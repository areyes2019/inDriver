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
use App\Models\Tenant\Pedido;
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

it('no pasa de 500 caracteres, y a un repartidor desconectado sí se le escribe y le sale el push (RN-MD-23, RN-MD-54 y D-71)', function () {
    $this->actingAs($this->admin, 'usuario')
        ->postJson(mensajesUrl(), ['texto' => str_repeat('a', 501)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('texto');

    tenancy()->initialize($this->tenant);
    ConductorEstado::where('id_conductor', $this->conductor->id_conductor)->update(['estado' => 'OFFLINE']);
    tenancy()->end();

    Event::fake([ConductorMensajeAgregado::class, MensajeDeDespachoParaRepartidor::class]);
    $this->actingAs($this->admin, 'usuario')
        ->postJson(mensajesUrl(), ['texto' => '¿Vienes hoy?'])
        ->assertCreated()
        ->assertJsonPath('visto_en', null);

    Event::assertDispatched(MensajeDeDespachoParaRepartidor::class, fn (MensajeDeDespachoParaRepartidor $e) => $e->idConductor === $this->conductor->id_conductor);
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

it('el repartidor escribe primero o contesta, hasta 300 caracteres; solo escribir primero hace sonar el Panel (D-69, RN-MD-52 y RN-MD-53)', function () {
    $token = mensajesToken();
    Event::fake([ConductorMensajeAgregado::class]);

    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => str_repeat('a', 301)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('texto');

    // Sin nada de despacho (un mensaje de ayer no cuenta): escribe primero.
    tenancy()->initialize($this->tenant);
    $ayer = ConductorMensaje::create(['id_conductor' => $this->conductor->id_conductor, 'texto' => '¿Vienes?', 'origen' => ConductorMensaje::DESPACHADOR]);
    $ayer->forceFill(['created_at' => ConductorMensaje::inicioDeHoy()->subHour()])->save();
    tenancy()->end();

    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => 'Problema con la moto'])
        ->assertCreated()
        ->assertJsonCount(1, 'mensajes')
        ->assertJsonPath('mensajes.0.origen', ConductorMensaje::REPARTIDOR)
        ->assertJsonPath('mensajes.0.numero_pedido', null)
        ->assertJsonPath('respuestas_rapidas.0', 'Todo bien 👍');
    Event::assertDispatched(ConductorMensajeAgregado::class, fn ($e) => $e->mensaje['texto'] === 'Problema con la moto' && $e->mensaje['escribe_primero'] === true);

    // Despacho le escribe y él contesta: sin tono.
    $this->actingAs($this->admin, 'usuario')->postJson(mensajesUrl(), ['texto' => '¿Qué le pasó?'])->assertCreated();
    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => 'Se ponchó la llanta'])
        ->assertCreated()
        ->assertJsonCount(3, 'mensajes')
        ->assertJsonMissingPath('mensajes.1.nombre_usuario');
    Event::assertDispatched(ConductorMensajeAgregado::class, fn ($e) => $e->mensaje['texto'] === 'Se ponchó la llanta' && $e->mensaje['escribe_primero'] === false);

    // Ya contestado: lo siguiente vuelve a ser escribir primero.
    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => 'Ya me conecto'])->assertCreated();
    Event::assertDispatched(ConductorMensajeAgregado::class, fn ($e) => $e->mensaje['texto'] === 'Ya me conecto' && $e->mensaje['escribe_primero'] === true);
});

it('con viaje, los mensajes de los dos lados llevan su folio como "ENV-…" y las respuestas de un toque son las del viaje (RN-MD-50 y RN-MD-61)', function () {
    tenancy()->initialize($this->tenant);
    $viejo = mensajesPedido('PED-000046', $this->conductor, 'TOMADO', now()->subMinutes(20));
    mensajesPedido('PED-000047', $this->conductor, 'EN_CAMINO', now()->subMinutes(5));
    tenancy()->end();
    $token = mensajesToken();

    $this->actingAs($this->admin, 'usuario')->postJson(mensajesUrl(), ['texto' => '¿Ya vas?'])
        ->assertCreated()
        ->assertJsonPath('numero_pedido', 'ENV-000047');

    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => 'Voy para allá'])
        ->assertCreated()
        ->assertJsonPath('mensajes.0.numero_pedido', 'ENV-000047')
        ->assertJsonPath('mensajes.1.numero_pedido', 'ENV-000047')
        ->assertJsonPath('respuestas_rapidas', ConductorMensaje::RESPUESTAS_RAPIDAS_CON_VIAJE);

    $this->actingAs($this->admin, 'usuario')->getJson('/api/v1/t/moto-uno/conductores/conversaciones')
        ->assertJsonPath('data.0.ultimo.numero_pedido', 'ENV-000047');

    // Termina el viaje: lo siguiente va sin folio y con las respuestas de sin viaje.
    tenancy()->initialize($this->tenant);
    Pedido::query()->where('id_conductor', $this->conductor->id_conductor)->update(['estado' => 'ENTREGADO']);
    tenancy()->end();

    $this->withToken($token)->getJson('/api/v1/t/moto-uno/conductor/mensajes')
        ->assertJsonPath('respuestas_rapidas', ConductorMensaje::RESPUESTAS_RAPIDAS);
    $this->actingAs($this->admin, 'usuario')->postJson(mensajesUrl(), ['texto' => 'Gracias'])
        ->assertJsonPath('numero_pedido', null);

    expect($viejo->numero_pedido)->toBe('PED-000046');
});

it('el repartidor manda como mucho 10 mensajes por minuto; el 11 se rechaza con 429 (RN-MD-57)', function () {
    $token = mensajesToken();

    for ($i = 1; $i <= ConductorMensaje::MAX_POR_MINUTO_REPARTIDOR; $i++) {
        $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => "Mensaje {$i}"])->assertCreated();
    }

    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => 'Mensaje 11'])
        ->assertStatus(429)
        ->assertJsonPath('message', 'Espera un momento antes de escribir otra vez');

    tenancy()->initialize($this->tenant);
    expect(ConductorMensaje::count())->toBe(10);
    tenancy()->end();

    $this->travel(61)->seconds();
    $this->withToken($token)->postJson('/api/v1/t/moto-uno/conductor/mensajes', ['texto' => 'Ya pasó el minuto'])->assertCreated();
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

/** Otro repartidor de la flotilla, con su estado. */
function mensajesOtroRepartidor(string $nombre, string $estado): Conductor
{
    $usuario = Usuario::create([
        'nombre' => $nombre, 'apellido_paterno' => 'Díaz', 'email' => strtolower($nombre).'@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);
    $conductor = Conductor::create([
        'id_usuario' => $usuario->id_usuario, 'numero_licencia' => 'LIC-'.$nombre, 'estado' => 'ACTIVO', 'disponibilidad' => 'DISPONIBLE',
    ]);
    ConductorEstado::create(['id_conductor' => $conductor->id_conductor, 'estado' => $estado, 'ultima_latitud' => 20.52, 'ultima_longitud' => -100.81]);

    return $conductor;
}

function mensajesPedido(string $numero, Conductor $conductor, string $estado, \Carbon\CarbonInterface $asignado): Pedido
{
    return Pedido::create([
        'numero_pedido' => $numero, 'nombre_solicitante' => 'Abdias', 'telefono_solicitante' => '4613581090',
        'direccion_recogida' => 'Sayer', 'latitud_recogida' => 20.54, 'longitud_recogida' => -100.82,
        'direccion_entrega' => 'Arce 200', 'latitud_entrega' => 20.53, 'longitud_entrega' => -100.81,
        'fecha_servicio' => now()->toDateString(), 'lo_antes_posible' => true, 'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO',
        'importe_envio' => 50, 'estado' => $estado, 'id_conductor' => $conductor->id_conductor, 'fecha_asignacion' => $asignado,
    ]);
}

function mensajesCrear(Conductor $conductor, string $texto, string $origen, ?\Carbon\CarbonInterface $creado = null, bool $leido = false): ConductorMensaje
{
    $mensaje = ConductorMensaje::create([
        'id_conductor' => $conductor->id_conductor, 'texto' => $texto, 'origen' => $origen,
        'leido_panel_en' => $leido ? now() : null,
    ]);
    if ($creado !== null) {
        $mensaje->forceFill(['created_at' => $creado])->save();
    }

    return $mensaje;
}

it('el botón 💬 lista a quien tiene mensajes de hoy, conectado o no, el más reciente primero y con sus respuestas sin abrir (RN-MD-40 a RN-MD-42)', function () {
    tenancy()->initialize($this->tenant);
    $desconectado = mensajesOtroRepartidor('Ana', 'OFFLINE');
    $soloAyer = mensajesOtroRepartidor('Ciro', 'ONLINE');
    mensajesOtroRepartidor('Dora', 'ONLINE'); // sin mensajes

    mensajesCrear($soloAyer, 'Ayer', ConductorMensaje::REPARTIDOR, ConductorMensaje::inicioDeHoy()->subMinute());
    mensajesCrear($this->conductor, '¿Todo bien?', ConductorMensaje::DESPACHADOR);
    mensajesCrear($this->conductor, 'Todo bien 👍', ConductorMensaje::REPARTIDOR, leido: true);
    mensajesCrear($desconectado, '¿Vienes?', ConductorMensaje::DESPACHADOR);
    mensajesCrear($desconectado, 'Problema con la moto', ConductorMensaje::REPARTIDOR);
    mensajesCrear($desconectado, 'Llámame', ConductorMensaje::REPARTIDOR);
    tenancy()->end();

    $this->actingAs($this->admin, 'usuario')->getJson('/api/v1/t/moto-uno/conductores/conversaciones')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id_conductor', $desconectado->id_conductor)
        ->assertJsonPath('data.0.nombre', 'Ana Díaz')
        ->assertJsonPath('data.0.conectado', false)
        ->assertJsonPath('data.0.sin_leer', 2)
        ->assertJsonPath('data.0.ultimo.texto', 'Llámame')
        ->assertJsonPath('data.0.ultimo.origen', ConductorMensaje::REPARTIDOR)
        ->assertJsonPath('data.0.color', fn ($color) => is_string($color) && $color !== '')
        ->assertJsonPath('data.1.id_conductor', $this->conductor->id_conductor)
        ->assertJsonPath('data.1.conectado', true)
        ->assertJsonPath('data.1.sin_leer', 0)
        ->assertJsonPath('data.1.ultimo.texto', 'Todo bien 👍');
});

it('lo de ayer no cuenta ni en el botón 💬 ni en el 📝 del globo (RN-MD-46)', function () {
    tenancy()->initialize($this->tenant);
    mensajesCrear($this->conductor, 'Ayer sin abrir', ConductorMensaje::REPARTIDOR, ConductorMensaje::inicioDeHoy()->subMinute());
    tenancy()->end();

    $this->actingAs($this->admin, 'usuario')->getJson('/api/v1/t/moto-uno/conductores/conversaciones')
        ->assertOk()
        ->assertJsonCount(0, 'data');
    $this->actingAs($this->admin, 'usuario')->getJson('/api/v1/t/moto-uno/conductores/activos')
        ->assertJsonPath('data.0.mensajes_sin_leer', 0);
});

it('la conversación de un repartidor desconectado se puede leer, marcar leída y escribirle (RN-MD-43 y RN-MD-54)', function () {
    tenancy()->initialize($this->tenant);
    $desconectado = mensajesOtroRepartidor('Ana', 'OFFLINE');
    mensajesCrear($desconectado, '¿Vienes?', ConductorMensaje::DESPACHADOR);
    mensajesCrear($desconectado, 'Problema con la moto', ConductorMensaje::REPARTIDOR);
    tenancy()->end();
    $url = '/api/v1/t/moto-uno/conductores/'.$desconectado->id_conductor.'/mensajes';

    $this->actingAs($this->admin, 'usuario')->getJson($url)
        ->assertOk()
        ->assertJsonCount(2, 'data');
    $this->actingAs($this->admin, 'usuario')->postJson($url.'/leidos')->assertOk();
    $this->actingAs($this->admin, 'usuario')->getJson('/api/v1/t/moto-uno/conductores/conversaciones')
        ->assertJsonPath('data.0.sin_leer', 0);
    $this->actingAs($this->admin, 'usuario')->postJson($url, ['texto' => 'Hola'])
        ->assertCreated();
});

it('la lista del botón 💬 es solo para el dueño y los despachadores (RN-MD-44)', function () {
    tenancy()->initialize($this->tenant);
    $despachador = Usuario::create([
        'nombre' => 'Mario', 'apellido_paterno' => 'Luna', 'email' => 'mario@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Despachador', 'estado' => 'Activo',
    ]);
    $repartidor = Usuario::where('email', 'beto@motouno.com')->first();
    tenancy()->end();

    $this->actingAs($despachador, 'usuario')->getJson('/api/v1/t/moto-uno/conductores/conversaciones')->assertOk();
    $this->actingAs($repartidor, 'usuario')->getJson('/api/v1/t/moto-uno/conductores/conversaciones')->assertForbidden();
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
