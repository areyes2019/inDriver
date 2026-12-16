<?php

use App\Events\Tenant\ModificacionRutaActualizada;
use App\Events\Tenant\PendienteCambioRutaActualizado;
use App\Listeners\EnviarPushSiEsCritico;
use App\Models\Tenant;
use App\Models\Tenant\CambioRutaPendiente;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorDispositivo;
use App\Models\Tenant\ConductorEstado;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoCambio;
use App\Models\Tenant\PedidoModificacion;
use App\Models\Tenant\PedidoOferta;
use App\Models\Tenant\Promocion;
use App\Models\Tenant\PromocionUso;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\WhatsappNumero;
use App\Services\FcmSender;
use App\Services\ModificacionRuta\ModificacionRutaService;
use App\Services\OfertaPedidoService;
use App\Services\Whatsapp\ConversacionWhatsappService;
use App\Services\Whatsapp\RespuestaBot;
use App\Support\PromocionDePedido;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/*
 * Modificar la ruta de un envío con autorización del cliente (spec tenant/046, §14).
 *
 * Google se finge con una tabla de distancias por calle ("origen>destino" → km, 5 km si no está) y
 * WhatsApp responde siempre con un wamid nuevo. Con el pedido de base: 5 km → $50 y 9 km → $85
 * (banderazo $35, 3 km incluidos, $8 el km, redondeo a $5).
 */

uses(RefreshDatabase::class);

const MR_CLIENTE = '4611112222';
const MR_RECEPTOR = '5511223344';
const MR_NUEVA_ENTREGA = ['direccion' => 'Calle Roble 88', 'lat' => 19.4402, 'lng' => -99.1988];
const MR_NUEVA_RECOGIDA = ['direccion' => 'Calle Pino 5', 'lat' => 19.45, 'lng' => -99.12];

beforeEach(function () {
    $this->withHeader('Referer', 'http://localhost:5173')
        ->withoutMiddleware(ValidateCsrfToken::class);

    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    config([
        'services.google_maps.key' => 'llave-de-prueba',
        'services.whatsapp.app_secret' => 'secreto-de-la-app',
        'services.whatsapp.graph_version' => 'v23.0',
    ]);

    $this->mock(ConversacionWhatsappService::class)->shouldReceive('atender')->andReturn(new RespuestaBot('Respuesta del bot'));

    $this->tenant = Tenant::create([
        'nombre_comercial' => 'Moto Celaya', 'razon_social' => 'Moto Celaya SA de CV', 'slug' => 'moto-celaya', 'estado' => 'Activo', 'telefono' => '4610001111',
    ]);
    WhatsappNumero::create(['phone_number_id' => 'NUM-MC', 'id_tenant' => $this->tenant->getTenantKey(), 'access_token' => 'token-mc']);

    tenancy()->initialize($this->tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, '35');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_INCLUIDOS, '3');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_ADICIONAL, '8');
    ConfiguracionTenant::establecer(ConfiguracionTenant::MODIFICAR_RUTA, 'Si');

    $this->admin = Usuario::create([
        'nombre' => 'Laura', 'apellido_paterno' => 'Torres', 'email' => 'laura@motocelaya.com',
        'password' => bcrypt('Password123!'), 'rol' => 'AdminCliente', 'estado' => 'Activo',
    ]);
    $usuarioConductor = Usuario::create([
        'nombre' => 'Beto', 'apellido_paterno' => 'Salgado', 'email' => 'beto@motocelaya.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);
    $this->conductor = Conductor::create([
        'id_usuario' => $usuarioConductor->id_usuario, 'numero_licencia' => 'LIC-1', 'estado' => 'ACTIVO', 'disponibilidad' => 'DISPONIBLE',
    ]);
    $this->conductor->forceFill(['version_app' => 11])->save();

    $this->googleFingido = false;
    mrGoogle();
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

/**
 * Http::fake acumula los fakes y gana el primero: se registra una vez y la tabla se cambia por prueba.
 *
 * @param  array<string, float>  $km  "lat,lng>lat,lng" → km por calle.
 */
function mrGoogle(array $km = []): void
{
    test()->distancias = $km;

    if (test()->googleFingido) {
        return;
    }

    test()->googleFingido = true;

    Http::fake(function (PeticionHttp $peticion) {
        if (str_contains($peticion->url(), 'maps.googleapis.com')) {
            parse_str((string) parse_url($peticion->url(), PHP_URL_QUERY), $consulta);
            $metros = (int) round((test()->distancias["{$consulta['origin']}>{$consulta['destination']}"] ?? 5) * 1000);

            return Http::response(['status' => 'OK', 'routes' => [['legs' => [['distance' => ['value' => $metros], 'duration' => ['value' => 900]]]]]]);
        }

        return Http::response(['messages' => [['id' => 'wamid.SALIDA'.uniqid()]]]);
    });
}

function mrPedido(array $datos = []): Pedido
{
    return Pedido::create(array_merge([
        'numero_pedido' => 'MP-'.random_int(1000, 9999),
        'nombre_solicitante' => 'Rosa Receptora', 'telefono_solicitante' => MR_RECEPTOR,
        'nombre_contratante' => 'Carlos Cliente', 'telefono_contratante' => MR_CLIENTE,
        'direccion_recogida' => 'Av. Reforma 100', 'latitud_recogida' => 19.4326, 'longitud_recogida' => -99.1332,
        'direccion_entrega' => 'Av. Insurgentes 200', 'latitud_entrega' => 19.42, 'longitud_entrega' => -99.16,
        'fecha_servicio' => now()->toDateString(), 'lo_antes_posible' => true,
        'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO', 'importe_envio' => 80, 'estado' => 'TOMADO',
        'id_conductor' => test()->conductor->id_conductor,
    ], $datos));
}

/** La recogida actual a la nueva entrega mide 9 km: $85 contra los $50 de 5 km. */
function mrNuevaEntregaMasLarga(): void
{
    mrGoogle(['19.4326,-99.1332>19.4402,-99.1988' => 9]);
}

function mrPosicion(float $lat = 19.43, float $lng = -99.14, ?DateTimeInterface $en = null): void
{
    ConductorEstado::updateOrCreate(['id_conductor' => test()->conductor->id_conductor], [
        'estado' => 'OCUPADO', 'ultima_latitud' => $lat, 'ultima_longitud' => $lng,
        'ultima_posicion_en' => $en ?? now(), 'ultima_actualizacion' => $en ?? now(),
    ]);
}

function mrSolicitar(Pedido $pedido, array $datos = []): PedidoModificacion
{
    return app(ModificacionRutaService::class)->solicitar($pedido, ['entrega' => MR_NUEVA_ENTREGA, 'motivo' => 'El cliente se cambió de domicilio', ...$datos], test()->admin);
}

function mrResponder(PedidoModificacion $solicitud, string $accion, string $telefono = MR_CLIENTE): string
{
    return app(ModificacionRutaService::class)->responder("MR:{$solicitud->uuid}:{$accion}", '52'.$telefono, 'wamid.RESP'.uniqid());
}

function mrUrl(string $ruta): string
{
    return "/api/v1/t/moto-celaya{$ruta}";
}

it('no deja modificar la ruta con el interruptor de la flotilla apagado', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::MODIFICAR_RUTA, 'No');
    $pedido = mrPedido();

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mrUrl("/pedidos/{$pedido->id_pedido}/modificaciones/calcular"), ['entrega' => MR_NUEVA_ENTREGA])
        ->assertForbidden()
        ->assertJsonPath('codigo', 'MODIFICACION_DESACTIVADA');
});

it('calcula antes de recoger desde la recogida, con el adicional como diferencia de fórmulas', function () {
    mrNuevaEntregaMasLarga();
    $pedido = mrPedido();

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mrUrl("/pedidos/{$pedido->id_pedido}/modificaciones/calcular"), ['entrega' => MR_NUEVA_ENTREGA])
        ->assertOk()
        ->assertJsonPath('distancia_vigente_km', 5)
        ->assertJsonPath('distancia_nueva_km', 9)
        ->assertJsonPath('adicional', 35)
        ->assertJsonPath('importe_nuevo', 115)
        // Paga el receptor y hay adicional: el cliente elige quién lo cubre (RN-24).
        ->assertJsonPath('flujo', PedidoModificacion::FLUJO_OPCIONES)
        ->assertJsonPath('opciones', ['PAGA_RECEPTOR', 'PAGO_ACUERDO', 'RECHAZAR']);

    expect(PedidoModificacion::count())->toBe(0);
});

it('nunca baja el precio: una ruta más corta queda sin cambio de tarifa', function () {
    mrGoogle(['19.4326,-99.1332>19.4402,-99.1988' => 2]);
    $pedido = mrPedido();

    $calculo = app(ModificacionRutaService::class)->calcular($pedido, ['entrega' => MR_NUEVA_ENTREGA]);

    expect($calculo['adicional'])->toEqual(0)
        ->and($calculo['importe_nuevo'])->toEqual(80)
        ->and($calculo['sin_cambio_tarifa'])->toBeTrue()
        ->and($calculo['flujo'])->toBe(PedidoModificacion::FLUJO_SIMPLE);
});

it('crea la solicitud, escribe al cliente con los botones y no toca el envío', function () {
    mrNuevaEntregaMasLarga();
    $pedido = mrPedido(['modalidad_pago' => 'REMITENTE_PAGA_ENVIO']);

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mrUrl("/pedidos/{$pedido->id_pedido}/modificaciones"), ['entrega' => MR_NUEVA_ENTREGA, 'motivo' => 'Cambio de domicilio'])
        ->assertCreated()
        ->assertJsonPath('estado', PedidoModificacion::PENDIENTE)
        ->assertJsonPath('flujo', PedidoModificacion::FLUJO_SIMPLE);

    $solicitud = PedidoModificacion::firstOrFail();
    $plantilla = Http::recorded(fn (PeticionHttp $p) => ($p['type'] ?? null) === 'template')->first()[0];

    expect($solicitud->telefono_cliente)->toBe(MR_CLIENTE)
        ->and($solicitud->via_cliente)->toBe('PLANTILLA')
        ->and($plantilla['to'])->toBe('52'.MR_CLIENTE)
        ->and(collect($plantilla['template']['components'])->where('type', 'button')->pluck('parameters.0.payload')->all())
        ->toBe(["MR:{$solicitud->uuid}:A", "MR:{$solicitud->uuid}:R"])
        ->and($pedido->fresh()->direccion_entrega)->toBe('Av. Insurgentes 200')
        ->and((float) $pedido->fresh()->importe_envio)->toBe(80.0);
});

it('acepta una sola solicitud pendiente por envío', function () {
    $pedido = mrPedido();
    mrSolicitar($pedido);

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mrUrl("/pedidos/{$pedido->id_pedido}/modificaciones"), ['entrega' => MR_NUEVA_RECOGIDA, 'motivo' => 'Otra vez'])
        ->assertStatus(409)
        ->assertJsonPath('codigo', 'MODIFICACION_PENDIENTE');
});

it('pide el WhatsApp del solicitante si falta, lo guarda en el envío y nunca usa el del receptor', function () {
    $pedido = mrPedido(['telefono_contratante' => null, 'nombre_contratante' => null]);

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mrUrl("/pedidos/{$pedido->id_pedido}/modificaciones"), ['entrega' => MR_NUEVA_ENTREGA, 'motivo' => 'Cambio'])
        ->assertUnprocessable()
        ->assertJsonPath('codigo', 'SIN_WHATSAPP');

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mrUrl("/pedidos/{$pedido->id_pedido}/modificaciones"), ['entrega' => MR_NUEVA_ENTREGA, 'motivo' => 'Cambio', 'telefono_solicitante' => '(461) 999-8888'])
        ->assertCreated();

    expect($pedido->fresh()->telefono_contratante)->toBe('4619998888')
        ->and($pedido->fresh()->telefono_solicitante)->toBe(MR_RECEPTOR)
        ->and(PedidoModificacion::firstOrFail()->telefono_cliente)->toBe('4619998888');
});

it('aplica el cambio cuando el cliente autoriza con el botón de la plantilla', function () {
    mrGoogle(['19.4326,-99.1332>19.4402,-99.1988' => 2]);
    $pedido = mrPedido(['notificado_conductor_en' => now()]);
    $solicitud = mrSolicitar($pedido);

    $cuerpo = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp',
        'metadata' => ['display_phone_number' => '524610000000', 'phone_number_id' => 'NUM-MC'],
        'contacts' => [['wa_id' => '521'.MR_CLIENTE, 'profile' => ['name' => 'Carlos']]],
        'messages' => [[
            'from' => '521'.MR_CLIENTE, 'id' => 'wamid.BOTON', 'timestamp' => (string) now()->timestamp, 'type' => 'button',
            'button' => ['payload' => "MR:{$solicitud->uuid}:A", 'text' => 'Autorizar'],
        ]],
    ]]]]]]);
    tenancy()->end();

    $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $cuerpo, 'secreto-de-la-app'),
    ], $cuerpo)->assertOk();

    tenancy()->initialize($this->tenant);
    $pedido->refresh();

    expect($solicitud->fresh()->estado)->toBe(PedidoModificacion::APLICADA)
        ->and($solicitud->fresh()->cubre_adicional)->toBe(PedidoModificacion::CUBRE_PRECIO)
        ->and($solicitud->fresh()->id_pedido_pendiente)->toBeNull()
        ->and($pedido->direccion_entrega)->toBe('Calle Roble 88')
        ->and((float) $pedido->latitud_entrega)->toBe(19.4402)
        ->and((float) $pedido->distancia_ruta_km)->toBe(2.0)
        ->and($pedido->version_ruta)->toBe(1)
        ->and($pedido->notificado_conductor_en)->toBeNull()
        ->and(PedidoCambio::where('id_pedido', $pedido->id_pedido)->value('tipo'))->toBe('REUBICADO')
        ->and(WhatsappMensaje::where('direccion', WhatsappMensaje::SALIENTE)->latest('id_mensaje')->value('texto'))
        ->toContain('Calle Roble 88');
});

it('ignora el botón de otro teléfono o de una solicitud cerrada', function () {
    $pedido = mrPedido();
    $solicitud = mrSolicitar($pedido);

    expect(mrResponder($solicitud, 'PA', '4610000000'))->toContain('ya no está vigente')
        ->and($solicitud->fresh()->paso)->toBe(PedidoModificacion::PASO_CLIENTE);

    mrResponder($solicitud, 'R');

    expect($solicitud->fresh()->estado)->toBe(PedidoModificacion::RECHAZADA)
        ->and($solicitud->fresh()->rechazada_por)->toBe('CLIENTE')
        ->and(mrResponder($solicitud, 'PA'))->toContain('ya no está vigente')
        ->and($pedido->fresh()->direccion_entrega)->toBe('Av. Insurgentes 200');
});

it('no aplica si la ruta cambió desde que se pidió la autorización', function () {
    mrGoogle(['19.4326,-99.1332>19.4402,-99.1988' => 2]);
    $pedido = mrPedido();
    $solicitud = mrSolicitar($pedido);
    $pedido->update(['version_ruta' => 5]);

    expect(mrResponder($solicitud, 'A'))->toContain('No pudimos aplicar')
        ->and($solicitud->fresh()->estado)->toBe(PedidoModificacion::CANCELADA)
        ->and($solicitud->fresh()->motivo_cierre)->toBe(PedidoModificacion::NO_APLICABLE);
});

it('bloquea entregar con un cambio de entrega pendiente, pero deja llegar', function () {
    $pedido = mrPedido(['estado' => 'EN_CAMINO']);
    mrPosicion();
    $solicitud = mrSolicitar($pedido);
    $token = $this->postJson(mrUrl('/conductor/login'), ['email' => 'beto@motocelaya.com', 'password' => 'Password123!'])->json('token');

    $this->withToken($token)->postJson(mrUrl("/conductor/pedidos/{$pedido->id_pedido}/estado"), ['estado' => 'ARRIBADO_A_ENTREGA'])
        ->assertOk();

    $this->withToken($token)->postJson(mrUrl("/conductor/pedidos/{$pedido->id_pedido}/estado"), ['estado' => 'ENTREGADO'])
        ->assertUnprocessable()
        ->assertJsonPath('codigo', 'MODIFICACION_PENDIENTE')
        ->assertJsonPath('vence_en', $solicitud->fresh()->vence_en->toIso8601String());

    expect($pedido->fresh()->estado)->toBe('ARRIBADO_A_ENTREGA');
});

it('deja pasar al repartidor en cuanto la solicitud vence, aunque nadie la haya cerrado', function () {
    $pedido = mrPedido(['estado' => 'ARRIBADO_A_ENTREGA']);
    mrPosicion();
    $solicitud = mrSolicitar($pedido);
    $token = $this->postJson(mrUrl('/conductor/login'), ['email' => 'beto@motocelaya.com', 'password' => 'Password123!'])->json('token');

    $this->travel(11)->minutes();

    $this->withToken($token)->postJson(mrUrl("/conductor/pedidos/{$pedido->id_pedido}/estado"), ['estado' => 'ENTREGADO'])
        ->assertOk();

    expect($solicitud->fresh()->estado)->toBe(PedidoModificacion::EXPIRADA)
        ->and($pedido->fresh()->estado)->toBe('ENTREGADO')
        ->and($pedido->fresh()->direccion_entrega)->toBe('Av. Insurgentes 200');
});

it('vence a los 5 minutos de entregado el mensaje, sin pasar del tope, y la revisión cada minuto la cierra', function () {
    $pedido = mrPedido();
    $solicitud = mrSolicitar($pedido);
    $servicio = app(ModificacionRutaService::class);

    expect($solicitud->vence_en->diffInMinutes(now(), true))->toEqualWithDelta(10, 0.1);

    $this->travel(2)->minutes();
    $servicio->registrarEstadoMensaje($solicitud->wamid_cliente, 'delivered');

    expect($solicitud->fresh()->vence_en->diffInMinutes(now(), true))->toEqualWithDelta(5, 0.1);

    $this->travel(4)->minutes();
    expect($servicio->vencerVencidas())->toBe(0);

    $this->travel(2)->minutes();
    $this->artisan('modificaciones:vencer')->assertSuccessful();

    tenancy()->initialize($this->tenant);
    expect($solicitud->fresh()->estado)->toBe(PedidoModificacion::EXPIRADA)
        ->and(mrResponder($solicitud->fresh(), 'A'))->toContain('ya no está vigente');
});

it('cancela la solicitud si el mensaje al cliente falla', function () {
    $pedido = mrPedido();
    $solicitud = mrSolicitar($pedido);

    app(ModificacionRutaService::class)->registrarEstadoMensaje($solicitud->wamid_cliente, 'failed');

    expect($solicitud->fresh()->estado)->toBe(PedidoModificacion::CANCELADA)
        ->and($solicitud->fresh()->motivo_cierre)->toBe(PedidoModificacion::MENSAJE_FALLIDO)
        ->and(app(ModificacionRutaService::class)->pendienteDe($pedido))->toBeNull();
});

it('cobra el adicional al receptor cuando acepta, con el remitente ya pagado', function () {
    $pedido = mrPedido(['modalidad_pago' => 'REMITENTE_PAGA_ENVIO', 'estado' => 'EN_CAMINO']);
    mrPosicion(19.43, -99.14);
    // Recogida → posición 2 km ya recorridos; posición → nueva entrega 7 km: 9 km en total.
    mrGoogle(['19.4326,-99.1332>19.43,-99.14' => 2, '19.43,-99.14>19.4402,-99.1988' => 7]);
    $solicitud = mrSolicitar($pedido);

    expect($solicitud->flujo)->toBe(PedidoModificacion::FLUJO_OPCIONES)
        ->and((float) $solicitud->km_consolidados_nuevos)->toBe(2.0)
        ->and((float) $solicitud->adicional)->toBe(35.0);

    expect(mrResponder($solicitud, 'PR'))->toContain('receptor');
    expect($solicitud->fresh()->paso)->toBe(PedidoModificacion::PASO_RECEPTOR)
        ->and($solicitud->fresh()->wamid_receptor)->not->toBeNull()
        // El cliente no puede contestar por el receptor.
        ->and(mrResponder($solicitud->fresh(), 'RA'))->toContain('ya no está vigente');

    mrResponder($solicitud->fresh(), 'RA', MR_RECEPTOR);
    $pedido->refresh();

    expect($solicitud->fresh()->estado)->toBe(PedidoModificacion::APLICADA)
        ->and($solicitud->fresh()->cubre_adicional)->toBe(PedidoModificacion::CUBRE_RECEPTOR)
        ->and((float) $pedido->adicional_receptor)->toBe(35.0)
        ->and((float) $pedido->km_consolidados)->toBe(2.0)
        ->and($pedido->punto_consolidado)->toBe(['lat' => 19.43, 'lng' => -99.14])
        ->and(app(ModificacionRutaService::class)->cobroConductor($pedido))->toBe(['en_recogida' => 80.0, 'en_entrega' => 35.0]);
});

it('aplica directo si el receptor tiene el mismo número que el cliente', function () {
    mrNuevaEntregaMasLarga();
    $pedido = mrPedido(['telefono_solicitante' => '+52 '.MR_CLIENTE]);
    $solicitud = mrSolicitar($pedido);

    mrResponder($solicitud, 'PR');

    expect($solicitud->fresh()->estado)->toBe(PedidoModificacion::APLICADA)
        ->and($solicitud->fresh()->cubre_adicional)->toBe(PedidoModificacion::CUBRE_RECEPTOR)
        ->and($solicitud->fresh()->wamid_receptor)->toBeNull();
});

it('el receptor puede no aceptar y el envío sigue igual', function () {
    mrNuevaEntregaMasLarga();
    $pedido = mrPedido();
    $solicitud = mrSolicitar($pedido);

    mrResponder($solicitud, 'PR');
    mrResponder($solicitud->fresh(), 'RN', MR_RECEPTOR);

    expect($solicitud->fresh()->estado)->toBe(PedidoModificacion::RECHAZADA)
        ->and($solicitud->fresh()->rechazada_por)->toBe('RECEPTOR')
        ->and((float) $pedido->fresh()->importe_envio)->toBe(80.0);
});

it('con pago por acuerdo espera al despachador y crea el cobro y el ajuste al confirmar', function () {
    mrNuevaEntregaMasLarga();
    $pedido = mrPedido();
    $solicitud = mrSolicitar($pedido);

    expect(mrResponder($solicitud, 'PA'))->toContain('La flotilla confirmará');
    expect($solicitud->fresh()->paso)->toBe(PedidoModificacion::PASO_ACUERDO)
        ->and($pedido->fresh()->direccion_entrega)->toBe('Av. Insurgentes 200');

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mrUrl("/modificaciones/{$solicitud->uuid}/confirmar-acuerdo"), ['observaciones' => 'Paga el lunes'])
        ->assertOk()
        ->assertJsonPath('estado', PedidoModificacion::APLICADA)
        ->assertJsonPath('cubre_adicional', PedidoModificacion::CUBRE_ACUERDO)
        ->assertJsonPath('observaciones_acuerdo', 'Paga el lunes');

    $pedido->refresh();
    $cobro = CambioRutaPendiente::where('tipo', CambioRutaPendiente::COBRO_CLIENTE)->firstOrFail();
    $ajuste = CambioRutaPendiente::where('tipo', CambioRutaPendiente::AJUSTE_REPARTIDOR)->firstOrFail();

    expect((float) $pedido->importe_envio)->toBe(115.0)
        ->and((float) $pedido->adicional_acuerdo)->toBe(35.0)
        // Paga el receptor: al entregar cobra el precio vigente menos lo que va por acuerdo (RN-30).
        ->and(app(ModificacionRutaService::class)->cobroConductor($pedido))->toBe(['en_recogida' => 0.0, 'en_entrega' => 80.0])
        ->and($cobro->telefono_cliente)->toBe(MR_CLIENTE)
        ->and((float) $cobro->importe)->toBe(35.0)
        ->and($ajuste->id_conductor)->toBe($this->conductor->id_conductor)
        ->and($ajuste->estado)->toBe(CambioRutaPendiente::PENDIENTE);

    $this->actingAs($this->admin, 'usuario')
        ->patchJson(mrUrl("/cambio-ruta/pendientes/{$ajuste->id_pendiente}/resolver"), ['observaciones' => 'Pagado en efectivo'])
        ->assertOk()
        ->assertJsonPath('estado', CambioRutaPendiente::RESUELTO);

    $this->actingAs($this->admin, 'usuario')
        ->patchJson(mrUrl("/cambio-ruta/pendientes/{$ajuste->id_pendiente}/resolver"))
        ->assertStatus(409);

    $this->actingAs($this->admin, 'usuario')
        ->getJson(mrUrl('/cambio-ruta/pendientes'))
        ->assertOk()
        ->assertJsonPath('por_resolver', 1)
        ->assertJsonPath('pendientes.0.tipo', CambioRutaPendiente::COBRO_CLIENTE);
});

it('con un acuerdo antes de que alguien tome el envío, el ajuste nace al entregar', function () {
    mrNuevaEntregaMasLarga();
    $pedido = mrPedido(['estado' => 'PUBLICADO', 'id_conductor' => null]);
    $solicitud = mrSolicitar($pedido);
    mrResponder($solicitud, 'PA');
    app(ModificacionRutaService::class)->confirmarAcuerdo($solicitud->fresh(), $this->admin, null);

    expect(CambioRutaPendiente::pluck('tipo')->all())->toBe([CambioRutaPendiente::COBRO_CLIENTE]);

    $pedido->refresh()->update(['id_conductor' => $this->conductor->id_conductor, 'estado' => 'ARRIBADO_A_ENTREGA']);
    $token = $this->postJson(mrUrl('/conductor/login'), ['email' => 'beto@motocelaya.com', 'password' => 'Password123!'])->json('token');
    $this->withToken($token)->postJson(mrUrl("/conductor/pedidos/{$pedido->id_pedido}/estado"), ['estado' => 'ENTREGADO'])->assertOk();

    expect(CambioRutaPendiente::where('tipo', CambioRutaPendiente::AJUSTE_REPARTIDOR)->value('id_conductor'))->toBe($this->conductor->id_conductor);

    $this->withToken($token)->getJson(mrUrl('/conductor/ajustes-cambio-ruta'))
        ->assertOk()
        ->assertJsonPath('total_pendiente', 35);
});

it('pide una ubicación reciente del repartidor para medir lo ya recorrido', function () {
    $pedido = mrPedido(['estado' => 'EN_CAMINO']);
    mrPosicion(en: now()->subMinutes(4));

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mrUrl("/pedidos/{$pedido->id_pedido}/modificaciones/calcular"), ['entrega' => MR_NUEVA_ENTREGA])
        ->assertUnprocessable()
        ->assertJsonPath('codigo', 'UBICACION_NO_RECIENTE');
});

it('no deja cambiar la recogida con el paquete ya recogido', function () {
    $pedido = mrPedido(['estado' => 'EN_CAMINO']);
    mrPosicion();

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mrUrl("/pedidos/{$pedido->id_pedido}/modificaciones/calcular"), ['recogida' => MR_NUEVA_RECOGIDA])
        ->assertUnprocessable()
        ->assertJsonPath('codigo', 'PUNTO_COMPLETADO');
});

it('pide actualizar la app del repartidor antes de modificar', function () {
    $this->conductor->forceFill(['version_app' => 10])->save();
    $pedido = mrPedido();

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mrUrl("/pedidos/{$pedido->id_pedido}/modificaciones/calcular"), ['entrega' => MR_NUEVA_ENTREGA])
        ->assertUnprocessable()
        ->assertJsonPath('codigo', 'APP_DESACTUALIZADA');
});

it('guarda la versión de la app que trae el repartidor', function () {
    $this->conductor->forceFill(['version_app' => null])->save();
    $token = $this->postJson(mrUrl('/conductor/login'), ['email' => 'beto@motocelaya.com', 'password' => 'Password123!'])->json('token');

    $this->withToken($token)->withHeader('X-App-Version', '11')->getJson(mrUrl('/conductor/sync'))->assertOk();

    expect($this->conductor->fresh()->version_app)->toBe(11);
});

it('el repartidor recibe el cambio pendiente y el aplicado por confirmar, y lo confirma', function () {
    mrNuevaEntregaMasLarga();
    $pedido = mrPedido();
    $solicitud = mrSolicitar($pedido);
    $token = $this->postJson(mrUrl('/conductor/login'), ['email' => 'beto@motocelaya.com', 'password' => 'Password123!'])->json('token');

    $this->withToken($token)->getJson(mrUrl('/conductor/pedidos/activo'))
        ->assertJsonPath('modificacion_ruta.pendiente.bloquea_entrega', true)
        ->assertJsonPath('modificacion_ruta.pendiente.telefono_flotilla', '4610001111')
        ->assertJsonPath('modificacion_ruta.por_confirmar', null);

    mrResponder($solicitud, 'PA');
    app(ModificacionRutaService::class)->confirmarAcuerdo($solicitud->fresh(), $this->admin, null);

    $this->withToken($token)->getJson(mrUrl('/conductor/pedidos/activo'))
        ->assertJsonPath('modificacion_ruta.pendiente', null)
        ->assertJsonPath('modificacion_ruta.por_confirmar.uuid', $solicitud->uuid)
        ->assertJsonPath('modificacion_ruta.por_confirmar.entrega_nueva', 'Calle Roble 88')
        ->assertJsonPath('modificacion_ruta.por_confirmar.recogida_nueva', null)
        ->assertJsonPath('cobro_conductor.en_entrega', 80)
        ->assertJsonPath('importe_envio', '80.00');

    $this->withToken($token)->postJson(mrUrl("/conductor/pedidos/{$pedido->id_pedido}/notificado"))->assertNoContent();

    expect($solicitud->fresh()->confirmada_en)->not->toBeNull();
});

it('contesta que use los botones si escribe texto con una solicitud esperando', function () {
    $pedido = mrPedido();
    mrSolicitar($pedido);

    expect(app(ModificacionRutaService::class)->textoSinBoton('521'.MR_CLIENTE))->toContain('usa los botones')
        ->and(app(ModificacionRutaService::class)->textoSinBoton('5214610000000'))->toBeNull();
});

it('cierra la solicitud pendiente cuando el envío se cancela', function () {
    $pedido = mrPedido();
    $solicitud = mrSolicitar($pedido);

    $this->actingAs($this->admin, 'usuario')
        ->patchJson(mrUrl("/pedidos/{$pedido->id_pedido}/estado"), ['estado' => 'CANCELADO'])
        ->assertOk();

    expect($solicitud->fresh()->estado)->toBe(PedidoModificacion::CANCELADA)
        ->and($solicitud->fresh()->motivo_cierre)->toBe(PedidoModificacion::ENVIO_CANCELADO);
});

it('deja retirar la solicitud al Panel', function () {
    $pedido = mrPedido();
    $solicitud = mrSolicitar($pedido);

    $this->actingAs($this->admin, 'usuario')
        ->deleteJson(mrUrl("/modificaciones/{$solicitud->uuid}"))
        ->assertOk()
        ->assertJsonPath('estado', PedidoModificacion::CANCELADA)
        ->assertJsonPath('motivo_cierre', PedidoModificacion::RETIRADA);

    $this->actingAs($this->admin, 'usuario')
        ->getJson(mrUrl("/pedidos/{$pedido->id_pedido}/modificaciones"))
        ->assertOk()
        ->assertJsonPath('disponibilidad.puede', true)
        ->assertJsonCount(1, 'modificaciones');
});

it('no deja cambiar direcciones ni precio al editar el envío, pero sí lo demás', function () {
    $pedido = mrPedido(['estado' => 'PUBLICADO', 'id_conductor' => null]);
    $datos = [
        'nombre_solicitante' => 'Rosa Receptora', 'telefono_solicitante' => MR_RECEPTOR,
        'direccion_recogida' => 'Av. Reforma 100', 'latitud_recogida' => 19.4326, 'longitud_recogida' => -99.1332,
        'direccion_entrega' => 'Av. Insurgentes 200', 'latitud_entrega' => 19.42, 'longitud_entrega' => -99.16,
        'lo_antes_posible' => true, 'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO', 'importe_envio' => 80,
    ];

    $this->actingAs($this->admin, 'usuario')
        ->putJson(mrUrl("/pedidos/{$pedido->id_pedido}"), [...$datos, 'direccion_entrega' => 'Otra calle 1'])
        ->assertUnprocessable()
        ->assertJsonPath('codigo', 'USA_MODIFICAR_RUTA');

    $this->actingAs($this->admin, 'usuario')
        ->putJson(mrUrl("/pedidos/{$pedido->id_pedido}"), [...$datos, 'importe_envio' => 90])
        ->assertJsonPath('codigo', 'USA_MODIFICAR_RUTA');

    $this->actingAs($this->admin, 'usuario')
        ->putJson(mrUrl("/pedidos/{$pedido->id_pedido}"), [...$datos, 'nombre_solicitante' => 'Rosa María', 'telefono_contratante' => '461 777 6666'])
        ->assertOk()
        ->assertJsonPath('nombre_solicitante', 'Rosa María')
        ->assertJsonPath('telefono_contratante', '4617776666');
});

it('con envío gratis el repartidor solo cobra lo que el cambio sumó', function () {
    $pedido = mrPedido(['importe_envio' => 115]);
    $promocion = Promocion::create([
        'codigo' => 'PANDA04', 'nombre' => 'Prueba', 'envios_por_cliente' => 1, 'tope_envios' => 10,
        'fecha_inicio' => now()->subDay()->toDateString(), 'fecha_fin' => now()->addDay()->toDateString(),
    ]);
    PromocionUso::create([
        'id_promocion' => $promocion->id_promocion, 'id_pedido' => $pedido->id_pedido, 'telefono' => MR_CLIENTE, 'importe_normal' => 80,
    ]);

    expect(PromocionDePedido::importeACobrar($pedido->fresh()))->toBe('35.00');
});

it('ofrece un envío con la ruta por modificar solo a repartidores con la app 1.7.0', function () {
    $usuario = Usuario::create([
        'nombre' => 'Toño', 'apellido_paterno' => 'Ruiz', 'email' => 'tono@motocelaya.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);
    $viejo = Conductor::create(['id_usuario' => $usuario->id_usuario, 'numero_licencia' => 'LIC-2', 'estado' => 'ACTIVO', 'disponibilidad' => 'DISPONIBLE']);
    $viejo->forceFill(['version_app' => 10])->save();
    $pedido = mrPedido(['estado' => 'PUBLICADO', 'id_conductor' => null]);

    mrSolicitar($pedido);
    app(OfertaPedidoService::class)->ofertar($pedido->fresh());

    expect(PedidoOferta::where('id_pedido', $pedido->id_pedido)->pluck('id_conductor')->all())->toBe([$this->conductor->id_conductor]);
});

it('pide un motivo de al menos 5 caracteres', function () {
    $pedido = mrPedido();

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mrUrl("/pedidos/{$pedido->id_pedido}/modificaciones"), ['entrega' => MR_NUEVA_ENTREGA, 'motivo' => 'Ya'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['motivo']);
});

it('avisa al menú del Panel cuántos pendientes quedan por resolver', function () {
    mrNuevaEntregaMasLarga();
    $solicitud = mrSolicitar(mrPedido());
    mrResponder($solicitud, 'PA');
    Event::fake([PendienteCambioRutaActualizado::class]);

    app(ModificacionRutaService::class)->confirmarAcuerdo($solicitud->fresh(), $this->admin, null);

    Event::assertDispatched(PendienteCambioRutaActualizado::class, fn ($e) => $e->porResolver === 2
        && collect($e->broadcastOn())->contains(fn ($canal) => $canal->name === 'private-tenant.moto-celaya.panel'));
});

it('le dice al Panel si la flotilla tiene encendido modificar la ruta', function () {
    $this->actingAs($this->admin, 'usuario')->getJson(mrUrl('/me'))->assertOk()->assertJsonPath('modificar_ruta', true);

    ConfiguracionTenant::establecer(ConfiguracionTenant::MODIFICAR_RUTA, 'No');

    $this->actingAs($this->admin, 'usuario')->getJson(mrUrl('/me'))->assertJsonPath('modificar_ruta', false);
});

it('manda el push del cambio de ruta y de los ajustes en el canal "Avisos del viaje"', function () {
    ConductorDispositivo::create(['id_conductor' => $this->conductor->id_conductor, 'fcm_token' => 'token-de-beto']);
    $this->mock(FcmSender::class)->shouldReceive('enviar')->twice()
        ->withArgs(fn (string $token, string $titulo, string $cuerpo, array $datos, array $android) => $token === 'token-de-beto'
            && in_array($titulo, ['Cambio de ruta autorizado', 'Ajuste a tu favor'], true)
            && $android['notification']['channel_id'] === 'avisos-viaje');

    $listener = app(EnviarPushSiEsCritico::class);
    $listener->handle(new ModificacionRutaActualizada('moto-celaya', 1, $this->conductor->id_conductor, [], ModificacionRutaActualizada::AVISO_AUTORIZADA));
    $listener->handle(new PendienteCambioRutaActualizado('moto-celaya', 1, CambioRutaPendiente::AJUSTE_REPARTIDOR, CambioRutaPendiente::PENDIENTE, '15.00', 1, $this->conductor->id_conductor));
});
