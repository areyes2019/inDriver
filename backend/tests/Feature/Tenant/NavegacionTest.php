<?php

use App\Models\ConfiguracionGlobal;
use App\Models\NavegacionSolicitud;
use App\Models\Tenant;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoModificacion;
use App\Models\Tenant\Usuario;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Mapa integrado de la app del conductor (spec tenant/041): interruptores (§11.3, RN-40), la
 * pregunta "¿puedo pedir esta ruta?" (§11.4) y los topes de D-25.
 */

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

/**
 * Flotilla con un conductor logueado desde la 1.6 y un pedido suyo en `$estado`. Interruptor global
 * y de flotilla según los argumentos; el del conductor, nulo (hereda).
 *
 * @return array{tenant: Tenant, conductor: Conductor, pedido: Pedido, token: string}
 */
function navEscenario(string $estado = 'TOMADO', bool $global = true, bool $flotilla = true): array
{
    $tenant = Tenant::create([
        'nombre_comercial' => 'Café Luna',
        'razon_social' => 'Café Luna SA de CV',
        'slug' => 'cafe-luna',
    ]);

    ConfiguracionGlobal::establecer(ConfiguracionGlobal::NAVEGACION_INTEGRADA, $global ? 'Si' : 'No');

    tenancy()->initialize($tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::NAVEGACION_INTEGRADA, $flotilla ? 'Si' : 'No');
    $usuario = Usuario::create([
        'nombre' => 'Beto',
        'apellido_paterno' => 'Salgado',
        'email' => 'beto@cafeluna.com',
        'password' => bcrypt('Password123!'),
        'rol' => 'Conductor',
        'estado' => 'Activo',
    ]);
    $conductor = Conductor::create([
        'id_usuario' => $usuario->id_usuario,
        'numero_licencia' => 'LIC-1',
        'estado' => 'ACTIVO',
        'disponibilidad' => 'OCUPADO',
    ]);
    $pedido = navPedido($conductor, $estado);
    tenancy()->end();

    $token = test()->withHeader('X-App-Version', '8')
        ->postJson('/api/v1/t/cafe-luna/conductor/login', ['email' => 'beto@cafeluna.com', 'password' => 'Password123!'])
        ->assertOk()
        ->json('token');

    return ['tenant' => $tenant, 'conductor' => $conductor, 'pedido' => $pedido, 'token' => $token];
}

/** Con la flotilla ya iniciada. */
function navPedido(Conductor $conductor, string $estado, array $overrides = []): Pedido
{
    return Pedido::create(array_merge([
        'numero_pedido' => 'PED-'.random_int(100000, 999999),
        'nombre_solicitante' => 'Mario Sánchez',
        'telefono_solicitante' => '5511223344',
        'direccion_recogida' => 'Av. Reforma 100',
        'latitud_recogida' => 20.5230000,
        'longitud_recogida' => -100.8150000,
        'direccion_entrega' => 'Av. Insurgentes 200',
        'latitud_entrega' => 20.5400000,
        'longitud_entrega' => -100.8300000,
        'fecha_servicio' => now()->toDateString(),
        'lo_antes_posible' => true,
        'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO',
        'importe_envio' => 80,
        'estado' => $estado,
        'fecha_publicacion' => now(),
        'id_conductor' => $conductor->id_conductor,
    ], $overrides));
}

function navPreguntar(array $e, string $tramo = 'RECOGIDA', ?string $id = null, int $version = 8, ?int $idPedido = null): TestResponse
{
    return test()->withHeader('Authorization', "Bearer {$e['token']}")
        ->withHeader('X-App-Version', (string) $version)
        ->postJson('/api/v1/t/cafe-luna/conductor/navegacion/solicitudes', [
            'id' => $id ?? (string) Str::uuid(),
            'id_pedido' => $idPedido ?? $e['pedido']->id_pedido,
            'tramo' => $tramo,
            'motivo' => 'INICIO',
        ]);
}

/** Rutas ya autorizadas de este conductor, insertadas directo en la base central. */
function navAutorizadasPrevias(array $e, int $cuantas, Carbon $cuando, string $tramo = 'ENTREGA', ?int $idPedido = null): void
{
    for ($i = 0; $i < $cuantas; $i++) {
        DB::connection(config('tenancy.database.central_connection'))->table('navegacion_solicitudes')->insert([
            'id' => (string) Str::uuid(),
            'id_tenant' => $e['tenant']->getTenantKey(),
            'id_conductor' => $e['conductor']->id_conductor,
            'id_pedido' => $idPedido ?? 999,
            'tramo' => $tramo,
            'motivo' => 'INICIO',
            'autorizada' => true,
            'creada_en' => $cuando,
        ]);
    }
}

function navInterruptorConductor(array $e, ?bool $valor): void
{
    tenancy()->initialize($e['tenant']);
    Conductor::whereKey($e['conductor']->id_conductor)->update(['navegacion_integrada' => $valor]);
    tenancy()->end();
}

it('sends the effective switch, the RAM floor and the travel mode with the session (RN-40)', function () {
    $e = navEscenario();

    $this->withHeader('Authorization', "Bearer {$e['token']}")->withHeader('X-App-Version', '8')
        ->getJson('/api/v1/t/cafe-luna/conductor/me')
        ->assertOk()
        ->assertJsonPath('navegacion_integrada', ['activa' => true, 'ram_minima_mb' => 3300, 'modo_viaje' => 'DOS_RUEDAS']);
});

it('turns the map on only when every switch allows it (RN-40, D-09)', function (bool $global, bool $flotilla, ?bool $conductor, int $version, bool $activa) {
    $e = navEscenario(global: $global, flotilla: $flotilla);
    navInterruptorConductor($e, $conductor);

    $this->withHeader('Authorization', "Bearer {$e['token']}")->withHeader('X-App-Version', (string) $version)
        ->getJson('/api/v1/t/cafe-luna/conductor/me')
        ->assertOk()
        ->assertJsonPath('navegacion_integrada.activa', $activa);
})->with([
    'todo encendido, hereda' => [true, true, null, 8, true],
    'la 1.5.1 nunca' => [true, true, null, 7, false],
    'flotilla apagada, conductor encendido' => [true, false, true, 8, true],
    'flotilla encendida, conductor apagado' => [true, true, false, 8, false],
    'flotilla apagada, hereda' => [true, false, null, 8, false],
    'el global apagado gana' => [false, true, true, 8, false],
]);

it('authorizes a route and gives the destination from the server for each leg (§11.4)', function (string $estado, string $tramo, float $lat, float $lng) {
    $e = navEscenario($estado);
    $id = (string) Str::uuid();

    navPreguntar($e, $tramo, $id)
        ->assertOk()
        ->assertJsonPath('autorizada', true)
        ->assertJsonPath('motivo_rechazo', null)
        ->assertJsonPath('destino.lat', $lat)
        ->assertJsonPath('destino.lng', $lng)
        ->assertJsonPath('modo_viaje', 'DOS_RUEDAS');

    $fila = NavegacionSolicitud::sole();
    expect($fila->id)->toBe($id)
        ->and($fila->id_tenant)->toBe($e['tenant']->getTenantKey())
        ->and($fila->id_pedido)->toBe($e['pedido']->id_pedido)
        ->and($fila->tramo)->toBe($tramo)
        ->and($fila->autorizada)->toBeTrue()
        ->and($fila->version_app)->toBe(8);
})->with([
    'recogida' => ['TOMADO', 'RECOGIDA', 20.523, -100.815],
    'recogida con la llegada ya anotada por el GPS (D-53)' => ['ARRIBADO', 'RECOGIDA', 20.523, -100.815],
    'entrega' => ['EN_CAMINO', 'ENTREGA', 20.54, -100.83],
    'entrega con la llegada ya anotada por el GPS (D-53)' => ['ARRIBADO_A_ENTREGA', 'ENTREGA', 20.54, -100.83],
    'regreso al vendedor' => ['EN_REGRESO', 'REGRESO', 20.523, -100.815],
]);

it('rejects a leg that does not match the pedido state, without counting it', function (string $estado, string $tramo) {
    $e = navEscenario($estado);

    navPreguntar($e, $tramo)->assertUnprocessable()->assertJsonValidationErrors('tramo');

    expect(NavegacionSolicitud::count())->toBe(0);
})->with([
    'entrega antes de recoger' => ['TOMADO', 'ENTREGA'],
    'recogida ya en camino a la entrega' => ['EN_CAMINO', 'RECOGIDA'],
    'regreso sin haber salido de regreso' => ['ARRIBADO_A_ENTREGA', 'REGRESO'],
]);

it('refuses a pedido of another conductor', function () {
    $e = navEscenario();
    tenancy()->initialize($e['tenant']);
    $otro = Conductor::create(['id_usuario' => $e['conductor']->id_usuario, 'numero_licencia' => 'LIC-2', 'estado' => 'ACTIVO', 'disponibilidad' => 'OCUPADO']);
    $ajeno = navPedido($otro, 'TOMADO');
    tenancy()->end();

    navPreguntar($e, idPedido: $ajeno->id_pedido)->assertForbidden();

    expect(NavegacionSolicitud::count())->toBe(0);
});

it('says no, without a destination, when the map is off, and keeps the record', function () {
    $e = navEscenario(flotilla: false);

    navPreguntar($e)
        ->assertOk()
        ->assertJsonPath('autorizada', false)
        ->assertJsonPath('motivo_rechazo', 'APAGADA')
        ->assertJsonPath('destino', null);

    expect(NavegacionSolicitud::sole()->autorizada)->toBeFalse();
});

it('stops at 3 routes for the same leg (D-25)', function () {
    $e = navEscenario();

    foreach (range(1, 3) as $vez) {
        navPreguntar($e)->assertJsonPath('autorizada', true);
    }

    navPreguntar($e)->assertJsonPath('autorizada', false)->assertJsonPath('motivo_rechazo', 'TOPE_TRAMO');
    navPreguntar($e)->assertJsonPath('motivo_rechazo', 'TOPE_TRAMO');

    expect(NavegacionSolicitud::where('autorizada', true)->count())->toBe(3);
});

it('gives a leg its 3 routes again after its route was modified (spec tenant/046, D-09)', function () {
    $e = navEscenario();

    foreach (range(1, 3) as $vez) {
        navPreguntar($e)->assertJsonPath('autorizada', true);
    }

    $this->travel(1)->minutes();
    tenancy()->initialize($e['tenant']);
    PedidoModificacion::create([
        'uuid' => (string) Str::uuid(), 'id_pedido' => $e['pedido']->id_pedido, 'id_usuario' => 1,
        'estado' => PedidoModificacion::APLICADA, 'motivo' => 'Cambio de recogida', 'cambia_recogida' => true,
        'distancia_vigente_km' => 5, 'distancia_pendiente_km' => 6, 'distancia_nueva_km' => 6,
        'importe_anterior' => 50, 'adicional' => 5, 'importe_nuevo' => 55, 'tarifas' => [],
        'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO', 'flujo' => PedidoModificacion::FLUJO_SIMPLE, 'version_ruta' => 0,
        'telefono_cliente' => '4611112222', 'vence_en' => now(), 'aplicada_en' => now(),
    ]);
    tenancy()->end();
    $this->travel(1)->minutes();

    navPreguntar($e)->assertJsonPath('autorizada', true);
    // El otro tramo no se modificó: su cuenta no cambia.
    navPreguntar($e, 'ENTREGA')->assertJsonPath('motivo_rechazo', null);
});

it('counts toward the caps only routes Google billed or that have no result yet (D-41)', function (?string $estadoRuta, bool $bloquea) {
    $e = navEscenario();

    foreach (range(1, 3) as $vez) {
        $id = navPreguntar($e)->assertJsonPath('autorizada', true)->json('id');
        if ($estadoRuta !== null) {
            $this->withHeader('Authorization', "Bearer {$e['token']}")
                ->patchJson("/api/v1/t/cafe-luna/conductor/navegacion/solicitudes/{$id}", ['estado_ruta' => $estadoRuta])
                ->assertOk();
        }
    }

    navPreguntar($e)
        ->assertJsonPath('autorizada', ! $bloquea)
        ->assertJsonPath('motivo_rechazo', $bloquea ? 'TOPE_TRAMO' : null);
})->with([
    'never requested' => ['NO_PEDIDA', false],
    'no network' => ['NETWORK_ERROR', false],
    'billed' => ['OK', true],
    'billed without route' => ['NO_ROUTE_FOUND', true],
    'no result yet' => [null, true],
]);

it('stops at 50 routes per conductor in the Celaya day (D-25)', function () {
    config(['app.timezone_operacion' => 'America/Mexico_City']);
    Carbon::setTestNow(Carbon::parse('2026-12-08 12:00', 'America/Mexico_City'));
    $e = navEscenario();

    // 23:30 de ayer en Celaya ya es hoy en UTC: no cuenta para hoy.
    navAutorizadasPrevias($e, 5, Carbon::parse('2026-12-07 23:30', 'America/Mexico_City')->utc());
    navAutorizadasPrevias($e, 49, Carbon::parse('2026-12-08 00:10', 'America/Mexico_City')->utc());

    navPreguntar($e)->assertJsonPath('autorizada', true);
    navPreguntar($e)->assertJsonPath('autorizada', false)->assertJsonPath('motivo_rechazo', 'TOPE_DIA');

    Carbon::setTestNow();
});

it('does not count unbilled routes toward the daily cap (D-41)', function () {
    $e = navEscenario();

    navAutorizadasPrevias($e, 50, now()->utc());
    NavegacionSolicitud::query()->update(['estado_ruta' => 'NO_PEDIDA', 'facturable_estimado' => false]);

    navPreguntar($e)->assertJsonPath('autorizada', true);
});

it('answers a repeated question the same way and counts it once, even after the state moved on', function () {
    $e = navEscenario();
    $id = (string) Str::uuid();

    $primera = navPreguntar($e, 'RECOGIDA', $id)->assertOk()->json();

    tenancy()->initialize($e['tenant']);
    Pedido::whereKey($e['pedido']->id_pedido)->update(['estado' => 'ARRIBADO']);
    tenancy()->end();

    expect(navPreguntar($e, 'RECOGIDA', $id)->assertOk()->json())->toBe($primera)
        ->and(NavegacionSolicitud::count())->toBe(1);
});

it('does not let a conductor reuse the id of a question that is not theirs', function () {
    $e = navEscenario();
    $id = (string) Str::uuid();
    DB::connection(config('tenancy.database.central_connection'))->table('navegacion_solicitudes')->insert([
        'id' => $id, 'id_tenant' => $e['tenant']->getTenantKey(), 'id_conductor' => 999, 'id_pedido' => 1,
        'tramo' => 'RECOGIDA', 'motivo' => 'INICIO', 'autorizada' => true, 'creada_en' => now(),
    ]);

    navPreguntar($e, 'RECOGIDA', $id)->assertConflict();
});

it('stores what Google answered for an authorized route (§10.5)', function () {
    $e = navEscenario();
    $id = navPreguntar($e)->json('id');

    $this->withHeader('Authorization', "Bearer {$e['token']}")
        ->patchJson("/api/v1/t/cafe-luna/conductor/navegacion/solicitudes/{$id}", ['estado_ruta' => 'OK'])
        ->assertOk()
        ->assertJsonPath('facturable_estimado', true);

    $fila = NavegacionSolicitud::sole();
    expect($fila->estado_ruta)->toBe('OK')->and($fila->resuelta_en)->not->toBeNull();

    $this->patchJson("/api/v1/t/cafe-luna/conductor/navegacion/solicitudes/{$id}", ['estado_ruta' => 'NETWORK_ERROR', 'error' => 'sin señal'])
        ->assertJsonPath('facturable_estimado', false);
});

it('does not store a result for a rejected or unknown question', function () {
    $e = navEscenario(flotilla: false);
    $id = navPreguntar($e)->json('id');

    $this->withHeader('Authorization', "Bearer {$e['token']}")
        ->patchJson("/api/v1/t/cafe-luna/conductor/navegacion/solicitudes/{$id}", ['estado_ruta' => 'OK'])
        ->assertUnprocessable();

    $this->patchJson('/api/v1/t/cafe-luna/conductor/navegacion/solicitudes/'.Str::uuid(), ['estado_ruta' => 'OK'])
        ->assertNotFound();
});
