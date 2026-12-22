<?php

use App\Models\Tenant;
use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\AgenteObjetivo;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

// spec tenant/047 v1.4 y spec 050 (parte 3b): las respuestas del agente de logística en la bandeja.

beforeEach(function () {
    $this->withHeader('Referer', 'http://localhost:5173')
        ->withoutMiddleware(ValidateCsrfToken::class);

    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    $this->tenant = Tenant::create([
        'nombre_comercial' => 'Moto Uno',
        'razon_social' => 'Moto Uno SA de CV',
        'slug' => 'moto-uno',
        'estado' => 'Activo',
    ]);
    tenancy()->initialize($this->tenant);

    $this->despachador = Usuario::create([
        'nombre' => 'Laura', 'apellido_paterno' => 'Torres', 'email' => 'laura@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Despachador', 'estado' => 'Activo',
    ]);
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

function mensajeDeLaPlatica(WhatsappConversacion $conversacion, string $direccion, string $texto): WhatsappMensaje
{
    static $numero = 0;
    $numero++;

    return WhatsappMensaje::create([
        'id_conversacion' => $conversacion->id_conversacion, 'wamid' => "wamid.{$numero}", 'direccion' => $direccion,
        'tipo' => 'text', 'texto' => $texto, 'enviado_en' => now(),
    ]);
}

it('marca las respuestas del agente y los respaldos con su detalle, sin la entrada de las herramientas', function () {
    $c = $this->conversacion;
    $pregunta = mensajeDeLaPlatica($c, WhatsappMensaje::ENTRANTE, 'Mando un pastel a Morelos 20');
    $objetivo = AgenteObjetivo::create(['id_conversacion' => $c->id_conversacion, 'tipo' => 'pedir_envio', 'descripcion' => 'Mandar un pastel', 'estado' => 'esperando_autorizacion']);
    AgenteEjecucion::create([
        'id_conversacion' => $c->id_conversacion, 'id_mensaje' => $pregunta->id_mensaje, 'resultado' => AgenteEjecucion::RESPONDIO,
        'pasos' => [
            'herramientas' => [
                ['herramienta' => 'ubicar_direccion', 'entrada' => ['direccion' => 'Morelos 20'], 'estado' => 'ok'],
                ['herramienta' => 'mostrar_resumen', 'estado' => 'error', 'codigo' => 'HOJA_INCOMPLETA'],
            ],
            'objetivos' => [$objetivo->id_objetivo],
        ],
        'ms' => 3400, 'costo_usd' => 0.0021,
    ]);
    $frase = mensajeDeLaPlatica($c, WhatsappMensaje::SALIENTE, 'Revisa el resumen');
    $resumen = mensajeDeLaPlatica($c, WhatsappMensaje::SALIENTE, 'Envías: Un pastel');

    $hola = mensajeDeLaPlatica($c, WhatsappMensaje::ENTRANTE, 'Hola');
    AgenteEjecucion::create(['id_conversacion' => $c->id_conversacion, 'id_mensaje' => $hola->id_mensaje, 'resultado' => AgenteEjecucion::RESPALDO, 'detalle' => 'falla_api']);
    $respaldo = mensajeDeLaPlatica($c, WhatsappMensaje::SALIENTE, '¡Hola! ¿Qué necesitas?');

    mensajeDeLaPlatica($c, WhatsappMensaje::ENTRANTE, 'Gracias');
    $delBot = mensajeDeLaPlatica($c, WhatsappMensaje::SALIENTE, 'De nada');

    $mensajes = collect($this->actingAs($this->despachador, 'usuario')
        ->getJson("/api/v1/t/moto-uno/whatsapp/conversaciones/{$c->id_conversacion}")
        ->assertOk()
        ->json('mensajes'))->keyBy('id_mensaje');

    expect($mensajes[$frase->id_mensaje]['autor'])->toBe('agente')
        ->and($mensajes[$frase->id_mensaje]['agente'])->toMatchArray([
            'resultado' => 'respondio',
            'motivo' => null,
            'herramientas' => [['nombre' => 'Buscó una dirección', 'ok' => true], ['nombre' => 'Mandó el resumen con los botones', 'ok' => false]],
            'objetivos' => [['descripcion' => 'Mandar un pastel', 'estado' => 'esperando_autorizacion']],
            'segundos' => 3.4,
            'costo_usd' => 0.0021,
            'primero' => true,
        ])
        ->and(json_encode($mensajes[$frase->id_mensaje]['agente']))->not->toContain('Morelos')
        ->and($mensajes[$resumen->id_mensaje]['autor'])->toBe('agente')
        ->and($mensajes[$resumen->id_mensaje]['agente']['primero'])->toBeFalse()
        ->and($mensajes[$respaldo->id_mensaje]['autor'])->toBe('bot')
        ->and($mensajes[$respaldo->id_mensaje]['agente'])->toMatchArray(['resultado' => 'respaldo', 'motivo' => 'Falló la conexión con la IA'])
        ->and($mensajes[$delBot->id_mensaje]['autor'])->toBe('bot')
        ->and($mensajes[$delBot->id_mensaje]['agente'])->toBeNull()
        ->and($mensajes[$pregunta->id_mensaje]['agente'])->toBeNull();
});
