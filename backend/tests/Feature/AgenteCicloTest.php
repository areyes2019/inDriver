<?php

use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Messages\Message;
use App\Models\Tenant\DireccionCliente;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\CicloAgente;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ModeloAgente;
use App\Services\Agente\PoliticaAutonomia;
use App\Services\Agente\ResultadoCiclo;
use GuzzleHttp\Psr7\Request as PeticionPsr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/AgenteAyudantes.php';

uses(RefreshDatabase::class);

// spec tenant/050, §5.3 (etapa 01): el ciclo con tool calling y el comando de prueba (E1-05).
// Claude se simula con respuestas guionadas (T-13): ninguna prueba llama a Anthropic.

beforeEach(function () {
    $this->tenant = iniciarFlotillaDelAgente();
    config(['services.anthropic.api_key' => 'llave-de-prueba']);
});

afterEach(function () {
    cerrarFlotillaDelAgente();
});

/**
 * @param  list<array<string, mixed>>  $contenido
 * @param  array<string, mixed>  $extra
 */
function claudeResponde(string $stopReason, array $contenido, array $extra = []): Message
{
    return Message::fromArray(array_merge([
        'id' => 'msg_'.uniqid(),
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-haiku-5-5',
        'stop_reason' => $stopReason,
        'stop_sequence' => null,
        'content' => $contenido,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 800, 'cache_creation_input_tokens' => 0],
    ], $extra));
}

/** @param  array<string, mixed>  $entrada */
function pideHerramienta(string $nombre, array $entrada = [], ?string $id = null): array
{
    return ['type' => 'tool_use', 'id' => $id ?? 'toolu_'.uniqid(), 'name' => $nombre, 'input' => $entrada === [] ? new stdClass : $entrada];
}

function dice(string $texto): array
{
    return ['type' => 'text', 'text' => $texto];
}

/**
 * Claude contesta en orden lo que se le da; guarda los mensajes que recibió en cada vuelta.
 *
 * @return ArrayObject<int, list<array<string, mixed>>>
 */
function claudeGuionado(Message ...$respuestas): ArrayObject
{
    $recibidos = new ArrayObject;
    test()->mock(ModeloAgente::class)
        ->shouldReceive('responder')
        ->andReturnUsing(function (string $sistema, array $herramientas, array $mensajes) use (&$respuestas, $recibidos) {
            $recibidos[] = $mensajes;

            return array_shift($respuestas);
        });

    return $recibidos;
}

function atender(string $mensaje): ResultadoCiclo
{
    return app(CicloAgente::class)->atender($mensaje, ContextoAgente::paraTelefono('4613581090'), PoliticaAutonomia::soloConsulta());
}

it('elige varias herramientas, combina sus resultados y responde con el precio del servidor', function () {
    $ana = clienteDelAgente();
    DireccionCliente::create(['id_cliente' => $ana->id_cliente, 'alias' => 'Casa', 'calle' => 'Hidalgo', 'numero' => '10', 'colonia' => 'Centro', 'latitud' => 20.52, 'longitud' => -100.81]);

    $recibidos = claudeGuionado(
        claudeResponde('tool_use', [
            dice('Déjame revisar.'),
            pideHerramienta('ver_cliente', [], 'toolu_a'),
            pideHerramienta('ubicar_direccion', ['direccion' => 'Morelos 20, Alameda', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], 'toolu_b'),
        ]),
        claudeResponde('tool_use', [pideHerramienta('cotizar', ['id_recogida' => 'p1', 'id_entrega' => 'p2', 'fecha' => '', 'hora' => ''], 'toolu_c')]),
        claudeResponde('end_turn', [dice('Ana, de tu casa a Morelos 20 te sale en $15.00. ¿Quién recibe?')]),
    );

    $resultado = atender('Quiero mandar algo de mi casa a Morelos 20, Alameda');

    expect($resultado->final)->toBe(ResultadoCiclo::RESPONDIO)
        ->and($resultado->respuesta)->toContain('$15.00')
        ->and($resultado->vueltas)->toBe(3)
        ->and(array_map(fn ($e) => $e->herramienta, $resultado->ejecuciones))->toBe(['ver_cliente', 'ubicar_direccion', 'cotizar'])
        ->and($resultado->tokens)->toBe(['entrada' => 300, 'salida' => 60, 'cache_leida' => 2400, 'cache_escrita' => 0]);

    // Los dos resultados de la primera vuelta vuelven juntos, en un solo mensaje.
    $segundaVuelta = $recibidos[1];
    $resultados = end($segundaVuelta)['content'];
    expect($resultados)->toHaveCount(2)
        ->and(array_column($resultados, 'toolUseID'))->toBe(['toolu_a', 'toolu_b'])
        ->and(json_decode($resultados[1]['content'], true)['datos']['id_punto'])->toBe('p2');

    // El mensaje del cliente va como dato, con la hora de la flotilla.
    expect($recibidos[0][0]['content'])->toContain('<mensaje>')->toContain('<ahora>');
});

it('descarta una respuesta con una cifra que ninguna herramienta devolvió (T-06)', function () {
    claudeGuionado(claudeResponde('end_turn', [dice('Ese viaje te sale en $99.')]));

    $resultado = atender('¿Cuánto cuesta ir al centro?');

    expect($resultado->final)->toBe(ResultadoCiclo::CIFRA_INVENTADA)
        ->and($resultado->usable())->toBeFalse()
        ->and($resultado->cifrasInventadas)->toBe(['$99']);
});

it('acepta cifras que vienen del texto de tarifas de la flotilla', function () {
    claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('ver_tarifas')]),
        claudeResponde('end_turn', [dice('Los primeros 5 km cuestan $10 y cada km adicional $5.00.')]),
    );

    expect(atender('¿Cuánto cobran?')->final)->toBe(ResultadoCiclo::RESPONDIO);
});

it('si el modelo pide una herramienta que no existe, se rechaza y el ciclo sigue', function () {
    $recibidos = claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('crear_envio', ['folio' => 'x'], 'toolu_x')]),
        claudeResponde('end_turn', [dice('Para crear el envío te muestro el resumen con el botón Confirmar.')]),
    );

    $resultado = atender('Créalo ya');

    $devuelto = end($recibidos[1])['content'][0];
    expect($resultado->final)->toBe(ResultadoCiclo::RESPONDIO)
        ->and($resultado->ejecuciones[0]->resultado->errores[0]['codigo'])->toBe('HERRAMIENTA_DESCONOCIDA')
        ->and($devuelto['isError'])->toBeTrue();
});

it('corta por tope de vueltas', function () {
    $respuestas = array_map(fn (int $i) => claudeResponde('tool_use', [pideHerramienta('hay_repartidores', [], "toolu_{$i}")]), range(1, CicloAgente::MAX_VUELTAS + 2));
    claudeGuionado(...$respuestas);

    $resultado = atender('¿Hay motos?');

    expect($resultado->final)->toBe(ResultadoCiclo::TOPE_VUELTAS)
        ->and($resultado->vueltas)->toBe(CicloAgente::MAX_VUELTAS);
});

it('una falla de la API, una negativa o una respuesta cortada no dan respuesta utilizable (T-08)', function () {
    test()->mock(ModeloAgente::class)->shouldReceive('responder')->andThrow(new APIConnectionException(new PeticionPsr('POST', 'https://api.anthropic.com/v1/messages'), message: 'sin red'));
    expect(atender('hola')->final)->toBe(ResultadoCiclo::FALLA_API);

    claudeGuionado(claudeResponde('refusal', [], ['stop_details' => ['type' => 'refusal', 'category' => 'cyber', 'explanation' => 'no']]));
    $negativa = atender('hola');
    expect($negativa->final)->toBe(ResultadoCiclo::NEGATIVA)->and($negativa->detalle)->toBe('cyber');

    claudeGuionado(claudeResponde('max_tokens', [dice('Te cuento que')]));
    expect(atender('hola')->final)->toBe(ResultadoCiclo::CORTADA);
});

it('solo ofrece al modelo herramientas de consulta, estrictas', function () {
    $herramientas = null;
    test()->mock(ModeloAgente::class)->shouldReceive('responder')
        ->andReturnUsing(function (string $sistema, array $definiciones) use (&$herramientas) {
            $herramientas = $definiciones;

            return claudeResponde('end_turn', [dice('¡Hola! ¿En qué te ayudo?')]);
        });

    atender('hola');

    expect(array_column($herramientas, 'name'))->toContain('ver_cliente', 'cotizar', 'calcular_cambio_destino')
        ->and(array_unique(array_column($herramientas, 'strict')))->toBe([true]);
});

it('el comando de prueba muestra la traza y la respuesta sin mandar ni guardar nada (E1-05)', function () {
    clienteDelAgente();
    claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('ver_envios')]),
        claudeResponde('end_turn', [dice('Ana, no tienes envíos en curso. ¿Te ayudo con uno nuevo?')]),
    );

    $this->artisan('agente:probar', ['flotilla' => 'moto-uno', 'telefono' => '4613581090', 'mensaje' => '¿dónde va mi envío?'])
        ->expectsOutputToContain('Cliente: registrado')
        ->expectsOutputToContain('1. ver_envios {} → sin_datos')
        ->expectsOutputToContain('Final: respondio')
        ->expectsOutputToContain('no tienes envíos en curso')
        ->assertSuccessful();

    tenancy()->initialize($this->tenant);
    expect(WhatsappMensaje::count())->toBe(0);
    Http::assertNotSent(fn (PeticionHttp $peticion) => str_contains($peticion->url(), 'graph.facebook.com'));
});

it('el comando corre varios mensajes seguidos con el historial de los anteriores y muestra el resumen sin mandarlo (F2-02)', function () {
    clienteDelAgente();
    WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID1', 'telefono' => '5214613581090']);
    $recibidos = claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('anotar_en_hoja', [
            'sentido' => 'enviar', 'que_se_envia' => 'Un pastel', 'id_recogida' => '', 'id_entrega' => '',
            'indicaciones_recogida' => '', 'indicaciones_entrega' => '', 'sin_indicaciones_al_recoger' => false,
            'quien_recibe_nombre' => 'Laura', 'quien_recibe_telefono' => '461 555 1234', 'quien_entrega' => 'el_cliente',
            'quien_entrega_nombre' => '', 'quien_entrega_telefono' => '', 'no_sabe_telefono_de_quien_entrega' => false,
            'quien_paga' => 'lado_entrega', 'cobro_producto' => 'no', 'importe_producto' => 0, 'cuando' => '', 'fecha' => '', 'hora' => '',
        ])]),
        claudeResponde('end_turn', [dice('¿Desde qué dirección sale?')]),
        claudeResponde('end_turn', [dice('Anotado.')]),
    );

    $this->artisan('agente:probar', ['flotilla' => 'moto-uno', 'telefono' => '4613581090', 'mensaje' => 'Un pastel para Laura', '--y-luego' => ['Sale de Hidalgo 10']])
        ->expectsOutputToContain('Turno 1: "Un pastel para Laura"')
        ->expectsOutputToContain('1. anotar_en_hoja')
        ->expectsOutputToContain('Turno 2: "Sale de Hidalgo 10"')
        ->expectsOutputToContain('Anotado.')
        ->assertSuccessful();

    $segundo = $recibidos[2];
    expect($segundo[0]['content'])->toContain('Un pastel para Laura')
        ->and($segundo[1])->toBe(['role' => 'assistant', 'content' => '¿Desde qué dirección sale?'])
        ->and(end($segundo)['content'])->toContain('Sale de Hidalgo 10');

    tenancy()->initialize($this->tenant);
    expect(WhatsappSolicitud::count())->toBe(0);
});

it('el comando deshace cualquier escritura de la tarea', function () {
    $ana = clienteDelAgente();
    test()->mock(ModeloAgente::class)->shouldReceive('responder')->andReturnUsing(function () use ($ana) {
        $ana->update(['nombre' => 'Cambiada']);

        return claudeResponde('end_turn', [dice('Listo.')]);
    });

    $this->artisan('agente:probar', ['flotilla' => 'moto-uno', 'telefono' => '4613581090', 'mensaje' => 'hola'])->assertSuccessful();

    tenancy()->initialize($this->tenant);
    expect($ana->fresh()->nombre)->toBe('Ana');
});

it('el comando no corre sin llave de Anthropic ni con una flotilla que no existe', function () {
    $this->artisan('agente:probar', ['flotilla' => 'no-existe', 'telefono' => '4613581090', 'mensaje' => 'hola'])
        ->expectsOutputToContain('No existe esa flotilla')
        ->assertFailed();

    config(['services.anthropic.api_key' => '']);
    $this->artisan('agente:probar', ['flotilla' => 'moto-uno', 'telefono' => '4613581090', 'mensaje' => 'hola'])
        ->expectsOutputToContain('Falta ANTHROPIC_API_KEY')
        ->assertFailed();
});
