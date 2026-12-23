<?php

use App\Models\AdminCentral;
use App\Models\PaqueteViaje;
use App\Models\Tenant;
use App\Models\Tenant\CompraPaquete;
use App\Models\Tenant\Usuario;
use App\Services\CreacionPedidoService;
use App\Support\SinSaldoDeEnvios;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/*
| spec 051: el tope de 10 repartidores de una flotilla de prueba (RN-15, RN-17) y el bloqueo de
| envíos con saldo en cero en cualquier flotilla (D-04, RN-18 a RN-22).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Referer', 'http://localhost:5173')
        ->withoutMiddleware(ValidateCsrfToken::class);

    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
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

function limitesFlotilla(string $tipo = 'Prueba'): Tenant
{
    return Tenant::create([
        'nombre_comercial' => 'Mandados Luis',
        'razon_social' => 'Mandados Luis',
        'slug' => 'mandados-luis',
        'codigo_registro' => 'MAN482',
        'tipo' => $tipo,
    ]);
}

function limitesRepartidores(Tenant $tenant, int $cuantos, string $estado = 'Activo'): void
{
    tenancy()->initialize($tenant);
    for ($i = 1; $i <= $cuantos; $i++) {
        Usuario::create([
            'nombre' => "Repartidor {$i}",
            'apellido_paterno' => 'X',
            'email' => "r{$i}-{$estado}@correo.com",
            'password' => 'MiClave123',
            'rol' => 'Conductor',
            'estado' => $estado,
        ]);
    }
    tenancy()->end();
}

function limitesRegistro(string $email = 'nuevo@correo.com')
{
    return test()->postJson('/api/v1/t/mandados-luis/conductor/registro', [
        'codigo' => 'MAN482',
        'nombre' => 'Beto',
        'apellido_paterno' => 'Salgado',
        'telefono' => '461 123 4567',
        'email' => $email,
        'password' => 'MiClave123',
        'password_confirmation' => 'MiClave123',
        'placa' => 'XYZ-'.random_int(100, 999),
        'marca' => 'Italika',
    ]);
}

// --- Tope de repartidores ----------------------------------------------------------------------

it('rejects the 11th driver of a trial fleet in the app registration, on the email field', function () {
    $tenant = limitesFlotilla();
    limitesRepartidores($tenant, 9);
    limitesRepartidores($tenant, 1, 'Pendiente');
    // Rechazados e inactivos no cuentan.
    limitesRepartidores($tenant, 2, 'Rechazado');

    limitesRegistro()
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'Esta flotilla está en prueba y ya tiene 10 repartidores.');
});

it('lets a trial fleet register up to its 10th driver', function () {
    $tenant = limitesFlotilla();
    limitesRepartidores($tenant, 9);

    limitesRegistro()->assertCreated();
});

it('has no driver cap for a client fleet', function () {
    $tenant = limitesFlotilla('Cliente');
    limitesRepartidores($tenant, 10);

    limitesRegistro()->assertCreated();
});

it('turns a trial into a client when a paid package is credited', function () {
    $tenant = limitesFlotilla();
    $admin = AdminCentral::create(['nombre' => 'Ana', 'apellido_paterno' => 'P', 'email' => 'ana@vlyyt.mx', 'password' => 'x', 'estado' => 'Activo']);
    // Viene de la migración, inactivo para que no se venda; aquí se activa para poder acreditarlo.
    $prueba = PaqueteViaje::where('codigo_paquete', 'PRUEBA-100')->sole();
    $prueba->update(['estado' => 'Activo']);
    $pagado = PaqueteViaje::create(['codigo_paquete' => 'P500', 'nombre' => '500 viajes', 'cantidad_viajes' => 500, 'precio' => 1500, 'estado' => 'Activo']);

    $this->actingAs($admin, 'admin')
        ->postJson("/api/v1/admin/tenants/{$tenant->id_tenant}/creditos-paquetes", ['id_paquete' => $prueba->id_paquete, 'cantidad_paquetes' => 1])
        ->assertCreated();
    expect($tenant->fresh()->tipo)->toBe('Prueba');

    $this->actingAs($admin, 'admin')
        ->postJson("/api/v1/admin/tenants/{$tenant->id_tenant}/creditos-paquetes", ['id_paquete' => $pagado->id_paquete, 'cantidad_paquetes' => 1])
        ->assertCreated();
    expect($tenant->fresh()->tipo)->toBe('Cliente');
});

// --- Bloqueo por saldo -------------------------------------------------------------------------

it('blocks creating deliveries with zero balance and unblocks when credited', function () {
    config(['prueba.bloquear_sin_saldo' => true]);
    $tenant = limitesFlotilla('Cliente');
    tenancy()->initialize($tenant);

    $datos = [
        'nombre_solicitante' => 'Juan Pérez',
        'telefono_solicitante' => '4611234567',
        'direccion_recogida' => 'Av. Tecnológico 100, Celaya',
        'latitud_recogida' => 20.52,
        'longitud_recogida' => -100.81,
        'direccion_entrega' => 'Centro, Celaya',
        'latitud_entrega' => 20.53,
        'longitud_entrega' => -100.82,
        'fecha_servicio' => '2026-11-05',
        'lo_antes_posible' => false,
        'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO_PRODUCTOS',
        'importe_envio' => 50,
        'importe_cobro' => 300,
    ];

    expect(fn () => app(CreacionPedidoService::class)->crear($datos, null))->toThrow(SinSaldoDeEnvios::class);

    $respuesta = (new SinSaldoDeEnvios)->render();
    expect($respuesta->getStatusCode())->toBe(422)
        ->and($respuesta->getData(true)['codigo'])->toBe('sin_saldo');

    CompraPaquete::create([
        'codigo_paquete' => 'P10', 'cantidad_paquetes' => 1, 'cantidad_viajes' => 10,
        'precio_unitario' => 0, 'importe_total' => 0, 'estado' => 'Activo', 'fecha_compra' => now(),
    ]);

    expect(app(CreacionPedidoService::class)->crear($datos, null)->numero_pedido)->toBe('PED-000001');
});
