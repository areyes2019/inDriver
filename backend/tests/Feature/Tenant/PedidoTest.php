<?php

use App\Models\Tenant;
use App\Models\Tenant\Auditoria;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\Usuario;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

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
    return array_merge([
        'nombre_solicitante' => 'Mario Sánchez',
        'descripcion_paquete' => 'Un pastel',
        'telefono_solicitante' => '5511223344',
        'direccion_recogida' => 'Av. Reforma 100',
        'direccion_entrega' => 'Av. Insurgentes 200',
        'fecha_servicio' => now()->addDay()->toDateString(),
        'lo_antes_posible' => true,
        'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO',
        'importe_envio' => 80,
    ], $overrides);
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

// spec tenant/045, RN-17: el Panel pide el precio al servidor, que también lo recalcula al guardar.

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

it('quotes the Panel price with the tarifa of the moment of the envío', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoEncenderNocturna($tenant);
    $this->travelTo(now()->setTimezone(config('app.timezone_operacion'))->setTime(23, 0));

    // Noche: 20 + (9 − 5) × 10 = 60.
    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/cotizar', ['distancia_km' => 9, 'lo_antes_posible' => true])
        ->assertOk()
        ->assertJson(['importe_envio' => 60, 'tarifa_nocturna' => true]);

    // Programado para mañana a las 10:00: día, 10 + 4 × 5 = 30.
    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos/cotizar', [
            'distancia_km' => 9,
            'lo_antes_posible' => false,
            'fecha_servicio' => now()->addDay()->toDateString(),
            'hora_desde' => '10:00',
        ])
        ->assertOk()
        ->assertJson(['importe_envio' => 30, 'tarifa_nocturna' => false]);
});

it('saves the tarifa nocturna mark on a pedido created at night', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoEncenderNocturna($tenant);
    $this->travelTo(now()->setTimezone(config('app.timezone_operacion'))->setTime(23, 0));

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos(['importe_envio' => 60, 'distancia_km' => 9]))
        ->assertCreated()
        ->assertJsonPath('tarifa_nocturna', true);
});

it('rejects saving a Panel price that no longer matches, with the new price', function () {
    $tenant = pedidoTenant();
    $admin = pedidoUsuario($tenant);
    pedidoEncenderNocturna($tenant);
    $this->travelTo(now()->setTimezone(config('app.timezone_operacion'))->setTime(22, 1));

    // El Panel mostró el precio de día (30) a las 21:59; al guardar ya es de noche.
    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/pedidos', pedidoDatosValidos(['importe_envio' => 30, 'distancia_km' => 9]))
        ->assertUnprocessable()
        ->assertJson(['importe_envio' => 60, 'tarifa_nocturna' => true]);

    tenancy()->initialize($tenant);
    expect(Pedido::count())->toBe(0);
    tenancy()->end();
});
