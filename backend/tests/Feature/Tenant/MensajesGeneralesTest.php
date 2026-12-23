<?php

use App\Events\Tenant\ConductorMensajeAgregado;
use App\Events\Tenant\ConductorMensajesActualizados;
use App\Events\Tenant\MensajeDeDespachoParaRepartidor;
use App\Listeners\EnviarPushSiEsCritico;
use App\Models\Tenant;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorDispositivo;
use App\Models\Tenant\ConductorEstado;
use App\Models\Tenant\ConductorMensaje;
use App\Models\Tenant\Usuario;
use App\Services\FcmSender;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

// spec tenant/047 v1.10 (RN-MD-20 a RN-MD-28) y spec 020, versión 2026-12-23 (RN-MD-30 a RN-MD-36):
// la conversación general entre despacho y un repartidor, desde su globo y sin envío.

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
    ConductorEstado::create(['id_conductor' => $this->conductor->id_conductor, 'estado' => 'ONLINE', 'ultima_latitud' => 20.52, 'ultima_longitud' => -100.81]);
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

function mensajesToken(): string
{
    return test()->postJson('/api/v1/t/moto-uno/conductor/login', ['email' => 'beto@motouno.com', 'password' => 'Password123!'])
        ->assertOk()->json('token');
}

function mensajesUrl(string $resto = ''): string
{
    return '/api/v1/t/moto-uno/conductores/'.test()->conductor->id_conductor.'/mensajes'.$resto;
}

it('despacho le escribe a un repartidor conectado sin envío; llega al Panel con texto y a la app sin él (RN-MD-22 a RN-MD-24)', function () {
    Event::fake([ConductorMensajeAgregado::class, MensajeDeDespachoParaRepartidor::class]);

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mensajesUrl(), ['texto' => '¿Todo bien?'])
        ->assertCreated()
        ->assertJsonPath('origen', ConductorMensaje::DESPACHADOR)
        ->assertJsonPath('nombre_usuario', 'Laura Torres')
        ->assertJsonPath('visto_en', null);

    Event::assertDispatched(ConductorMensajeAgregado::class, fn (ConductorMensajeAgregado $e) => $e->mensaje['texto'] === '¿Todo bien?');
    Event::assertDispatched(MensajeDeDespachoParaRepartidor::class, function (MensajeDeDespachoParaRepartidor $e) {
        return $e->idConductor === $this->conductor->id_conductor
            && ! array_key_exists('texto', $e->broadcastWith())
            && $e->broadcastOn()[0]->name === 'private-tenant.moto-uno.conductores';
    });
});

it('no se le escribe a un repartidor desconectado ni pasa de 500 caracteres (RN-MD-22 y RN-MD-23)', function () {
    $this->actingAs($this->admin, 'usuario')
        ->postJson(mensajesUrl(), ['texto' => str_repeat('a', 501)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('texto');

    tenancy()->initialize($this->tenant);
    ConductorEstado::where('id_conductor', $this->conductor->id_conductor)->update(['estado' => 'OFFLINE']);
    tenancy()->end();

    $this->actingAs($this->admin, 'usuario')
        ->postJson(mensajesUrl(), ['texto' => '¿Todo bien?'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('texto');
});

it('el mensaje general sale por push "Mensaje de despacho" solo a ese repartidor (RN-MD-30)', function () {
    tenancy()->initialize($this->tenant);
    ConductorDispositivo::create(['id_conductor' => $this->conductor->id_conductor, 'fcm_token' => 'token-de-beto']);
    $this->mock(FcmSender::class)->shouldReceive('enviar')->once()
        ->withArgs(fn (string $token, string $titulo, string $cuerpo, array $datos) => $token === 'token-de-beto'
            && $titulo === 'Mensaje de despacho'
            && $cuerpo === '¿Todo bien?'
            && $datos['tipo'] === 'conductor.mensaje');

    app(EnviarPushSiEsCritico::class)->handle(new MensajeDeDespachoParaRepartidor('moto-uno', $this->conductor->id_conductor, 1, '¿Todo bien?'));
});

it('el repartidor solo contesta si despacho le escribió hoy, y hasta 300 caracteres (RN-MD-33 y RN-MD-34)', function () {
    $token = mensajesToken();

    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => 'Hola'])
        ->assertStatus(409);

    // Un mensaje de ayer no cuenta.
    tenancy()->initialize($this->tenant);
    $ayer = ConductorMensaje::create(['id_conductor' => $this->conductor->id_conductor, 'texto' => '¿Vienes?', 'origen' => ConductorMensaje::DESPACHADOR]);
    $ayer->forceFill(['created_at' => ConductorMensaje::inicioDeHoy()->subHour()])->save();
    tenancy()->end();

    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => 'Hola'])
        ->assertStatus(409);

    $this->actingAs($this->admin, 'usuario')->postJson(mensajesUrl(), ['texto' => '¿Todo bien?'])->assertCreated();

    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => str_repeat('a', 301)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('texto');

    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => 'Todo bien 👍'])
        ->assertCreated()
        ->assertJsonCount(2, 'mensajes')
        ->assertJsonPath('mensajes.0.texto', '¿Todo bien?')
        ->assertJsonPath('mensajes.1.origen', ConductorMensaje::REPARTIDOR)
        ->assertJsonPath('respuestas_rapidas.0', 'Todo bien 👍')
        ->assertJsonMissingPath('mensajes.0.nombre_usuario');
});

it('la respuesta marca el globo con 📝 hasta que alguien abre la tarjeta (RN-MD-25)', function () {
    $token = mensajesToken();
    $this->actingAs($this->admin, 'usuario')->postJson(mensajesUrl(), ['texto' => '¿Todo bien?'])->assertCreated();
    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => 'Estoy en descanso'])->assertCreated();

    $this->actingAs($this->admin, 'usuario')->getJson('/api/v1/t/moto-uno/conductores/activos')
        ->assertJsonPath('data.0.mensajes_sin_leer', 1);

    Event::fake([ConductorMensajesActualizados::class]);
    $this->actingAs($this->admin, 'usuario')->postJson(mensajesUrl('/leidos'))->assertOk();
    Event::assertDispatched(ConductorMensajesActualizados::class, fn ($e) => $e->tipo === ConductorMensajesActualizados::LEIDOS);

    $this->actingAs($this->admin, 'usuario')->getJson('/api/v1/t/moto-uno/conductores/activos')
        ->assertJsonPath('data.0.mensajes_sin_leer', 0);
});

it('lo que la app ve en pantalla queda como visto (✓✓) y avisa al Panel (RN-MD-26 y RN-MD-35)', function () {
    $token = mensajesToken();
    $id = $this->actingAs($this->admin, 'usuario')->postJson(mensajesUrl(), ['texto' => '¿Todo bien?'])->json('id_mensaje');

    Event::fake([ConductorMensajesActualizados::class]);
    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes/vistos', ['hasta_id' => $id])->assertNoContent();
    Event::assertDispatched(ConductorMensajesActualizados::class, fn ($e) => $e->tipo === ConductorMensajesActualizados::VISTOS && $e->hastaId === $id);

    $this->actingAs($this->admin, 'usuario')->getJson(mensajesUrl())
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id_mensaje', $id)
        ->assertJsonPath('data.0.nombre_usuario', 'Laura Torres')
        ->assertJsonPath('data.0.visto_en', fn ($valor) => $valor !== null);
});

it('la tarjeta solo trae los mensajes de hoy, aunque los de ayer siguen guardados (D-60)', function () {
    tenancy()->initialize($this->tenant);
    $ayer = ConductorMensaje::create(['id_conductor' => $this->conductor->id_conductor, 'texto' => 'Ayer', 'origen' => ConductorMensaje::DESPACHADOR]);
    $ayer->forceFill(['created_at' => ConductorMensaje::inicioDeHoy()->subMinute()])->save();
    ConductorMensaje::create(['id_conductor' => $this->conductor->id_conductor, 'texto' => 'Hoy', 'origen' => ConductorMensaje::DESPACHADOR]);
    tenancy()->end();

    $this->actingAs($this->admin, 'usuario')->getJson(mensajesUrl())
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.texto', 'Hoy');

    tenancy()->initialize($this->tenant);
    expect(ConductorMensaje::count())->toBe(2);
});
