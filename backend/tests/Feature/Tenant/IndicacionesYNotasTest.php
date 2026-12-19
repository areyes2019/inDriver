<?php

use App\Events\Tenant\NotaPedidoAgregada;
use App\Listeners\EnviarPushSiEsCritico;
use App\Models\Tenant;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorDispositivo;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;
use App\Models\Tenant\PedidoOferta;
use App\Models\Tenant\Usuario;
use App\Services\FcmSender;
use App\Services\OfertaPedidoService;
use App\Services\PedidoNotaService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

// spec tenant/031 v1.9, RN-123 a RN-128, con sus partes en las specs 006, 020 y 047: las
// indicaciones de cada punto, quién entrega y las notas que llegan después de confirmar.

beforeEach(function () {
    $this->withHeader('Referer', 'http://localhost:5173')->withoutMiddleware(ValidateCsrfToken::class);

    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    $this->tenant = Tenant::create(['nombre_comercial' => 'Moto Uno', 'razon_social' => 'Moto Uno SA de CV', 'slug' => 'moto-uno']);
    tenancy()->initialize($this->tenant);

    $this->admin = Usuario::create([
        'nombre' => 'Laura', 'apellido_paterno' => 'Torres', 'email' => 'laura@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'AdminCliente', 'estado' => 'Activo',
    ]);
    $repartidor = Usuario::create([
        'nombre' => 'Beto', 'apellido_paterno' => 'Ruiz', 'email' => 'beto@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);
    $this->conductor = Conductor::create([
        'id_usuario' => $repartidor->id_usuario, 'numero_licencia' => 'LIC-1', 'estado' => 'ACTIVO', 'disponibilidad' => 'DISPONIBLE',
    ]);

    $this->pedido = Pedido::create([
        'numero_pedido' => 'PED-000047', 'nombre_solicitante' => 'Abdias', 'telefono_solicitante' => '4613581090',
        'direccion_recogida' => 'Sayer, Av. Tecnológico 52', 'latitud_recogida' => 20.54, 'longitud_recogida' => -100.82,
        'direccion_entrega' => 'Arce 200, Arboledas', 'latitud_entrega' => 20.53, 'longitud_entrega' => -100.81,
        'fecha_servicio' => now()->toDateString(), 'lo_antes_posible' => true, 'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO',
        'importe_envio' => 50, 'estado' => 'PUBLICADO',
        'contacto_recogida_nombre' => 'Sayer', 'contacto_recogida_telefono' => '4611112233',
        'referencias_recogida' => 'A nombre de Francisco, ya está pagado',
    ]);
    tenancy()->end();
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

function notasToken(): string
{
    return test()->postJson('/api/v1/t/moto-uno/conductor/login', ['email' => 'beto@motouno.com', 'password' => 'Password123!'])
        ->assertOk()->json('token');
}

it('la oferta solo dice que trae indicaciones, sin el texto ni el teléfono de quien entrega (spec 020)', function () {
    tenancy()->initialize($this->tenant);
    PedidoOferta::create([
        'id_pedido' => $this->pedido->id_pedido, 'id_conductor' => $this->conductor->id_conductor,
        'estado' => 'PENDIENTE', 'ofrecida_en' => now(), 'expira_en' => now()->addMinute(),
    ]);
    tenancy()->end();

    $oferta = $this->withToken(notasToken())->getJson('/api/v1/t/moto-uno/conductor/pedidos/disponibles')->assertOk()->json('data.0');

    expect($oferta['trae_indicaciones'])->toBeTrue()
        ->and($oferta)->not->toHaveKeys(['referencias_recogida', 'contacto_recogida_telefono', 'notas']);
});

it('ya aceptado, el repartidor ve las indicaciones, quién entrega y las notas', function () {
    tenancy()->initialize($this->tenant);
    $this->pedido->update(['estado' => 'TOMADO', 'id_conductor' => $this->conductor->id_conductor]);
    PedidoNota::create(['id_pedido' => $this->pedido->id_pedido, 'texto' => 'Que toque fuerte', 'origen' => PedidoNota::CLIENTE]);
    tenancy()->end();

    $this->withToken(notasToken())->getJson('/api/v1/t/moto-uno/conductor/pedidos/activo')
        ->assertOk()
        ->assertJsonPath('referencias_recogida', 'A nombre de Francisco, ya está pagado')
        ->assertJsonPath('contacto_recogida_nombre', 'Sayer')
        ->assertJsonPath('contacto_recogida_telefono', '4611112233')
        ->assertJsonPath('notas.0.texto', 'Que toque fuerte')
        ->assertJsonPath('notas.0.origen', PedidoNota::CLIENTE);
});

it('el Panel marca la nota del cliente sin ver hasta que se abre la ficha (spec 047)', function () {
    tenancy()->initialize($this->tenant);
    PedidoNota::create(['id_pedido' => $this->pedido->id_pedido, 'texto' => 'Que toque fuerte', 'origen' => PedidoNota::CLIENTE]);
    tenancy()->end();

    $this->actingAs($this->admin, 'usuario')->getJson('/api/v1/t/moto-uno/pedidos/en-turno')
        ->assertOk()
        ->assertJsonPath('data.0.notas_sin_ver', 1)
        ->assertJsonPath('data.0.referencias_recogida', 'A nombre de Francisco, ya está pagado');

    $this->actingAs($this->admin, 'usuario')->postJson("/api/v1/t/moto-uno/pedidos/{$this->pedido->id_pedido}/notas/vistas")->assertOk();

    $this->actingAs($this->admin, 'usuario')->getJson("/api/v1/t/moto-uno/pedidos/{$this->pedido->id_pedido}")
        ->assertOk()
        ->assertJsonPath('notas_sin_ver', 0)
        ->assertJsonPath('notas.0.texto', 'Que toque fuerte');
});

it('el Panel rechaza indicaciones de más de 500 caracteres (spec 006, RN-IN-01)', function () {
    $this->actingAs($this->admin, 'usuario')
        ->putJson("/api/v1/t/moto-uno/pedidos/{$this->pedido->id_pedido}", ['referencias_recogida' => str_repeat('a', 501)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('referencias_recogida');
});

it('una nota nueva avisa por push al repartidor que lleva el envío, y a nadie si no hay repartidor (RN-127)', function () {
    tenancy()->initialize($this->tenant);
    ConductorDispositivo::create(['id_conductor' => $this->conductor->id_conductor, 'fcm_token' => 'token-de-beto']);
    $this->mock(FcmSender::class)->shouldReceive('enviar')->once()
        ->withArgs(fn (string $token, string $titulo, string $cuerpo, array $datos, array $android) => $token === 'token-de-beto'
            && $titulo === 'Nota nueva de tu envío PED-000047'
            && $datos['tipo'] === 'pedido.nota'
            && $android['notification']['channel_id'] === 'avisos-viaje');

    $listener = app(EnviarPushSiEsCritico::class);
    $listener->handle(new NotaPedidoAgregada($this->pedido->id_pedido, 'moto-uno', $this->conductor->id_conductor, 'PED-000047', 'Que toque fuerte', PedidoNota::CLIENTE));
    $listener->handle(new NotaPedidoAgregada($this->pedido->id_pedido, 'moto-uno', null, 'PED-000047', 'Que toque fuerte', PedidoNota::CLIENTE));
});

it('la nota de un envío terminado ya no va a ningún repartidor', function () {
    Event::fake([NotaPedidoAgregada::class]);
    tenancy()->initialize($this->tenant);
    $this->pedido->update(['estado' => 'ENTREGADO', 'id_conductor' => $this->conductor->id_conductor]);

    app(PedidoNotaService::class)->agregar($this->pedido->fresh(), 'Gracias', PedidoNota::CLIENTE);

    Event::assertDispatched(NotaPedidoAgregada::class, fn (NotaPedidoAgregada $e) => $e->idConductor === null);
});

it('solo cuenta como disponible al repartidor en línea y sin viaje (RN-139)', function () {
    tenancy()->initialize($this->tenant);
    $ofertas = app(OfertaPedidoService::class);

    expect($ofertas->hayConductoresDisponibles())->toBeTrue();

    $this->pedido->update(['estado' => 'TOMADO', 'id_conductor' => $this->conductor->id_conductor]);

    expect($ofertas->hayConductoresDisponibles())->toBeFalse();
});
