<?php

use App\Events\Tenant\ConversacionWhatsappActualizada;
use App\Jobs\DescargarArchivoWhatsapp;
use App\Jobs\ProcesarMensajeWhatsapp;
use App\Jobs\RetomarBotWhatsapp;
use App\Models\Tenant;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\WhatsappAviso;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\Tenant\WhatsappSolicitud;
use App\Models\WhatsappNumero;
use App\Services\Whatsapp\ArchivosWhatsapp;
use App\Services\Whatsapp\ConversacionWhatsappService;
use App\Services\Whatsapp\WhatsappClient;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// spec tenant/031, etapa 7b: la bandeja de conversaciones del Panel.

beforeEach(function () {
    $this->withHeader('Referer', 'http://localhost:5173')
        ->withoutMiddleware(ValidateCsrfToken::class);

    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    config(['services.whatsapp.graph_version' => 'v23.0']);

    $this->tenant = Tenant::create([
        'nombre_comercial' => 'Moto Uno',
        'razon_social' => 'Moto Uno SA de CV',
        'slug' => 'moto-uno',
        'estado' => 'Activo',
    ]);

    WhatsappNumero::create([
        'phone_number_id' => 'NUM-A',
        'id_tenant' => $this->tenant->getTenantKey(),
        'access_token' => 'token-moto-uno',
    ]);

    tenancy()->initialize($this->tenant);

    $this->despachador = Usuario::create([
        'nombre' => 'Laura', 'apellido_paterno' => 'Torres', 'email' => 'laura@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Despachador', 'estado' => 'Activo',
    ]);
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

/** Una conversación con un mensaje del cliente de hace `$horas`. */
function conversacionConMensaje(string $usuario = 'MX.BSUID1', float $horas = 1, array $cambios = []): WhatsappConversacion
{
    $conversacion = WhatsappConversacion::create(array_merge(['usuario_whatsapp' => $usuario, 'telefono' => '5214619998877', 'nombre_perfil' => 'Abdi'], $cambios));
    WhatsappMensaje::create([
        'id_conversacion' => $conversacion->id_conversacion, 'wamid' => 'wamid.'.uniqid(), 'direccion' => WhatsappMensaje::ENTRANTE,
        'tipo' => 'text', 'texto' => 'Hola', 'enviado_en' => now()->subMinutes((int) ($horas * 60)),
    ]);

    return $conversacion;
}

function bandeja(string $ruta = ''): string
{
    return '/api/v1/t/moto-uno/whatsapp/conversaciones'.$ruta;
}

it('la ven el administrador y los despachadores, no un conductor', function () {
    $conductor = Usuario::create([
        'nombre' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'email' => 'pedro@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);

    $this->actingAs($conductor, 'usuario')->getJson(bandeja())->assertForbidden();
    $this->actingAs($this->despachador, 'usuario')->getJson(bandeja())->assertOk();
});

it('ordena por el último mensaje, marca a quien pidió una persona y los cuenta', function () {
    $vieja = conversacionConMensaje('MX.A', 3, ['pide_persona_en' => now()]);
    $nueva = conversacionConMensaje('MX.B', 1);
    WhatsappConversacion::create(['usuario_whatsapp' => 'MX.SIN-MENSAJES']);

    $lista = $this->actingAs($this->despachador, 'usuario')->getJson(bandeja())->assertOk()->json('data');

    expect(array_column($lista, 'id_conversacion'))->toBe([$nueva->id_conversacion, $vieja->id_conversacion])
        ->and($lista[1]['pide_persona'])->toBeTrue()
        ->and($lista[0]['ultimo_mensaje']['texto'])->toBe('Hola');

    $this->actingAs($this->despachador, 'usuario')->getJson(bandeja('/esperando'))->assertExactJson(['esperando' => 1]);
});

it('muestra el historial con su autor, el folio de los avisos, ubicaciones y textos borrados', function () {
    $cliente = Cliente::create(['nombre' => 'Abdias Reyes', 'telefono' => '4619998877', 'estado' => 'Activo']);
    $conversacion = conversacionConMensaje(cambios: ['id_cliente' => $cliente->id_cliente]);
    $pedido = Pedido::create([
        'numero_pedido' => 'PED-000012', 'estado' => 'TOMADO', 'nombre_solicitante' => 'Abdias', 'telefono_solicitante' => '4619998877',
        'direccion_recogida' => 'Hidalgo 10', 'direccion_entrega' => 'Morelos 20', 'fecha_servicio' => '2026-11-09',
        'lo_antes_posible' => true, 'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO', 'importe_envio' => 50,
    ]);
    WhatsappSolicitud::create(['id_conversacion' => $conversacion->id_conversacion, 'estado' => 'CONFIRMADA', 'id_pedido' => $pedido->id_pedido]);
    $base = ['id_conversacion' => $conversacion->id_conversacion, 'enviado_en' => now()];
    WhatsappMensaje::create([...$base, 'wamid' => 'wamid.UBI', 'direccion' => 'ENTRANTE', 'tipo' => 'location', 'latitud' => 20.52, 'longitud' => -100.81]);
    WhatsappMensaje::create([...$base, 'wamid' => 'wamid.AVISO', 'direccion' => 'SALIENTE', 'tipo' => WhatsappMensaje::TIPO_AVISO, 'texto' => 'Ya tenemos moto']);
    WhatsappAviso::create(['id_pedido' => $pedido->id_pedido, 'momento' => 'asignado', 'estado' => 'ENVIADO', 'wamid' => 'wamid.AVISO']);
    WhatsappMensaje::create([...$base, 'wamid' => 'wamid.PERSONA', 'direccion' => 'SALIENTE', 'tipo' => 'text', 'texto' => 'Voy', 'id_usuario' => $this->despachador->id_usuario]);
    WhatsappMensaje::create([...$base, 'wamid' => 'wamid.VIEJO', 'direccion' => 'ENTRANTE', 'tipo' => 'text', 'texto' => null, 'enviado_en' => now()->subDays(91)]);

    $detalle = $this->actingAs($this->despachador, 'usuario')->getJson(bandeja("/{$conversacion->id_conversacion}"))->assertOk()->json();
    $mensajes = $detalle['mensajes'];

    expect($detalle['nombre'])->toBe('Abdias Reyes')
        ->and($detalle['ventana_abierta'])->toBeTrue()
        ->and($detalle['pedidos'])->toBe([['id_pedido' => $pedido->id_pedido, 'numero_pedido' => 'PED-000012', 'estado' => 'TOMADO']])
        ->and(array_column($mensajes, 'autor'))->toBe(['cliente', 'cliente', 'aviso', 'persona', 'cliente'])
        ->and($mensajes[1]['mapa_url'])->toBe('https://www.google.com/maps?q=20.52,-100.81')
        ->and($mensajes[2]['folio'])->toBe('PED-000012')
        ->and($mensajes[3]['nombre_usuario'])->toBe('Laura Torres')
        ->and($mensajes[4]['borrado'])->toBeTrue()
        ->and($mensajes[0]['borrado'])->toBeFalse();
});

it('contestar manda el texto, lo firma, calla al bot dos horas y quita la marca', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.PANEL']]])]);
    $conversacion = conversacionConMensaje(cambios: ['pide_persona_en' => now()]);

    $this->actingAs($this->despachador, 'usuario')
        ->postJson(bandeja("/{$conversacion->id_conversacion}/mensajes"), ['texto' => ' Ya va el repartidor '])
        ->assertCreated()
        ->assertJsonPath('autor', 'persona');

    Http::assertSent(fn (PeticionHttp $p) => $p['to'] === '5214619998877' && $p['text']['body'] === 'Ya va el repartidor');

    $conversacion->refresh();
    expect(WhatsappMensaje::where('wamid', 'wamid.PANEL')->sole()->id_usuario)->toBe($this->despachador->id_usuario)
        ->and($conversacion->pide_persona_en)->toBeNull()
        ->and($conversacion->botPausado())->toBeTrue()
        ->and(abs($conversacion->bot_pausado_hasta->diffInMinutes(now()->addHours(2))))->toBeLessThan(1.0);
});

it('fuera de las 24 horas no deja contestar', function () {
    Http::fake();
    $conversacion = conversacionConMensaje(horas: 25);

    $this->actingAs($this->despachador, 'usuario')
        ->postJson(bandeja("/{$conversacion->id_conversacion}/mensajes"), ['texto' => 'Hola'])
        ->assertUnprocessable()
        ->assertJsonPath('message', fn (string $m) => str_contains($m, '24 horas'));

    $this->actingAs($this->despachador, 'usuario')
        ->getJson(bandeja("/{$conversacion->id_conversacion}"))
        ->assertJsonPath('ventana_abierta', false);

    Http::assertNothingSent();
});

it('si Meta rechaza la respuesta no la guarda y lo dice', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'falló']], 400)]);
    $conversacion = conversacionConMensaje();

    $this->actingAs($this->despachador, 'usuario')
        ->postJson(bandeja("/{$conversacion->id_conversacion}/mensajes"), ['texto' => 'Hola'])
        ->assertStatus(502);

    expect(WhatsappMensaje::where('direccion', 'SALIENTE')->count())->toBe(0)
        ->and($conversacion->fresh()->botPausado())->toBeFalse();
});

it('devolver al bot lo reactiva antes de las dos horas y contesta lo que quedó pendiente (031 v1.9, RN-137)', function () {
    Bus::fake([ProcesarMensajeWhatsapp::class]);
    $conversacion = conversacionConMensaje(cambios: ['pide_persona_en' => now(), 'pide_llamada_en' => now(), 'bot_pausado_hasta' => now()->addHours(2)]);

    $this->actingAs($this->despachador, 'usuario')
        ->postJson(bandeja("/{$conversacion->id_conversacion}/devolver-al-bot"))
        ->assertOk()
        ->assertJsonPath('bot_pausado_hasta', null);

    $conversacion->refresh();
    expect($conversacion->botPausado())->toBeFalse()
        ->and($conversacion->pide_persona_en)->toBeNull()
        ->and($conversacion->pide_llamada_en)->toBeNull();
    Bus::assertDispatched(ProcesarMensajeWhatsapp::class);
});

it('devolver al bot sin mensajes pendientes no le manda nada al cliente', function () {
    Bus::fake([ProcesarMensajeWhatsapp::class]);
    $conversacion = conversacionConMensaje(cambios: ['bot_pausado_hasta' => now()->addHours(2)]);
    WhatsappMensaje::create([
        'id_conversacion' => $conversacion->id_conversacion, 'wamid' => 'wamid.respuesta', 'direccion' => WhatsappMensaje::SALIENTE,
        'tipo' => 'text', 'texto' => 'Ya te atiendo', 'enviado_en' => now(),
    ]);

    $this->actingAs($this->despachador, 'usuario')
        ->postJson(bandeja("/{$conversacion->id_conversacion}/devolver-al-bot"))
        ->assertOk();

    Bus::assertNotDispatched(ProcesarMensajeWhatsapp::class);
});

it('contestar desde la bandeja quita la marca de llamada pedida (031 v1.9, RN-111)', function () {
    $conversacion = conversacionConMensaje(cambios: ['pide_llamada_en' => now()]);
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.salida']]])]);

    $this->actingAs($this->despachador, 'usuario')
        ->postJson(bandeja("/{$conversacion->id_conversacion}/mensajes"), ['texto' => 'Ahorita te marco'])
        ->assertCreated();

    expect($conversacion->fresh()->pide_llamada_en)->toBeNull();
});

it('si nadie contesta en 10 minutos durante la pausa, el bot retoma la conversación (031 v1.9, RN-138)', function () {
    Bus::fake([ProcesarMensajeWhatsapp::class]);
    $conversacion = conversacionConMensaje(cambios: ['pide_persona_en' => now(), 'bot_pausado_hasta' => now()->addHours(2)]);
    $mensaje = $conversacion->mensajes()->sole();

    (new RetomarBotWhatsapp($this->tenant, WhatsappNumero::sole()->id_numero, $mensaje->id_mensaje))->handle();

    expect($conversacion->fresh()->botPausado())->toBeFalse()
        // Sigue marcada para que la vean en la bandeja.
        ->and($conversacion->fresh()->pide_persona_en)->not->toBeNull();
    Bus::assertDispatched(ProcesarMensajeWhatsapp::class);
});

it('si una persona contestó antes de los 10 minutos, la pausa sigue', function () {
    Bus::fake([ProcesarMensajeWhatsapp::class]);
    $conversacion = conversacionConMensaje(cambios: ['bot_pausado_hasta' => now()->addHours(2)]);
    $mensaje = $conversacion->mensajes()->sole();
    WhatsappMensaje::create([
        'id_conversacion' => $conversacion->id_conversacion, 'wamid' => 'wamid.persona', 'direccion' => WhatsappMensaje::SALIENTE,
        'tipo' => 'text', 'texto' => 'Hola, soy Laura', 'enviado_en' => now(),
    ]);

    (new RetomarBotWhatsapp($this->tenant, WhatsappNumero::sole()->id_numero, $mensaje->id_mensaje))->handle();

    expect($conversacion->fresh()->botPausado())->toBeTrue();
    Bus::assertNotDispatched(ProcesarMensajeWhatsapp::class);
});

it('con el bot pausado, el mensaje del cliente queda atendido sin respuesta y se revisa a los 10 minutos', function () {
    Http::fake();
    Bus::fake([RetomarBotWhatsapp::class]);
    $conversacion = conversacionConMensaje(cambios: ['bot_pausado_hasta' => now()->addHour()]);
    $mensaje = $conversacion->mensajes()->sole();

    (new ProcesarMensajeWhatsapp($this->tenant, WhatsappNumero::sole()->id_numero, $mensaje->id_mensaje))
        ->handle(app(WhatsappClient::class), app(ConversacionWhatsappService::class));

    Http::assertNothingSent();
    expect($mensaje->fresh()->respondido_en)->not->toBeNull();
    Bus::assertDispatched(RetomarBotWhatsapp::class);
});

it('avisa al canal del Panel, no al de los conductores, cuando la conversación cambia', function () {
    Event::fake([ConversacionWhatsappActualizada::class]);
    $conversacion = conversacionConMensaje();
    Event::assertDispatchedTimes(ConversacionWhatsappActualizada::class, 1);

    $conversacion->update(['nombre_perfil' => 'Otro']);
    Event::assertDispatchedTimes(ConversacionWhatsappActualizada::class, 1);

    $conversacion->update(['pide_persona_en' => now()]);
    Event::assertDispatched(ConversacionWhatsappActualizada::class, function (ConversacionWhatsappActualizada $e) use ($conversacion) {
        return $e->idConversacion === $conversacion->id_conversacion
            && $e->broadcastOn()[0]->name === 'private-tenant.moto-uno.panel'
            && $e->broadcastWith() === ['id_conversacion' => $conversacion->id_conversacion, 'esperando' => 1];
    });
});

// spec tenant/047, Fase 4 (D-41, D-42) y spec 031, RN-91 y RN-92: pestañas y no leídos.

it('separa las pestañas Activos, En espera y Cerradas, y En espera gana a Activos', function () {
    $activa = conversacionConMensaje('MX.ACTIVA', 1);
    $espera = conversacionConMensaje('MX.ESPERA', 1, ['pide_persona_en' => now()]);
    $cerrada = conversacionConMensaje('MX.CERRADA', 30);

    foreach (['activos' => $activa, 'espera' => $espera, 'cerradas' => $cerrada] as $pestana => $conversacion) {
        $respuesta = $this->actingAs($this->despachador, 'usuario')->getJson(bandeja("?pestana={$pestana}"))->assertOk();

        expect(array_column($respuesta->json('data'), 'id_conversacion'))->toBe([$conversacion->id_conversacion])
            ->and($respuesta->json('meta.pestanas'))->toBe(['activos' => 1, 'espera' => 1, 'cerradas' => 1]);
    }

    $fila = $this->actingAs($this->despachador, 'usuario')->getJson(bandeja('?pestana=activos'))->json('data.0');
    expect($fila['es_cliente'])->toBeFalse()
        ->and($fila['ventana_vence_en'])->not->toBeNull();
});

it('cuenta los mensajes del cliente que nadie ha leído y los apaga para toda la flotilla', function () {
    $conversacion = conversacionConMensaje('MX.LEER', 1);
    $base = ['id_conversacion' => $conversacion->id_conversacion, 'direccion' => WhatsappMensaje::ENTRANTE, 'tipo' => 'text', 'enviado_en' => now()];
    $visto = WhatsappMensaje::create([...$base, 'wamid' => 'wamid.L1', 'texto' => 'Uno']);
    WhatsappMensaje::create([...$base, 'wamid' => 'wamid.L2', 'texto' => 'Dos']);
    // Lo que escribe el bot no cuenta como no leído.
    WhatsappMensaje::create([...$base, 'wamid' => 'wamid.L3', 'direccion' => WhatsappMensaje::SALIENTE, 'texto' => 'Bot']);

    expect($this->actingAs($this->despachador, 'usuario')->getJson(bandeja())->json('data.0.no_leidos'))->toBe(3);

    $this->actingAs($this->despachador, 'usuario')
        ->postJson(bandeja("/{$conversacion->id_conversacion}/leida"), ['id_mensaje' => $visto->id_mensaje])
        ->assertOk();
    expect($this->actingAs($this->despachador, 'usuario')->getJson(bandeja())->json('data.0.no_leidos'))->toBe(1);

    // Nunca retrocede, ni acepta un mensaje de otra conversación.
    $otra = conversacionConMensaje('MX.OTRA', 1);
    $this->actingAs($this->despachador, 'usuario')
        ->postJson(bandeja("/{$conversacion->id_conversacion}/leida"), ['id_mensaje' => $otra->mensajes()->value('id_mensaje')])
        ->assertOk();
    $this->actingAs($this->despachador, 'usuario')
        ->postJson(bandeja("/{$conversacion->id_conversacion}/leida"), ['id_mensaje' => 1])
        ->assertOk();

    expect($conversacion->fresh()->id_ultimo_mensaje_leido)->toBe($visto->id_mensaje);
});

// spec tenant/047, Fase 5 (D-45 a D-47) y spec 031, RN-95 a RN-98: archivos en el chat.

it('baja la imagen del cliente, la guarda en privado y solo la entrega con sesión de la flotilla', function () {
    Storage::fake('local');
    Http::fake([
        'graph.facebook.com/*/MEDIA-1' => Http::response(['url' => 'https://lookaside.fbsbx.com/foto', 'mime_type' => 'image/jpeg']),
        'lookaside.fbsbx.com/*' => Http::response('BYTES-DE-LA-FOTO'),
    ]);
    $conversacion = conversacionConMensaje();
    $foto = WhatsappMensaje::create([
        'id_conversacion' => $conversacion->id_conversacion, 'wamid' => 'wamid.FOTO', 'direccion' => WhatsappMensaje::ENTRANTE,
        'tipo' => 'image', 'archivo_mime' => 'image/jpeg', 'enviado_en' => now(),
    ]);

    expect($this->actingAs($this->despachador, 'usuario')->getJson(bandeja("/{$conversacion->id_conversacion}"))->json('mensajes.1.archivo.estado'))
        ->toBe('descargando');

    $numero = WhatsappNumero::where('phone_number_id', 'NUM-A')->sole();
    DescargarArchivoWhatsapp::dispatchSync($this->tenant, $numero->id_numero, $foto->id_mensaje, 'MEDIA-1');

    $archivo = $this->actingAs($this->despachador, 'usuario')->getJson(bandeja("/{$conversacion->id_conversacion}"))->json('mensajes.1.archivo');
    expect($archivo['estado'])->toBe('listo')
        ->and($archivo['ruta'])->toBe("t/moto-uno/whatsapp/archivos/{$foto->id_mensaje}");

    $this->actingAs($this->despachador, 'usuario')->get("/api/v1/{$archivo['ruta']}")->assertOk()->assertStreamedContent('BYTES-DE-LA-FOTO');

    $conductor = Usuario::create([
        'nombre' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'email' => 'pedro@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);
    $this->actingAs($conductor, 'usuario')->get("/api/v1/{$archivo['ruta']}")->assertForbidden();
});

it('manda una imagen con el texto como pie y la deja a la vista en el chat', function () {
    Storage::fake('local');
    Http::fake([
        'graph.facebook.com/*/media' => Http::response(['id' => 'MEDIA-SUBIDA']),
        'graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.IMAGEN']]]),
    ]);
    $conversacion = conversacionConMensaje();

    $this->actingAs($this->despachador, 'usuario')
        ->post(bandeja("/{$conversacion->id_conversacion}/mensajes"), [
            'texto' => 'Así quedó',
            'archivo' => UploadedFile::fake()->image('entrega.jpg'),
        ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('tipo', 'image')
        ->assertJsonPath('archivo.estado', 'listo');

    Http::assertSent(fn (PeticionHttp $p) => str_ends_with($p->url(), '/messages')
        && $p['type'] === 'image' && $p['image'] === ['id' => 'MEDIA-SUBIDA', 'caption' => 'Así quedó']);
    expect(WhatsappMensaje::where('wamid', 'wamid.IMAGEN')->sole()->archivo_nombre)->toBe('entrega.jpg');
});

it('no manda archivos de otro tipo ni más grandes que el tope', function (string $nombre, int $kilobytes) {
    Http::fake();
    $conversacion = conversacionConMensaje();

    $this->actingAs($this->despachador, 'usuario')
        ->post(bandeja("/{$conversacion->id_conversacion}/mensajes"), [
            'archivo' => UploadedFile::fake()->create($nombre, $kilobytes),
        ], ['Accept' => 'application/json'])
        ->assertUnprocessable();

    Http::assertNothingSent();
})->with([
    'un programa' => ['instalador.exe', 10],
    'un PDF de más de 20 MB' => ['contrato.pdf', 21 * 1024],
    'una imagen de más de 5 MB' => ['foto.png', 6 * 1024],
]);

it('a los 90 días borra el archivo y el mensaje queda como borrado', function () {
    $conversacion = conversacionConMensaje();
    $viejo = WhatsappMensaje::create([
        'id_conversacion' => $conversacion->id_conversacion, 'wamid' => 'wamid.VIEJA', 'direccion' => WhatsappMensaje::ENTRANTE,
        'tipo' => 'image', 'enviado_en' => now()->subDays(91),
    ]);
    $viejo->forceFill(['created_at' => now()->subDays(91)])->save();
    app(ArchivosWhatsapp::class)->guardar($viejo, 'BYTES', 'vieja.jpg', 'image/jpeg');
    $ruta = $viejo->fresh()->archivo_ruta;
    expect(Storage::disk('local')->exists($ruta))->toBeTrue();
    tenancy()->end();

    $this->artisan('whatsapp:purgar-mensajes')->assertSuccessful();

    tenancy()->initialize($this->tenant);
    expect(Storage::disk('local')->exists($ruta))->toBeFalse()
        ->and($viejo->fresh()->archivo_ruta)->toBeNull();
    expect($this->actingAs($this->despachador, 'usuario')->getJson(bandeja("/{$conversacion->id_conversacion}"))->json('mensajes.1'))
        ->borrado->toBeTrue()
        ->archivo->estado->toBe('borrado');
});

it('marca la etapa comercial de un prospecto y su prueba o cotización abierta (049, RN-55 y RN-56)', function () {
    $prospecto = conversacionConMensaje('MX.A', 1, ['estado_comercial' => WhatsappConversacion::ESTADO_EN_PRUEBA]);
    WhatsappSolicitud::create(['id_conversacion' => $prospecto->id_conversacion, 'estado' => WhatsappSolicitud::ABIERTA, 'modo' => WhatsappSolicitud::SIMULACION]);
    $cliente = Cliente::create(['nombre' => 'Ana', 'telefono' => '4610000000', 'estado' => 'Activo']);
    conversacionConMensaje('MX.B', 2, ['estado_comercial' => WhatsappConversacion::ESTADO_INFORMADO, 'id_cliente' => $cliente->id_cliente]);

    $lista = collect($this->actingAs($this->despachador, 'usuario')->getJson(bandeja())->assertOk()->json('data'))
        ->sortBy(fn (array $c) => $c['id_conversacion'] === $prospecto->id_conversacion ? 0 : 1)->values();
    $detalle = $this->actingAs($this->despachador, 'usuario')->getJson(bandeja("/{$prospecto->id_conversacion}"))->assertOk();

    expect($lista[0]['estado_comercial'])->toBe(WhatsappConversacion::ESTADO_EN_PRUEBA)
        ->and($lista[0]['hoja_comercial'])->toBe(WhatsappSolicitud::SIMULACION)
        // Con cliente, la etapa comercial ya no se muestra.
        ->and($lista[1]['estado_comercial'])->toBeNull()
        ->and($lista[1]['hoja_comercial'])->toBeNull()
        ->and($detalle->json('hoja_comercial'))->toBe(WhatsappSolicitud::SIMULACION)
        ->and($detalle->json('pedidos'))->toBe([]);
});
