<?php

use Anthropic\Client;
use App\Jobs\ProcesarMensajeWhatsapp;
use App\Jobs\RetomarBotWhatsapp;
use App\Models\Tenant;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\Tenant\WhatsappSolicitud;
use App\Models\WhatsappNumero;
use App\Services\Agente\AgenteLogisticaService;
use App\Services\ModificacionRuta\ModificacionRutaService;
use App\Services\Whatsapp\ConversacionWhatsappService;
use App\Services\Whatsapp\DetectorRespuestaAutomatica;
use App\Services\Whatsapp\ExtractorPedidoIA;
use App\Services\Whatsapp\RespuestaBot;
use App\Services\Whatsapp\WhatsappClient;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as RespuestaPsr;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/WhatsappBotAyudantes.php';

uses(RefreshDatabase::class);

// spec tenant/031 v1.21, D44: las respuestas automáticas de los negocios reciben solo una despedida.

const FUERA_DE_HORARIO = 'Gracias por tu mensaje. En este momento estamos fuera de horario, te responderemos a la brevedad.';

const DESPEDIDA_AUTOMATICA = '¡Gracias! Aquí estamos cuando lo necesites 🏍️';

beforeEach(function () {
    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    config([
        'services.google_maps.key' => 'llave-de-maps',
        'services.whatsapp.graph_version' => 'v23.0',
        'services.whatsapp.frases_al_azar' => false,
    ]);

    $this->tenant = Tenant::create([
        'nombre_comercial' => 'Moto Uno', 'razon_social' => 'Moto Uno SA de CV', 'slug' => 'moto-uno', 'estado' => 'Activo',
    ]);
    $this->numero = WhatsappNumero::create([
        'phone_number_id' => 'NUM-A', 'id_tenant' => $this->tenant->getTenantKey(), 'access_token' => 'token-moto-uno',
    ]);
    tenancy()->initialize($this->tenant);

    $this->conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID1', 'telefono' => '5214613581090']);

    Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.bot.'.uniqid()]]])]);
    googleResponde(lugaresDeCelaya());
    placesResponde([]);
    enlacesResponden([]);
    fingirGoogle();
    hayMotos(true);
    detectorContesta();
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
 * Lo que la IA contesta, en orden, a los textos sospechosos: si, no, duda o `null` si la API falla.
 * Devuelve las consultas hechas.
 */
function detectorContesta(?string ...$respuestas): ArrayObject
{
    $consultas = new ArrayObject;
    $pila = HandlerStack::create(new MockHandler(array_map(fn (?string $dice) => $dice === null
        ? new RespuestaPsr(500, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"api_error","message":"falló"}}')
        : new RespuestaPsr(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'content' => [['type' => 'text', 'text' => json_encode(['automatica' => $dice])]],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ])), $respuestas)));
    $pila->push(Middleware::history($consultas));

    app()->instance(Client::class, new Client(apiKey: 'llave', requestOptions: ['transporter' => new Guzzle(['handler' => $pila, 'http_errors' => false])]));

    return $consultas;
}

function llega(string $texto, array $cambios = []): WhatsappMensaje
{
    return WhatsappMensaje::create(array_merge([
        'id_conversacion' => test()->conversacion->id_conversacion, 'wamid' => 'wamid.'.uniqid(), 'direccion' => WhatsappMensaje::ENTRANTE,
        'tipo' => 'text', 'texto' => $texto, 'enviado_en' => now(),
    ], $cambios));
}

function procesa(WhatsappMensaje $mensaje, bool $retomar = false): void
{
    (new ProcesarMensajeWhatsapp(test()->tenant, test()->numero->id_numero, $mensaje->id_mensaje, $retomar))
        ->handle(app(WhatsappClient::class), app(ConversacionWhatsappService::class));
}

/** @return list<string> */
function loQueDijoElBot(): array
{
    return WhatsappMensaje::where('direccion', WhatsappMensaje::SALIENTE)
        ->where('tipo', '!=', WhatsappMensaje::TIPO_AVISO)->orderBy('id_mensaje')->pluck('texto')->all();
}

function nadieExtrae(): void
{
    test()->mock(ExtractorPedidoIA::class)->shouldNotReceive('extraer');
}

function envioEnCurso(): Pedido
{
    $pedido = Pedido::create([
        'numero_pedido' => 'PED-000056', 'estado' => 'PENDIENTE', 'nombre_solicitante' => 'Alan', 'telefono_solicitante' => '4611234567',
        'direccion_recogida' => 'Hidalgo 10', 'direccion_entrega' => 'Morelos 20', 'fecha_servicio' => now()->toDateString(),
        'lo_antes_posible' => true, 'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO', 'importe_envio' => 50,
    ]);
    WhatsappSolicitud::create(['id_conversacion' => test()->conversacion->id_conversacion, 'estado' => 'CONFIRMADA', 'id_pedido' => $pedido->id_pedido]);

    return $pedido;
}

it('a la respuesta automática de un aviso solo le contesta la despedida y no abre un pedido (RN-186 y RN-190)', function () {
    nadieExtrae();
    $consultas = detectorContesta();
    llega('Tienes un pedido no. 0056', ['direccion' => WhatsappMensaje::SALIENTE, 'tipo' => WhatsappMensaje::TIPO_AVISO]);

    $mensaje = llega(FUERA_DE_HORARIO);
    procesa($mensaje);

    expect(loQueDijoElBot())->toBe([DESPEDIDA_AUTOMATICA])
        ->and($mensaje->fresh()->automatico)->toBeTrue()
        ->and($mensaje->fresh()->respondido_en)->not->toBeNull()
        ->and(WhatsappSolicitud::count())->toBe(0)
        ->and(Cliente::count())->toBe(0)
        ->and((int) $this->conversacion->fresh()->visitas)->toBe(0)
        ->and($consultas)->toHaveCount(0);
});

it('se despide una sola vez cada 24 horas (RN-187)', function () {
    nadieExtrae();

    procesa(llega(FUERA_DE_HORARIO));
    $this->travel(23)->hours();
    $segunda = llega(FUERA_DE_HORARIO);
    procesa($segunda);

    expect(loQueDijoElBot())->toHaveCount(1)->and($segunda->fresh()->respondido_en)->not->toBeNull();

    $this->travel(2)->hours();
    procesa(llega(FUERA_DE_HORARIO));

    expect(loQueDijoElBot())->toBe([DESPEDIDA_AUTOMATICA, DESPEDIDA_AUTOMATICA]);
});

it('atiende normal a la persona que escribe después de la despedida (RN-188)', function () {
    iaDevuelve(['intencion' => 'pedido_envio']);

    procesa(llega(FUERA_DE_HORARIO));
    procesa(llega('Hola, quiero un envío'));

    expect(count(loQueDijoElBot()))->toBeGreaterThan(1)->and(WhatsappSolicitud::count())->toBe(1);
});

it('si llegan juntos uno automático y uno real, contesta solo el real (RN-189)', function (bool $primeroElReal) {
    $leido = null;
    $this->mock(ConversacionWhatsappService::class)->shouldReceive('atender')->once()
        ->andReturnUsing(function ($conversacion, $pendientes) use (&$leido) {
            $leido = $pendientes->pluck('texto')->all();

            return new RespuestaBot('¿A dónde va?');
        });

    $textos = [FUERA_DE_HORARIO, 'Quiero mandar un pastel'];
    $mensajes = array_map(fn (string $t) => llega($t), $primeroElReal ? array_reverse($textos) : $textos);
    array_map(fn (WhatsappMensaje $m) => procesa($m), $mensajes);

    expect($leido)->toBe(['Quiero mandar un pastel'])
        ->and(loQueDijoElBot())->toBe(['¿A dónde va?'])
        ->and(WhatsappMensaje::where('direccion', WhatsappMensaje::ENTRANTE)->whereNull('respondido_en')->count())->toBe(0);
})->with(['primero el automático' => false, 'primero el real' => true]);

it('distingue los textos claros, los de una persona y los que decide la IA (RN-182 a RN-184)', function (string $texto, ?string $ia, bool $esperado) {
    $consultas = detectorContesta(...($ia !== null ? [$ia] : []));

    expect(app(DetectorRespuestaAutomatica::class)->esAutomatico($texto))->toBe($esperado)
        ->and($consultas)->toHaveCount($ia !== null ? 1 : 0);
})->with([
    'ausencia de fábrica' => ['Gracias por tu mensaje. En este momento no podemos responder, pero lo haremos lo antes posible.', null, true],
    'bienvenida' => ['¡Gracias por comunicarte con Tacos El Güero! ¿Cómo podemos ayudarte?', null, true],
    'solo el agradecimiento' => ['Gracias por tu mensaje', 'si', true],
    'agradece y pide' => ['Gracias por tu mensaje, quiero un envío', 'no', false],
    'frase clara que además pide' => ['Gracias por comunicarte, necesito una moto', 'no', false],
    'duda' => ['Gracias por escribir', 'duda', false],
    'no disponible' => ['Hola, no estoy disponible por ahora', 'si', true],
    'persona' => ['Hola, quiero mandar un pastel a Morelos 20', null, false],
    'gracias' => ['Gracias', null, false],
    'dato suelto' => ['Alan', null, false],
    'pregunta el horario' => ['¿Qué horario tienen?', null, false],
]);

it('si la IA falla, el mensaje sigue el flujo de siempre (RN-184)', function () {
    detectorContesta(null, null);
    iaDevuelve(['intencion' => 'saludo_o_charla', 'sentido' => 'no_dicho']);

    $mensaje = llega('Gracias por tu mensaje');
    procesa($mensaje);

    expect($mensaje->fresh()->automatico)->toBeNull()
        ->and(loQueDijoElBot())->not->toContain(DESPEDIDA_AUTOMATICA)->not->toBeEmpty();
});

it('con un envío en curso no la anota como nota para el repartidor (RN-190)', function () {
    nadieExtrae();
    envioEnCurso();

    procesa(llega(FUERA_DE_HORARIO));

    expect(PedidoNota::count())->toBe(0)->and(loQueDijoElBot())->toBe([DESPEDIDA_AUTOMATICA]);
});

it('no mueve un pedido a medias y la siguiente respuesta contesta la pregunta que quedó (RN-190 y RN-191)', function () {
    $preguntas = [];
    WhatsappSolicitud::create(['id_conversacion' => $this->conversacion->id_conversacion, 'estado' => 'ABIERTA', 'sentido' => 'ENVIAR', 'paso' => 'destinatario_nombre', 'descripcion_paquete' => 'Un pastel']);
    llega('¿Quién lo recibe?', ['direccion' => WhatsappMensaje::SALIENTE]);
    iaDevuelve(['destinatario_nombre' => 'Alan']);
    $extraccion = app(ExtractorPedidoIA::class)->extraer([], null, '');
    $this->mock(ExtractorPedidoIA::class)->shouldReceive('extraer')->once()
        ->andReturnUsing(function (array $hoja, ?string $pregunta) use (&$preguntas, $extraccion) {
            $preguntas[] = $pregunta;

            return $extraccion;
        });

    procesa(llega(FUERA_DE_HORARIO));
    expect(solicitud()->paso)->toBe('destinatario_nombre');

    procesa(llega('Alan'));

    expect($preguntas)->toBe(['¿Quién lo recibe?'])->and(solicitud()->destinatario_nombre)->toBe('Alan');
});

it('con un cambio de ruta esperando no le pide usar los botones (RN-192)', function () {
    nadieExtrae();
    $this->partialMock(ModificacionRutaService::class)->shouldReceive('textoSinBoton')->andReturn('Usa los botones');

    procesa(llega(FUERA_DE_HORARIO));

    expect(loQueDijoElBot())->toBe([DESPEDIDA_AUTOMATICA]);
});

it('con una persona atendiendo no se despide ni programa que el bot retome (RN-193)', function () {
    nadieExtrae();
    Bus::fake([RetomarBotWhatsapp::class]);
    $this->conversacion->update(['bot_pausado_hasta' => now()->addHour()]);

    $mensaje = llega(FUERA_DE_HORARIO);
    procesa($mensaje);

    expect(loQueDijoElBot())->toBe([])
        ->and($mensaje->fresh()->respondido_en)->not->toBeNull()
        ->and($this->conversacion->fresh()->botPausado())->toBeTrue();
    Bus::assertNotDispatched(RetomarBotWhatsapp::class);
});

it('al retomar contesta lo de la persona aunque después llegara uno automático (RN-193)', function () {
    Bus::fake([ProcesarMensajeWhatsapp::class]);
    $this->conversacion->update(['bot_pausado_hasta' => now()->addHour()]);
    $real = llega('Quiero un envío');
    llega(FUERA_DE_HORARIO, ['automatico' => true]);

    (new RetomarBotWhatsapp($this->tenant, $this->numero->id_numero, $real->id_mensaje))->handle();

    Bus::assertDispatched(ProcesarMensajeWhatsapp::class, fn ($job) => (fn () => $this->idMensaje)->call($job) === $real->id_mensaje);
});

it('"Volver al bot" no contesta si lo único pendiente es automático (RN-193)', function () {
    Bus::fake([ProcesarMensajeWhatsapp::class]);
    $this->conversacion->update(['bot_pausado_hasta' => now()->addHour()]);
    llega(FUERA_DE_HORARIO, ['automatico' => true]);
    $despachador = Usuario::create([
        'nombre' => 'Laura', 'apellido_paterno' => 'Torres', 'email' => 'laura@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Despachador', 'estado' => 'Activo',
    ]);

    $this->withHeader('Referer', 'http://localhost:5173')->withoutMiddleware(ValidateCsrfToken::class)
        ->actingAs($despachador, 'usuario')
        ->postJson("/api/v1/t/moto-uno/whatsapp/conversaciones/{$this->conversacion->id_conversacion}/devolver-al-bot")
        ->assertOk();

    Bus::assertNotDispatched(ProcesarMensajeWhatsapp::class);
});

it('tampoco llega al agente de ventas ni al de logística (RN-192)', function () {
    nadieExtrae();
    Cliente::create(['nombre' => 'Tacos El Güero', 'telefono' => '4613581090', 'estado' => 'Activo']);
    ConfiguracionTenant::establecer('agente_logistica', 'Si');
    ConfiguracionTenant::establecer('agente_ventas_whatsapp', 'Si');
    $this->mock(AgenteLogisticaService::class)->shouldNotReceive('atender');

    procesa(llega(FUERA_DE_HORARIO));

    expect(loQueDijoElBot())->toBe([DESPEDIDA_AUTOMATICA])->and(WhatsappSolicitud::count())->toBe(0);
});

it('BAJA sigue funcionando y no se revisa (RN-192)', function () {
    $consultas = detectorContesta();
    nadieExtrae();

    procesa(llega('BAJA'));

    expect(loQueDijoElBot()[0])->toContain('ya no te escribiremos')->and($consultas)->toHaveCount(0);
    Http::assertSent(fn (PeticionHttp $p) => str_contains($p->url(), 'graph.facebook.com'));
});
