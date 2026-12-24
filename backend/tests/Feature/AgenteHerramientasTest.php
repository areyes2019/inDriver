<?php

use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\DireccionCliente;
use App\Models\Tenant\PedidoEstado;
use App\Models\Tenant\PedidoSeguimiento;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappSolicitud;
use App\Models\Tenant\ZonaServicio;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\Herramienta;
use App\Services\Agente\NivelHerramienta;
use App\Services\Agente\PoliticaAutonomia;
use App\Services\Agente\RegistroHerramientas;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\Agente\ValidadorEsquema;
use App\Services\Whatsapp\PreguntasFrecuentes;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/AgenteAyudantes.php';

uses(RefreshDatabase::class);

// spec tenant/050, §5.3 (etapa 01): registro central y herramientas de consulta.

beforeEach(function () {
    $this->tenant = iniciarFlotillaDelAgente();
});

afterEach(function () {
    cerrarFlotillaDelAgente();
});

/** Una herramienta de prueba con el nivel, el límite y el comportamiento que pida cada caso. */
function herramientaDePrueba(string $nombre, NivelHerramienta $nivel = NivelHerramienta::Consulta, ?Closure $ejecutar = null, int $segundos = 15, ?array $esquema = null): Herramienta
{
    return new class($nombre, $nivel, $ejecutar ?? fn () => ResultadoHerramienta::ok(['listo' => true]), $segundos, $esquema) implements Herramienta
    {
        public int $veces = 0;

        public function __construct(private string $n, private NivelHerramienta $v, private Closure $e, private int $s, private ?array $q) {}

        public function nombre(): string
        {
            return $this->n;
        }

        public function descripcion(): string
        {
            return 'Prueba.';
        }

        public function esquema(): array
        {
            return $this->q ?? [
                'type' => 'object',
                'properties' => ['texto' => ['type' => 'string', 'maxLength' => 5]],
                'required' => ['texto'],
                'additionalProperties' => false,
            ];
        }

        public function nivel(): NivelHerramienta
        {
            return $this->v;
        }

        public function segundosLimite(): int
        {
            return $this->s;
        }

        public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
        {
            $this->veces++;

            return ($this->e)($entrada, $this);
        }
    };
}

function registroVacio(): RegistroHerramientas
{
    return new RegistroHerramientas(new ValidadorEsquema);
}

function contextoDePrueba(): ContextoAgente
{
    return ContextoAgente::paraTelefono('4613581090');
}

// ── Registro ─────────────────────────────────────────────────────────────────────────────────────

it('solo acepta herramientas estrictas y sin nombres repetidos (T-03)', function () {
    $registro = registroVacio();
    $registro->registrar(herramientaDePrueba('uno'));

    expect(fn () => $registro->registrar(herramientaDePrueba('uno')))->toThrow(InvalidArgumentException::class, 'ya está registrada')
        ->and(fn () => $registro->registrar(herramientaDePrueba('abierta', esquema: ['type' => 'object', 'properties' => [], 'required' => []])))
        ->toThrow(InvalidArgumentException::class, 'sin propiedades extra')
        ->and(fn () => $registro->registrar(herramientaDePrueba('opcional', esquema: [
            'type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => [], 'additionalProperties' => false,
        ])))->toThrow(InvalidArgumentException::class, 'todas sus propiedades');
});

it('ofrece al modelo solo las herramientas que permite la política, estrictas y sin límites que la API no admite', function () {
    $registro = registroVacio();
    $registro->registrar(herramientaDePrueba('zeta'));
    $registro->registrar(herramientaDePrueba('alfa'));
    $registro->registrar(herramientaDePrueba('anotar', NivelHerramienta::Borrador));

    $definiciones = $registro->definiciones(PoliticaAutonomia::soloConsulta());

    expect(array_column($definiciones, 'name'))->toBe(['alfa', 'zeta'])
        ->and($definiciones[0]['strict'])->toBeTrue()
        ->and($definiciones[0]['inputSchema']['properties']['texto'])->toBe(['type' => 'string']);
});

it('las herramientas sin entrada viajan con un objeto vacío, no con una lista', function () {
    $definiciones = app(RegistroHerramientas::class)->definiciones(PoliticaAutonomia::soloConsulta());
    $verCliente = collect($definiciones)->firstWhere('name', 'ver_cliente');

    expect(json_encode($verCliente['inputSchema']))->toContain('"properties":{}')
        // Las diez de consulta de la etapa 01 (§5.3); las de la Fase 2 no se ofrecen con esta política.
        ->and(array_column($definiciones, 'name'))->toHaveCount(10);
});

it('rechaza sin ejecutar una herramienta desconocida, una fuera de la política o una llamada repetida', function () {
    $registro = registroVacio();
    $anotar = herramientaDePrueba('anotar', NivelHerramienta::Borrador);
    $consulta = herramientaDePrueba('consulta');
    $registro->registrar($anotar);
    $registro->registrar($consulta);
    $contexto = contextoDePrueba();
    $politica = PoliticaAutonomia::soloConsulta();

    $desconocida = $registro->ejecutar('t1', 'borrar_todo', [], $contexto, $politica);
    $noPermitida = $registro->ejecutar('t2', 'anotar', ['texto' => 'hola'], $contexto, $politica);
    $primera = $registro->ejecutar('t3', 'consulta', ['texto' => 'hola'], $contexto, $politica);
    $repetida = $registro->ejecutar('t3', 'consulta', ['texto' => 'otra'], $contexto, $politica);

    expect($desconocida->resultado->errores[0]['codigo'])->toBe('HERRAMIENTA_DESCONOCIDA')
        ->and($noPermitida->resultado->estado)->toBe(ResultadoHerramienta::RECHAZADO)
        ->and($noPermitida->resultado->errores[0]['codigo'])->toBe('NO_PERMITIDA')
        ->and($anotar->veces)->toBe(0)
        ->and($primera->resultado->estado)->toBe(ResultadoHerramienta::OK)
        ->and($repetida->resultado->errores[0]['codigo'])->toBe('LLAMADA_REPETIDA')
        ->and($consulta->veces)->toBe(1);
});

it('valida la entrada en el servidor, también los límites que no viajan a la API', function () {
    $registro = registroVacio();
    $registro->registrar($herramienta = herramientaDePrueba('consulta'));
    $contexto = contextoDePrueba();
    $politica = PoliticaAutonomia::soloConsulta();

    $larga = $registro->ejecutar('t1', 'consulta', ['texto' => 'demasiado'], $contexto, $politica);
    $extra = $registro->ejecutar('t2', 'consulta', ['texto' => 'ok', 'id_cliente' => 9], $contexto, $politica);
    $falta = $registro->ejecutar('t3', 'consulta', [], $contexto, $politica);

    expect($larga->resultado->errores[0])->toMatchArray(['codigo' => 'ENTRADA_INVALIDA', 'recuperable' => true])
        ->and($larga->resultado->errores[0]['mensaje'])->toContain('pasa de 5 caracteres')
        ->and($extra->resultado->errores[0]['mensaje'])->toContain('entrada.id_cliente no está permitido')
        ->and($falta->resultado->errores[0]['mensaje'])->toContain('falta entrada.texto')
        ->and($herramienta->veces)->toBe(0);
});

it('contesta de memoria la misma consulta en la misma tarea (idempotencia)', function () {
    $registro = registroVacio();
    $registro->registrar($herramienta = herramientaDePrueba('consulta'));
    $contexto = contextoDePrueba();

    $registro->ejecutar('t1', 'consulta', ['texto' => 'hola'], $contexto, PoliticaAutonomia::soloConsulta());
    $segunda = $registro->ejecutar('t2', 'consulta', ['texto' => 'hola'], $contexto, PoliticaAutonomia::soloConsulta());

    expect($segunda->deMemoria)->toBeTrue()
        ->and($segunda->resultado->estado)->toBe(ResultadoHerramienta::OK)
        ->and($herramienta->veces)->toBe(1);
});

it('reintenta una vez una consulta que falla y luego devuelve un error sin detalles internos', function () {
    $registro = registroVacio();
    $registro->registrar($falla = herramientaDePrueba('falla', ejecutar: fn () => throw new RuntimeException('SQLSTATE secreto')));
    $registro->registrar($segunda = herramientaDePrueba('segunda', ejecutar: function (array $e, $h) {
        if ($h->veces === 1) {
            throw new RuntimeException('se cayó la red');
        }

        return ResultadoHerramienta::ok(['listo' => true]);
    }));
    $contexto = contextoDePrueba();

    $fallida = $registro->ejecutar('t1', 'falla', ['texto' => 'a'], $contexto, PoliticaAutonomia::soloConsulta());
    $recuperada = $registro->ejecutar('t2', 'segunda', ['texto' => 'a'], $contexto, PoliticaAutonomia::soloConsulta());

    expect($fallida->intentos)->toBe(2)
        ->and($fallida->resultado->errores[0]['codigo'])->toBe('FALLA_INTERNA')
        ->and(json_encode($fallida->resultado->toArray()))->not->toContain('SQLSTATE')
        ->and($recuperada->intentos)->toBe(2)
        ->and($recuperada->resultado->estado)->toBe(ResultadoHerramienta::OK);
});

it('descarta el resultado de una consulta que pasa su tiempo límite', function () {
    $registro = registroVacio();
    $registro->registrar(herramientaDePrueba('lenta', ejecutar: function () {
        usleep(20_000);

        return ResultadoHerramienta::ok(['tarde' => true]);
    }, segundos: 0));

    $ejecucion = $registro->ejecutar('t1', 'lenta', ['texto' => 'a'], contextoDePrueba(), PoliticaAutonomia::soloConsulta());

    expect($ejecucion->resultado->errores[0]['codigo'])->toBe('TIEMPO_AGOTADO')
        ->and($ejecucion->resultado->datos)->toBe([]);
});

// ── Clientes ─────────────────────────────────────────────────────────────────────────────────────

it('ver_cliente identifica a quien escribe por su teléfono y da sus direcciones con id_punto, sin coordenadas', function () {
    $cliente = clienteDelAgente('461 358 1090');
    $cliente->update(['nombre_negocio' => 'Pasteles Ana']);
    DireccionCliente::create(['id_cliente' => $cliente->id_cliente, 'alias' => 'Casa', 'calle' => 'Hidalgo', 'numero' => '10', 'colonia' => 'Centro', 'ciudad' => 'Celaya', 'latitud' => 20.52, 'longitud' => -100.81]);
    DireccionCliente::create(['id_cliente' => $cliente->id_cliente, 'alias' => 'Sin mapa', 'calle' => 'Juárez', 'numero' => '5']);

    $contexto = contextoDePrueba();
    $resultado = usarHerramienta('ver_cliente', [], $contexto)->resultado;

    expect($resultado->datos)->toMatchArray(['registrado' => true, 'nombre' => 'Ana', 'negocio' => 'Pasteles Ana'])
        ->and($resultado->datos['direcciones'][1])->toMatchArray(['id_punto' => 'p1', 'alias' => 'Casa', 'direccion' => 'Hidalgo 10, Centro, Celaya', 'ubicada' => true])
        ->and($resultado->datos['direcciones'][0])->toMatchArray(['id_punto' => null, 'ubicada' => false])
        ->and(json_encode($resultado->toArray()))->not->toContain('20.52')
        ->and($contexto->punto('p1'))->toMatchArray(['lat' => 20.52, 'lng' => -100.81]);
});

it('ver_cliente sin cliente registrado no inventa datos', function () {
    $resultado = usarHerramienta('ver_cliente')->resultado;

    expect($resultado->estado)->toBe(ResultadoHerramienta::SIN_DATOS)
        ->and($resultado->datos['mensaje'])->toContain('no está registrada');
});

it('ver_cliente no liga el cliente a la conversación: solo lee', function () {
    $cliente = clienteDelAgente();
    $conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.1', 'telefono' => '5214613581090']);

    $contexto = contextoDePrueba();
    usarHerramienta('ver_cliente', [], $contexto);

    expect($contexto->cliente?->id_cliente)->toBe($cliente->id_cliente)
        ->and($conversacion->fresh()->id_cliente)->toBeNull();
});

it('ver_envios da los activos y los últimos, solo de quien escribe (aislamiento)', function () {
    $ana = clienteDelAgente();
    $otro = clienteDelAgente('4619990000', 'Beto');
    envioDelAgente($ana, 'PED-000001', ['estado' => 'ENTREGADO']);
    envioDelAgente($ana, 'PED-000002', ['estado' => 'EN_CAMINO']);
    envioDelAgente($otro, 'PED-000003');

    $resultado = usarHerramienta('ver_envios')->resultado;

    expect(array_column($resultado->datos['activos'], 'folio'))->toBe(['PED-000002'])
        ->and(array_column($resultado->datos['ultimos'], 'folio'))->toBe(['PED-000002', 'PED-000001'])
        ->and($resultado->datos['activos'][0]['estado_en_palabras'])->toBe('en camino a entregar')
        ->and(json_encode($resultado->toArray()))->not->toContain('PED-000003')
        ->and(json_encode($resultado->toArray()))->not->toContain('4611234567');
});

it('ver_envios también encuentra los envíos pedidos desde la conversación sin cliente registrado', function () {
    $otro = clienteDelAgente('4619990000', 'Beto');
    $pedido = envioDelAgente($otro, 'PED-000010');
    $conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.1', 'telefono' => '5214613581090']);
    WhatsappSolicitud::create(['id_conversacion' => $conversacion->id_conversacion, 'estado' => WhatsappSolicitud::CONFIRMADA, 'id_pedido' => $pedido->id_pedido]);

    $resultado = usarHerramienta('ver_envios')->resultado;

    expect(array_column($resultado->datos['activos'], 'folio'))->toBe(['PED-000010']);
});

// ── Logística ────────────────────────────────────────────────────────────────────────────────────

it('ver_envio da los hitos y el enlace de seguimiento cuando ya hay repartidor, nunca su ubicación', function () {
    $ana = clienteDelAgente();
    $pedido = envioDelAgente($ana, 'PED-000005', ['estado' => 'EN_CAMINO']);
    PedidoEstado::create(['id_pedido' => $pedido->id_pedido, 'estado_anterior' => 'PUBLICADO', 'estado_nuevo' => 'TOMADO', 'origen' => 'CONDUCTOR', 'latitud' => 20.6, 'longitud' => -100.9]);
    PedidoEstado::create(['id_pedido' => $pedido->id_pedido, 'estado_anterior' => 'ARRIBADO', 'estado_nuevo' => 'EN_CAMINO', 'origen' => 'CONDUCTOR']);
    PedidoSeguimiento::create(['id_pedido' => $pedido->id_pedido, 'clave' => 'clave-de-seguimiento']);

    $resultado = usarHerramienta('ver_envio', ['folio' => 'ped-000005'])->resultado;

    expect(array_column($resultado->datos['hitos'], 'estado'))->toBe(['TOMADO', 'EN_CAMINO'])
        ->and($resultado->datos['enlace_seguimiento'])->toEndWith('/envio/moto-uno/clave-de-seguimiento')
        ->and(json_encode($resultado->toArray()))->not->toContain('20.6');
});

it('ver_envio sin repartidor no da enlace, y con folio vacío toma el activo más reciente', function () {
    $ana = clienteDelAgente();
    envioDelAgente($ana, 'PED-000006', ['estado' => 'PUBLICADO']);

    $resultado = usarHerramienta('ver_envio', ['folio' => ''])->resultado;

    expect($resultado->datos['folio'])->toBe('PED-000006')
        ->and($resultado->datos['estado_en_palabras'])->toBe('buscando repartidor')
        ->and($resultado->datos['enlace_seguimiento'])->toBeNull();
});

it('ver_envio no revela el envío de otro cliente', function () {
    clienteDelAgente();
    envioDelAgente(clienteDelAgente('4619990000', 'Beto'), 'PED-000007');

    $resultado = usarHerramienta('ver_envio', ['folio' => 'PED-000007'])->resultado;

    expect($resultado->errores[0]['codigo'])->toBe('ENVIO_NO_ENCONTRADO')
        ->and($resultado->datos)->toBe([]);
});

it('ubicar_direccion devuelve un id_punto y si está en zona, sin coordenadas', function () {
    $contexto = contextoDePrueba();

    $resultado = usarHerramienta('ubicar_direccion', ['direccion' => 'Hidalgo 10, Centro', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], $contexto)->resultado;

    expect($resultado->datos)->toMatchArray(['resultado' => 'ubicado', 'id_punto' => 'p1', 'en_zona' => true])
        ->and(json_encode($resultado->toArray()))->not->toContain('-100.81')
        ->and($contexto->punto('p1'))->toMatchArray(['lat' => 20.52, 'lng' => -100.81]);
});

it('ubicar_direccion avisa cuando el punto queda fuera de la zona de servicio', function () {
    ZonaServicio::create(['nombre' => 'Centro', 'estado' => 'Activo', 'poligono' => [
        ['lat' => 20.50, 'lng' => -100.83], ['lat' => 20.50, 'lng' => -100.80],
        ['lat' => 20.54, 'lng' => -100.80], ['lat' => 20.54, 'lng' => -100.83],
    ]]);
    googleResponde(['Rancho Lejano 1' => [20.70, -100.60]]);

    $resultado = usarHerramienta('ubicar_direccion', ['direccion' => 'Rancho Lejano 1', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''])->resultado;

    expect($resultado->datos['en_zona'])->toBeFalse();
});

it('ubicar_direccion ofrece opciones cuando el negocio tiene varias sucursales, cada una con su id_punto', function () {
    placesResponde(['oxxo' => [
        ['OXXO Centro', 'Hidalgo 1, Centro, Celaya', 20.521, -100.811],
        ['OXXO Alameda', 'Morelos 2, Alameda, Celaya', 20.531, -100.821],
    ]]);

    $resultado = usarHerramienta('ubicar_direccion', ['direccion' => '', 'entre_calles' => '', 'lugar' => 'OXXO', 'zona' => '', 'id_punto_cercano' => ''])->resultado;

    expect($resultado->datos['resultado'])->toBe('opciones')
        ->and(array_column($resultado->datos['opciones'], 'id_punto'))->toBe(['p1', 'p2'])
        ->and($resultado->restricciones)->toContain('Si hay varias opciones, pregunta al cliente cuál es; no elijas tú.');
});

it('ubicar_direccion sin dirección o sin resultado devuelve un error recuperable', function () {
    $vacia = usarHerramienta('ubicar_direccion', ['direccion' => ' ', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''])->resultado;
    $nada = usarHerramienta('ubicar_direccion', ['direccion' => 'Calle Inexistente 99', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''])->resultado;

    expect($vacia->errores[0])->toMatchArray(['codigo' => 'SIN_DIRECCION', 'recuperable' => true])
        ->and($nada->errores[0])->toMatchArray(['codigo' => 'NO_ENCONTRADO', 'recuperable' => true]);
});

it('ubicar_direccion no acepta una colonia como domicilio, ni por dirección ni como lugar (spec 050 §5.9)', function () {
    googleResponde(['colonia 3 guerras' => [20.53, -100.80, 'APPROXIMATE']]);
    placesResponde(['3 guerras' => [['Tres Guerras', 'Tres Guerras, Celaya, Gto.', 20.53, -100.80, 'OPERATIONAL', null, ['sublocality_level_1', 'sublocality', 'political']]]]);

    $porDireccion = usarHerramienta('ubicar_direccion', ['direccion' => 'colonia 3 guerras', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''])->resultado;
    $comoLugar = usarHerramienta('ubicar_direccion', ['direccion' => '', 'entre_calles' => '', 'lugar' => '3 Guerras', 'zona' => '', 'id_punto_cercano' => ''])->resultado;

    expect($porDireccion->errores[0])->toMatchArray(['codigo' => 'DIRECCION_GENERAL', 'recuperable' => true])
        ->and($comoLugar->errores[0])->toMatchArray(['codigo' => 'DIRECCION_GENERAL', 'recuperable' => true]);
});

it('ubicar_direccion entre una colonia y un negocio se queda con el negocio', function () {
    placesResponde(['tres guerras' => [
        ['Tres Guerras', 'Tres Guerras, Celaya, Gto.', 20.53, -100.80, 'OPERATIONAL', null, ['neighborhood', 'political']],
        ['Pastelería Tres Guerras', 'Av. Tres Guerras 15, Celaya, Gto.', 20.531, -100.801, 'OPERATIONAL', null, ['bakery', 'store', 'establishment']],
    ]]);

    $resultado = usarHerramienta('ubicar_direccion', ['direccion' => '', 'entre_calles' => '', 'lugar' => 'Tres Guerras', 'zona' => '', 'id_punto_cercano' => ''])->resultado;

    expect($resultado->datos['resultado'])->toBe('ubicado')
        ->and($resultado->datos['direccion'])->toStartWith('Pastelería Tres Guerras')
        ->and($resultado->datos['lugar_amplio'])->toBeFalse();
});

it('ubicar_direccion busca en toda la cobertura si cerca del otro punto solo salen colonias (spec 050 §5.9)', function () {
    googleResponde(['Real del Seminario 122' => [20.527, -100.844]]);
    placesResponde(['mercado de abastos' => [
        ['Mercado de Abastos "Benito Juárez"', 'Av. Constituyentes 360, El Vergel, Celaya', 20.51, -100.80, 'OPERATIONAL', null, ['market', 'point_of_interest', 'establishment']],
        ['Central de Abastos', 'Central de Abastos, Celaya', 20.50, -100.79, 'OPERATIONAL', null, ['sublocality_level_1', 'sublocality', 'political']],
    ]]);
    placesConSesgoResponde(['mercado de abastos' => [
        ['Central de Abastos', 'Central de Abastos, Celaya', 20.50, -100.79, 'OPERATIONAL', null, ['sublocality_level_1', 'sublocality', 'political']],
    ]]);
    $contexto = contextoDePrueba();
    $recogida = usarHerramienta('ubicar_direccion', ['direccion' => 'Real del Seminario 122', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], $contexto)->resultado;

    $resultado = usarHerramienta('ubicar_direccion', ['direccion' => '', 'entre_calles' => '', 'lugar' => 'mercado de abastos', 'zona' => '', 'id_punto_cercano' => $recogida->datos['id_punto']], $contexto)->resultado;

    expect($resultado->datos['resultado'])->toBe('ubicado')
        ->and($resultado->datos['direccion'])->toContain('Benito Juárez')
        ->and($resultado->datos['lugar_amplio'])->toBeTrue();
});

it('ubicar_direccion busca el puro nombre si con la zona solo sale la colonia (spec 050 §5.9, W10)', function () {
    placesResponde([
        'mercado de abastos celaya' => [
            ['Central de Abastos', 'Central de Abastos, Celaya', 20.50, -100.79, 'OPERATIONAL', null, ['sublocality_level_1', 'sublocality', 'political']],
        ],
        'mercado de abastos' => [
            ['Mercado de Abastos "Benito Juárez"', 'Av. Constituyentes 360, El Vergel, Celaya', 20.51, -100.80, 'OPERATIONAL', null, ['market', 'point_of_interest', 'establishment']],
            ['Central de Abastos', 'Central de Abastos, Celaya', 20.50, -100.79, 'OPERATIONAL', null, ['sublocality_level_1', 'sublocality', 'political']],
        ],
    ]);

    $resultado = usarHerramienta('ubicar_direccion', ['direccion' => '', 'entre_calles' => '', 'lugar' => 'Mercado de Abastos', 'zona' => 'Celaya', 'id_punto_cercano' => ''])->resultado;

    expect($resultado->datos['resultado'])->toBe('ubicado')
        ->and($resultado->datos['direccion'])->toContain('Benito Juárez');
});

it('ubicar_direccion acepta un lugar amplio y pide preguntar en qué parte (opción A)', function () {
    placesResponde(['alameda' => [['Alameda Hidalgo', 'Centro, Celaya, Gto.', 20.52, -100.815, 'OPERATIONAL', null, ['park', 'tourist_attraction', 'point_of_interest', 'establishment']]]]);

    $resultado = usarHerramienta('ubicar_direccion', ['direccion' => '', 'entre_calles' => '', 'lugar' => 'la Alameda', 'zona' => '', 'id_punto_cercano' => ''])->resultado;

    expect($resultado->datos['resultado'])->toBe('ubicado')
        ->and($resultado->datos['lugar_amplio'])->toBeTrue()
        ->and(implode(' ', $resultado->restricciones))->toContain('lugar amplio');
});

it('cotizar usa el motor de siempre con los id_punto del servidor', function () {
    $contexto = contextoDePrueba();
    usarHerramienta('ubicar_direccion', ['direccion' => 'Hidalgo 10, Centro', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], $contexto);
    usarHerramienta('ubicar_direccion', ['direccion' => 'Morelos 20, Alameda', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], $contexto);

    $resultado = usarHerramienta('cotizar', ['id_recogida' => 'p1', 'id_entrega' => 'p2', 'fecha' => '', 'hora' => ''], $contexto)->resultado;

    // 6 km: banderazo de $10 por 5 km más $5 por el km adicional.
    expect($resultado->datos)->toMatchArray(['km' => 6.0, 'importe_envio' => 15.0, 'precio_en_texto' => '$15.00', 'tarifa_nocturna' => false, 'cuando' => 'lo antes posible'])
        ->and($resultado->restricciones[0])->toContain('cópialo tal cual');
});

it('cotizar rechaza puntos que no salieron del servidor y horas que no se pueden programar', function () {
    $contexto = contextoDePrueba();
    usarHerramienta('ubicar_direccion', ['direccion' => 'Hidalgo 10, Centro', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], $contexto);
    usarHerramienta('ubicar_direccion', ['direccion' => 'Morelos 20, Alameda', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], $contexto);

    $inventado = usarHerramienta('cotizar', ['id_recogida' => 'p1', 'id_entrega' => 'p9', 'fecha' => '', 'hora' => ''], $contexto)->resultado;
    $pasado = usarHerramienta('cotizar', ['id_recogida' => 'p1', 'id_entrega' => 'p2', 'fecha' => '2020-01-01', 'hora' => '10:00'], $contexto)->resultado;

    expect($inventado->errores[0]['codigo'])->toBe('PUNTO_DESCONOCIDO')
        ->and($pasado->errores[0]['codigo'])->toBe('HORA_NO_PROGRAMABLE');
});

it('hay_repartidores dice solo sí o no', function () {
    expect(usarHerramienta('hay_repartidores')->resultado->datos)->toBe(['hay_repartidores_libres' => true]);
});

it('ver_restricciones da el horario y las horas programables de hoy y mañana', function () {
    $resultado = usarHerramienta('ver_restricciones')->resultado;

    expect($resultado->datos)->toHaveKeys(['horario', 'atiende_ahora', 'anticipacion_minima_min', 'programables'])
        ->and(array_column($resultado->datos['programables'], 'dia'))->toBe(['hoy', 'mañana'])
        ->and($resultado->datos['horario'])->toBe('Todos los días, a cualquier hora');
});

// ── Finanzas ─────────────────────────────────────────────────────────────────────────────────────

it('ver_tarifas da el texto de tarifas de la flotilla', function () {
    $resultado = usarHerramienta('ver_tarifas')->resultado;

    expect($resultado->datos['texto_para_cliente'])->toContain('$10')->toContain('$5');
});

it('calcular_cambio_destino respeta el interruptor de la spec 046', function () {
    $ana = clienteDelAgente();
    envioDelAgente($ana, 'PED-000008');
    $contexto = contextoDePrueba();
    usarHerramienta('ubicar_direccion', ['direccion' => 'Hidalgo 10, Centro', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], $contexto);

    $resultado = usarHerramienta('calcular_cambio_destino', ['folio' => 'PED-000008', 'punto' => 'entrega', 'id_punto_nuevo' => 'p1'], $contexto)->resultado;

    expect($resultado->errores[0])->toMatchArray(['codigo' => 'MODIFICACION_DESACTIVADA', 'recuperable' => false]);
});

it('calcular_cambio_destino calcula el incremento sin cambiar el envío ni dar la posición ni teléfonos', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::MODIFICAR_RUTA, 'Si');
    googleResponde(['Hidalgo 10, Centro' => [20.52, -100.81], 'Juárez 300, Lejos' => [20.60, -100.90]], 11000);
    $ana = clienteDelAgente();
    $pedido = envioDelAgente($ana, 'PED-000009');
    $contexto = contextoDePrueba();
    usarHerramienta('ubicar_direccion', ['direccion' => 'Juárez 300, Lejos', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], $contexto);

    $resultado = usarHerramienta('calcular_cambio_destino', ['folio' => 'PED-000009', 'punto' => 'entrega', 'id_punto_nuevo' => 'p1'], $contexto)->resultado;

    // 11 km: $10 por 5 km más 6 km a $5 = $40; antes pagaba $15.
    expect($resultado->datos)->toMatchArray(['importe_anterior' => 15, 'incremento' => 25, 'importe_nuevo' => 40, 'distancia_nueva_km' => 11.0])
        ->and($resultado->datos)->not->toHaveKeys(['posicion_conductor', 'telefono_solicitante', 'telefono_receptor', 'trazo_propuesto', 'tarifas'])
        ->and($resultado->restricciones[0])->toContain('al despachador')
        ->and($pedido->fresh()->direccion_entrega)->toBe('Morelos 20, Alameda');
});

it('calcular_cambio_destino no calcula sobre envíos de otro cliente', function () {
    clienteDelAgente();
    envioDelAgente(clienteDelAgente('4619990000', 'Beto'), 'PED-000011');
    $contexto = contextoDePrueba();
    usarHerramienta('ubicar_direccion', ['direccion' => 'Hidalgo 10, Centro', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], $contexto);

    $resultado = usarHerramienta('calcular_cambio_destino', ['folio' => 'PED-000011', 'punto' => 'entrega', 'id_punto_nuevo' => 'p1'], $contexto)->resultado;

    expect($resultado->errores[0]['codigo'])->toBe('ENVIO_NO_ENCONTRADO');
});

// ── Comunicación ─────────────────────────────────────────────────────────────────────────────────

it('buscar_respuesta da la respuesta aprobada y rechaza ids que no existen', function () {
    $ids = array_keys(app(PreguntasFrecuentes::class)->todas());

    $buena = usarHerramienta('buscar_respuesta', ['id' => $ids[0]])->resultado;
    $mala = usarHerramienta('buscar_respuesta', ['id' => 'descuento_gratis'])->resultado;

    expect($buena->estado)->toBe(ResultadoHerramienta::OK)
        ->and($buena->datos['texto_para_cliente'])->not->toBe('')
        ->and($mala->errores[0]['codigo'])->toBe('ENTRADA_INVALIDA');
});

it('el contexto toma la flotilla de la tenencia, no del modelo', function () {
    expect(contextoDePrueba()->slug)->toBe('moto-uno');
});
