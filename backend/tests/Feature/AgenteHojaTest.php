<?php

use App\Models\Tenant\Cliente;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\EjecucionHerramienta;
use App\Services\Agente\PoliticaAutonomia;
use App\Services\Agente\RegistroHerramientas;
use App\Services\CotizacionPedidoService;
use App\Services\Whatsapp\ConversacionWhatsappService;
use App\Services\Whatsapp\ExtraccionPedido;
use App\Services\Whatsapp\HojaEnvioService;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/AgenteAyudantes.php';

uses(RefreshDatabase::class);

// spec tenant/050, §5.5 (Fase 2): la hoja, el resumen y la atención. El envío se crea solo con el
// botón Confirmar de siempre (E1-02); nada se manda a WhatsApp (F2-02).

beforeEach(function () {
    $this->tenant = iniciarFlotillaDelAgente();
    $this->conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID1', 'telefono' => '5214613581090']);
});

afterEach(function () {
    cerrarFlotillaDelAgente();
});

/** Una herramienta de la Fase 2, con la política de conversación. */
function usarEnConversacion(string $nombre, array $entrada, ContextoAgente $contexto): EjecucionHerramienta
{
    return usarHerramienta($nombre, $entrada, $contexto, PoliticaAutonomia::conversacion());
}

/** La entrada de anotar_en_hoja: lo que no se indica no cambia. */
function hojaCon(array $cambios): array
{
    return array_merge([
        'sentido' => '', 'que_se_envia' => '', 'id_recogida' => '', 'id_entrega' => '',
        'indicaciones_recogida' => '', 'indicaciones_entrega' => '', 'sin_indicaciones_al_recoger' => false,
        'quien_recibe_nombre' => '', 'quien_recibe_telefono' => '', 'quien_entrega' => '',
        'quien_entrega_nombre' => '', 'quien_entrega_telefono' => '', 'no_sabe_telefono_de_quien_entrega' => false,
        'quien_paga' => '', 'cobro_producto' => '', 'importe_producto' => 0, 'cuando' => '', 'fecha' => '', 'hora' => '',
    ], $cambios);
}

/** Ubica la recogida (p1) y la entrega (p2) con el servidor. */
function puntosDelEnvio(ContextoAgente $contexto): void
{
    foreach (['Hidalgo 10, Centro', 'Morelos 20, Alameda'] as $direccion) {
        usarEnConversacion('ubicar_direccion', ['direccion' => $direccion, 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], $contexto);
    }
}

/** Un envío normal completo: Ana le manda un pastel a Alan, que paga el envío y $300 del pastel. */
function hojaCompleta(): array
{
    return hojaCon([
        'sentido' => 'enviar', 'que_se_envia' => 'Un pastel', 'id_recogida' => 'p1', 'id_entrega' => 'p2',
        'quien_recibe_nombre' => 'Alan', 'quien_recibe_telefono' => '461 123 4567', 'quien_entrega' => 'el_cliente',
        'quien_paga' => 'lado_entrega', 'cobro_producto' => 'si', 'importe_producto' => 300,
    ]);
}

it('la política de solo consulta no ofrece las herramientas que escriben; la de conversación sí', function () {
    $registro = app(RegistroHerramientas::class);
    $consulta = array_column($registro->definiciones(PoliticaAutonomia::soloConsulta()), 'name');
    $conversacion = array_column($registro->definiciones(PoliticaAutonomia::conversacion()), 'name');

    expect($consulta)->not->toContain('anotar_en_hoja')->not->toContain('pasar_a_persona')
        ->and($conversacion)->toContain('anotar_en_hoja', 'mostrar_resumen', 'descartar_hoja', 'anotar_en_envio', 'pasar_a_persona')
        ->and($conversacion)->toHaveCount(count(RegistroHerramientas::DEL_AGENTE));

    $rechazo = usarHerramienta('anotar_en_hoja', hojaCompleta(), ContextoAgente::paraTelefono('4613581090'))->resultado;
    expect($rechazo->errores[0]['codigo'])->toBe('NO_PERMITIDA')
        ->and(WhatsappSolicitud::count())->toBe(0);
});

it('anotar_en_hoja abre la hoja de la conversación, anota con los puntos del servidor y dice lo que falta', function () {
    clienteDelAgente();
    $contexto = ContextoAgente::paraTelefono('4613581090');
    puntosDelEnvio($contexto);

    $resultado = usarEnConversacion('anotar_en_hoja', hojaCon([
        'sentido' => 'enviar', 'que_se_envia' => 'Un pastel', 'id_entrega' => 'p2',
        'quien_recibe_nombre' => 'Alan', 'indicaciones_entrega' => 'Portón negro',
    ]), $contexto)->resultado;

    $hoja = WhatsappSolicitud::sole();
    expect($resultado->estado)->toBe('ok')
        ->and($hoja->id_conversacion)->toBe($this->conversacion->id_conversacion)
        ->and($hoja->estado)->toBe(WhatsappSolicitud::ABIERTA)
        ->and($hoja->entrega_lat)->toBe(20.53)
        ->and($hoja->entrega_referencias)->toBe('Portón negro')
        ->and($hoja->id_pedido)->toBeNull()
        ->and(array_column($resultado->datos['faltan'], 'dato'))->toBe(['destinatario_telefono', 'quien_entrega', 'recogida', 'quien_paga', 'cobro_producto'])
        ->and(json_encode($resultado->toArray()))->not->toContain('-100.82')
        ->and(Pedido::count())->toBe(0);
});

it('anotar_en_hoja avisa del punto desconocido, el teléfono inválido, la hora que no se puede y el punto sin cobertura', function () {
    clienteDelAgente();
    $contexto = ContextoAgente::paraTelefono('4613581090');
    $this->mock(CotizacionPedidoService::class)->shouldReceive('cubre')->andReturn(false);
    puntosDelEnvio($contexto);

    $resultado = usarEnConversacion('anotar_en_hoja', hojaCon([
        'sentido' => 'enviar', 'id_recogida' => 'p9', 'id_entrega' => 'p2', 'quien_recibe_telefono' => '123',
        'cuando' => 'programado', 'fecha' => now()->subDay()->toDateString(), 'hora' => '10:00',
    ]), $contexto)->resultado;

    $hoja = WhatsappSolicitud::sole();
    expect($resultado->datos['avisos'])->toHaveCount(4)
        ->and($hoja->tieneEntrega())->toBeFalse()
        ->and($hoja->destinatario_telefono)->toBeNull()
        ->and($hoja->programada())->toBeFalse();
});

it('anotar_en_hoja no toca las hojas de comida, prueba o cotización: siguen con el bot (T-11)', function () {
    WhatsappSolicitud::create(['id_conversacion' => $this->conversacion->id_conversacion, 'estado' => WhatsappSolicitud::ABIERTA, 'sentido' => WhatsappSolicitud::COMIDA]);

    $resultado = usarEnConversacion('anotar_en_hoja', hojaCon(['que_se_envia' => 'Pizza']), ContextoAgente::paraTelefono('4613581090'))->resultado;

    expect($resultado->errores[0]['codigo'])->toBe('HOJA_DEL_BOT')
        ->and(WhatsappSolicitud::sole()->descripcion_paquete)->toBeNull();
});

it('mostrar_resumen no se muestra con faltantes ni sin cliente registrado (el registro es del bot)', function () {
    $contexto = ContextoAgente::paraTelefono('4613581090');
    puntosDelEnvio($contexto);
    usarEnConversacion('anotar_en_hoja', hojaCompleta(), $contexto);

    $resultado = usarEnConversacion('mostrar_resumen', [], $contexto)->resultado;

    expect($resultado->errores[0]['codigo'])->toBe('HOJA_INCOMPLETA')
        ->and($resultado->errores[0]['mensaje'])->toContain('registro')
        ->and($contexto->salidas())->toBe([])
        ->and(WhatsappSolicitud::sole()->estado)->toBe(WhatsappSolicitud::ABIERTA);
});

it('mostrar_resumen arma el resumen del servidor con sus botones y el botón Confirmar de siempre crea el envío (E1-02)', function () {
    $cliente = clienteDelAgente();
    $contexto = ContextoAgente::paraTelefono('4613581090');
    puntosDelEnvio($contexto);
    expect(usarEnConversacion('anotar_en_hoja', hojaCompleta(), $contexto)->resultado->datos['faltan'])->toBe([]);

    $resultado = usarEnConversacion('mostrar_resumen', [], $contexto)->resultado;
    $salida = $contexto->salidas()[0];

    expect($resultado->datos)->toMatchArray(['mostrado' => true, 'precio_en_texto' => '$15.00'])
        ->and($salida['botones'])->toBe(['confirmar' => 'Confirmar', 'corregir' => 'Corregir', 'cancelar' => 'Cancelar'])
        ->and($salida['texto'])->toContain('Envías: Un pastel')->toContain('Envío: $15.00 (6 km), lo paga Alan')->toContain('Alan paga en total: $315.00')
        ->and(WhatsappSolicitud::sole()->estado)->toBe(WhatsappSolicitud::CONFIRMANDO)
        ->and(Pedido::count())->toBe(0);

    $confirmado = pulsa($this->conversacion, 'confirmar');
    $pedido = Pedido::withoutGlobalScopes()->sole();

    expect($confirmado->texto)->toContain("Tu envío quedó como {$pedido->numero_pedido}")
        ->and($pedido->id_cliente)->toBe($cliente->id_cliente)
        ->and($pedido->nombre_solicitante)->toBe('Alan')
        ->and($pedido->telefono_solicitante)->toBe('4611234567')
        ->and((float) $pedido->importe_envio)->toBe(15.0)
        ->and((float) $pedido->importe_cobro)->toBe(300.0)
        ->and(WhatsappSolicitud::sole()->estado)->toBe(WhatsappSolicitud::CONFIRMADA);
});

it('corregir la hoja después del resumen la regresa a abierta para mostrarlo otra vez', function () {
    clienteDelAgente();
    $contexto = ContextoAgente::paraTelefono('4613581090');
    puntosDelEnvio($contexto);
    usarEnConversacion('anotar_en_hoja', hojaCompleta(), $contexto);
    usarEnConversacion('mostrar_resumen', [], $contexto);

    usarEnConversacion('anotar_en_hoja', hojaCon(['importe_producto' => 250]), $contexto);

    expect(WhatsappSolicitud::sole())->estado->toBe(WhatsappSolicitud::ABIERTA)->importe_producto->toBe(250.0);
});

it('descartar_hoja cancela solo la hoja, nunca un envío', function () {
    $cliente = clienteDelAgente();
    $envio = envioDelAgente($cliente, 'PED-000001');
    $contexto = ContextoAgente::paraTelefono('4613581090');
    usarEnConversacion('anotar_en_hoja', hojaCon(['sentido' => 'enviar', 'que_se_envia' => 'Llaves']), $contexto);

    $resultado = usarEnConversacion('descartar_hoja', [], $contexto)->resultado;

    expect($resultado->estado)->toBe('ok')
        ->and(WhatsappSolicitud::sole()->estado)->toBe(WhatsappSolicitud::CANCELADA)
        ->and($envio->fresh()->estado)->toBe('PUBLICADO')
        ->and(usarEnConversacion('descartar_hoja', [], $contexto)->resultado->estado)->toBe('sin_datos');
});

it('anotar_en_envio agrega la nota a un envío de quien escribe y no a los de otro cliente', function () {
    $cliente = clienteDelAgente();
    $propio = envioDelAgente($cliente, 'PED-000001');
    envioDelAgente(Cliente::create(['nombre' => 'Otro', 'telefono' => '4610000000', 'estado' => 'Activo']), 'PED-000002');
    $contexto = ContextoAgente::paraTelefono('4613581090');

    $resultado = usarEnConversacion('anotar_en_envio', ['folio' => '', 'nota' => 'Tocar fuerte, el timbre no sirve'], $contexto)->resultado;
    $ajeno = usarEnConversacion('anotar_en_envio', ['folio' => 'PED-000002', 'nota' => 'Hola'], $contexto)->resultado;

    expect($resultado->datos)->toMatchArray(['folio' => 'PED-000001', 'anotada' => true])
        ->and(PedidoNota::sole())->id_pedido->toBe($propio->id_pedido)->origen->toBe(PedidoNota::CLIENTE)
        ->and($ajeno->errores[0]['codigo'])->toBe('ENVIO_NO_ENCONTRADO');
});

it('pasar_a_persona para cancelar marca la bandeja, pausa el bot y deja el motivo en el envío sin cancelarlo (T-07)', function () {
    $cliente = clienteDelAgente();
    $envio = envioDelAgente($cliente, 'PED-000001');
    $contexto = ContextoAgente::paraTelefono('4613581090', '4611112222');

    $resultado = usarEnConversacion('pasar_a_persona', ['motivo' => 'pide_cancelar', 'detalle' => 'Ya no lo necesita', 'folio' => ''], $contexto)->resultado;
    $conversacion = $this->conversacion->fresh();

    expect($resultado->datos)->toMatchArray(['avisado' => true, 'folio' => 'PED-000001', 'telefono_de_la_flotilla' => '4611112222'])
        ->and($conversacion->pide_persona_en)->not->toBeNull()
        ->and($conversacion->botPausado())->toBeTrue()
        ->and(PedidoNota::sole()->texto)->toBe('Pide cancelar el envío: Ya no lo necesita')
        ->and($envio->fresh()->estado)->toBe('PUBLICADO');
});

it('pasar_a_persona para que le llamen lo marca sin pausar el bot (031 RN-111)', function () {
    $contexto = ContextoAgente::paraTelefono('4613581090');

    usarEnConversacion('pasar_a_persona', ['motivo' => 'pide_llamada', 'detalle' => '', 'folio' => ''], $contexto);
    $conversacion = $this->conversacion->fresh();

    expect($conversacion->pide_llamada_en)->not->toBeNull()
        ->and($conversacion->botPausado())->toBeFalse();
});

it('la lista de faltantes sigue las mismas reglas que las preguntas del bot (F2-03)', function () {
    $cliente = clienteDelAgente();
    $bot = app(ConversacionWhatsappService::class);
    $siguientePaso = new ReflectionMethod($bot, 'siguientePaso');
    $hojas = app(HojaEnvioService::class);
    $conocido = fn (string $paso) => match (true) {
        str_starts_with($paso, 'recogida') => 'recogida',
        str_starts_with($paso, 'entrega') => 'entrega',
        in_array($paso, ['cliente_nombre', 'cliente_telefono'], true) => 'registro',
        default => $paso,
    };
    $uno = fn (array $opciones) => $opciones[mt_rand(0, count($opciones) - 1)];
    mt_srand(50);

    for ($i = 0; $i < 400; $i++) {
        $atributos = [
            'id_conversacion' => $this->conversacion->id_conversacion,
            'estado' => WhatsappSolicitud::ABIERTA,
            'sentido' => $uno([WhatsappSolicitud::ENVIAR, WhatsappSolicitud::RECIBIR]),
            'pide_hora' => $uno([false, false, false, true]),
            'descripcion_paquete' => $uno([null, 'Pastel', 'Pastel', 'Pastel']),
            'destinatario_nombre' => $uno([null, 'Alan', 'Alan']),
            'destinatario_telefono' => $uno([null, '4611234567', '4611234567']),
            'entrega_lat' => $uno([null, 20.53, 20.53]),
            'recogida_lat' => $uno([null, 20.52, 20.52]),
            'quien_entrega' => $uno([null, WhatsappSolicitud::ENTREGA_CLIENTE, WhatsappSolicitud::ENTREGA_OTRA]),
            'contacto_recogida_nombre' => $uno([null, 'Luis', 'Luis']),
            'contacto_recogida_telefono' => $uno([null, '', '4611112222']),
            'indicaciones_preguntadas' => $uno([false, true]),
            'recogida_referencias' => $uno([null, null, 'Portón']),
            'quien_paga' => $uno([null, ExtraccionPedido::PAGA_REMITENTE, ExtraccionPedido::PAGA_DESTINATARIO]),
            'cobro_producto' => $uno([null, ExtraccionPedido::SI, ExtraccionPedido::NO]),
            'importe_producto' => $uno([null, 0, 300]),
        ];
        $atributos['entrega_lng'] = $atributos['entrega_lat'] === null ? null : -100.82;
        $atributos['recogida_lng'] = $atributos['recogida_lat'] === null ? null : -100.81;
        $conCliente = $uno([$cliente, $cliente, null]);

        $paso = $siguientePaso->invoke($bot, new WhatsappSolicitud($atributos), $this->conversacion, $conCliente);
        $faltan = $hojas->faltantes(new WhatsappSolicitud($atributos), $conCliente);

        expect($faltan[0] ?? null)->toBe($paso === null ? null : $conocido($paso[0]), 'Caso '.json_encode($atributos + ['cliente' => $conCliente !== null]));
    }
});
