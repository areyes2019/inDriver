<?php

use Anthropic\Core\Exceptions\APIConnectionException;
use App\Jobs\ProcesarMensajeWhatsapp;
use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\AgenteObjetivo;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\Tenant\WhatsappSolicitud;
use App\Models\WhatsappNumero;
use App\Services\Agente\AgenteLogisticaService;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ModeloAgente;
use App\Services\Agente\ObjetivosAgente;
use App\Services\Agente\PoliticaAutonomia;
use App\Services\Agente\RegistroHerramientas;
use App\Services\Whatsapp\ConversacionWhatsappService;
use App\Services\Whatsapp\ExtractorPedidoIA;
use App\Services\Whatsapp\RespuestaBot;
use App\Services\Whatsapp\WhatsappClient;
use GuzzleHttp\Psr7\Request as PeticionPsr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/AgenteAyudantes.php';

uses(RefreshDatabase::class);

// spec tenant/050, §5.6 (etapa 03, parte 3a): el orquestador con objetivos, el enrutador del bot con
// su interruptor, el respaldo al bot de siempre (T-08), los topes, los filtros, la traza y el
// candado. Claude se simula con respuestas guionadas (T-13): ninguna prueba llama a Anthropic.

beforeEach(function () {
    $this->tenant = iniciarFlotillaDelAgente();
    config(['services.anthropic.api_key' => 'llave-de-prueba']);
    $this->conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID1', 'telefono' => '5214613581090']);
});

afterEach(function () {
    cerrarFlotillaDelAgente();
});

function encenderAgente(): void
{
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, 'Si');
}

/** El bot de siempre contesta un saludo; sirve para saber que el mensaje llegó al flujo clásico. */
function clasicoContesta(): void
{
    iaDevuelve(['intencion' => 'saludo_o_charla', 'sentido' => 'no_dicho']);
}

function ubicarEn(string $direccion, string $id): array
{
    return pideHerramienta('ubicar_direccion', ['direccion' => $direccion, 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], $id);
}

/** La entrada de actualizar_objetivo: lo que no se indica va vacío. */
function objetivoCon(array $cambios): array
{
    return array_merge([
        'id_objetivo' => 0, 'tipo' => 'otro', 'descripcion' => 'Algo', 'prioridad' => 'normal', 'estado' => 'nuevo', 'folio' => '',
        'datos_confirmados' => [], 'faltantes' => [], 'acciones_pendientes' => [], 'autorizaciones' => [], 'restricciones' => [], 'resultado' => '',
    ], $cambios);
}

/** Lo que el servidor le mandó a Claude en `<etiqueta>` en la primera vuelta de un mensaje. */
function bloqueEnviado(ArrayObject $recibidos, string $etiqueta): string
{
    preg_match("/<{$etiqueta}>(.*?)<\\/{$etiqueta}>/s", (string) $recibidos[0][0]['content'], $m);

    return $m[1] ?? '';
}

function fallaClaude(): APIConnectionException
{
    return new APIConnectionException(new PeticionPsr('POST', 'https://api.anthropic.com/v1/messages'), message: 'sin red');
}

it('con el interruptor apagado el agente ni se consulta y contesta el bot de siempre (§7.1)', function () {
    clienteDelAgente();
    test()->mock(AgenteLogisticaService::class)->shouldNotReceive('atender');
    test()->mock(ModeloAgente::class)->shouldNotReceive('responder');
    clasicoContesta();

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Hola, ¿hay motos?']);

    expect($respuesta->texto)->not->toBe('')
        ->and(AgenteEjecucion::count())->toBe(0)
        ->and(AgenteObjetivo::count())->toBe(0);
});

it('encendido, el agente contesta el texto libre con el contexto del servidor y deja su traza con el costo', function () {
    encenderAgente();
    clienteDelAgente();
    test()->mock(ExtractorPedidoIA::class)->shouldNotReceive('extraer');

    $recibidos = claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('hay_repartidores')]),
        claudeResponde('end_turn', [dice('Sí hay motos en línea, Ana. ¿Qué quieres mandar?')]),
    );

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Hay motos?']);
    $traza = AgenteEjecucion::sole();

    expect($respuesta->texto)->toBe('Sí hay motos en línea, Ana. ¿Qué quieres mandar?')
        ->and($respuesta->botones)->toBe([])
        ->and(bloqueEnviado($recibidos, 'cliente'))->toContain('registrado, se llama Ana')
        // Sus direcciones y envíos ya van en el contexto: el modelo no gasta una vuelta en pedirlos.
        ->and(bloqueEnviado($recibidos, 'envios'))->toBe('ninguno')
        ->and(bloqueEnviado($recibidos, 'objetivos'))->toBe('ninguno abierto')
        ->and($traza->resultado)->toBe(AgenteEjecucion::RESPONDIO)
        ->and($traza->pasos['herramientas'][0])->toMatchArray(['herramienta' => 'hay_repartidores', 'estado' => 'ok'])
        ->and($traza->tokens_entrada)->toBe(200)
        ->and($traza->tokens_salida)->toBe(40)
        ->and($traza->tokens_cache)->toBe(1600)
        // Haiku: 200 × 0.10 + 40 × 0.50 + 1600 × 0.01 por millón.
        ->and($traza->costo_usd)->toBe(0.000056);
});

it('con teléfonos de prueba solo atiende a esos números; los demás siguen con el bot de siempre (031 v1.17, RN-176)', function () {
    encenderAgente();
    clienteDelAgente();
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_TELEFONOS_PRUEBA, '4610000000');
    test()->mock(ModeloAgente::class)->shouldNotReceive('responder');
    clasicoContesta();

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Hay motos?']);

    expect($respuesta->texto)->not->toBe('')
        ->and(AgenteEjecucion::count())->toBe(0);
});

it('con el teléfono del cliente en la lista de prueba el agente sí contesta, llegue con 52 o 521 (031 v1.17, RN-176)', function () {
    encenderAgente();
    clienteDelAgente();
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_TELEFONOS_PRUEBA, '4610000000,4613581090');
    claudeGuionado(claudeResponde('end_turn', [dice('Sí hay motos en línea, Ana.')]));

    $respuesta = clienteEscribe($this->conversacion, ['texto' => '¿Hay motos?']);

    expect($respuesta->texto)->toBe('Sí hay motos en línea, Ana.')
        ->and(AgenteEjecucion::sole()->resultado)->toBe(AgenteEjecucion::RESPONDIO);
});

it('con el envío de comida apagado no se le ofrece pasar_al_bot_comida (031 RN-177; 048 RN-03)', function () {
    encenderAgente();
    clienteDelAgente();
    $recibidos = claudeGuionado(claudeResponde('end_turn', [dice('Va, ¿de dónde recogemos?')]));

    clienteEscribe($this->conversacion, ['texto' => 'Soy de Pizza Dely, mando un pedido a un cliente']);

    expect(array_column(app(RegistroHerramientas::class)->definiciones(PoliticaAutonomia::conversacion()), 'name'))
        ->not->toContain('pasar_al_bot_comida')
        ->and($recibidos)->toHaveCount(1);
});

it('con el envío de comida encendido, la comida de un restaurante pasa al bot con el mismo mensaje y sin otra vuelta (031 RN-177; 048 RN-02)', function () {
    encenderAgente();
    ConfiguracionTenant::establecer(ConfiguracionTenant::ENVIO_COMIDA_WHATSAPP, 'Si');
    clienteDelAgente();
    $recibidos = claudeGuionado(claudeResponde('tool_use', [pideHerramienta('pasar_al_bot_comida')]));
    iaDevuelve(['sentido' => 'comida']);

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Mando un pedido de comida de mi restaurante']);
    $traza = AgenteEjecucion::sole();

    expect($recibidos)->toHaveCount(1)
        ->and(WhatsappSolicitud::sole()->sentido)->toBe(WhatsappSolicitud::COMIDA)
        ->and($respuesta->texto)->toContain('restaurante o negocio')
        ->and($traza->resultado)->toBe(AgenteEjecucion::RESPALDO)
        ->and($traza->detalle)->toBe('comida')
        ->and($traza->pasos['herramientas'][0])->toMatchArray(['herramienta' => 'pasar_al_bot_comida', 'estado' => 'ok']);

    // El siguiente mensaje ya ni pasa por el agente: la hoja es de comida.
    iaDevuelve(['nombre_negocio' => 'Pizza Dely']);
    clienteEscribe($this->conversacion, ['texto' => 'Pizza Dely']);

    expect(AgenteEjecucion::count())->toBe(1);
});

it('si el agente ya armaba un envío, la hoja pasa a comida con lo que tenía y su objetivo se cierra (031 RN-177)', function () {
    encenderAgente();
    ConfiguracionTenant::establecer(ConfiguracionTenant::ENVIO_COMIDA_WHATSAPP, 'Si');
    clienteDelAgente();
    $hoja = WhatsappSolicitud::create(['id_conversacion' => $this->conversacion->id_conversacion, 'estado' => WhatsappSolicitud::ABIERTA,
        'sentido' => WhatsappSolicitud::ENVIAR, 'destinatario_nombre' => 'Adela']);
    $objetivo = AgenteObjetivo::create(['id_conversacion' => $this->conversacion->id_conversacion, 'tipo' => 'pedir_envio', 'descripcion' => 'Envío a Adela',
        'prioridad' => 'normal', 'estado' => 'esperando_informacion', 'id_solicitud' => $hoja->id_solicitud]);
    claudeGuionado(claudeResponde('tool_use', [pideHerramienta('pasar_al_bot_comida')]));
    iaDevuelve(['nombre_negocio' => 'Pasteles Katy']);

    clienteEscribe($this->conversacion, ['texto' => 'Ah, es un pedido de mi negocio de pasteles para mi clienta']);

    expect($hoja->fresh()->sentido)->toBe(WhatsappSolicitud::COMIDA)
        ->and($hoja->fresh()->destinatario_nombre)->toBe('Adela')
        ->and(WhatsappSolicitud::count())->toBe(1)
        ->and($objetivo->fresh()->estado)->toBe('descartado')
        ->and($objetivo->fresh()->resultado)->toBe('Lo atiende el bot de comida.');
});

it('si Claude falla contesta el bot de siempre, una sola vez, y queda en la traza (T-08)', function () {
    encenderAgente();
    clienteDelAgente();
    test()->mock(ModeloAgente::class)->shouldReceive('responder')->once()->andThrow(fallaClaude());
    clasicoContesta();

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Hola']);

    expect($respuesta->texto)->not->toBe('')
        ->and(AgenteEjecucion::sole()->only(['resultado', 'detalle']))->toBe(['resultado' => AgenteEjecucion::RESPALDO, 'detalle' => 'falla_api']);
});

it('tres fallas de la API en 5 minutos pausan el agente 15 minutos (§7.2)', function () {
    encenderAgente();
    clienteDelAgente();
    test()->mock(ModeloAgente::class)->shouldReceive('responder')->times(3)->andThrow(fallaClaude());
    clasicoContesta();

    foreach (range(1, 4) as $i) {
        clienteEscribe($this->conversacion, ['texto' => "Hola {$i}"]);
    }

    expect(AgenteEjecucion::pluck('detalle')->all())->toBe(['falla_api', 'falla_api', 'falla_api', 'pausa_api']);

    $this->travel(16)->minutes();
    claudeGuionado(claudeResponde('end_turn', [dice('Aquí sigo, Ana.')]));

    expect(clienteEscribe($this->conversacion, ['texto' => 'Hola 5'])->texto)->toBe('Aquí sigo, Ana.');
});

it('con el tope de gasto del día alcanzado contesta el bot de siempre y lo anota una sola vez (C-03)', function () {
    encenderAgente();
    clienteDelAgente();
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_TOPE_USD_DIA, '1');
    AgenteEjecucion::create(['resultado' => AgenteEjecucion::RESPONDIO, 'costo_usd' => 1.0]);
    test()->mock(ModeloAgente::class)->shouldNotReceive('responder');
    clasicoContesta();

    clienteEscribe($this->conversacion, ['texto' => 'Hola']);
    clienteEscribe($this->conversacion, ['texto' => 'Hola otra vez']);

    expect(AgenteEjecucion::where('detalle', 'tope_del_dia')->count())->toBe(1);
});

it('se quedan con el bot de siempre aunque el agente esté encendido (§7.3)', function (Closure $preparar, array $mensaje) {
    encenderAgente();
    $preparar($this->conversacion);
    test()->mock(ModeloAgente::class)->shouldNotReceive('responder');
    clasicoContesta();

    clienteEscribe($this->conversacion, $mensaje);

    expect(AgenteEjecucion::count())->toBe(0);
})->with([
    'quien no está registrado (registro y bienvenida comercial)' => [fn () => null, ['texto' => 'Hola']],
    'una hoja de comida' => [function (WhatsappConversacion $c) {
        clienteDelAgente();
        WhatsappSolicitud::create(['id_conversacion' => $c->id_conversacion, 'estado' => WhatsappSolicitud::ABIERTA, 'sentido' => WhatsappSolicitud::COMIDA]);
    }, ['texto' => 'Una pizza']],
    'un envío de prueba' => [function (WhatsappConversacion $c) {
        clienteDelAgente();
        WhatsappSolicitud::create(['id_conversacion' => $c->id_conversacion, 'estado' => WhatsappSolicitud::ABIERTA, 'modo' => WhatsappSolicitud::SIMULACION]);
    }, ['texto' => 'Un pastel']],
    'un paso de registro' => [function (WhatsappConversacion $c) {
        clienteDelAgente();
        $c->update(['paso_comercial' => WhatsappConversacion::PASO_REGISTRO_NOMBRE]);
    }, ['texto' => 'Ana López']],
    'una ubicación compartida' => [fn () => clienteDelAgente(), ['tipo' => 'location', 'texto' => null, 'latitud' => 20.52, 'longitud' => -100.81]],
]);

it('arma la hoja, manda el resumen del servidor con sus botones, el botón Confirmar de siempre crea el envío y el objetivo se resuelve', function () {
    encenderAgente();
    $ana = clienteDelAgente();

    claudeGuionado(
        claudeResponde('tool_use', [
            pideHerramienta('actualizar_objetivo', objetivoCon(['tipo' => 'pedir_envio', 'descripcion' => 'Mandar un pastel a Alan', 'estado' => 'investigando']), 'toolu_1'),
            ubicarEn('Hidalgo 10, Centro', 'toolu_2'),
            ubicarEn('Morelos 20, Alameda', 'toolu_3'),
        ]),
        claudeResponde('tool_use', [pideHerramienta('anotar_en_hoja', hojaCompleta(), 'toolu_4')]),
        claudeResponde('tool_use', [
            pideHerramienta('actualizar_objetivo', objetivoCon(['id_objetivo' => 1, 'tipo' => 'pedir_envio', 'descripcion' => 'Mandar un pastel a Alan', 'estado' => 'esperando_autorizacion']), 'toolu_5'),
            pideHerramienta('mostrar_resumen', [], 'toolu_6'),
        ]),
        claudeResponde('end_turn', [dice('Revisa el resumen y toca Confirmar si todo está bien.')]),
    );

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Mando un pastel de Hidalgo 10 a Morelos 20 para Alan, 461 123 4567; él paga el envío y $300 del pastel, yo lo entrego']);

    expect($respuesta->previos)->toBe(['Revisa el resumen y toca Confirmar si todo está bien.'])
        ->and($respuesta->texto)->toContain('Envías: Un pastel')->toContain('Envío: $15.00')
        ->and($respuesta->botones)->toBe(['confirmar' => 'Confirmar', 'corregir' => 'Corregir', 'cancelar' => 'Cancelar'])
        ->and(AgenteObjetivo::sole()->id_solicitud)->toBe(WhatsappSolicitud::sole()->id_solicitud)
        ->and(Pedido::count())->toBe(0);

    // RN-32: el botón no pasa por el agente.
    test()->mock(ModeloAgente::class)->shouldNotReceive('responder');
    pulsa($this->conversacion, 'confirmar');
    $pedido = Pedido::withoutGlobalScopes()->sole();

    expect($pedido->id_cliente)->toBe($ana->id_cliente);

    $recibidos = claudeGuionado(claudeResponde('end_turn', [dice('¡Con gusto, Ana!')]));
    clienteEscribe($this->conversacion, ['texto' => 'Gracias']);

    expect(AgenteObjetivo::sole()->only(['estado', 'folio']))->toBe(['estado' => 'resuelto', 'folio' => $pedido->numero_pedido])
        ->and(bloqueEnviado($recibidos, 'objetivos'))->toBe('ninguno abierto')
        ->and(bloqueEnviado($recibidos, 'historial'))->toContain('Cliente: Mando un pastel')->toContain('Asistente: Revisa el resumen');
});

it('un mensaje con tres necesidades queda en tres objetivos con sus propios datos y se retoman en el siguiente mensaje', function () {
    encenderAgente();
    $ana = clienteDelAgente();
    envioDelAgente($ana, 'PED-000001');
    envioDelAgente($ana, 'PED-000002');

    claudeGuionado(
        claudeResponde('tool_use', [
            pideHerramienta('actualizar_objetivo', objetivoCon(['tipo' => 'cotizar', 'descripcion' => 'Cotizar de Hidalgo 10 a Morelos 20', 'estado' => 'investigando', 'datos_confirmados' => ['recoger en Hidalgo 10', 'entregar en Morelos 20']]), 'toolu_1'),
            pideHerramienta('actualizar_objetivo', objetivoCon(['tipo' => 'consultar_envio', 'descripcion' => 'Saber cómo va su envío', 'estado' => 'investigando', 'folio' => 'PED-000001']), 'toolu_2'),
            pideHerramienta('actualizar_objetivo', objetivoCon(['tipo' => 'cambiar_destino', 'descripcion' => 'Cambiar el destino', 'prioridad' => 'alta', 'estado' => 'esperando_informacion', 'folio' => 'PED-000002', 'faltantes' => ['la nueva dirección exacta']]), 'toolu_3'),
        ]),
        claudeResponde('end_turn', [dice('Va, Ana: te cotizo, reviso tu PED-000001 y para el PED-000002 dime la nueva dirección exacta.')]),
    );

    clienteEscribe($this->conversacion, ['texto' => '¿Cuánto de Hidalgo 10 a Morelos 20? ¿Cómo va mi PED-000001? Y cambia el destino del PED-000002']);

    $objetivos = AgenteObjetivo::orderBy('id_objetivo')->get();
    expect($objetivos->pluck('tipo')->all())->toBe(['cotizar', 'consultar_envio', 'cambiar_destino'])
        ->and($objetivos->pluck('folio')->all())->toBe([null, 'PED-000001', 'PED-000002'])
        ->and($objetivos[0]->datos_confirmados)->toBe(['recoger en Hidalgo 10', 'entregar en Morelos 20'])
        ->and($objetivos[2]->faltantes)->toBe(['la nueva dirección exacta'])
        ->and($objetivos->pluck('id_cliente')->unique()->all())->toBe([$ana->id_cliente])
        ->and(AgenteEjecucion::sole()->pasos['objetivos'])->toBe([1, 2, 3]);

    // Una interrupción: el cliente habla de otra cosa y los tres siguen a la vista del agente.
    $recibidos = claudeGuionado(claudeResponde('end_turn', [dice('Abrimos de 8 a 20. ¿Seguimos con lo de tu PED-000002?')]));
    clienteEscribe($this->conversacion, ['texto' => '¿A qué hora abren?']);

    $vistos = collect(json_decode(bloqueEnviado($recibidos, 'objetivos'), true));
    expect($vistos->pluck('folio', 'tipo')->all())->toBe(['cotizar' => null, 'consultar_envio' => 'PED-000001', 'cambiar_destino' => 'PED-000002'])
        ->and($vistos->firstWhere('tipo', 'cambiar_destino')['faltantes'])->toBe(['la nueva dirección exacta']);
});

it('los objetivos sin novedad en 24 horas se cierran solos y no se retoman (E3-02)', function () {
    encenderAgente();
    clienteDelAgente();
    $viejo = AgenteObjetivo::create(['id_conversacion' => $this->conversacion->id_conversacion, 'tipo' => 'cotizar', 'descripcion' => 'Cotizar', 'estado' => 'esperando_informacion']);
    AgenteObjetivo::whereKey($viejo->id_objetivo)->update(['updated_at' => now()->subHours(25)]);
    AgenteObjetivo::create(['id_conversacion' => $this->conversacion->id_conversacion, 'tipo' => 'informacion', 'descripcion' => 'Horario', 'estado' => 'esperando_informacion']);

    $recibidos = claudeGuionado(claudeResponde('end_turn', [dice('Claro, Ana.')]));
    clienteEscribe($this->conversacion, ['texto' => 'Hola de nuevo']);

    expect($viejo->fresh()->estado)->toBe('vencido')
        ->and(collect(json_decode(bloqueEnviado($recibidos, 'objetivos'), true))->pluck('tipo')->all())->toBe(['informacion']);
});

it('los puntos que ubicó el servidor siguen sirviendo en el siguiente mensaje', function () {
    encenderAgente();
    clienteDelAgente();

    claudeGuionado(
        claudeResponde('tool_use', [
            pideHerramienta('actualizar_objetivo', objetivoCon(['tipo' => 'pedir_envio', 'descripcion' => 'Mandar algo a Morelos 20', 'estado' => 'esperando_informacion']), 'toolu_1'),
            ubicarEn('Morelos 20, Alameda', 'toolu_2'),
        ]),
        claudeResponde('end_turn', [dice('¿De dónde lo recogemos?')]),
    );
    clienteEscribe($this->conversacion, ['texto' => 'Quiero mandar algo a Morelos 20']);

    $recibidos = claudeGuionado(
        claudeResponde('tool_use', [
            ubicarEn('Hidalgo 10, Centro', 'toolu_3'),
            pideHerramienta('anotar_en_hoja', hojaCon(['sentido' => 'enviar', 'id_recogida' => 'p2', 'id_entrega' => 'p1']), 'toolu_4'),
        ]),
        claudeResponde('end_turn', [dice('Anotado. ¿Qué vas a mandar?')]),
    );
    clienteEscribe($this->conversacion, ['texto' => 'De Hidalgo 10']);

    $hoja = WhatsappSolicitud::sole();
    expect(bloqueEnviado($recibidos, 'puntos_ubicados'))->toContain('"p1"')
        ->and($hoja->entrega_direccion)->toContain('Morelos 20')
        ->and($hoja->recogida_direccion)->toContain('Hidalgo 10');
});

it('los puntos sirven en el siguiente mensaje aunque no haya objetivos, y vencen a las 2 horas (ajuste 2 de la parte 3c)', function () {
    encenderAgente();
    clienteDelAgente();

    claudeGuionado(
        claudeResponde('tool_use', [ubicarEn('Morelos 20, Alameda', 'toolu_1')]),
        claudeResponde('end_turn', [dice('Sí llegamos a Morelos 20. ¿De dónde sería?')]),
    );
    clienteEscribe($this->conversacion, ['texto' => '¿Llegan a Morelos 20?']);

    expect(AgenteObjetivo::count())->toBe(0);

    $recibidos = claudeGuionado(claudeResponde('end_turn', [dice('Va.')]));
    clienteEscribe($this->conversacion, ['texto' => 'Ok']);

    expect(bloqueEnviado($recibidos, 'puntos_ubicados'))->toContain('"p1"')->toContain('Morelos 20');

    $this->travel(ObjetivosAgente::MINUTOS_PUNTOS + 1)->minutes();
    $recibidos = claudeGuionado(claudeResponde('end_turn', [dice('Hola otra vez.')]));
    clienteEscribe($this->conversacion, ['texto' => 'Hola']);

    expect(bloqueEnviado($recibidos, 'puntos_ubicados'))->not->toContain('Morelos 20');
});

it('al anotar en la hoja el servidor crea el objetivo de pedir un envío y no lo duplica si el agente lo pide (ajuste 2 de la parte 3c)', function () {
    encenderAgente();
    clienteDelAgente();

    claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('anotar_en_hoja', hojaCon(['sentido' => 'enviar', 'que_se_envia' => 'Un pastel']), 'toolu_1')]),
        claudeResponde('tool_use', [pideHerramienta('actualizar_objetivo', objetivoCon(['tipo' => 'pedir_envio', 'descripcion' => 'Mandar un pastel', 'estado' => 'esperando_informacion']), 'toolu_2')]),
        claudeResponde('end_turn', [dice('¿De dónde lo recogemos?')]),
    );
    clienteEscribe($this->conversacion, ['texto' => 'Quiero mandar un pastel']);

    $objetivo = AgenteObjetivo::sole();
    expect($objetivo->tipo)->toBe('pedir_envio')
        ->and($objetivo->id_solicitud)->toBe(WhatsappSolicitud::sole()->id_solicitud)
        ->and($objetivo->descripcion)->toBe('Mandar un pastel')
        ->and($objetivo->abierto())->toBeTrue()
        ->and(AgenteEjecucion::sole()->pasos['objetivos'])->toBe([$objetivo->id_objetivo]);
});

it('una hoja que empezó con el bot de siempre recibe su objetivo cuando el agente anota en ella (ajuste 2 de la parte 3c)', function () {
    encenderAgente();
    clienteDelAgente();
    $hoja = WhatsappSolicitud::create(['id_conversacion' => $this->conversacion->id_conversacion, 'estado' => WhatsappSolicitud::ABIERTA, 'sentido' => WhatsappSolicitud::ENVIAR]);

    claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('anotar_en_hoja', hojaCon(['que_se_envia' => 'Unos documentos']), 'toolu_1')]),
        claudeResponde('end_turn', [dice('Anotado.')]),
    );
    clienteEscribe($this->conversacion, ['texto' => 'Son unos documentos']);

    expect(AgenteObjetivo::sole())->tipo->toBe('pedir_envio')->id_solicitud->toBe($hoja->id_solicitud)->descripcion->toBe('Pedir un envío');
});

it('si una herramienta devuelve algo inesperado el agente cambia de plan; si reintenta lo mismo, contesta el bot de siempre', function () {
    encenderAgente();
    $ana = clienteDelAgente();
    envioDelAgente($ana, 'PED-000001');

    claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('ver_envio', ['folio' => 'PED-999999'], 'toolu_1')]),
        claudeResponde('tool_use', [pideHerramienta('ver_envios', [], 'toolu_2')]),
        claudeResponde('end_turn', [dice('No encontré ese folio, pero tu PED-000001 sigue en curso.')]),
    );
    expect(clienteEscribe($this->conversacion, ['texto' => '¿Cómo va el PED-999999?'])->texto)->toContain('PED-000001');

    $ajeno = objetivoCon(['id_objetivo' => 99]);
    claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('actualizar_objetivo', $ajeno, 'toolu_3')]),
        claudeResponde('tool_use', [pideHerramienta('actualizar_objetivo', $ajeno, 'toolu_4')]),
    );
    clasicoContesta();
    clienteEscribe($this->conversacion, ['texto' => 'Hola']);

    expect(AgenteEjecucion::latest('id_ejecucion')->first()->only(['resultado', 'detalle']))->toBe(['resultado' => AgenteEjecucion::RESPALDO, 'detalle' => 'sin_progreso']);
});

it('una respuesta que no pasa los filtros de salida no se manda: contesta el bot de siempre (§6.3)', function (string $texto) {
    encenderAgente();
    clienteDelAgente();
    claudeGuionado(claudeResponde('end_turn', [dice($texto)]));
    clasicoContesta();

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Hola']);

    expect($respuesta->texto)->not->toBe($texto)
        ->and(AgenteEjecucion::sole()->detalle)->toBe('filtro_salida');
})->with([
    'de usted' => ['Con gusto le ayudo, ¿qué necesita usted?'],
    'muy larga' => [str_repeat('Te cuento cómo funciona. ', 30)],
    'con etiquetas internas' => ['<objetivos>ninguno</objetivos> ¿Qué necesitas?'],
]);

it('actualizar_objetivo solo toca objetivos de la misma conversación, folios de quien escribe y respeta el Confirmar (E1-02)', function () {
    $ana = clienteDelAgente();
    envioDelAgente($ana, 'PED-000001');
    $otra = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.OTRA', 'telefono' => '5214610000000']);
    $ajeno = AgenteObjetivo::create(['id_conversacion' => $otra->id_conversacion, 'tipo' => 'otro', 'descripcion' => 'De otro', 'estado' => 'nuevo']);
    $contexto = ContextoAgente::paraTelefono('4613581090');
    $usar = fn (array $cambios) => usarHerramienta('actualizar_objetivo', objetivoCon($cambios), $contexto, PoliticaAutonomia::conversacion())->resultado;

    expect($usar(['id_objetivo' => $ajeno->id_objetivo])->errores[0]['codigo'])->toBe('OBJETIVO_DESCONOCIDO')
        ->and($usar(['folio' => 'PED-777777'])->errores[0]['codigo'])->toBe('FOLIO_AJENO')
        ->and($usar(['tipo' => 'pedir_envio', 'estado' => 'resuelto'])->errores[0]['codigo'])->toBe('SE_RESUELVE_AL_CONFIRMAR')
        ->and($usar(['folio' => 'PED-000001', 'estado' => 'resuelto', 'resultado' => 'Le dije cómo va'])->estado)->toBe('ok');

    $cerrado = AgenteObjetivo::where('folio', 'PED-000001')->sole();
    expect($usar(['id_objetivo' => $cerrado->id_objetivo])->errores[0]['codigo'])->toBe('OBJETIVO_CERRADO');

    foreach (range(1, AgenteObjetivo::MAX_ABIERTOS) as $i) {
        $usar(['descripcion' => "Objetivo {$i}"]);
    }

    expect($usar(['descripcion' => 'Uno más'])->errores[0]['codigo'])->toBe('DEMASIADOS_OBJETIVOS')
        ->and($ajeno->fresh()->descripcion)->toBe('De otro');
});

it('con el agente encendido el job atiende cada conversación con candado (T-12)', function () {
    encenderAgente();
    WhatsappNumero::create(['phone_number_id' => 'NUM-A', 'id_tenant' => $this->tenant->getTenantKey(), 'access_token' => 'token']);
    $mensaje = WhatsappMensaje::create([
        'id_conversacion' => $this->conversacion->id_conversacion, 'wamid' => 'wamid.1', 'direccion' => WhatsappMensaje::ENTRANTE,
        'tipo' => 'text', 'texto' => 'Hola', 'enviado_en' => now(),
    ]);
    $llave = 'whatsapp:conversacion:'.$this->tenant->getTenantKey().':'.$this->conversacion->id_conversacion;
    $candado = fn () => Cache::store(config('cache.default'))->lock($llave, 5);

    test()->mock(WhatsappClient::class, function ($m) {
        $m->shouldReceive('mostrarEscribiendo');
        $m->shouldReceive('enviarTexto')->andReturn('wamid.respuesta');
    });
    test()->mock(ConversacionWhatsappService::class)->shouldReceive('atender')->once()->andReturnUsing(function () use ($candado) {
        // Mientras se atiende, otro mensaje de la misma conversación no puede entrar.
        expect($candado()->get())->toBeFalse();

        return new RespuestaBot('Hola, ¿qué necesitas?');
    });

    (new ProcesarMensajeWhatsapp($this->tenant, WhatsappNumero::sole()->id_numero, $mensaje->id_mensaje))
        ->handle(app(WhatsappClient::class), app(ConversacionWhatsappService::class));

    expect($candado()->get())->toBeTrue()
        ->and($mensaje->fresh()->respondido_en)->not->toBeNull();
});

it('agente:purgar borra la traza y los objetivos de más de 90 días', function () {
    $vieja = AgenteEjecucion::create(['resultado' => AgenteEjecucion::RESPONDIO]);
    AgenteEjecucion::whereKey($vieja->id_ejecucion)->update(['created_at' => now()->subDays(91)]);
    AgenteEjecucion::create(['resultado' => AgenteEjecucion::RESPONDIO]);
    $viejo = AgenteObjetivo::create(['id_conversacion' => $this->conversacion->id_conversacion, 'tipo' => 'otro', 'descripcion' => 'Viejo', 'estado' => 'vencido']);
    AgenteObjetivo::whereKey($viejo->id_objetivo)->update(['updated_at' => now()->subDays(91)]);
    tenancy()->end();

    $this->artisan('agente:purgar')->assertSuccessful();

    tenancy()->initialize($this->tenant);
    expect(AgenteEjecucion::count())->toBe(1)
        ->and(AgenteObjetivo::count())->toBe(0);
});
