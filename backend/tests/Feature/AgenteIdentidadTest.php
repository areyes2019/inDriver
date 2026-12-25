<?php

use Anthropic\Messages\Message;
use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\WhatsappConversacion;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\InstruccionesAgente;
use App\Services\Agente\ModeloAgente;
use App\Services\Agente\PoliticaAutonomia;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\Whatsapp\ExtractorPedidoIA;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/AgenteAyudantes.php';

uses(RefreshDatabase::class);

// spec tenant/050, §5.9 (etapa 06): la identidad común en archivos versionados (E6-07), con el
// nombre de cada flotilla (E6-01), la traza con las partes usadas, el largo de los mensajes (E6-05)
// y los botones del agente (E6-06). Claude se simula: ninguna prueba llama a Anthropic.

beforeEach(function () {
    $this->tenant = iniciarFlotillaDelAgente();
    config(['services.anthropic.api_key' => 'llave-de-prueba']);
    $this->conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID1', 'telefono' => '5214613581090']);
});

afterEach(function () {
    cerrarFlotillaDelAgente();
});

function encenderAgenteDeIdentidad(): void
{
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, 'Si');
}

/**
 * Como `claudeGuionado`, pero guarda también las instrucciones fijas de cada vuelta.
 *
 * @return ArrayObject<int, array{sistema: string, mensajes: list<array<string, mixed>>}>
 */
function claudeConInstrucciones(Message ...$respuestas): ArrayObject
{
    $recibidos = new ArrayObject;
    test()->mock(ModeloAgente::class)
        ->shouldReceive('responder')
        ->andReturnUsing(function (string $sistema, array $herramientas, array $mensajes) use (&$respuestas, $recibidos) {
            $recibidos[] = ['sistema' => $sistema, 'mensajes' => $mensajes];

            return array_shift($respuestas);
        });

    return $recibidos;
}

it('arma la identidad común con el nombre de la flotilla y el papel; la v1 es el texto de antes, sin identidad (E6-01, E6-07)', function () {
    $instrucciones = app(InstruccionesAgente::class);

    $cliente = $instrucciones->armar(InstruccionesAgente::CLIENTE);
    $despachador = $instrucciones->armar(InstruccionesAgente::DESPACHADOR, [InstruccionesAgente::AL_ESCALAR]);

    expect($cliente['partes'])->toBe('identidad.v1+cliente.v3')
        ->and($cliente['texto'])->toContain('Eres Moto Uno,')
        ->and($cliente['texto'])->not->toContain('{flotilla}')
        ->and($cliente['texto'])->toContain('ATIENDES A UN CLIENTE POR WHATSAPP')
        ->and($despachador['partes'])->toBe('identidad.v1+despachador.v2+despachador-escalar.v1')
        ->and($despachador['texto'])->toContain('SUPERVISAS UN ENVÍO PARA EL DESPACHADOR');

    $instrucciones->usar('v1');
    $anterior = $instrucciones->armar(InstruccionesAgente::CLIENTE);

    expect($anterior['partes'])->toBe('cliente.v1')
        ->and($anterior['texto'])->toStartWith('Atiendes por WhatsApp a los clientes de una flotilla')
        ->and($anterior['texto'])->not->toContain('IDENTIDAD');
});

it('una versión de instrucciones que no existe se rechaza', function () {
    app(InstruccionesAgente::class)->usar('v99');
})->throws(InvalidArgumentException::class);

it('el agente atiende con la versión activa y la traza guarda sus partes (E6-07)', function () {
    encenderAgenteDeIdentidad();
    clienteDelAgente();
    test()->mock(ExtractorPedidoIA::class)->shouldNotReceive('extraer');

    $recibidos = claudeConInstrucciones(claudeResponde('end_turn', [dice('Claro, Ana. ¿Qué quieres mandar?')]));

    clienteEscribe($this->conversacion, ['texto' => 'Hola, quiero mandar algo']);

    expect($recibidos[0]['sistema'])->toContain('Eres Moto Uno,')
        ->and($recibidos[0]['sistema'])->toContain('ATIENDES A UN CLIENTE POR WHATSAPP')
        // Lo del cliente nunca va en las instrucciones fijas: llega aparte, en el mensaje.
        ->and($recibidos[0]['sistema'])->not->toContain('quiero mandar algo')
        ->and(AgenteEjecucion::sole()->pasos['instrucciones'])->toBe('identidad.v1+cliente.v3');
});

it('una explicación de hasta 1,000 caracteres sí sale; más larga pasa al bot de siempre (E6-05)', function (int $repeticiones, bool $sale) {
    encenderAgenteDeIdentidad();
    clienteDelAgente();
    $texto = trim(str_repeat('Te cuento cómo funciona. ', $repeticiones));
    claudeGuionado(claudeResponde('end_turn', [dice($texto)]));
    iaDevuelve(['intencion' => 'saludo_o_charla', 'sentido' => 'no_dicho']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Cómo funciona?']);

    expect($respuesta->texto === $texto)->toBe($sale);
})->with([
    'unos 800 caracteres' => [32, true],
    'más de 1,000' => [42, false],
]);

it('el agente pone hasta 3 botones en su respuesta y la traza los guarda (E6-06)', function () {
    encenderAgenteDeIdentidad();
    clienteDelAgente();
    claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('ofrecer_botones', ['opciones' => ['En mi casa', 'Otra dirección']])]),
        claudeResponde('end_turn', [dice('¿Lo recogemos en tu casa o en otro lado?')]),
    );

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Quiero mandar unos papeles']);

    expect($respuesta->texto)->toBe('¿Lo recogemos en tu casa o en otro lado?')
        ->and($respuesta->botones)->toBe(['agente_1' => 'En mi casa', 'agente_2' => 'Otra dirección'])
        ->and(AgenteEjecucion::sole()->pasos['botones'])->toBe(['En mi casa', 'Otra dirección']);
});

it('tocar un botón del agente le llega al agente como si el cliente lo hubiera escrito (E6-06)', function () {
    encenderAgenteDeIdentidad();
    clienteDelAgente();
    test()->mock(ExtractorPedidoIA::class)->shouldNotReceive('extraer');
    $recibidos = claudeGuionado(claudeResponde('end_turn', [dice('Perfecto, en tu casa. ¿A dónde va?')]));

    $respuesta = clienteEscribe($this->conversacion, ['tipo' => 'interactive', 'boton' => 'agente_1', 'texto' => 'En mi casa']);

    expect($respuesta->texto)->toBe('Perfecto, en tu casa. ¿A dónde va?')
        ->and((string) $recibidos[0][0]['content'])->toContain("<mensaje>\nEn mi casa");
});

it('ofrecer_botones rechaza los botones del sistema, los repetidos y más de 3 (E6-06)', function (array $opciones, string $codigo) {
    $contexto = ContextoAgente::paraTelefono('4613581090');

    $ejecucion = usarHerramienta('ofrecer_botones', ['opciones' => $opciones], $contexto, PoliticaAutonomia::conversacion());

    expect($ejecucion->resultado->estado)->not->toBe(ResultadoHerramienta::OK)
        ->and($ejecucion->resultado->errores[0]['codigo'] ?? null)->toBe($codigo)
        ->and($contexto->botones())->toBe([]);
})->with([
    'imita Confirmar' => [['Confirmar', 'Otra cosa'], 'BOTON_RESERVADO'],
    'repetidos' => [['Sí', 'Sí'], 'BOTONES_INVALIDOS'],
    'más de 3' => [['Uno', 'Dos', 'Tres', 'Cuatro'], 'ENTRADA_INVALIDA'],
    'más de 20 caracteres' => [['Sí', 'Una opción demasiado larga'], 'ENTRADA_INVALIDA'],
]);

it('si el agente arma el resumen, salen los botones del sistema y no los suyos (E6-06)', function () {
    encenderAgenteDeIdentidad();
    clienteDelAgente();
    claudeGuionado(
        claudeResponde('tool_use', [
            pideHerramienta('ofrecer_botones', ['opciones' => ['Sí', 'No']], 'toolu_1'),
            pideHerramienta('ubicar_direccion', ['direccion' => 'Hidalgo 10, Centro', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], 'toolu_2'),
            pideHerramienta('ubicar_direccion', ['direccion' => 'Morelos 20, Alameda', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], 'toolu_3'),
        ]),
        claudeResponde('tool_use', [pideHerramienta('anotar_en_hoja', hojaCompleta(), 'toolu_4')]),
        claudeResponde('tool_use', [pideHerramienta('mostrar_resumen', [], 'toolu_5')]),
        claudeResponde('end_turn', [dice('Revisa el resumen y toca Confirmar si todo está bien.')]),
    );

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Mando un pastel de Hidalgo 10 a Morelos 20 para Alan, 461 123 4567; él paga el envío y $300 del pastel, yo lo entrego']);

    expect($respuesta->botones)->toBe(['confirmar' => 'Confirmar', 'corregir' => 'Corregir', 'cancelar' => 'Cancelar']);
});

it('si el modelo escribe la pregunta junto con los botones y termina sin texto, sale esa pregunta (§5.9)', function () {
    encenderAgenteDeIdentidad();
    clienteDelAgente();
    test()->mock(ExtractorPedidoIA::class)->shouldNotReceive('extraer');
    claudeGuionado(
        claudeResponde('tool_use', [dice('¿Seguimos con el envío de las llaves?'), pideHerramienta('ofrecer_botones', ['opciones' => ['Sí, seguirlo', 'No, gracias']])]),
        claudeResponde('end_turn', []),
    );

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Hola']);

    expect($respuesta->texto)->toBe('¿Seguimos con el envío de las llaves?')
        ->and($respuesta->botones)->toBe(['agente_1' => 'Sí, seguirlo', 'agente_2' => 'No, gracias'])
        ->and(AgenteEjecucion::sole()->resultado)->toBe(AgenteEjecucion::RESPONDIO);
});

it('la v4 lleva la identidad casi literal y la iniciativa comercial, pero no es la activa hasta validarla (§5.9)', function () {
    $instrucciones = app(InstruccionesAgente::class);
    $instrucciones->usar('v4');
    $cliente = $instrucciones->armar(InstruccionesAgente::CLIENTE);
    $despachador = $instrucciones->armar(InstruccionesAgente::DESPACHADOR);

    expect(InstruccionesAgente::ACTIVA)->toBe('v3')
        ->and($cliente['partes'])->toBe('identidad.v2+cliente.v4')
        ->and($cliente['texto'])->toContain('Eres Moto Uno,')
        ->and($cliente['texto'])->toContain('CLIENTES RECURRENTES')
        ->and($cliente['texto'])->toContain('Iniciativa comercial, sin insistir')
        ->and($despachador['partes'])->toBe('identidad.v2+despachador.v2');

    $instrucciones->usar('v5');

    expect($instrucciones->armar(InstruccionesAgente::CLIENTE)['partes'])->toBe('identidad.v2+cliente.v5');
});
