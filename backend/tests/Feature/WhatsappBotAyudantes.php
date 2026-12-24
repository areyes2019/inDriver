<?php

use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\OfertaPedidoService;
use App\Services\Whatsapp\ConversacionWhatsappService;
use App\Services\Whatsapp\ExtraccionPedido;
use App\Services\Whatsapp\ExtractorPedidoIA;
use App\Services\Whatsapp\RespuestaBot;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\Http;

// Ayudantes de las pruebas del bot de WhatsApp (spec tenant/031 y spec tenant/048): la IA y Google
// simulados, y lo que hace el job al recibir un mensaje. Los usan WhatsappAsistenteTest y
// WhatsappComidaTest.

/** spec 031 v1.9, RN-139: si hay repartidores disponibles ahora mismo. */
function hayMotos(bool $hay): void
{
    test()->partialMock(OfertaPedidoService::class)->shouldReceive('hayConductoresDisponibles')->andReturn($hay);
}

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
 * @param  array<string, list<array{0: string, 1: string, 2: float, 3: float, 4?: string, 5?: bool|null, 6?: list<string>}>>  $lugares  texto => [[nombre, dirección, lat, lng, estado, abierto, tipos], ...]
 */
function placesResponde(array $lugares): void
{
    $GLOBALS['google_places'] = $lugares;
    unset($GLOBALS['google_places_con_sesgo']);
}

/**
 * Lo que encuentra Places cuando la búsqueda va sesgada a un punto (`locationBias.circle`). Sin
 * esto, las dos búsquedas devuelven lo de `placesResponde`.
 *
 * @param  array<string, list<array<int, mixed>>>  $lugares  Mismo formato que `placesResponde`.
 */
function placesConSesgoResponde(array $lugares): void
{
    $GLOBALS['google_places_con_sesgo'] = $lugares;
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
            $sesgada = isset($peticion['locationBias']['circle'], $GLOBALS['google_places_con_sesgo']);

            foreach ($sesgada ? $GLOBALS['google_places_con_sesgo'] : $GLOBALS['google_places'] as $clave => $encontrados) {
                if (str_contains($consulta, mb_strtolower($clave))) {
                    return Http::response(['places' => array_map(fn (array $uno) => array_filter([
                        'displayName' => ['text' => $uno[0]],
                        'formattedAddress' => $uno[1],
                        'location' => ['latitude' => $uno[2], 'longitude' => $uno[3]],
                        'businessStatus' => $uno[4] ?? 'OPERATIONAL',
                        'currentOpeningHours' => isset($uno[5]) ? ['openNow' => $uno[5]] : null,
                        'types' => $uno[6] ?? null,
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
