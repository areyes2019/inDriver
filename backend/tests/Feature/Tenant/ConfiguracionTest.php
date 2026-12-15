<?php

use App\Models\Tenant;
use App\Models\Tenant\Despachador;
use App\Models\Tenant\Usuario;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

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

function configuracionTenant(array $overrides = []): Tenant
{
    return Tenant::create(array_merge([
        'nombre_comercial' => 'Café Luna',
        'razon_social' => 'Café Luna SA de CV',
        'slug' => 'cafe-luna',
    ], $overrides));
}

function configuracionAdminUsuario(Tenant $tenant, array $overrides = []): Usuario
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

    tenancy()->end();

    return $usuario;
}

function configuracionDatosValidos(array $overrides = []): array
{
    return array_merge([
        'tarifa_banderazo' => 10,
        'km_incluidos_banderazo' => 5,
        'tarifa_km_adicional' => 5,
        'modalidad_conductores' => 'Prepago',
        'costo_viaje_prepago' => 20,
        'usar_despachadores' => 'No',
    ], $overrides);
}

it('defaults usar_despachadores to No when never configured', function () {
    $tenant = configuracionTenant();
    $admin = configuracionAdminUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/configuracion')
        ->assertOk()
        ->assertJsonPath('usar_despachadores', 'No');
});

it('reports tarifas_configuradas as false and null tarifas when never configured', function () {
    $tenant = configuracionTenant();
    $admin = configuracionAdminUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/configuracion')
        ->assertOk()
        ->assertJsonPath('tarifas_configuradas', false)
        ->assertJsonPath('tarifa_banderazo', null)
        ->assertJsonPath('km_incluidos_banderazo', null)
        ->assertJsonPath('tarifa_km_adicional', null);
});

it('reports tarifas_configuradas as true once the three tarifas are saved', function () {
    $tenant = configuracionTenant();
    $admin = configuracionAdminUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', configuracionDatosValidos())
        ->assertOk()
        ->assertJsonPath('tarifas_configuradas', true)
        ->assertJsonPath('tarifa_banderazo', '10')
        ->assertJsonPath('km_incluidos_banderazo', '5')
        ->assertJsonPath('tarifa_km_adicional', '5');
});

it('rejects saving km_incluidos_banderazo as zero', function () {
    $tenant = configuracionTenant();
    $admin = configuracionAdminUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', configuracionDatosValidos(['km_incluidos_banderazo' => 0]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['km_incluidos_banderazo']);
});

it('rejects saving configuracion without usar_despachadores', function () {
    $tenant = configuracionTenant();
    $admin = configuracionAdminUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', configuracionDatosValidos(['usar_despachadores' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['usar_despachadores']);
});

it('sets all despachadores to Inactivo when usar_despachadores changes from Sí to No', function () {
    $tenant = configuracionTenant();
    $admin = configuracionAdminUsuario($tenant);

    tenancy()->initialize($tenant);
    $usuarioActivo = Usuario::create([
        'nombre' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'email' => 'pedro@cafeluna.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Despachador', 'estado' => 'Activo',
    ]);
    $despachadorActivo = Despachador::create(['id_usuario' => $usuarioActivo->id_usuario, 'estado' => 'Activo']);

    $usuarioSuspendido = Usuario::create([
        'nombre' => 'Ana', 'apellido_paterno' => 'Gómez', 'email' => 'ana@cafeluna.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Despachador', 'estado' => 'Activo',
    ]);
    $despachadorSuspendido = Despachador::create(['id_usuario' => $usuarioSuspendido->id_usuario, 'estado' => 'Suspendido']);
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', configuracionDatosValidos(['usar_despachadores' => 'Sí']))
        ->assertOk()
        ->assertJsonPath('usar_despachadores', 'Sí');

    $this->actingAs($admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', configuracionDatosValidos(['usar_despachadores' => 'No']))
        ->assertOk()
        ->assertJsonPath('usar_despachadores', 'No');

    tenancy()->initialize($tenant);
    expect($despachadorActivo->fresh()->estado)->toBe('Inactivo');
    expect($despachadorSuspendido->fresh()->estado)->toBe('Inactivo');
    expect(Usuario::find($usuarioActivo->id_usuario)->estado)->toBe('Activo');
    tenancy()->end();
});

it('still serves the configuración when the tenant balance cannot be computed', function () {
    $tenant = configuracionTenant();
    $admin = configuracionAdminUsuario($tenant);

    // El caso real: migración de tenant pendiente. Que se caiga el saldo, no las tarifas.
    tenancy()->initialize($tenant);
    Schema::drop('consumos_viajes_tenant');
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/configuracion')
        ->assertOk()
        ->assertJsonPath('saldo_viajes_tenant', null);

    $this->actingAs($admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', configuracionDatosValidos())
        ->assertOk()
        ->assertJsonPath('tarifa_banderazo', '10');
});

// spec tenant/045: tarifa nocturna.

function configuracionNocturna(array $overrides = []): array
{
    return configuracionDatosValidos(array_merge([
        'tarifa_nocturna_activa' => true,
        'tarifa_nocturna_desde' => '22:00',
        'tarifa_nocturna_hasta' => '06:00',
        'tarifa_nocturna_banderazo' => 45,
        'tarifa_nocturna_km_adicional' => 10,
    ], $overrides));
}

it('saves the tarifa nocturna and returns it', function () {
    $tenant = configuracionTenant();
    $admin = configuracionAdminUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', configuracionNocturna())
        ->assertOk()
        ->assertJsonPath('tarifa_nocturna_activa', true)
        ->assertJsonPath('tarifa_nocturna_desde', '22:00')
        ->assertJsonPath('tarifa_nocturna_hasta', '06:00')
        ->assertJsonPath('tarifa_nocturna_banderazo', '45')
        ->assertJsonPath('tarifa_nocturna_km_adicional', '10');
});

it('rejects turning on the tarifa nocturna with a missing field', function (string $campo, string $mensaje) {
    $tenant = configuracionTenant();
    $admin = configuracionAdminUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', configuracionNocturna([$campo => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$campo => $mensaje]);
})->with([
    ['tarifa_nocturna_desde', 'Falta la hora de inicio.'],
    ['tarifa_nocturna_hasta', 'Falta la hora de fin.'],
    ['tarifa_nocturna_banderazo', 'Falta el banderazo nocturno.'],
    ['tarifa_nocturna_km_adicional', 'Falta el kilómetro adicional nocturno.'],
]);

it('rejects a tarifa nocturna that starts and ends at the same hour', function () {
    $tenant = configuracionTenant();
    $admin = configuracionAdminUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', configuracionNocturna(['tarifa_nocturna_hasta' => '22:00']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['tarifa_nocturna_hasta' => 'La hora de inicio y la de fin no pueden ser iguales.']);
});

it('saves a turned-off tarifa nocturna with empty fields and keeps what was written', function () {
    $tenant = configuracionTenant();
    $admin = configuracionAdminUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', configuracionNocturna())
        ->assertOk();

    $this->actingAs($admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', configuracionNocturna([
            'tarifa_nocturna_activa' => false,
            'tarifa_nocturna_desde' => null,
            'tarifa_nocturna_banderazo' => null,
        ]))
        ->assertOk()
        ->assertJsonPath('tarifa_nocturna_activa', false)
        ->assertJsonPath('tarifa_nocturna_desde', '22:00')
        ->assertJsonPath('tarifa_nocturna_banderazo', '45');
});

it('lets a Despachador read the tarifa nocturna but not change it', function () {
    $tenant = configuracionTenant();
    $despachador = configuracionAdminUsuario($tenant, ['email' => 'd@cafeluna.com', 'rol' => 'Despachador']);

    $this->actingAs($despachador, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/configuracion')
        ->assertOk()
        ->assertJsonPath('tarifa_nocturna_activa', false);

    $this->actingAs($despachador, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion', configuracionNocturna())
        ->assertForbidden();
});
