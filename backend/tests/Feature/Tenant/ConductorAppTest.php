<?php

use App\Events\Tenant\PedidoCanceladoParaConductor;
use App\Events\Tenant\PedidoDevuelto;
use App\Events\Tenant\PedidoDisponible;
use App\Events\Tenant\PedidoEntregado;
use App\Events\Tenant\PedidoYaTomado;
use App\Models\Tenant;
use App\Models\Tenant\Auditoria;
use App\Models\Tenant\ComisionConductor;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorEstado;
use App\Models\Tenant\ConductorPosicion;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\LiquidacionComision;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoEstado;
use App\Models\Tenant\PedidoOferta;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\Vehiculo;
use App\Models\Tenant\VentaViajeConductor;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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

function conductorAppTenant(array $overrides = []): Tenant
{
    return Tenant::create(array_merge([
        'nombre_comercial' => 'Café Luna',
        'razon_social' => 'Café Luna SA de CV',
        'slug' => 'cafe-luna',
    ], $overrides));
}

/**
 * Configura las tres tarifas (spec 015) y la modalidad Prepago con costo de viaje, porque la
 * liquidación al entregar (spec tenant/013) las necesita.
 */
function conductorAppConfigurar(Tenant $tenant): void
{
    tenancy()->initialize($tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, '10');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_INCLUIDOS, '5');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_ADICIONAL, '5');
    ConfiguracionTenant::establecer(ConfiguracionTenant::MODALIDAD, 'Prepago');
    ConfiguracionTenant::establecer(ConfiguracionTenant::COSTO_VIAJE_PREPAGO, '50');
    tenancy()->end();
}

/**
 * Crea el Usuario (rol Conductor) y su perfil Conductor. Devuelve ambos ids y la contraseña en
 * claro, para poder loguearse por HTTP como lo haría panda_express.
 *
 * @return array{usuario: Usuario, conductor: Conductor, password: string}
 */
function conductorAppCrear(Tenant $tenant, array $usuarioOverrides = [], array $conductorOverrides = []): array
{
    tenancy()->initialize($tenant);

    $password = 'Password123!';
    $usuario = Usuario::create(array_merge([
        'nombre' => 'Beto',
        'apellido_paterno' => 'Salgado',
        'email' => 'beto@cafeluna.com',
        'password' => bcrypt($password),
        'rol' => 'Conductor',
        'estado' => 'Activo',
    ], $usuarioOverrides));

    $conductor = Conductor::create(array_merge([
        'id_usuario' => $usuario->id_usuario,
        'numero_licencia' => 'LIC-'.$usuario->id_usuario,
        'estado' => 'ACTIVO',
        'disponibilidad' => 'DISPONIBLE',
    ], $conductorOverrides));

    tenancy()->end();

    return ['usuario' => $usuario, 'conductor' => $conductor, 'password' => $password];
}

/**
 * Login real contra /conductor/login, igual que panda_express — devuelve el token Bearer.
 */
function conductorAppToken(string $email, string $password): string
{
    $response = test()->postJson('/api/v1/t/cafe-luna/conductor/login', [
        'email' => $email,
        'password' => $password,
    ])->assertOk();

    return $response->json('token');
}

/**
 * Acredita 1 viaje prepagado al conductor (spec tenant/019, RN-02): desde SPEC-019, ponerse ONLINE
 * exige saldo disponible, así que las pruebas de conexión ya no arrancan de un saldo en cero.
 */
function conductorAppAcreditarViaje(Tenant $tenant, Conductor $conductor, Usuario $usuario): void
{
    tenancy()->initialize($tenant);
    VentaViajeConductor::create([
        'id_conductor' => $conductor->id_conductor,
        'cantidad_viajes' => 1,
        'monto_pagado' => 50,
        'id_usuario' => $usuario->id_usuario,
        'fecha_venta' => now(),
    ]);
    tenancy()->end();
}

function conductorAppPedidoPublicado(Tenant $tenant, array $overrides = []): Pedido
{
    tenancy()->initialize($tenant);

    $pedido = Pedido::create(array_merge([
        'numero_pedido' => 'PED-'.random_int(100000, 999999),
        'nombre_solicitante' => 'Mario Sánchez',
        'telefono_solicitante' => '5511223344',
        'direccion_recogida' => 'Av. Reforma 100',
        'latitud_recogida' => 19.4326,
        'longitud_recogida' => -99.1332,
        'direccion_entrega' => 'Av. Insurgentes 200',
        'latitud_entrega' => 19.4200,
        'longitud_entrega' => -99.1600,
        'fecha_servicio' => now()->toDateString(),
        'lo_antes_posible' => true,
        'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO',
        'importe_envio' => 80,
        'estado' => 'PUBLICADO',
        'fecha_publicacion' => now(),
    ], $overrides));

    tenancy()->end();

    return $pedido;
}

it('issues a token only for a usuario with rol Conductor', function () {
    $tenant = conductorAppTenant();
    ['usuario' => $admin] = conductorAppCrear($tenant, ['email' => 'admin@cafeluna.com', 'rol' => 'AdminCliente']);

    $this->postJson('/api/v1/t/cafe-luna/conductor/login', [
        'email' => 'admin@cafeluna.com',
        'password' => 'Password123!',
    ])->assertUnprocessable();
});

it('logs in a Conductor and returns a bearer token', function () {
    $tenant = conductorAppTenant();
    conductorAppCrear($tenant);

    $response = $this->postJson('/api/v1/t/cafe-luna/conductor/login', [
        'email' => 'beto@cafeluna.com',
        'password' => 'Password123!',
    ])->assertOk();

    expect($response->json('token'))->not->toBeNull();
    expect($response->json('usuario.rol'))->toBe('Conductor');
});

it('exposes the id_conductor on login and on /me so the App can filter its own events', function () {
    $tenant = conductorAppTenant();
    $datos = conductorAppCrear($tenant);

    $login = $this->postJson('/api/v1/t/cafe-luna/conductor/login', [
        'email' => 'beto@cafeluna.com',
        'password' => 'Password123!',
    ])->assertOk();

    expect($login->json('usuario.id_conductor'))->toBe($datos['conductor']->id_conductor);

    $this->withToken($login->json('token'))
        ->getJson('/api/v1/t/cafe-luna/conductor/me')
        ->assertOk()
        ->assertJsonPath('id_conductor', $datos['conductor']->id_conductor);
});

// spec tenant/036, RN-03: la app distingue "esa flotilla no existe" (404) de "credenciales
// incorrectas" (422), porque el repartidor escribe el código a mano.
it('answers 404 to a conductor login with a fleet code that does not exist', function () {
    $tenant = conductorAppTenant();
    $datos = conductorAppCrear($tenant);

    $this->postJson('/api/v1/t/no-existe/conductor/login', [
        'email' => $datos['usuario']->email,
        'password' => $datos['password'],
    ])->assertNotFound();
});

it('rejects conductor routes without a token', function () {
    conductorAppTenant();

    $this->getJson('/api/v1/t/cafe-luna/conductor/pedidos/disponibles')->assertUnauthorized();
});

it('only lists the conductor own pending, unexpired offers', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    $conOferta = conductorAppPedidoPublicado($tenant, ['numero_pedido' => 'PED-111111']);
    $ofertaExpirada = conductorAppPedidoPublicado($tenant, ['numero_pedido' => 'PED-222222']);
    conductorAppPedidoPublicado($tenant, ['numero_pedido' => 'PED-333333']); // sin oferta para este conductor

    tenancy()->initialize($tenant);
    PedidoOferta::create([
        'id_pedido' => $conOferta->id_pedido,
        'id_conductor' => $datos['conductor']->id_conductor,
        'estado' => 'PENDIENTE',
        'ofrecida_en' => now(),
        'expira_en' => now()->addSeconds(45),
    ]);
    PedidoOferta::create([
        'id_pedido' => $ofertaExpirada->id_pedido,
        'id_conductor' => $datos['conductor']->id_conductor,
        'estado' => 'PENDIENTE',
        'ofrecida_en' => now()->subSeconds(90),
        'expira_en' => now()->subSeconds(45),
    ]);
    tenancy()->end();

    $response = $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/t/cafe-luna/conductor/pedidos/disponibles')
        ->assertOk();

    expect($response->json('data'))->toHaveCount(1);
    expect($response->json('data.0.id_pedido'))->toBe($conOferta->id_pedido);
    expect($response->json('data.0.latitud_recogida'))->not->toBeNull();
    expect($response->json('data.0'))->not->toHaveKey('telefono_solicitante');
});

it('accepts an available pedido, assigns the vehicle, and broadcasts pedido.tomado', function () {
    Event::fake([PedidoYaTomado::class]);

    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');
    $pedido = conductorAppPedidoPublicado($tenant);

    tenancy()->initialize($tenant);
    $vehiculo = Vehiculo::create([
        'id_conductor' => $datos['conductor']->id_conductor,
        'placa' => 'ABC-123',
        'marca' => 'Nissan',
    ]);
    tenancy()->end();

    $response = $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/aceptar")
        ->assertOk();

    expect($response->json('estado'))->toBe('TOMADO');
    expect($response->json('id_vehiculo'))->toBe($vehiculo->id_vehiculo);

    Event::assertDispatched(PedidoYaTomado::class, fn ($event) => $event->idPedido === $pedido->id_pedido);
});

it('rejects accepting a pedido that another conductor already took', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    conductorAppCrear($tenant);
    $otro = conductorAppCrear($tenant, ['email' => 'otro@cafeluna.com']);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');
    $pedido = conductorAppPedidoPublicado($tenant, ['estado' => 'TOMADO', 'id_conductor' => $otro['conductor']->id_conductor]);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/aceptar")
        ->assertUnprocessable();
});

it('rejects accepting a second pedido while one is already active', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    conductorAppPedidoPublicado($tenant, ['id_conductor' => $datos['conductor']->id_conductor, 'estado' => 'TOMADO']);
    $segundo = conductorAppPedidoPublicado($tenant, ['numero_pedido' => 'PED-222222']);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$segundo->id_pedido}/aceptar")
        ->assertUnprocessable();
});

it('advances a pedido through the conductor transitions and liquidates prepago on ENTREGADO', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    tenancy()->initialize($tenant);
    VentaViajeConductor::create([
        'id_conductor' => $datos['conductor']->id_conductor,
        'cantidad_viajes' => 1,
        'monto_pagado' => 50,
        'id_usuario' => $datos['usuario']->id_usuario,
        'fecha_venta' => now(),
    ]);
    tenancy()->end();

    $pedido = conductorAppPedidoPublicado($tenant);
    tenancy()->initialize($tenant);
    $pedido->update(['id_conductor' => $datos['conductor']->id_conductor, 'estado' => 'TOMADO']);
    tenancy()->end();

    foreach (['ARRIBADO', 'EN_CAMINO', 'ARRIBADO_A_ENTREGA', 'ENTREGADO'] as $siguiente) {
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", ['estado' => $siguiente])
            ->assertOk()
            ->assertJsonPath('estado', $siguiente);
    }

    tenancy()->initialize($tenant);
    expect($pedido->fresh()->prepago_descontado)->toBeTrue();
    tenancy()->end();
});

it('broadcasts pedido.entregado when a pedido reaches ENTREGADO', function () {
    Event::fake([PedidoEntregado::class]);

    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    $pedido = conductorAppPedidoPublicado($tenant);
    tenancy()->initialize($tenant);
    $pedido->update([
        'id_conductor' => $datos['conductor']->id_conductor,
        'estado' => 'ARRIBADO_A_ENTREGA',
    ]);
    tenancy()->end();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", ['estado' => 'ENTREGADO'])
        ->assertOk();

    Event::assertDispatched(
        PedidoEntregado::class,
        fn (PedidoEntregado $evento) => $evento->idPedido === $pedido->id_pedido
            && $evento->tenantSlug === 'cafe-luna',
    );
});

it('rejects a conductor moving a pedido to the retired RECHAZADO state', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    $pedido = conductorAppPedidoPublicado($tenant);
    tenancy()->initialize($tenant);
    $pedido->update(['id_conductor' => $datos['conductor']->id_conductor, 'estado' => 'TOMADO']);
    tenancy()->end();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", ['estado' => 'RECHAZADO'])
        ->assertUnprocessable();
});

it("rejects a conductor changing another conductor's pedido", function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    conductorAppCrear($tenant);
    $otro = conductorAppCrear($tenant, ['email' => 'otro@cafeluna.com']);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    $pedido = conductorAppPedidoPublicado($tenant, ['estado' => 'TOMADO', 'id_conductor' => $otro['conductor']->id_conductor]);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", ['estado' => 'ARRIBADO'])
        ->assertForbidden();
});

it('answers a repeated accept from the same conductor without accepting it twice (spec tenant/041, RN-36)', function () {
    Event::fake([PedidoYaTomado::class]);

    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');
    $pedido = conductorAppPedidoPublicado($tenant);

    foreach ([1, 2] as $intento) {
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/aceptar")
            ->assertOk()
            ->assertJsonPath('estado', 'TOMADO');
    }

    Event::assertDispatchedTimes(PedidoYaTomado::class, 1);

    tenancy()->initialize($tenant);
    expect(Auditoria::where('descripcion', 'like', 'El conductor aceptó%')->count())->toBe(1);
    tenancy()->end();
});

it('answers a repeated state change from the same conductor without repeating its effects (spec tenant/041, RN-32)', function () {
    Event::fake([PedidoEntregado::class]);

    ['tenant' => $tenant, 'pedido' => $pedido, 'token' => $token] = conductorAppPedidoEn('ARRIBADO_A_ENTREGA');

    foreach ([1, 2] as $intento) {
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", ['estado' => 'ENTREGADO'])
            ->assertOk()
            ->assertJsonPath('estado', 'ENTREGADO');
    }

    Event::assertDispatchedTimes(PedidoEntregado::class, 1);

    tenancy()->initialize($tenant);
    expect(PedidoEstado::count())->toBe(1)
        ->and(Auditoria::where('descripcion', 'like', 'Cambio de estado%')->count())->toBe(1);
    tenancy()->end();
});

it('rejects repeating a state change once the retry window is over (spec tenant/041, RN-32)', function () {
    ['pedido' => $pedido, 'token' => $token] = conductorAppPedidoEn('TOMADO');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", ['estado' => 'ARRIBADO'])
        ->assertOk();

    $this->travel(11)->minutes();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", ['estado' => 'ARRIBADO'])
        ->assertUnprocessable();
});

it('rejects the current state when this conductor did not set it (spec tenant/041, RN-32)', function () {
    ['pedido' => $pedido, 'token' => $token] = conductorAppPedidoEn('ARRIBADO');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", ['estado' => 'ARRIBADO'])
        ->assertUnprocessable();
});

it('lets only the first of ENTREGADO and EN_REGRESO through (spec tenant/041, RN-30)', function () {
    ['tenant' => $tenant, 'pedido' => $pedido, 'token' => $token] = conductorAppPedidoEn('ARRIBADO_A_ENTREGA');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", ['estado' => 'ENTREGADO'])
        ->assertOk();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", ['estado' => 'EN_REGRESO'])
        ->assertUnprocessable();

    tenancy()->initialize($tenant);
    expect($pedido->fresh()->estado)->toBe('ENTREGADO')
        ->and(PedidoEstado::count())->toBe(1);
    tenancy()->end();
});

/**
 * Conductor con sesión y un pedido suyo en `$estado`, para las pruebas de la bitácora de estados
 * (spec tenant/039).
 *
 * @return array{tenant: Tenant, pedido: Pedido, token: string, usuario: Usuario}
 */
function conductorAppPedidoEn(string $estado): array
{
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    $pedido = conductorAppPedidoPublicado($tenant);
    tenancy()->initialize($tenant);
    $pedido->update(['id_conductor' => $datos['conductor']->id_conductor, 'estado' => $estado]);
    tenancy()->end();

    return ['tenant' => $tenant, 'pedido' => $pedido, 'token' => $token, 'usuario' => $datos['usuario']];
}

it('logs a state change without location when the App sends only the estado (spec tenant/039, RN-13)', function () {
    ['tenant' => $tenant, 'pedido' => $pedido, 'token' => $token, 'usuario' => $usuario] = conductorAppPedidoEn('TOMADO');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", ['estado' => 'ARRIBADO'])
        ->assertOk()
        ->assertJsonPath('estado', 'ARRIBADO');

    tenancy()->initialize($tenant);
    $fila = PedidoEstado::sole();
    expect($fila->id_pedido)->toBe($pedido->id_pedido)
        ->and($fila->id_usuario)->toBe($usuario->id_usuario)
        ->and($fila->estado_anterior)->toBe('TOMADO')
        ->and($fila->estado_nuevo)->toBe('ARRIBADO')
        ->and($fila->origen)->toBe('CONDUCTOR')
        ->and($fila->motivo)->toBeNull()
        ->and($fila->latitud)->toBeNull()
        ->and($fila->longitud)->toBeNull()
        ->and($fila->distancia_metros)->toBeNull();
    tenancy()->end();
});

it('logs where the conductor was and how far from the point when marking an arrival (spec tenant/039, D4)', function () {
    ['tenant' => $tenant, 'pedido' => $pedido, 'token' => $token] = conductorAppPedidoEn('EN_CAMINO');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", [
            'estado' => 'ARRIBADO_A_ENTREGA',
            'latitud' => 20.5314,
            'longitud' => -100.8381,
            'distancia_metros' => 91,
            'forma_llegada' => 'BOTON',
        ])
        ->assertOk()
        ->assertJsonPath('estado', 'ARRIBADO_A_ENTREGA');

    tenancy()->initialize($tenant);
    $fila = PedidoEstado::sole();
    expect($fila->estado_anterior)->toBe('EN_CAMINO')
        ->and($fila->estado_nuevo)->toBe('ARRIBADO_A_ENTREGA')
        ->and($fila->motivo)->toBe('BOTON')
        ->and($fila->latitud)->toBe('20.5314000')
        ->and($fila->longitud)->toBe('-100.8381000')
        ->and($fila->distancia_metros)->toBe(91);
    tenancy()->end();
});

it('does not reject an arrival marked far from the point (spec tenant/039, RN-14)', function () {
    ['tenant' => $tenant, 'pedido' => $pedido, 'token' => $token] = conductorAppPedidoEn('TOMADO');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", [
            'estado' => 'ARRIBADO',
            'latitud' => 20.5,
            'longitud' => -100.8,
            'distancia_metros' => 5000,
            'forma_llegada' => 'BOTON',
        ])
        ->assertOk();

    tenancy()->initialize($tenant);
    expect(PedidoEstado::sole()->distancia_metros)->toBe(5000);
    tenancy()->end();
});

it('rejects invalid arrival data without changing the pedido (spec tenant/039, D4)', function (array $extra, string $campo) {
    ['tenant' => $tenant, 'pedido' => $pedido, 'token' => $token] = conductorAppPedidoEn('TOMADO');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/estado", ['estado' => 'ARRIBADO', ...$extra])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($campo);

    tenancy()->initialize($tenant);
    expect($pedido->fresh()->estado)->toBe('TOMADO')
        ->and(PedidoEstado::count())->toBe(0);
    tenancy()->end();
})->with([
    'latitud sin longitud' => [['latitud' => 20.5], 'longitud'],
    'longitud sin latitud' => [['longitud' => -100.8], 'latitud'],
    'latitud fuera de rango' => [['latitud' => 91, 'longitud' => -100.8], 'latitud'],
    'longitud fuera de rango' => [['latitud' => 20.5, 'longitud' => -181], 'longitud'],
    'distancia negativa' => [['distancia_metros' => -1], 'distancia_metros'],
    'forma de llegada desconocida' => [['forma_llegada' => 'SATELITE'], 'forma_llegada'],
]);

it('lets every App version through while the minimum version is 0 (spec tenant/039, RN-18)', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    conductorAppCrear($tenant);

    $this->postJson('/api/v1/t/cafe-luna/conductor/login', ['email' => 'beto@cafeluna.com', 'password' => 'Password123!'])
        ->assertOk();
});

it('asks an older App to update with a 426 on login and on its operative routes (spec tenant/039, D8)', function (array $encabezados) {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    config(['app.conductor_version_minima' => 6]);

    $this->withHeaders($encabezados)
        ->postJson('/api/v1/t/cafe-luna/conductor/login', ['email' => 'beto@cafeluna.com', 'password' => 'Password123!'])
        ->assertStatus(426)
        ->assertJsonPath('actualizar', true);

    $this->withHeaders([...$encabezados, 'Authorization' => "Bearer {$token}"])
        ->getJson('/api/v1/t/cafe-luna/conductor/pedidos/activo')
        ->assertStatus(426);

    $this->withHeaders([...$encabezados, 'Authorization' => "Bearer {$token}"])
        ->getJson('/api/v1/t/cafe-luna/conductor/me')
        ->assertStatus(426);
})->with([
    'versión 5' => [['X-App-Version' => '5']],
    'sin encabezado (App anterior a la 1.4)' => [[]],
]);

it('lets an App at the minimum version through (spec tenant/039, D8)', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    config(['app.conductor_version_minima' => 6]);

    $this->withHeaders(['X-App-Version' => '6', 'Authorization' => "Bearer {$token}"])
        ->getJson('/api/v1/t/cafe-luna/conductor/pedidos/activo')
        ->assertOk();
});

it('returns the active pedido to PUBLICADO and broadcasts pedido.devuelto when the conductor cancels', function () {
    Event::fake([PedidoDevuelto::class, PedidoCanceladoParaConductor::class]);

    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    $pedido = conductorAppPedidoPublicado($tenant);
    tenancy()->initialize($tenant);
    $pedido->update(['id_conductor' => $datos['conductor']->id_conductor, 'estado' => 'TOMADO']);
    tenancy()->end();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson("/api/v1/t/cafe-luna/conductor/pedidos/{$pedido->id_pedido}/cancelar")
        ->assertOk()
        ->assertJsonPath('estado', 'PUBLICADO');

    Event::assertDispatched(PedidoDevuelto::class, fn ($event) => $event->idPedido === $pedido->id_pedido);
    Event::assertNotDispatched(PedidoCanceladoParaConductor::class);
});

it('broadcasts pedido.disponible when a pedido is published', function () {
    Event::fake([PedidoDisponible::class]);

    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    conductorAppCrear($tenant);

    tenancy()->initialize($tenant);
    $adminUsuario = Usuario::create([
        'nombre' => 'Laura', 'apellido_paterno' => 'Torres', 'email' => 'laura@cafeluna.com',
        'password' => bcrypt('Password123!'), 'rol' => 'AdminCliente', 'estado' => 'Activo',
    ]);
    $pedido = Pedido::create([
        'numero_pedido' => 'PED-000111', 'nombre_solicitante' => 'Mario', 'telefono_solicitante' => '5511223344',
        'direccion_recogida' => 'Av. Reforma 100', 'direccion_entrega' => 'Av. Insurgentes 200',
        'fecha_servicio' => now()->toDateString(), 'lo_antes_posible' => true,
        'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO', 'importe_envio' => 80, 'estado' => 'PENDIENTE',
    ]);
    tenancy()->end();

    $this->actingAs($adminUsuario, 'usuario')
        ->patchJson("/api/v1/t/cafe-luna/pedidos/{$pedido->id_pedido}/estado", ['estado' => 'PUBLICADO'])
        ->assertOk();

    Event::assertDispatched(PedidoDisponible::class, fn ($event) => $event->pedido->id_pedido === $pedido->id_pedido);
});

it('returns null for the active pedido when the conductor has none', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    $response = $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/t/cafe-luna/conductor/pedidos/activo')
        ->assertOk();

    expect($response->getContent())->toBe('null');
});

it('connects and disconnects the conductor', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    conductorAppAcreditarViaje($tenant, $datos['conductor'], $datos['usuario']);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/v1/t/cafe-luna/conductor/estado', ['estado' => 'ONLINE'])
        ->assertOk()
        ->assertJsonPath('estado', 'ONLINE');

    tenancy()->initialize($tenant);
    $estado = ConductorEstado::where('id_conductor', $datos['conductor']->id_conductor)->first();
    expect($estado->estado)->toBe('ONLINE');
    expect($estado->ultima_conexion)->not->toBeNull();
    tenancy()->end();
});

it('syncs conductores.disponibilidad from the ONLINE/OFFLINE toggle, not the admin panel', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant, [], ['disponibilidad' => 'FUERA_DE_SERVICIO']);
    conductorAppAcreditarViaje($tenant, $datos['conductor'], $datos['usuario']);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/v1/t/cafe-luna/conductor/estado', ['estado' => 'ONLINE'])
        ->assertOk();

    tenancy()->initialize($tenant);
    expect($datos['conductor']->fresh()->disponibilidad)->toBe('DISPONIBLE');
    tenancy()->end();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/v1/t/cafe-luna/conductor/estado', ['estado' => 'OFFLINE'])
        ->assertOk();

    tenancy()->initialize($tenant);
    expect($datos['conductor']->fresh()->disponibilidad)->toBe('FUERA_DE_SERVICIO');
    tenancy()->end();
});

it('rejects a conductor estado outside ONLINE/OFFLINE', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/v1/t/cafe-luna/conductor/estado', ['estado' => 'OCUPADO'])
        ->assertUnprocessable();
});

it('records a location update in conductor_estado and conductor_posiciones', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    // spec tenant/021, RN-01: solo se registra tracking con un envío activo.
    conductorAppPedidoPublicado($tenant, ['id_conductor' => $datos['conductor']->id_conductor, 'estado' => 'TOMADO']);

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/v1/t/cafe-luna/conductor/ubicacion', [
            'latitud' => 19.4326,
            'longitud' => -99.1332,
            'precision' => 12.5,
            'velocidad' => 40,
            'rumbo' => 180,
            'bateria' => 80,
        ])
        ->assertNoContent();

    tenancy()->initialize($tenant);
    $estado = ConductorEstado::where('id_conductor', $datos['conductor']->id_conductor)->first();
    expect((float) $estado->ultima_latitud)->toBe(19.4326);
    expect(ConductorPosicion::where('id_conductor', $datos['conductor']->id_conductor)->count())->toBe(1);
    tenancy()->end();
});

it('returns the prepaid trip balance for Prepago modalidad', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    tenancy()->initialize($tenant);
    VentaViajeConductor::create([
        'id_conductor' => $datos['conductor']->id_conductor,
        'cantidad_viajes' => 3,
        'monto_pagado' => 150,
        'id_usuario' => $datos['usuario']->id_usuario,
        'fecha_venta' => now(),
    ]);
    tenancy()->end();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/t/cafe-luna/conductor/saldo-viajes')
        ->assertOk()
        ->assertJsonPath('saldo', 3);
});

it('returns a null balance for Comision modalidad', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    tenancy()->initialize($tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::MODALIDAD, 'Comision');
    tenancy()->end();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/t/cafe-luna/conductor/saldo-viajes')
        ->assertOk()
        ->assertJsonPath('saldo', null);
});

it('builds the Comision wallet from real commissions and payouts, respecting the period', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    $otro = conductorAppCrear($tenant, ['email' => 'otro@cafeluna.com']);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');
    $idConductor = $datos['conductor']->id_conductor;

    $reciente = conductorAppPedidoPublicado($tenant, ['numero_pedido' => 'PED-1', 'id_conductor' => $idConductor]);
    $viejo = conductorAppPedidoPublicado($tenant, ['numero_pedido' => 'PED-2', 'id_conductor' => $idConductor]);
    $ajeno = conductorAppPedidoPublicado($tenant, ['numero_pedido' => 'PED-3', 'id_conductor' => $otro['conductor']->id_conductor]);

    tenancy()->initialize($tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::MODALIDAD, 'Comision');
    $comision = fn (Pedido $p, float $monto) => ComisionConductor::create([
        'id_pedido' => $p->id_pedido,
        'id_conductor' => $p->id_conductor,
        'importe_envio' => 100,
        'porcentaje_aplicado' => 10,
        'importe_comision' => $monto,
        'estado' => ComisionConductor::ESTADO_PENDIENTE,
    ]);
    $comision($reciente, 30);
    $comision($viejo, 20);
    $comision($ajeno, 99);
    ComisionConductor::where('id_pedido', $viejo->id_pedido)->update(['created_at' => now()->subDays(10)]);
    LiquidacionComision::create([
        'id_conductor' => $idConductor,
        'id_usuario' => $datos['usuario']->id_usuario,
        'monto' => 5,
    ]);
    tenancy()->end();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/t/cafe-luna/conductor/monedero?desde='.urlencode(now()->subDay()->toIso8601String()))
        ->assertOk()
        ->assertJsonPath('modalidad', 'Comision')
        ->assertJsonPath('entradas', 30)
        ->assertJsonPath('salidas', 5)
        // Pendiente histórico: incluye la comisión fuera del periodo, igual que el Panel.
        ->assertJsonPath('balance', 45)
        ->assertJsonPath('viajes_prepagados', null)
        ->assertJsonCount(2, 'movimientos');
});

it('builds the Prepago wallet from delivered orders and trip purchases', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    $datos = conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');
    $idConductor = $datos['conductor']->id_conductor;

    conductorAppPedidoPublicado($tenant, [
        'numero_pedido' => 'PED-1',
        'id_conductor' => $idConductor,
        'estado' => 'ENTREGADO',
        'fecha_entrega' => now(),
        'importe_envio' => 80,
    ]);
    conductorAppPedidoPublicado($tenant, ['numero_pedido' => 'PED-2', 'id_conductor' => $idConductor, 'estado' => 'CANCELADO']);

    tenancy()->initialize($tenant);
    VentaViajeConductor::create([
        'id_conductor' => $idConductor,
        'cantidad_viajes' => 3,
        'monto_pagado' => 150,
        'id_usuario' => $datos['usuario']->id_usuario,
        'fecha_venta' => now(),
    ]);
    tenancy()->end();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/t/cafe-luna/conductor/monedero?desde='.urlencode(now()->subDay()->toIso8601String()))
        ->assertOk()
        ->assertJsonPath('modalidad', 'Prepago')
        ->assertJsonPath('entradas', 80)
        ->assertJsonPath('salidas', 150)
        ->assertJsonPath('balance', -70)
        ->assertJsonPath('viajes_prepagados', 3)
        ->assertJsonCount(2, 'movimientos');
});

it('requires a start date for the wallet', function () {
    $tenant = conductorAppTenant();
    conductorAppConfigurar($tenant);
    conductorAppCrear($tenant);
    $token = conductorAppToken('beto@cafeluna.com', 'Password123!');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/t/cafe-luna/conductor/monedero')
        ->assertUnprocessable();
});
