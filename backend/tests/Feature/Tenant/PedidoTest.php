<?php

use App\Models\Tenant;
use App\Models\Tenant\Auditoria;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\ZonaServicio;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Referer', 'http://localhost:5173')
        ->withoutMiddleware(ValidateCsrfToken::class);

    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        if (! File::delete($file)) {
            usleep(50000);
            File::delete($file);
        }
    }
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

function pedidoTenant(array $overrides = []): Tenant
{
    return Tenant::create(array_merge([
        'nombre_comercial' => 'Café Luna',
        'razon_social' => 'Café Luna SA de CV',
        'slug' => 'cafe-luna',
    ], $overrides));
}

/**
 * Configura las tres tarifas (spec 015) por defecto, porque casi todos los tests de este archivo
 * esperan poder crear pedidos sin ocuparse de ese detalle. Los tests que ejercitan el bloqueo por
 * falta de tarifas pasan `configurarTarifas: false`.
 */
function pedidoUsuario(Tenant $tenant, array $overrides = [], bool $configurarTarifas = true): Usuario
{
    tenancy()->initialize($tenant);

    $usuario = Usuario::create(array_merge([
        'nombre' => 'Laura',
        'apellido_paterno' => 'Torres',
        'email' => 'laura@cafeluna.com',
        'password' => bcrypt('Password123!'),
        'rol' => 'AdminCliente',
        'estado' => 'Activo',
    ], $overrides));

    if ($configurarTarifas) {
        ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, '10');
        ConfiguracionTenant::establecer(ConfiguracionTenant::KM_INCLUIDOS, '5');
        ConfiguracionTenant::establecer(ConfiguracionTenant::KM_ADICIONAL, '5');
    }

    tenancy()->end();

    return $usuario;
}

/**
 * Por defecto el tenant no usa despachadores (spec tenant/011), así que solo AdminCliente puede
 * crear pedidos. Los tests que quieren probar el flujo con despachadores activan esta config.
 */
function pedidoHabilitarDespachadores(Tenant $tenant): void
{
    tenancy()->initialize($tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::USAR_DESPACHADORES, 'Sí');
    tenancy()->end();
}

function pedidoDatosValidos(array $overrides = []): array
{
    return conSelloPanel(array_merge([
        'nombre_solicitante' => 'Mario Sánchez',
        'descripcion_paquete' => 'Un pastel',
        'telefono_solicitante' => '5511223344',
        'direccion_recogida' => 'Av. Reforma 100',
        'direccion_entrega' => 'Av. Insurgentes 200',
        'fecha_servicio' => now()->addDay()->toDateString(),
        'lo_antes_posible' => true,
        'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO',
        'importe_envio' => 80,
    ], $overrides));
}

it('rejects listing pedidos without a session', function () {
    $tenant = pedidoTenant();

    $this->getJson('/api/v1/t/cafe-luna/pedidos')->assertUnauthorized();
});

it('rejects pedidos access for a Conductor role', function () {
    $tenant = pedidoTenant();
    $conductor = pedidoUsuario($tenant, ['email' => 'c@cafeluna.com', 'rol' => 'Conductor']);

    $this->actingAs($conductor, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/pedidos')
        ->assertForbidden();
});

it('allows a Despachador to list pedidos', function () {
    $tenant = pedidoTenant();
    $despachador = pedidoUsuario($tenant, ['email' => 'd@cafeluna.com', 'rol' => 'Despachador']);

    $this->actingAs($despachador, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/pedidos')
        ->assertOk();
});

it('allows an AdminCliente to create a pedido when the tenant does not use despachadores', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos())
        ->assertCreated();
});

it('rejects creating a pedido for a Despachador role when the tenant does not use despachadores', function () {
    $tenant = pedidoTenant();
    $despachador = pedidoUsuario($tenant, ['email' => 'd@cafeluna.com', 'rol' => 'Despachador']);

    $this->actingAs($despachador, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos())
        ->assertForbidden();
});

it('allows a Despachador to create a pedido when the tenant uses despachadores', function () {
    $tenant = pedidoTenant();
    pedidoHabilitarDespachadores($tenant);
    $despachador = pedidoUsuario($tenant, ['email' => 'd@cafeluna.com', 'rol' => 'Despachador']);

    $this->actingAs($despachador, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos())
        ->assertCreated();
});

it('rejects creating a pedido for an AdminCliente role when the tenant uses despachadores', function () {
    $tenant = pedidoTenant();
    pedidoHabilitarDespachadores($tenant);
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos())
        ->assertForbidden();
});

it('rejects creating a pedido without required fields', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'nombre_solicitante', 'telefono_solicitante', 'direccion_recogida', 'direccion_entrega',
            'modalidad_pago',
        ]);
});

it('rejects creating a pedido with a fixed horario but no fecha_servicio', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos([
            'lo_antes_posible' => false,
            'fecha_servicio' => null,
            'hora_desde' => '09:00',
            'hora_hasta' => '11:00',
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['fecha_servicio']);
});

it('rejects creating a pedido with a fixed horario but no hora_desde/hora_hasta', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos(['lo_antes_posible' => false]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['hora_desde']);
});

it('creates a pedido without fecha_servicio when lo_antes_posible is true, defaulting to today', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $response = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos(['fecha_servicio' => null]))
        ->assertCreated();

    expect($response->json('fecha_servicio'))->toBe(now()->toDateString());
});

it('rejects creating a pedido without importe_envio', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos(['importe_envio' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['importe_envio']);
});

// spec 006 (2026-12-14): qué se envía es obligatorio al crear.
it('rejects creating a pedido without a valid descripcion_paquete', function (?string $descripcion) {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos(['descripcion_paquete' => $descripcion]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['descripcion_paquete']);
})->with([null, '', str_repeat('a', 151)]);

it('saves descripcion_paquete trimmed and returns it', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos(['descripcion_paquete' => '  Un pastel  ']))
        ->assertCreated()
        ->assertJsonPath('descripcion_paquete', 'Un pastel');
});

it('rejects an importe_envio that is not rounded to a multiple of 5 (spec 006)', function (float|int $importe) {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos(['importe_envio' => $importe]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['importe_envio']);
})->with([
    'con centavos' => [68.80],
    'entero que no es múltiplo de 5' => [67],
    'por debajo del mínimo' => [0],
]);

it('accepts an importe_envio rounded to a multiple of 5', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $response = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos(['importe_envio' => 70]))
        ->assertCreated();

    expect((float) $response->json('importe_envio'))->toBe(70.0);
});

it('forces importe_cobro to zero when modalidad_pago does not involve producto', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $response = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos([
            'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO',
            'importe_cobro' => 500,
        ]))
        ->assertCreated();

    expect((float) $response->json('importe_cobro'))->toBe(0.0);
});

it('keeps importe_cobro when modalidad_pago is RECEPTOR_PAGA_ENVIO_PRODUCTOS', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $response = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos([
            'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO_PRODUCTOS',
            'importe_cobro' => 500,
        ]))
        ->assertCreated();

    expect((float) $response->json('importe_cobro'))->toBe(500.0);
});

it('does not let the Panel create REMITENTE_PAGA_ENVIO_PRODUCTOS but keeps it when editing such a pedido (spec 048, A-06)', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos([
            'modalidad_pago' => 'REMITENTE_PAGA_ENVIO_PRODUCTOS',
            'importe_cobro' => 250,
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('modalidad_pago');

    $creado = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos([
            'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO_PRODUCTOS',
            'importe_cobro' => 250,
        ]))
        ->assertCreated()
        ->json();

    tenancy()->initialize($tenant);
    Pedido::whereKey($creado['id_pedido'])->update(['modalidad_pago' => 'REMITENTE_PAGA_ENVIO_PRODUCTOS']);
    tenancy()->end();

    $response = $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/pedidos/{$creado['id_pedido']}", pedidoDatosValidos([
            'modalidad_pago' => 'REMITENTE_PAGA_ENVIO_PRODUCTOS',
            'importe_cobro' => 300,
        ]))
        ->assertOk();

    expect($response->json('modalidad_pago'))->toBe('REMITENTE_PAGA_ENVIO_PRODUCTOS')
        ->and((float) $response->json('importe_cobro'))->toBe(300.0);
});

it('allows a Despachador to read clientes and configuracion, but not manage them', function () {
    $tenant = pedidoTenant();
    $despachador = pedidoUsuario($tenant, ['email' => 'd@cafeluna.com', 'rol' => 'Despachador']);

    $this->actingAs($despachador, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/clientes')
        ->assertOk();

    $this->actingAs($despachador, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/configuracion')
        ->assertOk();

    $this->actingAs($despachador, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/clientes', ['nombre' => 'Cliente nuevo'])
        ->assertForbidden();

    $this->actingAs($despachador, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', ['tarifa_banderazo' => 10])
        ->assertForbidden();
});

// spec tenant/024: un pedido "lo antes posible" nace PENDIENTE y sale de la misma petición ya
// PUBLICADO. Los agendados sí se quedan PENDIENTE (ver PublicacionPedidoTest).
it('creates a pedido with an autogenerated numero_pedido, PUBLICADO estado, and logs it', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $response = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos())
        ->assertCreated()
        ->assertJsonPath('estado', 'PUBLICADO');

    expect($response->json('numero_pedido'))->toStartWith('PED-');

    tenancy()->initialize($tenant);
    expect(Auditoria::where('tabla_afectada', 'pedidos')->where('accion', 'ALTA')->exists())->toBeTrue();
    tenancy()->end();
});

it('updates a pedido and logs it', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $creado = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos())
        ->json();

    $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/pedidos/{$creado['id_pedido']}", pedidoDatosValidos(['nombre_solicitante' => 'Mario Actualizado']))
        ->assertOk()
        ->assertJsonPath('nombre_solicitante', 'Mario Actualizado');

    tenancy()->initialize($tenant);
    expect(Auditoria::where('tabla_afectada', 'pedidos')->where('accion', 'EDICION')->exists())->toBeTrue();
    tenancy()->end();
});

it('rejects updating a pedido that is already in a final estado', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    tenancy()->initialize($tenant);
    $pedido = Pedido::create([...pedidoDatosValidos(), 'numero_pedido' => 'PED-000001', 'estado' => 'CANCELADO']);
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/pedidos/{$pedido->id_pedido}", pedidoDatosValidos())
        ->assertUnprocessable();
});

it('advances a pedido through a valid transition and stamps the matching fecha', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    // Agendado a propósito: es el único que sigue naciendo PENDIENTE (spec tenant/024), y por
    // tanto el único sobre el que se puede probar la transición manual a PUBLICADO.
    $creado = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos([
            'lo_antes_posible' => false,
            'hora_desde' => '10:00',
            'hora_hasta' => '11:00',
        ]))
        ->assertJsonPath('estado', 'PENDIENTE')
        ->json();

    $response = $this->actingAs($admin, 'usuario')
        ->patchJson("/api/v1/t/cafe-luna/pedidos/{$creado['id_pedido']}/estado", ['estado' => 'PUBLICADO'])
        ->assertOk()
        ->assertJsonPath('estado', 'PUBLICADO');

    expect($response->json('fecha_publicacion'))->not->toBeNull();

    tenancy()->initialize($tenant);
    expect(Auditoria::where('tabla_afectada', 'pedidos')->where('accion', 'CAMBIO_ESTADO')->exists())->toBeTrue();
    tenancy()->end();
});

it('rejects an invalid estado transition', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $creado = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos())
        ->json();

    $this->actingAs($admin, 'usuario')
        ->patchJson("/api/v1/t/cafe-luna/pedidos/{$creado['id_pedido']}/estado", ['estado' => 'ENTREGADO'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['estado']);
});

it('rejects creating a pedido when the tenant has no tarifas configured', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant, [], configurarTarifas: false);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['importe_envio']);
});

it('rejects creating a pedido when only one tarifa is configured', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant, [], configurarTarifas: false);

    tenancy()->initialize($tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, '10');
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['importe_envio']);
});

it('rejects creating a pedido when km_incluidos_banderazo is not configured', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant, [], configurarTarifas: false);

    tenancy()->initialize($tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, '10');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_ADICIONAL, '5');
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['importe_envio']);
});

it('allows creating a pedido when banderazo and km adicional are explicitly zero but km_incluidos_banderazo is set', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant, [], configurarTarifas: false);

    tenancy()->initialize($tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, '0');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_INCLUIDOS, '5');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_ADICIONAL, '0');
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos())
        ->assertCreated();
});

it('cancels a pedido and stamps fecha_cancelacion', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $creado = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos())
        ->json();

    $response = $this->actingAs($admin, 'usuario')
        ->patchJson("/api/v1/t/cafe-luna/pedidos/{$creado['id_pedido']}/estado", ['estado' => 'CANCELADO'])
        ->assertOk()
        ->assertJsonPath('estado', 'CANCELADO');

    expect($response->json('fecha_cancelacion'))->not->toBeNull();
});

// spec tenant/006 (versión 2026-12-17) y 045, RN-17 bis: la ventana "Nuevo envío" calcula en el
// servidor (ruta por calles, zona y tarifa del momento) y agenda con el precio sellado.

/** Tarifas de la flotilla de pedidoUsuario() (10 + km sobre 5 × 5) con nocturna de 22:00 a 06:00. */
function pedidoEncenderNocturna(Tenant $tenant): void
{
    tenancy()->initialize($tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_ACTIVA, '1');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_DESDE, '22:00');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_HASTA, '06:00');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_BANDERAZO, '20');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_KM_ADICIONAL, '10');
    tenancy()->end();
}

/** Google contesta una ruta de 9 km y 15 minutos, con su línea. */
function pedidoFingirRuta(string $status = 'OK'): void
{
    config(['services.google_maps.key' => 'llave-de-prueba']);

    Http::fake(['maps.googleapis.com/*' => Http::response($status === 'OK' ? [
        'status' => 'OK',
        'routes' => [[
            'legs' => [['distance' => ['value' => 9000], 'duration' => ['value' => 900]]],
            'overview_polyline' => ['points' => '_p~iF~ps|U_ulLnnqC_mqNvxq`@'],
        ]],
    ] : ['status' => $status, 'routes' => []])]);
}

/** @return array<string, mixed> */
function pedidoCalculo(array $cambios = []): array
{
    return array_merge([
        'recogida' => ['lat' => 20.5235, 'lng' => -100.8157],
        'entrega' => ['lat' => 20.5400, 'lng' => -100.8000],
        'lo_antes_posible' => true,
    ], $cambios);
}

/** Los datos de `POST /pedidos` que corresponden a `pedidoCalculo()`, con el sello que devolvió. */
function pedidoDatosDelCalculo(string $sello, array $cambios = []): array
{
    return pedidoDatosValidos(array_merge([
        'latitud_recogida' => 20.5235,
        'longitud_recogida' => -100.8157,
        'latitud_entrega' => 20.5400,
        'longitud_entrega' => -100.8000,
        'sello' => $sello,
    ], $cambios));
}

it('calculates the envío on the server with the route line and a seal (NE-04, NE-06)', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoFingirRuta();

    // Día: 10 + (9 − 5) × 5 = 30.
    $respuesta = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo())
        ->assertOk()
        ->assertJson(['distancia_km' => 9, 'minutos' => 15, 'importe_envio' => 30, 'tarifa_nocturna' => false]);

    expect($respuesta->json('trazo'))->toHaveCount(3)
        ->and($respuesta->json('sello'))->toBeString();
});

it('calculates with the tarifa of the moment of the envío', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoEncenderNocturna($tenant);
    pedidoFingirRuta();
    $this->travelTo(now()->setTimezone(config('app.timezone_operacion'))->setTime(23, 0));

    // Noche: 20 + (9 − 5) × 10 = 60.
    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo())
        ->assertOk()
        ->assertJson(['importe_envio' => 60, 'tarifa_nocturna' => true]);

    // Programado para mañana de 10:00 a 12:00: día, 30.
    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo([
            'lo_antes_posible' => false,
            'fecha_servicio' => now()->setTimezone(config('app.timezone_operacion'))->addDay()->toDateString(),
            'hora_desde' => '10:00',
            'hora_hasta' => '12:00',
        ]))
        ->assertOk()
        ->assertJson(['importe_envio' => 30, 'tarifa_nocturna' => false]);
});

it('rejects calculating a point outside the service zone and says which one (NE-05)', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoFingirRuta();

    tenancy()->initialize($tenant);
    ZonaServicio::create(['nombre' => 'Centro', 'estado' => 'Activo', 'poligono' => [
        ['lat' => 20.53, 'lng' => -100.82],
        ['lat' => 20.53, 'lng' => -100.81],
        ['lat' => 20.52, 'lng' => -100.81],
        ['lat' => 20.52, 'lng' => -100.82],
    ]]);
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo())
        ->assertUnprocessable()
        ->assertJson([
            'motivo' => 'FUERA_DE_ZONA',
            'punto' => 'entrega',
            'message' => 'La entrega está fuera de la zona de servicio.',
        ]);
});

it('does not calculate without a street route', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoFingirRuta('ZERO_RESULTS');

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo())
        ->assertUnprocessable()
        ->assertJsonPath('motivo', 'SIN_RUTA');
});

it('rejects a programado that starts in less than 15 minutes (NE-09)', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoFingirRuta();
    $this->travelTo(now()->setTimezone(config('app.timezone_operacion'))->setTime(12, 0));

    $horario = [
        'lo_antes_posible' => false,
        'fecha_servicio' => now()->setTimezone(config('app.timezone_operacion'))->toDateString(),
        'hora_desde' => '12:10',
        'hora_hasta' => '13:00',
    ];

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo($horario))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['hora_desde']);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos($horario))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['hora_desde']);
});

it('creates the pedido with the sealed price, distance and minutes, not the ones sent', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoFingirRuta();

    $sello = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo())
        ->json('sello');

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosDelCalculo($sello, ['importe_envio' => 500]))
        ->assertCreated()
        ->assertJsonPath('importe_envio', '30.00');

    tenancy()->initialize($tenant);
    $pedido = Pedido::first();
    expect((float) $pedido->distancia_ruta_km)->toBe(9.0)
        ->and($pedido->minutos_estimados)->toBe(15)
        ->and($pedido->tarifa_nocturna)->toBeFalse();
    tenancy()->end();
});

it('rejects a pedido without seal, with an altered or expired seal, or with other points', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoFingirRuta();

    $sello = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo())
        ->json('sello');

    $sinSello = pedidoDatosDelCalculo($sello);
    unset($sinSello['sello']);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', $sinSello)
        ->assertUnprocessable()
        ->assertJsonPath('errors.sello.0', 'Actualiza la página para usar el nuevo formulario.');

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosDelCalculo($sello.'x'))
        ->assertUnprocessable()
        ->assertJsonPath('errors.sello.0', 'Vuelve a calcular el envío.');

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosDelCalculo($sello, ['latitud_entrega' => 20.60]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.sello.0', 'Cambiaste la ruta o el horario. Vuelve a calcular el envío.');

    $this->travel(11)->minutes();

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosDelCalculo($sello))
        ->assertUnprocessable()
        ->assertJsonPath('errors.sello.0', 'El cálculo venció. Vuelve a calcular el envío.');

    tenancy()->initialize($tenant);
    expect(Pedido::count())->toBe(0);
    tenancy()->end();
});

it('rejects a seal from another fleet', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos([
            'sello' => selloCalculoPanel(conSelloPanel(['lo_antes_posible' => true, 'sello' => null]), 'otra-flotilla'),
        ]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.sello.0', 'Vuelve a calcular el envío.');
});

it('saves the tarifa nocturna mark on a pedido calculated at night', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoEncenderNocturna($tenant);
    pedidoFingirRuta();
    $this->travelTo(now()->setTimezone(config('app.timezone_operacion'))->setTime(23, 0));

    $sello = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo())
        ->json('sello');

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosDelCalculo($sello, ['importe_envio' => 60]))
        ->assertCreated()
        ->assertJsonPath('tarifa_nocturna', true)
        ->assertJsonPath('importe_envio', '60.00');
});

it('keeps the sealed price 5 minutes and then asks to recalculate if the tarifa changed', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoEncenderNocturna($tenant);
    pedidoFingirRuta();
    $this->travelTo(now()->setTimezone(config('app.timezone_operacion'))->setTime(21, 57));

    // Calculado de día (30) a las 21:57.
    $sello = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo())
        ->assertJsonPath('importe_envio', 30)
        ->json('sello');

    // 22:03: pasaron 6 minutos y ya es de noche.
    $this->travel(6)->minutes();

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosDelCalculo($sello, ['importe_envio' => 30]))
        ->assertUnprocessable()
        ->assertJson(['importe_envio' => 60, 'tarifa_nocturna' => true]);

    tenancy()->initialize($tenant);
    expect(Pedido::count())->toBe(0);
    tenancy()->end();
});

it('keeps the sealed day price within 5 minutes even if the night already started', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoEncenderNocturna($tenant);
    pedidoFingirRuta();
    $this->travelTo(now()->setTimezone(config('app.timezone_operacion'))->setTime(21, 58));

    $sello = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo())
        ->json('sello');

    $this->travel(3)->minutes();

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosDelCalculo($sello, ['importe_envio' => 30]))
        ->assertCreated()
        ->assertJsonPath('importe_envio', '30.00')
        ->assertJsonPath('tarifa_nocturna', false);
});

it('lists only active clientes when the buscador asks for them (NE-10)', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    tenancy()->initialize($tenant);
    Cliente::create(['nombre' => 'Ana Activa', 'telefono' => '4611111111', 'estado' => 'Activo']);
    Cliente::create(['nombre' => 'Ana Inactiva', 'telefono' => '4612222222', 'estado' => 'Inactivo']);
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/clientes?search=Ana&estado=Activo')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.nombre', 'Ana Activa');
});

// spec tenant/006, NE-11: el teléfono de quien recibe, 10 dígitos al crear.

it('rejects creating a pedido whose receiver phone does not have 10 digits', function (string $telefono) {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos(['telefono_solicitante' => $telefono]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.telefono_solicitante.0', 'El teléfono de quien recibe debe tener 10 dígitos.');

    tenancy()->initialize($tenant);
    expect(Pedido::count())->toBe(0);
    tenancy()->end();
})->with(['corto' => '461123456', 'largo' => '46112345678', 'letras' => 'sin número']);

it('saves the receiver phone as 10 digits however it was written', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos(['telefono_solicitante' => '+52 (461) 123-4567']))
        ->assertCreated()
        ->assertJsonPath('telefono_solicitante', '4611234567');
});

it('still lets an old pedido with a badly written receiver phone be edited', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);

    tenancy()->initialize($tenant);
    $pedido = Pedido::create([
        'numero_pedido' => 'PED-000900',
        'nombre_solicitante' => 'Mario Sánchez',
        'telefono_solicitante' => '12345',
        'direccion_recogida' => 'Av. Reforma 100',
        'direccion_entrega' => 'Av. Insurgentes 200',
        'fecha_servicio' => now()->addDay()->toDateString(),
        'lo_antes_posible' => true,
        'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO',
        'importe_envio' => 80,
        'importe_cobro' => 0,
        'estado' => 'PENDIENTE',
    ]);
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/pedidos/{$pedido->id_pedido}", [
            'nombre_solicitante' => 'Mario S.',
            'telefono_solicitante' => '12345',
            'direccion_recogida' => 'Av. Reforma 100',
            'direccion_entrega' => 'Av. Insurgentes 200',
            'lo_antes_posible' => true,
            'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO',
            'importe_envio' => 80,
        ])
        ->assertOk()
        ->assertJsonPath('nombre_solicitante', 'Mario S.');
});

/*
| spec tenant/006 (versión 2026-12-20): programar solo hoy o mañana, de 15 en 15, al menos 15 minutos
| después, dentro del horario de atención y con la ventana de la flotilla.
*/

function pedidoHorario(Tenant $tenant, string $abre, string $cierra): void
{
    tenancy()->initialize($tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::HORARIO_ATENCION, json_encode(array_fill_keys(range(1, 7), [$abre, $cierra])));
    tenancy()->end();
}

function pedidoProgramado(string $hora, string $dia = 'hoy'): array
{
    $local = now()->setTimezone(config('app.timezone_operacion'));

    return [
        'lo_antes_posible' => false,
        'fecha_servicio' => match ($dia) {
            'hoy' => $local->toDateString(),
            'manana' => $local->copy()->addDay()->toDateString(),
            default => $local->copy()->addDays(2)->toDateString(),
        },
        'hora_desde' => $hora,
    ];
}

it('lists the hours of today and tomorrow inside the horario, from 15 minutes after now', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoHorario($tenant, '08:00', '20:00');
    $this->travelTo(now()->setTimezone(config('app.timezone_operacion'))->setTime(12, 7));

    $respuesta = $this->actingAs($admin, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/pedidos/horas-programables')
        ->assertOk()
        ->assertJson(['anticipacion_min' => 15, 'ventana_min' => 60, 'abierto_ahora' => true]);

    $hoy = collect($respuesta->json('dias.0.horas'))->pluck('hora');
    $manana = collect($respuesta->json('dias.1.horas'))->pluck('hora');

    expect($respuesta->json('dias.0.clave'))->toBe('hoy')
        ->and($hoy->first())->toBe('12:30')
        ->and($hoy->last())->toBe('19:45')
        ->and($manana->first())->toBe('08:00')
        ->and($manana->count())->toBe(48)
        ->and($respuesta->json('ahora_ms'))->toBe(now()->getTimestampMs());
});

it('creates a programado with the end hour of the fleet window, without asking for it', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoFingirRuta();
    $this->travelTo(now()->setTimezone(config('app.timezone_operacion'))->setTime(12, 0));

    $sello = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo(pedidoProgramado('12:15')))
        ->assertOk()
        ->json('sello');

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosDelCalculo($sello, pedidoProgramado('12:15')))
        ->assertCreated()
        ->assertJsonPath('hora_desde', '12:15')
        ->assertJsonPath('hora_hasta', '13:15');
});

it('does not program the day after tomorrow, minutes off the quarter or outside the horario', function (string $hora, string $dia, string $campo) {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoFingirRuta();
    pedidoHorario($tenant, '08:00', '20:00');
    $this->travelTo(now()->setTimezone(config('app.timezone_operacion'))->setTime(12, 0));

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo(pedidoProgramado($hora, $dia)))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$campo]);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos(pedidoProgramado($hora, $dia)))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$campo]);
})->with([
    'pasado mañana' => ['10:00', 'pasado', 'fecha_servicio'],
    'a las 13:10' => ['13:10', 'hoy', 'hora_desde'],
    'después de cerrar' => ['20:15', 'hoy', 'hora_desde'],
    'antes de abrir mañana' => ['07:45', 'manana', 'hora_desde'],
]);

it('does not take a lo antes posible outside the horario', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoFingirRuta();
    pedidoHorario($tenant, '08:00', '20:00');
    $this->travelTo(now()->setTimezone(config('app.timezone_operacion'))->setTime(21, 0));

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/calcular', pedidoCalculo())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lo_antes_posible']);
});
