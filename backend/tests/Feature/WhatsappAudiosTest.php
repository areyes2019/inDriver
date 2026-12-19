<?php

use App\Console\Commands\PurgarMensajesWhatsapp;
use App\Http\Resources\Tenant\WhatsappMensajeResource;
use App\Models\Tenant;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\WhatsappNumero;
use App\Services\Whatsapp\AudiosWhatsapp;
use App\Services\Whatsapp\DuracionAudio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// spec tenant/031 v1.10, D33: los audios del cliente se pasan a texto con Gemini antes de que el bot
// conteste. Lo que el bot hace con ese texto se prueba en WhatsappAsistenteTest.

beforeEach(function () {
    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    config(['services.gemini.api_key' => 'llave-gemini', 'services.gemini.modelo_audio' => 'gemini-prueba']);
    Storage::fake('local');

    $this->tenant = Tenant::create([
        'nombre_comercial' => 'Moto Uno',
        'razon_social' => 'Moto Uno SA de CV',
        'slug' => 'moto-uno',
        'estado' => 'Activo',
    ]);
    $this->numero = WhatsappNumero::create([
        'phone_number_id' => 'NUM-1',
        'id_tenant' => $this->tenant->getTenantKey(),
        'access_token' => 'token-moto-uno',
    ]);

    tenancy()->initialize($this->tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::AUDIOS_WHATSAPP, 'Si');
    $this->conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID1', 'telefono' => '5214613581090']);
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

/** Un OGG con Opus mínimo: lo único que se lee es el pre-skip de la cabecera y el gránulo de la última página. */
function oggDe(float $segundos): string
{
    $preskip = 312;

    return 'OggS'."\x00\x02".pack('P', 0).str_repeat("\x00", 14).'OpusHead'."\x01\x01".pack('v', $preskip).str_repeat("\x00", 40)
        .'OggS'."\x00\x04".pack('P', $preskip + (int) round($segundos * 48000)).str_repeat("\x00", 20);
}

/** Meta entrega el audio en dos pasos y Gemini contesta `$gemini`. */
function fingirMetaYGemini(string $audio, mixed $gemini): void
{
    Http::fake([
        'graph.facebook.com/*/MEDIA-AUDIO' => Http::response(['url' => 'https://lookaside.fbsbx.com/audio', 'mime_type' => 'audio/ogg; codecs=opus']),
        'lookaside.fbsbx.com/*' => Http::response($audio),
        'generativelanguage.googleapis.com/*' => $gemini,
    ]);
}

function geminiDice(string $texto, int $tokensAudio = 480): array
{
    return [
        'candidates' => [['content' => ['parts' => [['text' => $texto]]]]],
        'usageMetadata' => ['promptTokensDetails' => [['modality' => 'TEXT', 'tokenCount' => 60], ['modality' => 'AUDIO', 'tokenCount' => $tokensAudio]]],
    ];
}

function audioDelCliente(WhatsappConversacion $conversacion): WhatsappMensaje
{
    return WhatsappMensaje::create([
        'id_conversacion' => $conversacion->id_conversacion,
        'wamid' => 'wamid.AUDIO'.uniqid(),
        'direccion' => WhatsappMensaje::ENTRANTE,
        'tipo' => WhatsappMensaje::TIPO_AUDIO,
        'archivo_mime' => 'audio/ogg; codecs=opus',
        'archivo_id_meta' => 'MEDIA-AUDIO',
        'enviado_en' => now(),
    ]);
}

it('mide la duración de un OGG y no adivina la de otro formato', function () {
    $duracion = new DuracionAudio;

    expect($duracion->segundos(oggDe(15.5)))->toEqualWithDelta(15.5, 0.01)
        ->and($duracion->segundos(oggDe(150)))->toEqualWithDelta(150.0, 0.01)
        ->and($duracion->segundos('ID3 esto es un mp3'))->toBeNull();
});

it('pasa el audio a texto con Gemini, lo guarda para el Panel y anota los segundos (RN-142, RN-147)', function () {
    fingirMetaYGemini(oggDe(15), Http::response(geminiDice('Quiero mandar un paquete de la Alameda a Las Insurgentes')));
    $mensaje = audioDelCliente($this->conversacion);

    app(AudiosWhatsapp::class)->preparar(collect([$mensaje]), $this->numero);

    $mensaje->refresh();
    expect($mensaje->texto)->toBe('Quiero mandar un paquete de la Alameda a Las Insurgentes')
        ->and($mensaje->audio_estado)->toBe(WhatsappMensaje::AUDIO_TRANSCRITO)
        ->and($mensaje->audio_segundos)->toBe(15)
        ->and($mensaje->archivo_ruta)->toEndWith('.ogg');
    Storage::disk('local')->assertExists($mensaje->archivo_ruta);

    Http::assertSent(fn (PeticionHttp $p) => str_contains($p->url(), 'models/gemini-prueba:generateContent')
        && $p->hasHeader('x-goog-api-key', 'llave-gemini')
        && $p['contents'][0]['parts'][1]['inlineData']['mimeType'] === 'audio/ogg'
        && base64_decode($p['contents'][0]['parts'][1]['inlineData']['data']) === oggDe(15));
});

it('usa el audio que ya se bajó para el Panel en vez de pedirlo otra vez a Meta', function () {
    fingirMetaYGemini('no debería pedirse', Http::response(geminiDice('Hola')));
    $mensaje = audioDelCliente($this->conversacion);
    Storage::disk('local')->put('whatsapp/1/audio.ogg', oggDe(5));
    $mensaje->update(['archivo_ruta' => 'whatsapp/1/audio.ogg']);

    app(AudiosWhatsapp::class)->preparar(collect([$mensaje]), $this->numero);

    expect($mensaje->fresh()->texto)->toBe('Hola');
    Http::assertNotSent(fn (PeticionHttp $p) => str_contains($p->url(), 'graph.facebook.com'));
});

it('un audio de más de 2 minutos no se manda a Gemini (RN-144)', function () {
    fingirMetaYGemini(oggDe(121), Http::response(geminiDice('no debería llegar')));
    $mensaje = audioDelCliente($this->conversacion);

    app(AudiosWhatsapp::class)->preparar(collect([$mensaje]), $this->numero);

    $mensaje->refresh();
    expect($mensaje->audio_estado)->toBe(WhatsappMensaje::AUDIO_LARGO)
        ->and($mensaje->texto)->toBeNull()
        ->and($mensaje->audio_segundos)->toBe(121)
        ->and($mensaje->archivo_ruta)->not->toBeNull();
    Http::assertNotSent(fn (PeticionHttp $p) => str_contains($p->url(), 'generativelanguage'));
});

it('un audio sin voz queda como vacío (RN-146)', function () {
    fingirMetaYGemini(oggDe(4), Http::response(geminiDice('SIN_VOZ')));
    $mensaje = audioDelCliente($this->conversacion);

    app(AudiosWhatsapp::class)->preparar(collect([$mensaje]), $this->numero);

    expect($mensaje->fresh()->audio_estado)->toBe(WhatsappMensaje::AUDIO_VACIO)
        ->and($mensaje->fresh()->texto)->toBeNull();
});

it('si Gemini falla o tarda demasiado, el audio queda como fallido (RN-145)', function (Closure $gemini) {
    fingirMetaYGemini(oggDe(10), $gemini);
    $mensaje = audioDelCliente($this->conversacion);

    app(AudiosWhatsapp::class)->preparar(collect([$mensaje]), $this->numero);

    expect($mensaje->fresh()->audio_estado)->toBe(WhatsappMensaje::AUDIO_FALLO)
        ->and($mensaje->fresh()->texto)->toBeNull();
})->with([
    'error de Gemini' => fn () => fn () => Http::response(['error' => ['message' => 'falló']], 500),
    'sin respuesta a tiempo' => fn () => fn () => throw new ConnectionException('tiempo agotado'),
]);

it('sin la llave de Gemini, el audio queda como fallido', function () {
    config(['services.gemini.api_key' => null]);
    fingirMetaYGemini(oggDe(10), Http::response(geminiDice('Hola')));
    $mensaje = audioDelCliente($this->conversacion);

    app(AudiosWhatsapp::class)->preparar(collect([$mensaje]), $this->numero);

    expect($mensaje->fresh()->audio_estado)->toBe(WhatsappMensaje::AUDIO_FALLO);
});

it('con el interruptor apagado no baja ni pasa a texto nada (RN-149)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::AUDIOS_WHATSAPP, 'No');
    Http::fake();
    $mensaje = audioDelCliente($this->conversacion);

    app(AudiosWhatsapp::class)->preparar(collect([$mensaje]), $this->numero);

    expect($mensaje->fresh()->audio_estado)->toBeNull();
    Http::assertNothingSent();
});

it('el Panel recibe el audio y lo que pasó al pasarlo a texto (RN-147)', function () {
    $mensaje = audioDelCliente($this->conversacion);
    $mensaje->update(['archivo_ruta' => 'whatsapp/1/audio.ogg', 'texto' => 'Hola', 'audio_estado' => WhatsappMensaje::AUDIO_TRANSCRITO]);

    $datos = (new WhatsappMensajeResource($mensaje->fresh()))->toArray(request());

    expect($datos['archivo']['estado'])->toBe('listo')
        ->and($datos['archivo']['ruta'])->toBe("t/moto-uno/whatsapp/archivos/{$mensaje->id_mensaje}")
        ->and($datos['audio_estado'])->toBe('TRANSCRITO')
        ->and($datos['texto'])->toBe('Hola');
});

it('a los 90 días se borran el audio y su texto (RN-148)', function () {
    $mensaje = audioDelCliente($this->conversacion);
    Storage::disk('local')->put('whatsapp/1/audio.ogg', oggDe(5));
    $mensaje->update(['archivo_ruta' => 'whatsapp/1/audio.ogg', 'texto' => 'Hola', 'audio_estado' => WhatsappMensaje::AUDIO_TRANSCRITO]);
    WhatsappMensaje::whereKey($mensaje->id_mensaje)->update(['created_at' => now()->subDays(91), 'enviado_en' => now()->subDays(91)]);
    tenancy()->end();

    $this->artisan(PurgarMensajesWhatsapp::class)->assertSuccessful();

    tenancy()->initialize($this->tenant);
    $mensaje->refresh();
    expect($mensaje->texto)->toBeNull()
        ->and($mensaje->archivo_ruta)->toBeNull()
        ->and((new WhatsappMensajeResource($mensaje))->toArray(request())['archivo']['estado'])->toBe('borrado');
    Storage::disk('local')->assertMissing('whatsapp/1/audio.ogg');
});
