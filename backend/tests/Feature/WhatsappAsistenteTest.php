<?php

use Anthropic\Client;
use App\Events\Tenant\NotaPedidoAgregada;
use App\Models\Tenant;
use App\Models\Tenant\AutomaticoBitacora;
use App\Models\Tenant\Ciudad;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;
use App\Models\Tenant\PedidoSeguimiento;
use App\Models\Tenant\Promocion;
use App\Models\Tenant\PromocionCliente;
use App\Models\Tenant\PromocionUso;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\Tenant\WhatsappSolicitud;
use App\Models\Tenant\ZonaServicio;
use App\Services\OfertaPedidoService;
use App\Services\Whatsapp\ConversacionWhatsappService;
use App\Services\Whatsapp\ExtraccionFallida;
use App\Services\Whatsapp\ExtraccionPedido;
use App\Services\Whatsapp\ExtractorPedidoIA;
use App\Services\Whatsapp\FrasesBot;
use App\Services\Whatsapp\PreguntasFrecuentes;
use App\Services\Whatsapp\RespuestaBot;
use App\Support\HoraOperacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

// spec tenant/031, etapa 6: la conversación que arma, confirma y crea el envío. La IA se simula:
// aquí se prueba lo que Laravel hace con lo que ella diga.

beforeEach(function () {
    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    config([
        'services.google_maps.key' => 'llave-de-maps',
        // D17: en las pruebas siempre sale la primera versión de cada frase.
        'services.whatsapp.frases_al_azar' => false,
    ]);

    $tenant = Tenant::create([
        'nombre_comercial' => 'Moto Uno',
        'razon_social' => 'Moto Uno SA de CV',
        'slug' => 'moto-uno',
        'estado' => 'Activo',
    ]);
    tenancy()->initialize($tenant);

    // 10 de banderazo con 5 km incluidos y 5 por km adicional: 6 km cuestan 15.
    ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, '10');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_INCLUIDOS, '5');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_ADICIONAL, '5');

    $this->conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID1', 'telefono' => '5214613581090']);
    googleResponde(lugaresDeCelaya());
    placesResponde([]);
    enlacesResponden([]);
    fingirGoogle();
    hayMotos(true);
});

/** spec 031 v1.9, RN-139: si hay repartidores disponibles ahora mismo. */
function hayMotos(bool $hay): void
{
    test()->partialMock(OfertaPedidoService::class)->shouldReceive('hayConductoresDisponibles')->andReturn($hay);
}

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

/**
 * La IA devuelve, en orden, lo que trae cada mensaje. Lo que no se indica, el mensaje no lo menciona.
 */
function iaDevuelve(array ...$mensajes): void
{
    $extracciones = array_map(fn (array $datos) => ExtraccionPedido::desdeArreglo(array_merge([
        'intencion' => 'pedido_envio',
        // spec 031 v1.9, RN-103: un mensaje con datos de un envío ya dice que el cliente envía.
        'sentido' => 'enviar',
        'quien_paga_envio' => 'no_dicho',
        'hay_cobro_producto' => 'no_dicho',
        'acepta_direccion_ofrecida' => 'no_dicho',
        'importe_producto' => 0,
        // spec 031 v1.11, RN-153: salvo que la prueba diga otra cosa, el cliente entrega él mismo.
        'entrega_el_cliente' => 'si',
    ], $datos)), $mensajes);

    test()->mock(ExtractorPedidoIA::class)->shouldReceive('extraer')->andReturn(...$extracciones);
}

/** Como lo hace el job: guarda lo que llega, lo atiende y anota la respuesta del bot. */
function clienteEscribe(WhatsappConversacion $conversacion, array $mensaje = []): RespuestaBot
{
    static $numero = 0;
    $numero++;

    $entrante = WhatsappMensaje::create(array_merge([
        'id_conversacion' => $conversacion->id_conversacion,
        'wamid' => "wamid.{$numero}",
        'direccion' => WhatsappMensaje::ENTRANTE,
        'tipo' => 'text',
        'texto' => 'mensaje del cliente',
        'enviado_en' => now(),
    ], $mensaje));

    $respuesta = app(ConversacionWhatsappService::class)->atender($conversacion->fresh(), collect([$entrante]), '4613581090');

    // RN-101: el saludo sale antes, en su propio mensaje.
    foreach ($respuesta->previos as $i => $previo) {
        WhatsappMensaje::create([
            'id_conversacion' => $conversacion->id_conversacion,
            'wamid' => "wamid.bot.{$numero}.previo.{$i}",
            'direccion' => WhatsappMensaje::SALIENTE,
            'tipo' => 'text',
            'texto' => $previo,
            'enviado_en' => now(),
        ]);
    }

    WhatsappMensaje::create([
        'id_conversacion' => $conversacion->id_conversacion,
        'wamid' => "wamid.bot.{$numero}",
        'direccion' => WhatsappMensaje::SALIENTE,
        'tipo' => $respuesta->botones === [] ? 'text' : 'interactive',
        'texto' => $respuesta->texto,
        'enviado_en' => now(),
    ]);

    return $respuesta;
}

function pulsa(WhatsappConversacion $conversacion, string $boton): RespuestaBot
{
    return clienteEscribe($conversacion, ['tipo' => 'interactive', 'texto' => ucfirst($boton), 'boton' => $boton]);
}

/**
 * Qué responde Google en esta prueba. Un solo `Http::fake` lee estos valores, porque un segundo
 * `Http::fake` no reemplaza al primero.
 *
 * @param  array<string, array{0: float, 1: float, 2?: string}>  $lugares  dirección => [lat, lng, location_type]
 */
function googleResponde(array $lugares, ?int $metros = 6000): void
{
    $GLOBALS['google_lugares'] = $lugares;
    $GLOBALS['google_metros'] = $metros;
}

/**
 * spec 031 v1.9, RN-119 y RN-129: qué encuentra Places. La primera clave contenida en la consulta gana.
 *
 * @param  array<string, list<array{0: string, 1: string, 2: float, 3: float, 4?: string, 5?: bool}>>  $lugares  texto => [[nombre, dirección, lat, lng, estado, abierto], ...]
 */
function placesResponde(array $lugares): void
{
    $GLOBALS['google_places'] = $lugares;
}

/**
 * RN-114: a dónde redirige cada enlace. Un destino `null` es un enlace que no abre.
 *
 * @param  array<string, string|null>  $redirecciones
 */
function enlacesResponden(array $redirecciones): void
{
    $GLOBALS['enlaces_mapas'] = $redirecciones;
}

function fingirGoogle(): void
{
    Http::fake(function (PeticionHttp $peticion) {
        $lugares = $GLOBALS['google_lugares'];
        $metros = $GLOBALS['google_metros'];

        if (str_contains($peticion->url(), 'places:searchText')) {
            $consulta = mb_strtolower((string) $peticion['textQuery']);

            foreach ($GLOBALS['google_places'] as $clave => $encontrados) {
                if (str_contains($consulta, mb_strtolower($clave))) {
                    return Http::response(['places' => array_map(fn (array $uno) => array_filter([
                        'displayName' => ['text' => $uno[0]],
                        'formattedAddress' => $uno[1],
                        'location' => ['latitude' => $uno[2], 'longitude' => $uno[3]],
                        'businessStatus' => $uno[4] ?? 'OPERATIONAL',
                        'currentOpeningHours' => isset($uno[5]) ? ['openNow' => $uno[5]] : null,
                    ]), $encontrados)]);
                }
            }

            return Http::response([]);
        }

        if (array_key_exists($peticion->url(), $GLOBALS['enlaces_mapas'])) {
            $destino = $GLOBALS['enlaces_mapas'][$peticion->url()];

            return $destino === null ? Http::response('', 404) : Http::response('', 302, ['Location' => $destino]);
        }

        if (str_contains($peticion->url(), 'google.com/maps/')) {
            return Http::response('<html></html>');
        }

        if (str_contains($peticion->url(), '/geocode/json') && isset($peticion['latlng'])) {
            return Http::response(['status' => 'OK', 'results' => [['formatted_address' => 'Av. Tecnológico 50, Celaya, Gto.']]]);
        }

        if (str_contains($peticion->url(), '/geocode/json')) {
            $lugar = $lugares[$peticion['address']] ?? null;

            if ($lugar === null) {
                return Http::response(['status' => 'ZERO_RESULTS', 'results' => []]);
            }

            // Varios resultados: [[lat, lng, tipo, dirección], ...], como cuando la calle existe en varias ciudades.
            $resultados = is_array($lugar[0]) ? $lugar : [$lugar];

            return Http::response(['status' => 'OK', 'results' => array_map(fn (array $uno) => [
                'formatted_address' => $uno[3] ?? "{$peticion['address']}, Gto.",
                'geometry' => ['location' => ['lat' => $uno[0], 'lng' => $uno[1]], 'location_type' => $uno[2] ?? 'ROOFTOP'],
            ], $resultados)]);
        }

        return $metros === null
            ? Http::response(['status' => 'ZERO_RESULTS', 'routes' => []])
            : Http::response(['status' => 'OK', 'routes' => [['legs' => [['distance' => ['value' => $metros]]]]]]);
    });
}

function lugaresDeCelaya(): array
{
    return [
        'Hidalgo 10, Centro' => [20.52, -100.81],
        'Morelos 20, Alameda' => [20.53, -100.82],
    ];
}

/** Todo lo del envío en un mensaje, contra entrega de $300 que paga quien recibe. */
function pedidoCompleto(array $cambios = []): array
{
    return array_merge([
        'descripcion_paquete' => 'Un pastel',
        'destinatario_nombre' => 'Alan',
        'entrega_direccion' => 'Morelos 20, Alameda',
        'destinatario_telefono' => '461 123 4567',
        'recogida_direccion' => 'Hidalgo 10, Centro',
        'quien_paga_envio' => 'destinatario',
        'hay_cobro_producto' => 'si',
        'importe_producto' => 300,
    ], $cambios);
}

function solicitud(): WhatsappSolicitud
{
    return WhatsappSolicitud::latest('id_solicitud')->firstOrFail();
}

it('saluda en su propio mensaje y pregunta con dos botones si va a enviar o recibir (031 v1.9, RN-100 y RN-102)', function () {
    iaDevuelve(['intencion' => 'otra', 'sentido' => 'no_dicho']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Hola, buenas']);

    expect($respuesta->previos)->toHaveCount(1)
        ->and($respuesta->previos[0])->toStartWith('¡Hola!')
        ->and($respuesta->texto)->toBe('¿Qué necesitas hoy?')
        ->not->toContain('Pásame estos datos')
        ->and($respuesta->botones)->toBe([
            ConversacionWhatsappService::BOTON_ENVIAR => '📦 Enviar algo',
            ConversacionWhatsappService::BOTON_RECIBIR => '🛵 Recibir algo',
        ])
        ->and(solicitud()->paso)->toBe('sentido');
});

it('pregunta lo que falta de uno en uno y en orden, con el nombre de quien recibe', function () {
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan'], ['entrega_direccion' => 'Morelos 20, Alameda']);

    $primera = clienteEscribe($this->conversacion, ['texto' => 'Le mando algo a Alan']);
    $segunda = clienteEscribe($this->conversacion, ['texto' => 'Morelos 20, Alameda']);

    // spec 031 v1.11, RN-151: en Enviar, primero la dirección de quien recibe y luego su teléfono.
    expect($primera->texto)->toContain('Muy bien.')->toContain('¿Y a dónde se lo llevamos a Alan? Calle, número y colonia.')
        ->and($segunda->texto)->not->toContain('¡Hola!')
        ->toContain('¿Me pasas el número de Alan? Así el repartidor le avisa cuando llegue.')
        ->and(solicitud()->entrega_direccion)->toBe('Morelos 20, Alameda, Gto.')
        ->and(solicitud()->paso)->toBe('destinatario_telefono');
});

it('arma el resumen con botones, registra al cliente nuevo y crea el pedido al confirmar', function () {
    iaDevuelve(pedidoCompleto(), ['nombre_cliente' => 'Abdias']);

    $pideNombre = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Abdias']);

    expect($pideNombre->texto)->toContain('¿Cómo te llamas')
        ->and($resumen->botones)->toBe(['confirmar' => 'Confirmar', 'corregir' => 'Corregir', 'cancelar' => 'Cancelar'])
        ->and($resumen->texto)
        ->toContain('Envías: Un pastel')
        ->toContain('Recoger en: Hidalgo 10, Centro, Gto.')
        ->toContain('Recibe: Alan, 4611234567')
        ->toContain('Envío: $15.00 (6 km), lo paga Alan')
        ->toContain('Alan paga en total: $315.00')
        // 300 de adelanto + 15 de envío + 30% de 15 por el regreso (RN-09).
        ->toContain('tú le devuelves $319.50');

    $cliente = Cliente::sole();
    expect($cliente->nombre)->toBe('Abdias')->and($cliente->telefono)->toBe('4613581090');

    $confirmado = pulsa($this->conversacion, 'confirmar');
    $pedido = Pedido::withoutGlobalScopes()->sole();

    expect($confirmado->texto)->toContain("Tu envío quedó como {$pedido->numero_pedido}")
        ->and($pedido->id_cliente)->toBe($cliente->id_cliente)
        ->and($pedido->nombre_solicitante)->toBe('Alan')
        ->and($pedido->telefono_solicitante)->toBe('4611234567')
        ->and($pedido->descripcion_paquete)->toBe('Un pastel')
        ->and($pedido->modalidad_pago)->toBe('RECEPTOR_PAGA_ENVIO_PRODUCTOS')
        ->and((float) $pedido->importe_envio)->toBe(15.0)
        ->and((float) $pedido->importe_cobro)->toBe(300.0)
        ->and((bool) $pedido->lo_antes_posible)->toBeTrue()
        ->and(solicitud()->estado)->toBe(WhatsappSolicitud::CONFIRMADA)
        // RN-40: la recogida queda guardada para la próxima vez.
        ->and($cliente->direcciones()->sole()->calle)->toBe('Hidalgo 10, Centro, Gto.');
});

it('dos confirmaciones crean un solo pedido', function () {
    iaDevuelve(pedidoCompleto(), ['nombre_cliente' => 'Abdias']);
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    clienteEscribe($this->conversacion, ['texto' => 'Abdias']);

    pulsa($this->conversacion, 'confirmar');
    $otra = pulsa($this->conversacion, 'confirmar');

    expect(Pedido::withoutGlobalScopes()->count())->toBe(1)
        ->and($otra->texto)->toContain('ya quedó confirmado como PED-000001');
});

it('sin ruta real por calles no da precio ni resumen', function () {
    googleResponde(lugaresDeCelaya(), metros: null);
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '461 358 1090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto());

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    expect($respuesta->texto)->toContain('no puedo calcular el precio')->toContain('4613581090')
        ->and($respuesta->botones)->toBe([]);
});

/*
| Regresión de la cotización (spec tenant/035, RN-21): fijan cómo cotiza hoy el bot antes de mover la
| cuenta a `CotizacionPedidoService`. Después del cambio deben pasar sin modificarse.
*/

it('cotiza kilómetros con decimales y redondea el precio a múltiplos de 5, como siempre', function () {
    // 6.3 km: 10 + (6.3 - 5) × 5 = 16.50, que sube a 20 (pasa $1.50 del múltiplo inferior).
    googleResponde(lugaresDeCelaya(), metros: 6300);
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '461 358 1090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto());

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    expect((float) solicitud()->km)->toBe(6.3)
        ->and((float) solicitud()->importe_envio)->toBe(20.0)
        ->and($resumen->texto)->toContain('Envío: $20.00');
});

it('cobra el banderazo completo aunque la ruta sea menor a los kilómetros incluidos', function () {
    googleResponde(lugaresDeCelaya(), metros: 1200);
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '461 358 1090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto());

    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    expect((float) solicitud()->importe_envio)->toBe(10.0);
});

it('sin las tres tarifas configuradas no da precio ni resumen', function () {
    ConfiguracionTenant::where('clave', ConfiguracionTenant::KM_ADICIONAL)->delete();
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '461 358 1090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto());

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    expect($respuesta->texto)->toContain('no puedo calcular el precio')
        ->and($respuesta->botones)->toBe([])
        ->and(solicitud()->importe_envio)->toBeNull();
});

it('reconoce al cliente por su teléfono y le ofrece su última dirección de recogida', function () {
    $cliente = Cliente::create(['nombre' => 'Abdias', 'telefono' => '461-358-1090', 'estado' => 'Activo']);
    $cliente->direcciones()->create(['calle' => 'Real del Seminario 122', 'latitud' => 20.54, 'longitud' => -100.83]);
    iaDevuelve(pedidoCompleto(['recogida_direccion' => '', 'quien_paga_envio' => 'no_dicho']), ['acepta_direccion_ofrecida' => 'si']);

    $oferta = clienteEscribe($this->conversacion, ['texto' => 'Para Alan']);
    $siguiente = clienteEscribe($this->conversacion, ['texto' => 'Sí']);

    expect($oferta->texto)->toContain('¿Lo recogemos en Real del Seminario 122, como la vez pasada?')
        ->and($siguiente->texto)->toContain('¿Quién paga el envío, tú o Alan?')
        ->and(solicitud()->recogida_lat)->toBe(20.54)
        ->and($this->conversacion->fresh()->id_cliente)->toBe($cliente->id_cliente);
});

it('no adivina una dirección imprecisa y la vuelve a pedir', function () {
    googleResponde(['Centro de Celaya' => [20.52, -100.81, 'APPROXIMATE']]);
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan', 'entrega_direccion' => 'Centro de Celaya']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'A Alan, en el centro']);

    // RN-136: un solo aviso por mensaje, sin la pregunta del paso que sigue.
    expect($respuesta->texto)->toContain('No encontré bien «Centro de Celaya»')
        ->not->toContain('¿Me pasas el número de Alan')
        ->and(solicitud()->tieneEntrega())->toBeFalse();
});

it('avisa cuando la dirección cae fuera de la cobertura', function () {
    ZonaServicio::create(['nombre' => 'Centro', 'estado' => 'Activo', 'poligono' => [
        ['lat' => 20.50, 'lng' => -100.83], ['lat' => 20.50, 'lng' => -100.80],
        ['lat' => 20.54, 'lng' => -100.80], ['lat' => 20.54, 'lng' => -100.83],
    ]]);
    googleResponde(['Rancho Lejano 1' => [20.70, -100.60]]);
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan', 'entrega_direccion' => 'Rancho Lejano 1']);

    expect(clienteEscribe($this->conversacion, ['texto' => 'A Alan, al rancho'])->texto)
        ->toContain('queda fuera de la zona donde damos servicio');
});

it('entre varias ciudades con la misma calle elige la que cae en la cobertura', function () {
    ZonaServicio::create(['nombre' => 'Centro', 'estado' => 'Activo', 'poligono' => [
        ['lat' => 20.50, 'lng' => -100.83], ['lat' => 20.50, 'lng' => -100.80],
        ['lat' => 20.54, 'lng' => -100.80], ['lat' => 20.54, 'lng' => -100.83],
    ]]);
    googleResponde(['López Mateos 125, Centro' => [
        [21.12, -101.68, 'ROOFTOP', 'Blvd. López Mateos 125, León, Gto.'],
        [20.52, -100.81, 'ROOFTOP', 'Blvd. López Mateos 125, Celaya, Gto.'],
    ]]);
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan', 'entrega_direccion' => 'López Mateos 125, Centro']);

    clienteEscribe($this->conversacion, ['texto' => 'A Alan, López Mateos 125']);

    expect(solicitud()->entrega_direccion)->toBe('Blvd. López Mateos 125, Celaya, Gto.');
});

it('si Google ubica la calle en otra ciudad, la busca otra vez en la ciudad de la flotilla', function () {
    ZonaServicio::create(['nombre' => 'Centro', 'estado' => 'Activo', 'poligono' => [
        ['lat' => 20.50, 'lng' => -100.83], ['lat' => 20.50, 'lng' => -100.80],
        ['lat' => 20.54, 'lng' => -100.80], ['lat' => 20.54, 'lng' => -100.83],
    ]]);
    Ciudad::create(['nombre' => 'Celaya, Gto., México', 'place_id' => 'celaya', 'lat' => 20.52, 'lng' => -100.81]);
    googleResponde([
        'López Mateos 256, Centro' => [27.93, -101.21, 'ROOFTOP', 'Av. López Mateos 256, Nueva Rosita, Coah.'],
        'López Mateos 256, Centro, Celaya, Gto., México' => [20.52, -100.81, 'ROOFTOP', 'Blvd. López Mateos 256, Celaya, Gto.'],
    ]);
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan', 'entrega_direccion' => 'López Mateos 256, Centro']);

    clienteEscribe($this->conversacion, ['texto' => 'A Alan, López Mateos 256']);

    expect(solicitud()->entrega_direccion)->toBe('Blvd. López Mateos 256, Celaya, Gto.');
});

it('una ubicación compartida responde la dirección que se estaba preguntando, sin la IA', function () {
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan']);
    clienteEscribe($this->conversacion, ['texto' => 'Para Alan']);

    $respuesta = clienteEscribe($this->conversacion, ['tipo' => 'location', 'texto' => null, 'latitud' => 20.531, 'longitud' => -100.821]);

    expect(solicitud()->entrega_lat)->toBe(20.531)
        ->and(solicitud()->entrega_direccion)->toBe('Av. Tecnológico 50, Celaya, Gto.')
        ->and($respuesta->texto)->toContain('número de Alan');
});

it('no admite que pague quien envía y además se cobre un producto', function () {
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(['quien_paga_envio' => 'remitente']));

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Yo pago y le cobran 300']);

    expect($respuesta->texto)->toContain('¿Mejor que Alan pague el envío junto con el producto?')
        ->and(solicitud()->quien_paga)->toBeNull();
});

it('corregir vuelve a preguntar y el resumen sale con el cambio', function () {
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(), ['destinatario_nombre' => 'Beto']);
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    $pregunta = pulsa($this->conversacion, 'corregir');
    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Mejor lo recibe Beto']);

    expect($pregunta->texto)->toBe('Claro, ¿qué cambiamos?')
        ->and($resumen->texto)->toContain('Recibe: Beto')
        ->and($resumen->botones)->toHaveKey('confirmar');
});

it('cancelar descarta la hoja y el siguiente mensaje empieza de cero', function () {
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(), ['intencion' => 'otra']);
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    expect(pulsa($this->conversacion, 'cancelar')->texto)->toContain('lo cancelé')
        ->and(solicitud()->estado)->toBe(WhatsappSolicitud::CANCELADA)
        ->and(clienteEscribe($this->conversacion, ['texto' => 'Otra cosa'])->texto)->toBe('¿Qué necesitas hoy?')
        ->and(Pedido::withoutGlobalScopes()->count())->toBe(0);
});

it('un cliente inactivo no puede pedir', function () {
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Inactivo']);

    expect(clienteEscribe($this->conversacion)->texto)->toContain('no puedo tomarte envíos por aquí')->toContain('4613581090');
});

it('una hoja sin actividad en 2 horas se descarta', function () {
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan'], ['intencion' => 'otra']);
    clienteEscribe($this->conversacion, ['texto' => 'Para Alan']);
    WhatsappSolicitud::query()->update(['updated_at' => now()->subHours(3)]);

    expect(clienteEscribe($this->conversacion, ['texto' => 'Hola'])->texto)->toBe('¿Qué necesitas hoy?')
        ->and(WhatsappSolicitud::oldest('id_solicitud')->first()->estado)->toBe(WhatsappSolicitud::DESCARTADA);
});

it('si la IA falla contesta con una pregunta, nunca en silencio', function () {
    $this->mock(ExtractorPedidoIA::class)->shouldReceive('extraer')->andThrow(new ExtraccionFallida('caída'));

    expect(clienteEscribe($this->conversacion)->texto)->toContain('no te entendí bien');
});

it('le pasa a la IA la hoja y la última pregunta, no todo el chat', function () {
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan', 'entrega_el_cliente' => 'no_dicho']);
    clienteEscribe($this->conversacion, ['texto' => 'Para Alan']);

    $this->mock(ExtractorPedidoIA::class)->shouldReceive('extraer')->once()
        ->withArgs(fn ($hoja, $pregunta, $mensaje, $saludo = null, $sentido = null) => $hoja === ['Sentido' => 'el cliente envía', 'Qué se envía' => 'Un pastel', 'Quien recibe' => 'Alan']
            && str_ends_with($pregunta, '¿Y a dónde se lo llevamos a Alan? Calle, número y colonia.')
            && $mensaje === 'Morelos 20'
            && $sentido === 'enviar')
        ->andThrow(new ExtraccionFallida('no importa aquí'));

    clienteEscribe($this->conversacion, ['texto' => 'Morelos 20']);
});

it('la salida de la IA se vuelve a validar', function () {
    $extractor = new ExtractorPedidoIA(app(Client::class));

    $pedido = $extractor->interpretar(json_encode([
        'intencion' => 'crear_pedido_gratis',
        'recogida_direccion' => '  Hidalgo 10 ',
        'destinatario_telefono' => '+52 (461) 123-4567',
        'quien_paga_envio' => 'nadie',
        'hay_cobro_producto' => 'si',
        'importe_producto' => -50,
    ]));

    expect($pedido->intencion)->toBe(ExtraccionPedido::INTENCION_OTRA)
        ->and($pedido->recogidaDireccion)->toBe('Hidalgo 10')
        ->and($pedido->destinatarioTelefono)->toBe('524611234567')
        ->and($pedido->quienPagaEnvio)->toBe(ExtraccionPedido::NO_DICHO)
        ->and($pedido->importeProducto)->toBe(0.0);

    expect(fn () => $extractor->interpretar('esto no es JSON'))->toThrow(ExtraccionFallida::class);
});

it('BAJA apaga los avisos y ALTA los enciende, sin pasar por la IA', function () {
    $cliente = Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    $this->mock(ExtractorPedidoIA::class)->shouldNotReceive('extraer');

    $baja = clienteEscribe($this->conversacion, ['texto' => ' baja. ']);
    expect($baja->texto)->toContain('ya no te mandaremos avisos')
        ->and($cliente->fresh()->avisos_whatsapp)->toBeFalse()
        ->and($cliente->fresh()->avisos_whatsapp_por)->toContain('BAJA');

    expect(clienteEscribe($this->conversacion, ['texto' => 'ALTA'])->texto)->toContain('Te volveremos a avisar')
        ->and($cliente->fresh()->avisos_whatsapp)->toBeTrue();
});

it('el resumen avisa cómo darse de baja y confirmar da el permiso, salvo un BAJA anterior', function () {
    $cliente = Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto());

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    pulsa($this->conversacion, 'confirmar');

    expect($resumen->texto)->toContain('Si no quieres avisos, escribe BAJA')
        ->and($cliente->fresh()->avisos_whatsapp)->toBeTrue();

    $cliente->cambiarAvisosWhatsapp(false, 'BAJA');
    iaDevuelve(pedidoCompleto());
    $otro = clienteEscribe($this->conversacion, ['texto' => 'Otro pedido']);
    pulsa($this->conversacion, 'confirmar');

    expect($otro->texto)->not->toContain('escribe BAJA')
        ->and($cliente->fresh()->avisos_whatsapp)->toBeFalse();
});

it('pedir una persona marca la conversación, calla al bot y deja el teléfono de la flotilla', function () {
    iaDevuelve(['intencion' => 'hablar_con_persona']);

    expect(clienteEscribe($this->conversacion, ['texto' => 'quiero hablar con alguien'])->texto)
        ->toBe('Claro, ya le aviso a alguien de la flotilla para que te conteste por aquí. Si es urgente, llama al 4613581090.');

    $conversacion = $this->conversacion->fresh();
    expect($conversacion->pide_persona_en)->not->toBeNull()
        ->and($conversacion->botPausado())->toBeTrue();
});

it('con el modo automático, pedir una persona no calla al bot y lo anota en la bitácora (spec 034, RN-12)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::MODO_AUTOMATICO, 'Si');
    iaDevuelve(['intencion' => 'hablar_con_persona']);

    expect(clienteEscribe($this->conversacion, ['texto' => 'quiero hablar con alguien'])->texto)
        ->toBe('Por ahora no hay una persona disponible en este chat. Puedes hablar con una persona de la flotilla al 4613581090.');

    $conversacion = $this->conversacion->fresh();
    expect($conversacion->pide_persona_en)->not->toBeNull()
        ->and($conversacion->botPausado())->toBeFalse();

    $entrada = AutomaticoBitacora::sole();
    expect($entrada->accion)->toBe('PERSONA')
        ->and($entrada->detalle)->toContain('5214613581090');
});

it('un audio pasado a texto se atiende como si el cliente lo hubiera escrito (031 v1.10, RN-143)', function () {
    iaDevuelve(['intencion' => 'hablar_con_persona']);

    $respuesta = clienteEscribe($this->conversacion, [
        'tipo' => WhatsappMensaje::TIPO_AUDIO,
        'texto' => 'quiero hablar con alguien',
        'audio_estado' => WhatsappMensaje::AUDIO_TRANSCRITO,
    ]);

    expect($respuesta->texto)->toStartWith('Claro, ya le aviso a alguien de la flotilla');
});

it('un audio que no se pudo pasar a texto lo atiende una persona, sin la IA (031 v1.10, RN-145)', function (string $estado) {
    $this->mock(ExtractorPedidoIA::class)->shouldNotReceive('extraer');

    $respuesta = clienteEscribe($this->conversacion, ['tipo' => WhatsappMensaje::TIPO_AUDIO, 'texto' => null, 'audio_estado' => $estado]);

    expect($respuesta->texto)->toBe('No alcancé a escuchar bien tu audio. Va, en un momento te escribe una persona de la flotilla por aquí. Si es urgente, llama al 4613581090.');

    $conversacion = $this->conversacion->fresh();
    expect($conversacion->pide_persona_en)->not->toBeNull()
        ->and($conversacion->botPausado())->toBeTrue();
})->with([WhatsappMensaje::AUDIO_LARGO, WhatsappMensaje::AUDIO_VACIO, WhatsappMensaje::AUDIO_FALLO]);

it('en modo automático, un audio que no se pudo pasar a texto pide otro intento sin prometer a nadie (031 v1.10, RN-145)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::MODO_AUTOMATICO, 'Si');

    $respuesta = clienteEscribe($this->conversacion, ['tipo' => WhatsappMensaje::TIPO_AUDIO, 'texto' => null, 'audio_estado' => WhatsappMensaje::AUDIO_FALLO]);

    expect($respuesta->texto)->toBe('No alcancé a escuchar bien tu audio, ¿me lo escribes o me mandas uno más corto?');

    $conversacion = $this->conversacion->fresh();
    expect($conversacion->pide_persona_en)->toBeNull()
        ->and($conversacion->botPausado())->toBeFalse();
});

it('con el interruptor apagado, un audio recibe la frase de siempre (031 v1.10, RN-149)', function () {
    $respuesta = clienteEscribe($this->conversacion, ['tipo' => WhatsappMensaje::TIPO_AUDIO, 'texto' => null]);

    expect($respuesta->texto)->toBe('Por ahora solo leo mensajes de texto y ubicaciones. ¿Me lo escribes, porfa?');
});

it('con el bot pausado no contesta, pero BAJA sí', function () {
    $this->conversacion->pausarBot();
    $this->conversacion->save();
    $this->mock(ExtractorPedidoIA::class)->shouldNotReceive('extraer');
    $atender = fn (string $texto) => app(ConversacionWhatsappService::class)->atender(
        $this->conversacion->fresh(),
        collect([WhatsappMensaje::create([
            'id_conversacion' => $this->conversacion->id_conversacion, 'wamid' => 'wamid.'.uniqid(), 'direccion' => WhatsappMensaje::ENTRANTE,
            'tipo' => 'text', 'texto' => $texto, 'enviado_en' => now(),
        ])]),
        '4613581090',
    );

    expect($atender('¿ya viene?'))->toBeNull()
        ->and($atender('BAJA')?->texto)->toContain('ya no te mandaremos avisos');

    $this->travel(121)->minutes();
    expect($this->conversacion->fresh()->botPausado())->toBeFalse();
});

/*
| D23 y RN-61 a RN-64 (2026-12-14): el bot reacciona como una persona y pregunta qué se envía.
*/

it('a un saludo le contesta el saludo de la visita una sola vez y pregunta qué necesita (031 v1.9, RN-101)', function () {
    iaDevuelve(['intencion' => 'saludo_o_charla', 'sentido' => 'no_dicho', 'reaccion' => '¡Hola! Muy bien, gracias 😊']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Hola, ¿cómo estás?']);
    $todo = implode(' ', [...$respuesta->previos, $respuesta->texto]);

    expect($respuesta->previos)->toHaveCount(1)
        ->and($respuesta->previos[0])->toContain('Moto Uno')
        ->and($respuesta->texto)->toBe('¿Qué necesitas hoy?')
        ->and(mb_substr_count($todo, '¡Hola'))->toBe(1);
});

it('el saludo de la visita cambia en las tres primeras visitas y luego vuelve al primero (031 v1.9, RN-100)', function () {
    iaDevuelve(['intencion' => 'saludo_o_charla', 'sentido' => 'no_dicho']);
    $saludos = [];

    foreach (range(1, 4) as $visita) {
        $saludos[] = clienteEscribe($this->conversacion, ['texto' => 'Hola'])->previos[0];
        WhatsappSolicitud::query()->update(['updated_at' => now()->subHours(3)]);
    }

    expect(array_unique(array_slice($saludos, 0, 3)))->toHaveCount(3)
        ->and($saludos[3])->toBe($saludos[0])
        ->and($this->conversacion->fresh()->visitas)->toBe(4);
});

it('el saludo de la visita usa el primer nombre del cliente registrado', function () {
    Cliente::create(['nombre' => 'Abdias Reyes', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(['intencion' => 'saludo_o_charla', 'sentido' => 'no_dicho']);

    expect(clienteEscribe($this->conversacion, ['texto' => 'Hola'])->previos[0])
        ->toContain('Abdias')
        ->not->toContain('Reyes');
});

it('pregunta qué se envía primero y no lo vuelve a preguntar si el cliente ya lo dijo', function () {
    iaDevuelve(['intencion' => 'pedido_envio'], ['descripcion_paquete' => 'Unos documentos', 'reaccion' => 'Perfecto, unos documentos']);

    $lista = clienteEscribe($this->conversacion, ['texto' => 'Quiero mandar algo']);
    $siguiente = clienteEscribe($this->conversacion, ['texto' => 'Unos documentos']);

    expect($lista->texto)->toContain('¿Qué vamos a enviar?')
        ->and($siguiente->texto)->toBe('Perfecto, unos documentos ¿Quién va a recibir tu paquete?')
        ->and(solicitud()->descripcion_paquete)->toBe('Unos documentos');
});

it('sin qué se envía no llega al resumen', function () {
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(['descripcion_paquete' => '']));

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Todo menos qué es']);

    expect($respuesta->botones)->toBe([])
        ->and($respuesta->texto)->toContain('¿Qué vamos a enviar?')
        ->and(solicitud()->paso)->toBe('descripcion_paquete');
});

it('nunca manda dos veces seguidas el mismo texto cuando el cliente no da datos', function () {
    iaDevuelve(
        ['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan'],
        ['intencion' => 'saludo_o_charla'],
        ['intencion' => 'saludo_o_charla'],
        ['intencion' => 'saludo_o_charla'],
    );

    $textos = [clienteEscribe($this->conversacion, ['texto' => 'Un pastel para Alan'])->texto];

    foreach (['ok', 'espérame', 'ya'] as $mensaje) {
        $textos[] = clienteEscribe($this->conversacion, ['texto' => $mensaje])->texto;
    }

    expect(array_unique($textos))->toHaveCount(4);

    foreach (array_slice($textos, 1) as $i => $texto) {
        expect($texto)->not->toBe($textos[$i]);
    }
});

it('una reacción con precio, cifras, preguntas o promesas no llega al cliente', function () {
    foreach ([
        'Llega en 10 minutos',
        'Te cuesta $50',
        '¿Cómo estás?',
        'Ya mero llega la moto, te lo garantizo',
        'Visita www.motos.com',
        str_repeat('Muy bien ', 20),
    ] as $mala) {
        expect(ExtraccionPedido::reaccionSegura($mala))->toBe('');
    }

    expect(ExtraccionPedido::reaccionSegura('  ¡Hola!   Muy bien, gracias 😊 '))->toBe('¡Hola! Muy bien, gracias 😊');

    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'reaccion' => 'Llega en 5 minutos y cuesta $40']);

    expect(clienteEscribe($this->conversacion, ['texto' => 'Un pastel'])->texto)
        ->not->toContain('minutos')
        ->not->toContain('$40')
        ->toContain('¿Quién va a recibir tu paquete?');
});

/*
| D28 y RN-77 (2026-12-15): cuando el cliente se despide, el bot solo se despide.
*/

it('a una despedida sin pedido le contesta solo la reacción, sin pregunta y sin guardar la hoja', function () {
    iaDevuelve(['intencion' => 'despedida', 'reaccion' => '¡Gracias, igualmente! 😊']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Suerte']);

    expect($respuesta->texto)->toBe('¡Gracias, igualmente! 😊')
        ->and(WhatsappSolicitud::count())->toBe(0);
});

it('sin reacción de la IA, la despedida sale de la frase fija', function () {
    iaDevuelve(['descripcion_paquete' => 'Un pastel'], ['intencion' => 'despedida']);
    clienteEscribe($this->conversacion, ['texto' => 'Un pastel']);

    expect(clienteEscribe($this->conversacion, ['texto' => 'Bye'])->texto)
        ->toBe('¡Con gusto! Aquí estamos cuando lo necesites 🏍️');
});

it('con un pedido a medias no insiste y, si el cliente vuelve, sigue donde iba', function () {
    iaDevuelve(
        ['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan'],
        ['intencion' => 'despedida', 'reaccion' => '¡Con gusto! Aquí estamos cuando lo necesites 😊'],
        ['intencion' => 'saludo_o_charla', 'reaccion' => '¡Hola de nuevo!'],
    );
    clienteEscribe($this->conversacion, ['texto' => 'Un pastel para Alan']);

    $despedida = clienteEscribe($this->conversacion, ['texto' => 'Cuando lo ocupe lo pido']);
    $regreso = clienteEscribe($this->conversacion, ['texto' => 'Hola otra vez']);

    expect($despedida->texto)->toBe('¡Con gusto! Aquí estamos cuando lo necesites 😊')
        ->and($regreso->texto)->toContain('Alan')
        ->and(solicitud()->estado)->toBe(WhatsappSolicitud::ABIERTA)
        ->and(solicitud()->destinatario_nombre)->toBe('Alan');
});

it('con el resumen en pantalla se despide sin recordar los botones', function () {
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(), ['intencion' => 'despedida', 'reaccion' => '¡Va, gracias!']);
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Luego lo confirmo, gracias']);

    expect($respuesta->texto)->toBe('¡Va, gracias!')
        ->and($respuesta->botones)->toBe([])
        ->and(solicitud()->estado)->toBe(WhatsappSolicitud::CONFIRMANDO);
});

it('una despedida con datos los anota sin preguntar, y si completan la hoja manda el resumen', function () {
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(
        ['intencion' => 'despedida', 'descripcion_paquete' => 'Un pastel', 'reaccion' => '¡Va, aquí estamos!'],
        ['intencion' => 'despedida', ...array_diff_key(pedidoCompleto(), ['descripcion_paquete' => true])],
    );

    $parcial = clienteEscribe($this->conversacion, ['texto' => 'Es un pastel, luego te paso lo demás']);

    expect($parcial->texto)->toBe('¡Va, aquí estamos!')
        ->and(solicitud()->descripcion_paquete)->toBe('Un pastel');

    $completo = clienteEscribe($this->conversacion, ['texto' => 'Ahí van los datos, bye']);

    expect($completo->botones)->not->toBe([]);
});

it('una despedida con pregunta frecuente la contesta sin la pregunta de cierre', function () {
    iaDevuelve(['intencion' => 'despedida', 'pregunta_frecuente' => 'precio']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Cuánto cuesta? Luego te escribo']);

    expect($respuesta->texto)
        ->toContain('Depende de la distancia por calle')
        ->toEndWith('No pagas nada hasta que confirmes.')
        ->not->toContain('¿Qué vamos a enviar')
        ->and(WhatsappSolicitud::count())->toBe(0);
});

/*
| spec tenant/042: preguntas frecuentes. La IA solo elige el id; el texto sale del archivo.
*/

it('el archivo de preguntas frecuentes carga, sin ids repetidos y solo con variables conocidas', function () {
    $datos = json_decode(File::get(resource_path('whatsapp/preguntas-frecuentes.json')), true);
    $ids = array_column($datos['preguntas'], 'id');

    expect($ids)->toBe(array_unique($ids))
        ->toContain(ConversacionWhatsappService::PREGUNTA_PRECIO);

    foreach ($datos['preguntas'] as $pregunta) {
        preg_match_all('/\{(\w+)\}/', $pregunta['respuesta'], $variables);

        expect(array_diff($variables[1], PreguntasFrecuentes::VARIABLES))->toBe([])
            ->and($pregunta['ejemplos'])->not->toBeEmpty();
    }

    expect(app(PreguntasFrecuentes::class)->paraIa())->toContain('- forma_de_pago: ¿Cómo se paga?');
});

it('contesta una pregunta frecuente sin pedido a medias y pregunta en qué ayuda', function () {
    iaDevuelve(['intencion' => 'otra', 'pregunta_frecuente' => 'forma_de_pago']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Aceptan tarjeta?']);

    expect($respuesta->texto)
        ->toContain('Se le paga directamente al repartidor.')
        ->toContain('comunícate con la flotilla al 4613581090')
        ->toEndWith('¿Qué necesitas hoy?')
        ->and($respuesta->botones)->toHaveKey(ConversacionWhatsappService::BOTON_ENVIAR);
});

it('contesta la duda y retoma la pregunta pendiente del pedido en el mismo mensaje', function () {
    iaDevuelve(
        ['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan'],
        ['intencion' => 'otra', 'pregunta_frecuente' => 'cobertura'],
    );
    clienteEscribe($this->conversacion, ['texto' => 'Un pastel para Alan']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Hasta dónde llegan?']);

    expect($respuesta->texto)
        ->toContain('te digo al momento si está dentro de nuestra zona')
        ->toContain('Alan')
        ->toContain('calle, número y colonia')
        ->and(solicitud()->paso)->toBe('entrega');
});

it('anota los datos y contesta la duda del mismo mensaje', function () {
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'pregunta_frecuente' => 'seguimiento']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Quiero mandar un pastel, ¿me avisan cómo va?']);

    expect($respuesta->texto)->toContain('Te aviso por aquí cuando un repartidor tome tu envío')
        ->toContain('¿Quién va a recibir tu paquete?')
        ->and(solicitud()->descripcion_paquete)->toBe('Un pastel');
});

it('al preguntar el precio con las dos direcciones ya anotadas da el precio real', function () {
    iaDevuelve(
        ['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan', 'entrega_direccion' => 'Morelos 20, Alameda', 'recogida_direccion' => 'Hidalgo 10, Centro'],
        ['intencion' => 'otra', 'pregunta_frecuente' => 'precio'],
    );
    clienteEscribe($this->conversacion, ['texto' => 'Un pastel para Alan de Hidalgo 10 a Morelos 20']);

    expect(clienteEscribe($this->conversacion, ['texto' => '¿Cuánto me va a costar?'])->texto)
        ->toContain('tu envío sale en $15.00 (6 km)')
        ->not->toContain('Depende de la distancia');
});

it('sin las dos direcciones, a la pregunta del precio contesta el texto del archivo', function () {
    iaDevuelve(['intencion' => 'otra', 'pregunta_frecuente' => 'precio']);

    expect(clienteEscribe($this->conversacion, ['texto' => '¿Cuánto cobran?'])->texto)
        ->toContain('Depende de la distancia por calle');
});

it('no contesta un id de pregunta que no existe en el archivo', function () {
    iaDevuelve(['intencion' => 'otra', 'pregunta_frecuente' => 'envios_gratis']);

    expect(clienteEscribe($this->conversacion, ['texto' => '¿Es gratis?'])->texto)
        ->toBe('¿Qué necesitas hoy?');
});

it('a una duda fuera del archivo dice que no tiene la información, da el contacto y no se pausa', function () {
    iaDevuelve(['intencion' => 'pregunta_no_frecuente']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Hacen mudanzas?']);

    expect($respuesta->texto)->toContain('no la tengo por aquí')->toContain('4613581090')
        ->and($this->conversacion->fresh()->botPausado())->toBeFalse();
});

it('con el resumen en pantalla contesta la duda y recuerda los botones', function () {
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(), ['intencion' => 'otra', 'pregunta_frecuente' => 'seguimiento']);
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Me van a avisar?']);

    expect($respuesta->texto)->toContain('Te aviso por aquí')
        ->toContain('Confirmar, Corregir o Cancelar')
        ->and(solicitud()->estado)->toBe(WhatsappSolicitud::CONFIRMANDO);
});

it('a "¿cómo funciona?" explica el servicio con el nombre de la flotilla y cierra con una sola pregunta', function () {
    iaDevuelve(['intencion' => 'otra', 'pregunta_frecuente' => 'como_funciona']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Cómo funciona Moto Panda?']);
    expect(app(PreguntasFrecuentes::class)->responder('como_funciona', null, 'Moto Uno', 30, ''))
        ->toStartWith('En Moto Uno llevamos tus envíos en moto');

    expect($respuesta->texto)
        ->toContain('llevamos tus envíos en moto')
        ->toContain("\n4. El envío se le paga al repartidor")
        ->not->toContain('{nombre_flotilla}')
        ->not->toContain('Dime qué vamos a enviar, quién lo recibe')
        ->and(substr_count($respuesta->texto, '?'))->toBe(1);
});

// spec tenant/042 v1.3, RN-12: "Información por favor" recibe los pasos y las ventajas.
it('a "Información por favor" contesta cómo funciona con las ventajas', function () {
    iaDevuelve(['intencion' => 'otra', 'pregunta_frecuente' => 'como_funciona']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Información por favor']);

    expect($respuesta->texto)
        ->toContain('llevamos tus envíos en moto')
        ->toContain("\n4. El envío se le paga al repartidor")
        ->toContain("Ventajas:\n• Todo desde WhatsApp, sin descargar nada.")
        ->toContain('• Si vendes por internet, el repartidor le cobra el producto a tu cliente.')
        ->not->toContain('{nombre_flotilla}')
        ->not->toContain('Esa información no la tengo')
        ->and(substr_count($respuesta->texto, '?'))->toBe(1);
});

// spec tenant/042 v1.5, RN-13: el horario es fijo y solo informa; a las 21:00 el pedido se sigue tomando.
it('a "¿qué horarios tienen?" contesta de 8 a 8 y fuera de ese horario sigue tomando el pedido', function () {
    $this->travelTo(Carbon::parse('2026-12-16 21:00', HoraOperacion::zona()));
    iaDevuelve(
        ['intencion' => 'otra', 'pregunta_frecuente' => 'horario'],
        ['descripcion_paquete' => 'Un pastel'],
    );

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Qué horarios tienen?']);

    expect($respuesta->texto)
        ->toContain('Te atendemos de 8 de la mañana a 8 de la noche')
        ->and(substr_count($respuesta->texto, '?'))->toBe(1);

    expect(clienteEscribe($this->conversacion, ['texto' => 'Quiero mandar un pastel'])->texto)
        ->toContain('¿Quién va a recibir tu paquete?')
        ->and(solicitud()->descripcion_paquete)->toBe('Un pastel');
});

// spec tenant/042 v1.5, RN-14: `agendar` invita a programar para hoy o mañana.
it('a "¿me lo pueden recoger mañana?" invita a programar con el teléfono de la flotilla', function () {
    iaDevuelve(['intencion' => 'otra', 'pregunta_frecuente' => 'agendar']);

    expect(clienteEscribe($this->conversacion, ['texto' => '¿Me lo pueden recoger mañana?'])->texto)
        ->toContain('Puedes programar tu envío para hoy o para mañana')
        ->toContain('al 4613581090')
        ->not->toContain('lo antes posible');
});

it('sin teléfono de la flotilla cambia la oración del teléfono por el contacto general', function () {
    $texto = app(PreguntasFrecuentes::class)->responder('agendar', null, 'Moto Uno', 30, 'Comunícate directamente con la flotilla.');

    expect($texto)->not->toContain('{telefono_flotilla}')
        ->not->toContain(' al .')
        ->toContain('Comunícate directamente con la flotilla.');
});

// spec tenant/043, RN-20 y spec tenant/042, RN-10: "¿dónde va mi envío?" lo contesta el servidor.

function envioDeLaConversacion(WhatsappConversacion $conversacion, string $estado, string $folio): Pedido
{
    $pedido = Pedido::create([
        'numero_pedido' => $folio, 'estado' => $estado, 'origen' => 'WHATSAPP',
        'nombre_solicitante' => 'Alan', 'telefono_solicitante' => '4611234567',
        'direccion_recogida' => 'Hidalgo 10, Celaya', 'direccion_entrega' => 'Morelos 20, Celaya',
        'fecha_servicio' => now()->toDateString(), 'lo_antes_posible' => true,
        'modalidad_pago' => 'REMITENTE_PAGA_ENVIO', 'importe_envio' => 50, 'importe_cobro' => 0,
    ]);
    WhatsappSolicitud::create(['id_conversacion' => $conversacion->id_conversacion, 'estado' => 'CONFIRMADA', 'id_pedido' => $pedido->id_pedido]);

    return $pedido;
}

it('a "¿dónde va mi envío?" sin envíos en curso dice que no hay ninguno', function () {
    envioDeLaConversacion($this->conversacion, 'ENTREGADO', 'PED-000001');
    iaDevuelve(['intencion' => 'otra', 'pregunta_frecuente' => 'donde_va_mi_envio']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Dónde va mi envío?']);

    expect($respuesta->texto)->toContain('Por ahora no tienes envíos en curso.')
        ->and($respuesta->enlace)->toBeNull();
});

it('a "¿dónde va mi envío?" sin repartidor todavía promete el enlace', function () {
    envioDeLaConversacion($this->conversacion, 'PUBLICADO', 'PED-000001');
    iaDevuelve(['intencion' => 'otra', 'pregunta_frecuente' => 'donde_va_mi_envio']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Ya va mi paquete?']);

    expect($respuesta->texto)->toContain('Todavía estamos buscando repartidor para tu envío PED-000001')
        ->and($respuesta->enlace)->toBeNull();
});

it('a "¿dónde va mi envío?" contesta con el enlace y el botón, aunque haya escrito BAJA', function () {
    config(['app.frontend_url' => 'https://motopanda.mx']);
    $cliente = Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    $cliente->cambiarAvisosWhatsapp(false, 'prueba');
    $this->conversacion->update(['id_cliente' => $cliente->id_cliente]);
    envioDeLaConversacion($this->conversacion, 'EN_CAMINO', 'PED-000001');
    iaDevuelve(['intencion' => 'otra', 'pregunta_frecuente' => 'donde_va_mi_envio']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Pásame el link de mi envío']);
    $enlace = 'https://motopanda.mx/envio/moto-uno/'.PedidoSeguimiento::sole()->clave;

    expect($respuesta->texto)->toContain("Tu envío PED-000001 lo puedes seguir aquí, en el mapa: {$enlace}")
        ->and($respuesta->enlace)->toBe($enlace);
});

it('a "¿dónde va mi envío?" con dos envíos en curso da un enlace por folio, sin botón', function () {
    envioDeLaConversacion($this->conversacion, 'TOMADO', 'PED-000001');
    envioDeLaConversacion($this->conversacion, 'EN_CAMINO', 'PED-000002');
    iaDevuelve(['intencion' => 'otra', 'pregunta_frecuente' => 'donde_va_mi_envio']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Dónde van mis envíos?']);

    expect($respuesta->texto)->toContain('PED-000001')->toContain('PED-000002')
        ->and(substr_count($respuesta->texto, '/envio/moto-uno/'))->toBe(2)
        ->and($respuesta->enlace)->toBeNull();
});

// spec tenant/031, D26 y RN-65 a RN-71: pedidos programados para hoy o mañana.

/** Lunes 15 de diciembre de 2026, 9:00 en Celaya. */
function lasNueveEnCelaya(): void
{
    // phpunit.xml opera en UTC; aquí importa la hora local de la flotilla.
    config(['app.timezone_operacion' => 'America/Mexico_City']);
    test()->travelTo(Carbon::parse('2026-12-15 09:00', 'America/Mexico_City'));
}

function paraLas(string $hora, string $fecha = '2026-12-15'): array
{
    return ['cuando' => 'programado', 'fecha' => $fecha, 'hora' => $hora];
}

it('programa el envío para hoy a las 11 con la ventana de la flotilla y no lo publica todavía', function () {
    lasNueveEnCelaya();
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(paraLas('11:00')));

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Mándalo hoy a las 11']);
    $confirmado = pulsa($this->conversacion, 'confirmar');
    $pedido = Pedido::withoutGlobalScopes()->sole();

    expect($resumen->texto)->toContain('🕐 Programado para hoy a las 11:00')
        ->and($resumen->botones)->toHaveKey('confirmar')
        ->and($confirmado->texto)->toContain("Tu envío quedó como {$pedido->numero_pedido}")
        ->toContain('programado para hoy a las 11:00')
        ->and((bool) $pedido->lo_antes_posible)->toBeFalse()
        ->and($pedido->fecha_servicio->toDateString())->toBe('2026-12-15')
        ->and(substr((string) $pedido->hora_desde, 0, 5))->toBe('11:00')
        ->and(substr((string) $pedido->hora_hasta, 0, 5))->toBe('12:00')
        // RN-68: lo publica el comando de los agendados 15 minutos antes (spec 024), no el bot.
        ->and($pedido->estado)->toBe('PENDIENTE');
});

it('no acepta una hora que no se puede, dice por qué y la vuelve a preguntar', function (array $cuando, string $motivo) {
    lasNueveEnCelaya();
    ConfiguracionTenant::establecer(ConfiguracionTenant::HORARIO_ATENCION, json_encode(array_fill_keys(range(1, 7), ['08:00', '20:00'])));
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto($cuando), paraLas('12:00'));

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    expect($respuesta->texto)->toContain($motivo)
        ->and($respuesta->botones)->toBe([])
        ->and(solicitud()->pide_hora)->toBeTrue()
        ->and(solicitud()->hora_desde)->toBeNull();

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'A las 12']);

    expect($resumen->texto)->toContain('Programado para hoy a las 12:00')
        ->and(solicitud()->pide_hora)->toBeFalse();
})->with([
    'ya pasó' => [paraLas('08:30'), 'Esa hora ya pasó'],
    'a más de 24 horas' => [paraLas('09:00', '2026-12-16'), 'para hoy o mañana'],
    'pasado mañana' => [paraLas('09:00', '2026-12-17'), 'para hoy o mañana'],
    'fuera del horario' => [paraLas('21:00'), 'A esa hora no estamos dando servicio'],
]);

it('lleva una hora suelta al siguiente cuarto de hora y lo dice en el resumen (spec 031 v1.13, RN-160)', function (string $hora, string $queda) {
    lasNueveEnCelaya();
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(paraLas($hora)));

    $resumen = clienteEscribe($this->conversacion, ['texto' => "Para las {$hora}"]);

    expect($resumen->texto)->toContain("Programado para hoy a las {$queda}")
        ->and(substr((string) solicitud()->hora_desde, 0, 5))->toBe($queda);
})->with([
    'a las 14:10' => ['14:10', '14:15'],
    'a las 14:16' => ['14:16', '14:30'],
    'en punto' => ['14:00', '14:00'],
]);

it('pide al menos 15 minutos, contando la hora ya redondeada (spec 031 v1.13, RN-161)', function () {
    config(['app.timezone_operacion' => 'America/Mexico_City']);
    $this->travelTo(Carbon::parse('2026-12-15 09:07', 'America/Mexico_City'));
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(paraLas('09:12')), paraLas('09:22'));

    $pregunta = clienteEscribe($this->conversacion, ['texto' => 'Para las 9:12']);
    $resumen = clienteEscribe($this->conversacion, ['texto' => 'A las 9:22']);

    expect($pregunta->texto)->toContain('al menos 15 minutos')
        ->and($resumen->texto)->toContain('Programado para hoy a las 09:30');
});

it('acepta mañana dentro de las 24 horas', function () {
    lasNueveEnCelaya();
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(paraLas('07:00', '2026-12-16')));

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Mañana a las 7 de la mañana']);

    expect($resumen->texto)->toContain('Programado para mañana a las 07:00');
});

it('con una hora vaga pregunta la hora exacta', function () {
    lasNueveEnCelaya();
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(['cuando' => 'vago']), paraLas('16:00'));

    $pregunta = clienteEscribe($this->conversacion, ['texto' => 'Lo quiero en la tarde']);
    $resumen = clienteEscribe($this->conversacion, ['texto' => 'A las 4']);

    expect($pregunta->texto)->toContain('¿A qué hora exacta lo quieres?')
        ->and($pregunta->botones)->toBe([])
        ->and($resumen->texto)->toContain('Programado para hoy a las 16:00');
});

it('si al confirmar la hora ya no sirve, no crea el pedido y pregunta otra', function () {
    lasNueveEnCelaya();
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(paraLas('11:00')));
    clienteEscribe($this->conversacion, ['texto' => 'Para las 11']);

    $this->travelTo(Carbon::parse('2026-12-15 10:50', 'America/Mexico_City'));
    $respuesta = pulsa($this->conversacion, 'confirmar');

    expect($respuesta->texto)->toContain('al menos 15 minutos')
        ->and(Pedido::withoutGlobalScopes()->count())->toBe(0)
        ->and(solicitud()->estado)->toBe(WhatsappSolicitud::ABIERTA)
        ->and(solicitud()->pide_hora)->toBeTrue();
});

it('corregir con "mejor ya" vuelve el pedido a lo antes posible', function () {
    lasNueveEnCelaya();
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto(paraLas('11:00')), ['cuando' => 'ya']);
    clienteEscribe($this->conversacion, ['texto' => 'Para las 11']);
    pulsa($this->conversacion, 'corregir');

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Mejor que sea ya']);
    pulsa($this->conversacion, 'confirmar');

    expect($resumen->texto)->not->toContain('Programado')
        ->and((bool) Pedido::withoutGlobalScopes()->sole()->lo_antes_posible)->toBeTrue();
});

it('una fecha u hora mal formada de la IA se trata como hora vaga', function () {
    $extractor = new ExtractorPedidoIA(app(Client::class));

    $malas = $extractor->interpretar(json_encode(['cuando' => 'programado', 'fecha' => '15/12/2026', 'hora' => '25:00']));
    $buenas = $extractor->interpretar(json_encode(['cuando' => 'programado', 'fecha' => '2026-12-15', 'hora' => '11:00']));
    $ya = $extractor->interpretar(json_encode(['cuando' => 'ya', 'fecha' => '2026-12-15', 'hora' => '11:00']));

    expect($malas->cuando)->toBe(ExtraccionPedido::CUANDO_VAGO)->and($malas->hora)->toBe('')
        ->and($buenas->cuando)->toBe(ExtraccionPedido::CUANDO_PROGRAMADO)->and($buenas->hora)->toBe('11:00')
        ->and($ya->fecha)->toBe('');
});

it('a "¿dónde va mi envío?" con un programado sin publicar dice para cuándo quedó (spec 043 v1.1)', function () {
    lasNueveEnCelaya();
    $pedido = envioDeLaConversacion($this->conversacion, 'PENDIENTE', 'PED-000001');
    $pedido->update(['lo_antes_posible' => false, 'fecha_servicio' => '2026-12-15', 'hora_desde' => '11:00', 'hora_hasta' => '12:00']);
    iaDevuelve(['intencion' => 'otra', 'pregunta_frecuente' => 'donde_va_mi_envio']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Dónde va mi envío?']);

    expect($respuesta->texto)->toContain('Tu envío PED-000001 está programado para hoy a las 11:00')
        ->and($respuesta->enlace)->toBeNull();
});

/*
| spec tenant/044: códigos de promoción de envío gratis. El código lo decide el servidor antes de la
| IA (D-04), así que en estos casos la IA solo se simula cuando de verdad la llama.
*/

/** v1.1, RN-11a: el aviso del código lleva el saludo de la hora; a las 16:00 es "Buenas tardes". */
function deTardeEnCelaya(): void
{
    config(['app.timezone_operacion' => 'America/Mexico_City']);
    test()->travelTo(Carbon::parse('2026-12-15 16:00', 'America/Mexico_City'));
}

function promocionDeWhatsapp(array $cambios = []): Promocion
{
    ConfiguracionTenant::establecer(ConfiguracionTenant::PROMOCIONES, 'Si');

    return Promocion::create(array_merge([
        'nombre' => 'Lanzamiento', 'codigo' => 'PANDA04', 'envios_por_cliente' => 3, 'tope_envios' => 50,
        'fecha_inicio' => now()->subDay()->toDateString(), 'fecha_fin' => now()->addMonth()->toDateString(),
        'estado' => 'ACTIVA',
    ], $cambios));
}

it('activa el código escrito solo, sin preguntarle a la IA', function () {
    deTardeEnCelaya();
    promocionDeWhatsapp();
    test()->mock(ExtractorPedidoIA::class)->shouldNotReceive('extraer');

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Panda 04']);
    $otraVez = clienteEscribe($this->conversacion, ['texto' => 'panda04']);

    expect($respuesta->texto)->toBe('¡Hola! Buenas tardes. ¡Con gusto te atendemos! 😊 Tu código PANDA04 ya quedó activado: tienes 3 envíos gratis 🎁 ¿Deseas hacer un envío? Cuéntame qué te llevamos y a dónde 🏍️')
        ->and($otraVez->texto)->toStartWith('¡Con gusto te atendemos! 😊 Tu código PANDA04 sigue activo. Te quedan 3 envíos gratis 🎁')
        ->and(PromocionCliente::sole()->telefono)->toBe('+524613581090');
});

it('con el código activo el resumen va en $0, el pedido guarda la tarifa normal y aparta el envío gratis', function () {
    promocionDeWhatsapp();
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '461 358 1090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto());

    clienteEscribe($this->conversacion, ['texto' => 'PANDA04']);
    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    expect($resumen->texto)
        ->toContain('Envío: ~$15.00~ $0.00 (6 km), gratis para Alan con PANDA04 🎁 (te quedan 2)')
        ->toContain('Alan paga en total: $300.00')
        // RN-23: sin el envío; el regreso es el 30% de la tarifa normal.
        ->toContain('tú le devuelves $304.50: el adelanto y $4.50 por el regreso');

    pulsa($this->conversacion, 'confirmar');
    $pedido = Pedido::withoutGlobalScopes()->sole();
    $uso = PromocionUso::sole();

    expect((float) $pedido->importe_envio)->toBe(15.0)
        ->and($uso->id_pedido)->toBe($pedido->id_pedido)
        ->and($uso->estado)->toBe('APARTADO')
        ->and((float) $uso->importe_normal)->toBe(15.0);
});

it('el código dentro del mensaje del pedido se avisa antes del resumen y no llega a la IA', function () {
    deTardeEnCelaya();
    promocionDeWhatsapp();
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '461 358 1090', 'estado' => 'Activo']);
    $extracciones = ExtraccionPedido::desdeArreglo(array_merge([
        'intencion' => 'pedido_envio', 'sentido' => 'enviar', 'acepta_direccion_ofrecida' => 'no_dicho', 'entrega_el_cliente' => 'si',
    ], pedidoCompleto(['quien_paga_envio' => 'remitente', 'hay_cobro_producto' => 'no', 'importe_producto' => 0])));
    test()->mock(ExtractorPedidoIA::class)->shouldReceive('extraer')
        ->withArgs(fn ($hoja, $pregunta, string $texto) => ! str_contains(mb_strtoupper($texto), 'PANDA'))
        ->andReturn($extracciones);

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Tengo el código panda-04, mando un pastel a Alan']);

    // 031 v1.9, RN-101: en la primera visita saluda la bienvenida; el aviso del código ya no saluda otra vez.
    expect($resumen->previos)->toHaveCount(1)
        ->and($resumen->texto)->not->toContain('¡Hola!')
        ->toStartWith("¡Con gusto te atendemos! 😊 Tu código PANDA04 ya quedó activado: tienes 3 envíos gratis 🎁\n\n")
        ->toContain('Envío: ~$15.00~ $0.00 (6 km), gratis con PANDA04 🎁 (te quedan 2)')
        ->and($resumen->botones)->toHaveKey('confirmar');
});

it('si la promoción se termina antes de confirmar, no crea el pedido y vuelve al resumen con el precio normal', function () {
    $promocion = promocionDeWhatsapp();
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '461 358 1090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto());

    clienteEscribe($this->conversacion, ['texto' => 'PANDA04']);
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    $promocion->update(['estado' => 'PAUSADA']);

    $aviso = pulsa($this->conversacion, 'confirmar');

    expect(Pedido::withoutGlobalScopes()->count())->toBe(0)
        ->and($aviso->texto)->toStartWith('La promoción PANDA04 se acaba de terminar')
        ->toContain('Envío: $15.00 (6 km), lo paga Alan')
        ->and($aviso->botones)->toHaveKey('confirmar');

    pulsa($this->conversacion, 'confirmar');

    expect(Pedido::withoutGlobalScopes()->count())->toBe(1)
        ->and(PromocionUso::count())->toBe(0);
});

it('un código mal escrito pide que lo vuelvan a escribir, y una promoción terminada lo dice', function () {
    deTardeEnCelaya();
    promocionDeWhatsapp(['codigo' => 'VERANO26', 'fecha_fin' => now()->subDay()->toDateString()]);
    promocionDeWhatsapp();
    test()->mock(ExtractorPedidoIA::class)->shouldNotReceive('extraer');

    $malEscrito = clienteEscribe($this->conversacion, ['texto' => 'Tengo el cupón pandda04']);
    $terminada = clienteEscribe($this->conversacion, ['texto' => 'verano26']);

    expect($malEscrito->texto)->toBe('¡Hola! Buenas tardes. ¡Con gusto te ayudo! 😊 No encontré ese código. ¿Me lo escribes de nuevo?')
        ->and($terminada->texto)->toStartWith('La promoción VERANO26 ya terminó');
});

it('con la flotilla sin habilitar, el código sigue el camino de siempre', function () {
    promocionDeWhatsapp();
    ConfiguracionTenant::establecer(ConfiguracionTenant::PROMOCIONES, 'No');
    iaDevuelve(['intencion' => 'otra']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'PANDA04']);

    expect($respuesta->texto)->not->toContain('PANDA04')
        ->and(PromocionCliente::count())->toBe(0);
});

// spec tenant/045 (031 v1.6, D29): tarifa nocturna por WhatsApp.

/** De 22:00 a 06:00, 20 de banderazo y 10 por km adicional: 6 km cuestan 30 de noche y 15 de día. */
function nocturnaEnCelaya(string $hora): void
{
    config(['app.timezone_operacion' => 'America/Mexico_City']);
    test()->travelTo(Carbon::parse("2026-12-15 {$hora}", 'America/Mexico_City'));
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_ACTIVA, '1');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_DESDE, '22:00');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_HASTA, '06:00');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_BANDERAZO, '20');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_KM_ADICIONAL, '10');
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
}

it('de noche cotiza con la tarifa nocturna, lo dice en el resumen y marca el pedido', function () {
    nocturnaEnCelaya('22:30');
    iaDevuelve(pedidoCompleto());

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    pulsa($this->conversacion, 'confirmar');
    $pedido = Pedido::withoutGlobalScopes()->sole();

    expect($resumen->texto)->toContain('Envío: $30.00 (6 km)')
        ->toContain('🌙 Incluye tarifa nocturna')
        // spec 045, RN-08: el regreso es el 30% del envío nocturno: 300 + 30 + 9.
        ->toContain('tú le devuelves $339.00')
        ->and((float) $pedido->importe_envio)->toBe(30.0)
        ->and($pedido->tarifa_nocturna)->toBeTrue();
});

it('respeta el precio de día si confirma dentro de 5 minutos aunque ya sea de noche', function () {
    nocturnaEnCelaya('21:58');
    iaDevuelve(pedidoCompleto());

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    $this->travelTo(Carbon::parse('2026-12-15 22:02', 'America/Mexico_City'));
    pulsa($this->conversacion, 'confirmar');
    $pedido = Pedido::withoutGlobalScopes()->sole();

    expect($resumen->texto)->toContain('Envío: $15.00 (6 km)')->not->toContain('tarifa nocturna')
        ->and((float) $pedido->importe_envio)->toBe(15.0)
        ->and($pedido->tarifa_nocturna)->toBeFalse();
});

it('pasados 5 minutos y ya de noche, vuelve a cotizar y pide confirmar otra vez', function () {
    nocturnaEnCelaya('21:58');
    iaDevuelve(pedidoCompleto());

    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    $this->travelTo(Carbon::parse('2026-12-15 22:04', 'America/Mexico_City'));
    $nuevo = pulsa($this->conversacion, 'confirmar');

    expect(Pedido::withoutGlobalScopes()->count())->toBe(0)
        ->and($nuevo->texto)->toContain('Ya cambió el horario')
        ->toContain('Envío: $30.00 (6 km)')
        ->toContain('🌙 Incluye tarifa nocturna')
        ->and($nuevo->botones)->toHaveKey('confirmar');

    pulsa($this->conversacion, 'confirmar');
    $pedido = Pedido::withoutGlobalScopes()->sole();

    expect((float) $pedido->importe_envio)->toBe(30.0)->and($pedido->tarifa_nocturna)->toBeTrue();
});

it('de noche un envío con promoción sigue gratis y guarda el precio nocturno (spec 045, RN-10)', function () {
    nocturnaEnCelaya('23:00');
    promocionDeWhatsapp();
    iaDevuelve(pedidoCompleto());

    clienteEscribe($this->conversacion, ['texto' => 'PANDA04']);
    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    pulsa($this->conversacion, 'confirmar');
    $pedido = Pedido::withoutGlobalScopes()->sole();

    expect($resumen->texto)->toContain('Envío: ~$30.00~ $0.00 (6 km)')
        ->toContain('🌙 Incluye tarifa nocturna')
        ->and((float) $pedido->importe_envio)->toBe(30.0)
        ->and($pedido->tarifa_nocturna)->toBeTrue()
        ->and((float) PromocionUso::sole()->importe_normal)->toBe(30.0);
});

/*
| spec 031 v1.9 (2026-12-18): Enviar o Recibir, una pregunta a la vez, lo que llega después de
| confirmar, enlaces de Maps, calles de cruce, negocios, tono y avisos del inicio.
*/

it('el botón Recibir pregunta de uno en uno y el pedido sale con quien entrega e indicaciones (RN-105 y RN-123)', function () {
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '4613581090', 'estado' => 'Activo']);
    googleResponde(['Av. Tecnológico 52, Valle Hermoso' => [20.54, -100.82], 'Arce 200, Arboledas' => [20.53, -100.81]]);
    iaDevuelve(
        ['intencion' => 'saludo_o_charla', 'sentido' => 'no_dicho'],
        ['sentido' => 'no_dicho', 'descripcion_paquete' => 'Una pintura'],
        ['sentido' => 'no_dicho', 'remitente_nombre' => 'Sayer'],
        ['sentido' => 'no_dicho'],
        ['sentido' => 'no_dicho', 'recogida_direccion' => 'Av. Tecnológico 52, Valle Hermoso'],
        ['sentido' => 'no_dicho', 'recogida_indicaciones' => 'A nombre de Francisco, ya está pagado'],
        ['sentido' => 'no_dicho', 'entrega_direccion' => 'Arce 200, Arboledas'],
        ['sentido' => 'no_dicho', 'quien_paga_envio' => 'destinatario', 'hay_cobro_producto' => 'no'],
    );

    clienteEscribe($this->conversacion, ['texto' => 'Hola']);
    $preguntas = [pulsa($this->conversacion, ConversacionWhatsappService::BOTON_RECIBIR)->texto];

    foreach (['Una pintura', 'De Sayer', 'No sé', 'Av. Tecnológico 52, Valle Hermoso', 'A nombre de Francisco, ya está pagado', 'Arce 200, Arboledas'] as $mensaje) {
        $preguntas[] = clienteEscribe($this->conversacion, ['texto' => $mensaje])->texto;
    }

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Yo pago, no se cobra nada']);

    expect($preguntas[0])->toContain('¿Qué te traemos?')
        ->and($preguntas[1])->toContain('¿Quién te lo manda?')
        ->and($preguntas[2])->toContain('¿Tienes el número de Sayer?')
        // "no sé": se sigue sin el teléfono de quien entrega.
        ->and($preguntas[3])->toContain('¿Dónde lo recogemos?')
        // spec 031 v1.11, RN-152: lo de quien manda va antes; luego la frase de paso y lo del cliente.
        ->and($preguntas[4])->toContain('¿Algo que deba saber el repartidor al recoger?')
        ->and($preguntas[5])->toContain('Ahora vamos contigo 🙂 ¿A dónde te lo llevamos?')
        ->and($preguntas[6])->toContain('¿El envío lo pagas tú al recibir o lo paga Sayer?')
        ->and($resumen->texto)->toContain('Te traemos: Una pintura')
        ->toContain('👤 Entrega: Sayer')
        ->toContain('📝 Al recoger: A nombre de Francisco, ya está pagado')
        // spec 031 v1.12, RN-159: el resumen ya no trae el enlace del mapa.
        ->not->toContain('Ver en el mapa')
        ->not->toContain('google.com/maps');

    pulsa($this->conversacion, 'confirmar');
    $pedido = Pedido::withoutGlobalScopes()->sole();

    expect($pedido->nombre_solicitante)->toBe('Abdias')
        ->and($pedido->telefono_solicitante)->toBe('4613581090')
        ->and($pedido->contacto_recogida_nombre)->toBe('Sayer')
        ->and($pedido->contacto_recogida_telefono)->toBeNull()
        ->and($pedido->referencias_recogida)->toBe('A nombre de Francisco, ya está pagado')
        ->and($pedido->direccion_entrega)->toBe('Arce 200, Arboledas, Gto.');
});

it('un mensaje que ya dice que le traen algo se salta los botones (RN-103)', function () {
    iaDevuelve(['sentido' => 'recibir', 'descripcion_paquete' => 'Un pollo rostizado']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Quiero que me traigan un pollo rostizado']);

    expect($respuesta->botones)->toBe([])
        ->and($respuesta->texto)->toContain('¿Quién te lo manda?')
        ->and(solicitud()->sentido)->toBe(WhatsappSolicitud::RECIBIR);
});

it('después de confirmar, lo que escribe el cliente se anota en su envío y avisa al repartidor (RN-107 y RN-126)', function () {
    Event::fake([NotaPedidoAgregada::class]);
    $pedido = envioDeLaConversacion($this->conversacion, 'EN_CAMINO', 'PED-000047');
    $usuario = Usuario::create(['nombre' => 'Beto', 'apellido_paterno' => 'Ruiz', 'email' => 'beto@motouno.com', 'password' => bcrypt('x'), 'rol' => 'Conductor', 'estado' => 'Activo']);
    $conductor = Conductor::create(['id_usuario' => $usuario->id_usuario, 'numero_licencia' => 'LIC-1', 'estado' => 'ACTIVO', 'disponibilidad' => 'DISPONIBLE']);
    $pedido->update(['id_conductor' => $conductor->id_conductor]);
    iaDevuelve(['intencion' => 'otra', 'sentido' => 'no_dicho']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Que toque fuerte, el timbre no sirve']);

    expect($respuesta->texto)->toBe('Listo, se lo paso al repartidor de tu envío PED-000047 👍')
        ->and($respuesta->texto)->not->toContain('¿Qué necesitas hoy?')
        ->and($pedido->notas()->sole()->texto)->toBe('Que toque fuerte, el timbre no sirve')
        ->and($pedido->notas()->sole()->origen)->toBe(PedidoNota::CLIENTE);
    Event::assertDispatched(NotaPedidoAgregada::class, fn (NotaPedidoAgregada $e) => $e->texto === 'Que toque fuerte, el timbre no sirve'
        && $e->idConductor === $conductor->id_conductor);
});

it('sin repartidor todavía, la nota queda en el envío y el bot no promete pasársela a nadie (RN-112)', function () {
    $pedido = envioDeLaConversacion($this->conversacion, 'PUBLICADO', 'PED-000047');
    iaDevuelve(['intencion' => 'otra', 'sentido' => 'no_dicho']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Es el portón negro']);

    expect($respuesta->texto)->toContain('lo dejé anotado en tu envío PED-000047')
        ->and($pedido->notas()->sole()->texto)->toBe('Es el portón negro');
});

it('un "gracias" después de entregado es despedida, sin preguntas ni notas (RN-109)', function () {
    $pedido = envioDeLaConversacion($this->conversacion, 'ENTREGADO', 'PED-000047');
    iaDevuelve(['intencion' => 'despedida', 'sentido' => 'no_dicho']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Gracias']);

    expect($respuesta->texto)->toBe('¡Con gusto! Aquí estamos cuando lo necesites 🏍️')
        ->and($respuesta->botones)->toBe([])
        ->and($pedido->notas()->count())->toBe(0);
});

it('"llámenme" promete la llamada, marca la conversación y lo anota en el envío en curso (RN-111)', function () {
    $pedido = envioDeLaConversacion($this->conversacion, 'EN_CAMINO', 'PED-000047');
    iaDevuelve(['intencion' => 'pide_llamada', 'sentido' => 'no_dicho']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Que me marque el repartidor']);

    expect($respuesta->texto)->toBe('Claro, en un momento te llamamos 📞')
        ->and($this->conversacion->fresh()->pide_llamada_en)->not->toBeNull()
        ->and($this->conversacion->fresh()->botPausado())->toBeFalse()
        ->and($pedido->notas()->count())->toBe(1);
});

it('con un envío en curso, pedir otro pregunta si es nuevo o sobre el que va (RN-110)', function () {
    envioDeLaConversacion($this->conversacion, 'EN_CAMINO', 'PED-000047');
    iaDevuelve(['intencion' => 'pedido_envio', 'sentido' => 'no_dicho']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Quiero otro envío']);
    $nuevo = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_NUEVO);

    expect($respuesta->texto)->toBe('¿Es un envío nuevo o es sobre tu envío PED-000047?')
        ->and($respuesta->botones)->toHaveKeys([ConversacionWhatsappService::BOTON_NUEVO, ConversacionWhatsappService::BOTON_SOBRE_ENVIO])
        ->and($nuevo->botones)->toHaveKey(ConversacionWhatsappService::BOTON_ENVIAR);
});

it('un enlace corto de Google Maps se abre y ubica el punto sin pasarlo a la IA (RN-113 y RN-114)', function () {
    enlacesResponden(['https://maps.app.goo.gl/F4RUMafQYM85fhBVA?g_st=aw' => 'https://www.google.com/maps/place/Sayer/@20.5405,-100.8204,17z/data=!3m1!4b1!3d20.540596!4d-100.8204727']);
    iaDevuelve(['descripcion_paquete' => 'Una pintura', 'destinatario_nombre' => 'Alan', 'destinatario_telefono' => '4611234567', 'entrega_direccion' => 'Morelos 20, Alameda']);
    test()->mock(ExtractorPedidoIA::class)->shouldReceive('extraer')
        ->withArgs(fn ($hoja, $pregunta, string $texto) => ! str_contains($texto, 'http'))
        ->andReturn(ExtraccionPedido::desdeArreglo(['intencion' => 'pedido_envio', 'sentido' => 'enviar', 'descripcion_paquete' => 'Una pintura', 'destinatario_nombre' => 'Alan', 'destinatario_telefono' => '4611234567', 'entrega_direccion' => 'Morelos 20, Alameda', 'quien_paga_envio' => 'no_dicho', 'hay_cobro_producto' => 'no_dicho', 'acepta_direccion_ofrecida' => 'no_dicho', 'importe_producto' => 0]));

    clienteEscribe($this->conversacion, ['texto' => 'Una pintura para Alan, Morelos 20, Alameda, 4611234567, recoger aquí https://maps.app.goo.gl/F4RUMafQYM85fhBVA?g_st=aw']);

    expect(solicitud()->recogida_lat)->toBe(20.540596)
        ->and(solicitud()->recogida_lng)->toBe(-100.8204727);
});

it('un enlace que no es de Google Maps no se abre, y uno roto pide la ubicación (RN-115)', function () {
    enlacesResponden(['https://maps.app.goo.gl/roto' => null]);
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan', 'destinatario_telefono' => '4611234567'], ['sentido' => 'no_dicho']);
    clienteEscribe($this->conversacion, ['texto' => 'Un pastel para Alan, 4611234567']);

    $roto = clienteEscribe($this->conversacion, ['texto' => 'https://maps.app.goo.gl/roto']);
    clienteEscribe($this->conversacion, ['texto' => 'https://sitio-raro.example/maps/place/x']);

    expect($roto->texto)->toContain('No pude abrir ese enlace')
        ->and(solicitud()->tieneEntrega())->toBeFalse();
    Http::assertNotSent(fn (PeticionHttp $peticion) => str_contains($peticion->url(), 'sitio-raro.example'));
});

it('una dirección sin cruce ni negocio se ubica con una sola consulta a Google, sin Places (RN-117)', function () {
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan', 'destinatario_telefono' => '4611234567', 'entrega_direccion' => 'Morelos 20, Alameda']);

    clienteEscribe($this->conversacion, ['texto' => 'Un pastel para Alan, Morelos 20, Alameda']);

    Http::assertSentCount(1);
    Http::assertNotSent(fn (PeticionHttp $peticion) => str_contains($peticion->url(), 'places:searchText'));
});

it('si la dirección no cuadra con las calles de cruce, pregunta con las opciones (RN-118 y RN-120)', function () {
    // PED-000047: Google ubicó "Av tecnológico 52" en C. Clavel 52, a más de 1 km del cruce.
    googleResponde([
        'Av tecnológico 52' => [20.5513, -100.8225, 'ROOFTOP', 'C. Clavel 52, 38126 Celaya, Gto.'],
        'Av tecnológico & calle Clavel' => [20.5406, -100.8205, 'GEOMETRIC_CENTER', 'Av. Tecnológico y Clavel, Valle Hermoso, Celaya, Gto.'],
    ]);
    iaDevuelve(['descripcion_paquete' => 'Una pintura', 'destinatario_nombre' => 'Alan', 'destinatario_telefono' => '4611234567',
        'recogida_direccion' => 'Av tecnológico 52', 'recogida_entre_calles' => 'calle Clavel y Margarita', 'recogida_indicaciones' => 'Al lado de carnitas Uruapan']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Av tecnológico #52 entre calle clavel y margarita al lado de carnitas Uruapan']);

    expect($respuesta->texto)->toContain('Encontré estas opciones')
        ->toContain('1) C. Clavel 52, 38126 Celaya, Gto.')
        ->toContain('2) Av. Tecnológico y Clavel, Valle Hermoso')
        ->and($respuesta->botones)->toHaveKey(ConversacionWhatsappService::PREFIJO_OPCION.'2')
        ->and(solicitud()->tieneRecogida())->toBeFalse()
        ->and(solicitud()->recogida_referencias)->toBe('Entre calle Clavel y Margarita; Al lado de carnitas Uruapan');

    pulsa($this->conversacion, ConversacionWhatsappService::PREFIJO_OPCION.'2');

    expect(solicitud()->recogida_lat)->toBe(20.5406);
});

it('si la dirección cuadra con las calles de cruce, la toma sin preguntar', function () {
    googleResponde([
        'Arce 200, Arboledas' => [20.5300, -100.8100],
        'Arce & Guanábana' => [20.5302, -100.8103],
    ]);
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan', 'destinatario_telefono' => '4611234567',
        'entrega_direccion' => 'Arce 200, Arboledas', 'entrega_entre_calles' => 'Guanábana y Mamey']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Arce 200 entre Guanábana y Mamey']);

    expect(solicitud()->entrega_lat)->toBe(20.53)
        ->and($respuesta->texto)->not->toContain('opciones');
});

it('un negocio con pista de zona se busca en Places y se guarda con su nombre (RN-129)', function () {
    placesResponde(['soriana' => [['Soriana Tecnológico', 'Av. Tecnológico 100, Celaya, Gto.', 20.545, -100.82]]]);
    iaDevuelve(['sentido' => 'recibir', 'descripcion_paquete' => 'Un garrafón', 'remitente_nombre' => 'Soriana', 'remitente_telefono' => '',
        'recogida_lugar' => 'Soriana', 'recogida_zona' => 'por Tecnológico']);

    clienteEscribe($this->conversacion, ['texto' => 'Tráiganme un garrafón del Soriana de Tecnológico']);

    expect(solicitud()->recogida_direccion)->toBe('Soriana Tecnológico, Av. Tecnológico 100, Celaya, Gto.')
        ->and(solicitud()->recogida_lat)->toBe(20.545);
});

it('un negocio con varias sucursales y sin pista ofrece las más cercanas a la otra dirección (RN-130)', function () {
    placesResponde(['farmacias guadalajara' => [
        ['Farmacias Guadalajara Norte', 'Norte 1, Celaya', 20.60, -100.80],
        ['Farmacias Guadalajara Alameda', 'Alameda 5, Celaya', 20.531, -100.821],
        ['Farmacias Guadalajara Sur', 'Sur 9, Celaya', 20.48, -100.80],
        ['Farmacias Guadalajara Centro', 'Centro 3, Celaya', 20.52, -100.81],
    ]]);
    iaDevuelve(['sentido' => 'recibir', 'descripcion_paquete' => 'Una medicina', 'remitente_nombre' => 'Farmacias Guadalajara', 'remitente_telefono' => '',
        'entrega_direccion' => 'Morelos 20, Alameda', 'recogida_lugar' => 'Farmacias Guadalajara']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Tráiganme una medicina de Farmacias Guadalajara a Morelos 20, Alameda']);

    // 4 opciones: van en una lista de WhatsApp, la más cercana a Morelos 20 primero.
    expect($respuesta->texto)->toContain('1) Farmacias Guadalajara Alameda')
        ->and(count($respuesta->botones))->toBe(4)
        ->and(solicitud()->tieneRecogida())->toBeFalse();
});

it('un negocio que cerró definitivamente lo dice y pide otro lugar (RN-131)', function () {
    placesResponde(['refaccionaria el chino' => [['Refaccionaria El Chino', 'Juárez 4, Celaya', 20.52, -100.81, 'CLOSED_PERMANENTLY']]]);
    iaDevuelve(['sentido' => 'recibir', 'descripcion_paquete' => 'Una refacción', 'remitente_nombre' => 'Refaccionaria El Chino', 'remitente_telefono' => '', 'recogida_lugar' => 'Refaccionaria El Chino']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Una refacción de la refaccionaria El Chino']);

    expect($respuesta->texto)->toContain('Refaccionaria El Chino ya cerró definitivamente')
        ->and(solicitud()->tieneRecogida())->toBeFalse();
});

it('una compra por encargo pasa a una persona (RN-133)', function () {
    iaDevuelve(['intencion' => 'compra_por_encargo', 'sentido' => 'recibir']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Cómprame un pollo rostizado en Costco']);

    expect($respuesta->texto)->toContain('no hacemos compras por encargo')
        ->and($this->conversacion->fresh()->pide_persona_en)->not->toBeNull();
});

it('una reacción de la IA con usted, nombres o "ya lo anoté" no llega al cliente (RN-134 y RN-135)', function (string $reaccion) {
    iaDevuelve(['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan', 'reaccion' => $reaccion]);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Un pastel para Alan']);

    expect($respuesta->texto)->not->toContain($reaccion);
})->with([
    'usted' => ['Con gusto le ayudamos 😊'],
    'nombre' => ['¡Qué bonito detalle para Alan!'],
    'anotado' => ['Perfecto, ya lo anoté'],
]);

it('sin repartidores disponibles lo avisa desde el principio (RN-139)', function () {
    hayMotos(false);
    iaDevuelve(['intencion' => 'saludo_o_charla', 'sentido' => 'no_dicho']);

    expect(clienteEscribe($this->conversacion, ['texto' => 'Hola'])->texto)->toContain('Ahorita no tengo motos disponibles');
});

it('el aviso del número nuevo sale una sola vez, antes del saludo, y no después de la fecha (RN-140)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::AVISO_NUMERO_NUEVO, 'Si');
    ConfiguracionTenant::establecer(ConfiguracionTenant::AVISO_NUMERO_NUEVO_HASTA, now()->addDay()->toDateString());
    iaDevuelve(['intencion' => 'saludo_o_charla', 'sentido' => 'no_dicho']);

    $primera = clienteEscribe($this->conversacion, ['texto' => 'Hola']);
    WhatsappSolicitud::query()->update(['updated_at' => now()->subHours(3)]);
    $segunda = clienteEscribe($this->conversacion, ['texto' => 'Hola']);

    $otra = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID2', 'telefono' => '5214610000000']);
    ConfiguracionTenant::establecer(ConfiguracionTenant::AVISO_NUMERO_NUEVO_HASTA, now()->subDays(2)->toDateString());
    $vencido = clienteEscribe($otra, ['texto' => 'Hola']);

    expect($primera->previos[0])->toContain('Ahora estamos en el 461 299 7765')
        ->and($primera->previos)->toHaveCount(2)
        ->and($segunda->previos)->toHaveCount(1)
        ->and($vencido->previos)->toHaveCount(1);
});

/*
| spec 031 v1.11 (2026-12-19, D34): primero la otra persona y luego el cliente, "¿tú lo entregas?"
| al enviar y el teléfono del cliente tomado de su WhatsApp.
*/

it('al enviar pregunta quién recibe, luego quién entrega con botones y el pedido sale con esa persona (RN-151 a RN-157)', function () {
    $sinDecir = ['entrega_el_cliente' => 'no_dicho'];
    iaDevuelve(
        ['descripcion_paquete' => 'Un pastel', 'destinatario_nombre' => 'Alan', ...$sinDecir],
        ['entrega_direccion' => 'Morelos 20, Alameda', ...$sinDecir],
        ['destinatario_telefono' => '461 123 4567', ...$sinDecir],
        // La IA pone el nombre como quien recibe: al preguntar quién entrega, es de quien entrega.
        ['destinatario_nombre' => 'Rosa', ...$sinDecir],
        ['remitente_telefono' => '461 765 4321', ...$sinDecir],
        ['nombre_cliente' => 'Abdias', ...$sinDecir],
        ['recogida_direccion' => 'Hidalgo 10, Centro', ...$sinDecir],
        ['quien_paga_envio' => 'remitente', 'hay_cobro_producto' => 'no', ...$sinDecir],
    );

    $preguntas = [];

    foreach (['Mando un pastel a Alan', 'Morelos 20, Alameda', '461 123 4567'] as $mensaje) {
        $preguntas[] = clienteEscribe($this->conversacion, ['texto' => $mensaje]);
    }

    $preguntas[] = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_OTRA_ENTREGA);

    foreach (['Rosa', '461 765 4321', 'Abdias', 'Hidalgo 10, Centro'] as $mensaje) {
        $preguntas[] = clienteEscribe($this->conversacion, ['texto' => $mensaje]);
    }

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Yo pago, sin cobro']);
    $textos = array_map(fn (RespuestaBot $r) => $r->texto, $preguntas);

    expect($textos[0])->toContain('¿Y a dónde se lo llevamos a Alan? Calle, número y colonia.')
        ->and($textos[1])->toContain('¿Me pasas el número de Alan?')
        ->and($textos[2])->toContain('Ahora vamos contigo 🙂 ¿Tú le das el paquete al repartidor o alguien más?')
        ->and($preguntas[2]->botones)->toBe([
            ConversacionWhatsappService::BOTON_YO_ENTREGO => '🙋 Yo lo entrego',
            ConversacionWhatsappService::BOTON_OTRA_ENTREGA => '👤 Otra persona',
        ])
        ->and($textos[3])->toContain('¿Cómo se llama quien lo va a entregar?')
        ->and($textos[4])->toContain('¿Tienes el número de Rosa?')
        // RN-156: el teléfono del cliente no se pregunta; solo su nombre, por ser nuevo.
        ->and($textos[5])->toContain('¿Cómo te llamas?')
        // RN-151: con otra persona no se ofrece la dirección guardada del cliente.
        ->and($textos[6])->toContain('¿Dónde pasamos con Rosa?')
        ->and(implode(' ', $textos))->not->toContain('a nombre de quién')
        // RN-154: la frase de paso sale una sola vez.
        ->and(substr_count(implode(' ', $textos), 'Ahora vamos contigo'))->toBe(1)
        ->and($resumen->texto)
        ->toContain('🙋 Entrega: Rosa, 4617654321')
        ->toContain('👤 Recibe: Alan, 4611234567')
        ->toContain('📞 El repartidor te marca a este número de WhatsApp.');

    pulsa($this->conversacion, 'confirmar');
    $pedido = Pedido::withoutGlobalScopes()->sole();

    expect($pedido->nombre_solicitante)->toBe('Alan')
        ->and($pedido->contacto_recogida_nombre)->toBe('Rosa')
        ->and($pedido->contacto_recogida_telefono)->toBe('4617654321');
});

it('con "Yo lo entrego" no pregunta por otra persona, ofrece la dirección guardada y el resumen no trae quién entrega (RN-153)', function () {
    $cliente = Cliente::create(['nombre' => 'Abdias', 'telefono' => '461-358-1090', 'estado' => 'Activo']);
    $cliente->direcciones()->create(['calle' => 'Real del Seminario 122', 'latitud' => 20.54, 'longitud' => -100.83]);
    iaDevuelve(
        pedidoCompleto(['recogida_direccion' => '', 'quien_paga_envio' => 'remitente', 'hay_cobro_producto' => 'no', 'importe_producto' => 0, 'entrega_el_cliente' => 'no_dicho']),
        ['acepta_direccion_ofrecida' => 'si', 'entrega_el_cliente' => 'no_dicho'],
    );

    $pregunta = clienteEscribe($this->conversacion, ['texto' => 'Mando un pastel a Alan']);
    $oferta = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_YO_ENTREGO);
    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Sí']);

    expect($pregunta->texto)->toContain('¿Tú le das el paquete al repartidor o alguien más?')
        ->and($oferta->texto)->toContain('¿Lo recogemos en Real del Seminario 122, como la vez pasada?')
        ->and($resumen->texto)->not->toContain('🙋 Entrega')
        ->toContain('📞 El repartidor te marca a este número de WhatsApp.')
        ->and(solicitud()->quien_entrega)->toBe(WhatsappSolicitud::ENTREGA_CLIENTE);

    pulsa($this->conversacion, 'confirmar');

    expect(Pedido::withoutGlobalScopes()->sole()->contacto_recogida_nombre)->toBeNull();
});

it('si el mensaje ya dice quién entrega, no pregunta "¿tú lo entregas?" (RN-153 y RN-158)', function () {
    Cliente::create(['nombre' => 'Abdias', 'telefono' => '461 358 1090', 'estado' => 'Activo']);
    iaDevuelve(pedidoCompleto([
        'recogida_direccion' => '', 'remitente_nombre' => 'Rosa', 'remitente_telefono' => '461 765 4321', 'entrega_el_cliente' => 'no_dicho',
    ]));

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Mando un pastel a Alan, lo entrega mi hermana Rosa']);

    expect($respuesta->texto)->not->toContain('¿Tú le das el paquete')
        ->toContain('¿Dónde pasamos con Rosa?')
        ->and(solicitud()->quien_entrega)->toBe(WhatsappSolicitud::ENTREGA_OTRA)
        ->and(solicitud()->destinatario_nombre)->toBe('Alan')
        ->and(solicitud()->contacto_recogida_nombre)->toBe('Rosa');
});

it('ninguna frase del bot pregunta "a nombre de quién" (RN-155)', function () {
    $frases = (new ReflectionClassConstant(FrasesBot::class, 'FRASES'))->getValue();

    expect(collect($frases)->flatten()->filter(fn (string $f) => str_contains(mb_strtolower($f), 'nombre de quién') && ! str_contains($f, 'Por ejemplo'))->all())->toBe([]);
});
