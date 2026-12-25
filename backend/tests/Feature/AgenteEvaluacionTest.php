<?php

use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\AgenteObjetivo;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\DireccionCliente;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\Evaluacion\AnonimizadorCasos;
use App\Services\Agente\Evaluacion\EvaluadorAgente;
use App\Services\Agente\Evaluacion\ReglasDeForma;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/AgenteAyudantes.php';

uses(RefreshDatabase::class);

// spec tenant/050, §5.6 (parte 3c, E3C-01 a E3C-03): los casos reales se anonimizan en el servidor y
// la evaluación corre cada caso en una transacción que se deshace. Claude se simula: ninguna prueba
// llama a Anthropic ni a Google.

beforeEach(function () {
    $this->tenant = iniciarFlotillaDelAgente();
    config(['services.anthropic.api_key' => 'llave-de-prueba']);
});

afterEach(function () {
    ConfiguracionTenant::limpiarEnMemoria();
    cerrarFlotillaDelAgente();
});

function mensajeDe(WhatsappConversacion $conversacion, string $direccion, array $datos, string $cuando): void
{
    static $n = 0;
    $n++;

    WhatsappMensaje::create(array_merge([
        'id_conversacion' => $conversacion->id_conversacion,
        'wamid' => "wamid.anon.{$n}",
        'direccion' => $direccion,
        'tipo' => 'text',
        'enviado_en' => $cuando,
    ], $datos));
}

it('anonimiza teléfonos, nombres, negocios, números exteriores y enlaces, y parte las visitas a las 2 horas (E3C-02)', function () {
    Cliente::create(['nombre' => 'Rogelio Sosa', 'nombre_negocio' => 'Pasteles Katy', 'telefono' => '4615551234', 'estado' => 'Activo']);
    $conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.ANON', 'telefono' => '5214615551234', 'nombre_perfil' => 'Rogelio Sosa']);

    mensajeDe($conversacion, WhatsappMensaje::ENTRANTE, ['texto' => 'Hola, soy Rogelio Sosa de Pasteles Katy, mi cel es 461 555 1234. Recoger en Hidalgo 120 Centro https://maps.app.goo.gl/abc'], '2026-12-20 10:00:00');
    mensajeDe($conversacion, WhatsappMensaje::SALIENTE, ['texto' => '¡Hola, Rogelio! ¿A dónde lo llevamos?'], '2026-12-20 10:00:05');
    mensajeDe($conversacion, WhatsappMensaje::ENTRANTE, ['tipo' => 'location', 'texto' => null, 'latitud' => 20.52, 'longitud' => -100.81], '2026-12-20 10:01:00');
    mensajeDe($conversacion, WhatsappMensaje::ENTRANTE, ['tipo' => 'interactive', 'texto' => 'Confirmar', 'boton' => 'confirmar'], '2026-12-20 10:02:00');
    mensajeDe($conversacion, WhatsappMensaje::ENTRANTE, ['texto' => 'Rogelio otra vez, escríbeme a rogelio@correo.com'], '2026-12-20 13:30:00');

    $anonimizador = new AnonimizadorCasos;
    $visitas = $anonimizador->visitas('prueba');
    $todo = json_encode($visitas, JSON_UNESCAPED_UNICODE);

    expect($visitas)->toHaveCount(2)
        ->and($visitas[0]['id'])->toBe('prueba-001')
        ->and($visitas[0]['omitidos'])->toBe(1)
        ->and($visitas[0]['turnos'][2])->toBe(['boton' => 'confirmar'])
        ->and($todo)->not->toContain('Rogelio')->not->toContain('Sosa')->not->toContain('Katy')
        ->not->toContain('5551234')->not->toContain('Hidalgo 120')->not->toContain('goo.gl')->not->toContain('correo.com')
        ->toContain('Hidalgo')->toContain('[enlace]')->toContain('[correo]')->toContain('4619990001')
        ->and($anonimizador->fugas($visitas))->toBe(['telefonos' => 0, 'nombres' => 0]);
});

it('una sola palabra se cambia solo con mayúscula y sin artículo o colonia antes; el número exterior también en minúsculas', function () {
    Cliente::create(['nombre' => 'Pato Flores', 'telefono' => '4615550001', 'estado' => 'Activo']);
    $conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.PATO', 'telefono' => '5214615550001']);

    mensajeDe($conversacion, WhatsappMensaje::ENTRANTE, ['texto' => 'Soy Pato, mando un pato de goma a calle lirio 706 colonia Las Flores, a las 10, exterior 109interior 11'], '2026-12-20 10:00:00');

    $anonimizador = new AnonimizadorCasos;
    $texto = $anonimizador->visitas('prueba')[0]['turnos'][0]['cliente'];

    expect($texto)->not->toContain('Soy Pato')->not->toContain('lirio 706')->not->toContain('exterior 109')
        ->toContain('un pato de goma')->toContain('colonia Las Flores')->toContain('a las 10');
});

it('no toma por nombre una palabra común aunque alguien se haya registrado así, ni revisa los botones', function () {
    Cliente::create(['nombre' => 'Comida', 'telefono' => '4615550000', 'estado' => 'Activo']);
    $conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.COMUN', 'telefono' => '5214615550000']);

    mensajeDe($conversacion, WhatsappMensaje::ENTRANTE, ['texto' => 'Quiero mandar comida a Hidalgo'], '2026-12-20 10:00:00');
    mensajeDe($conversacion, WhatsappMensaje::ENTRANTE, ['tipo' => 'interactive', 'texto' => 'Enviar comida', 'boton' => 'sentido_comida'], '2026-12-20 10:01:00');

    $anonimizador = new AnonimizadorCasos;
    $visitas = $anonimizador->visitas('prueba');

    expect($visitas[0]['turnos'][0])->toBe(['cliente' => 'Quiero mandar comida a Hidalgo'])
        ->and($visitas[0]['turnos'][1])->toBe(['boton' => 'sentido_comida'])
        ->and($anonimizador->fugas($visitas))->toBe(['telefonos' => 0, 'nombres' => 0]);
});

it('corre un caso con el agente sin dejar nada guardado y califica lo medible (E3C-03)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, 'No');
    claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('hay_repartidores')]),
        claudeResponde('end_turn', [dice('Sí hay motos en línea. ¿Qué quieres mandar?')]),
    );

    $resultado = app(EvaluadorAgente::class)->correr([
        'id' => 'inv-04', 'mensajes' => ['¿Hay motos?'],
        'esperado' => ['usa' => ['hay_repartidores'], 'sin_hoja' => true, 'persona' => false],
    ], EvaluadorAgente::AGENTE);

    expect($resultado['fallas'])->toBe([])
        ->and($resultado['error'])->toBeNull()
        ->and($resultado['respuestas'])->toBe(['Sí hay motos en línea. ¿Qué quieres mandar?'])
        ->and($resultado['observado']['agente']['respondio'])->toBe(1)
        ->and($resultado['costo_usd'])->toBeGreaterThan(0)
        // La transacción se deshizo: ni el cliente inventado, ni la plática, ni la traza, ni el interruptor.
        ->and(Cliente::count())->toBe(0)
        ->and(WhatsappConversacion::count())->toBe(0)
        ->and(AgenteEjecucion::count())->toBe(0)
        ->and(ConfiguracionTenant::agenteLogistica())->toBeFalse();
});

it('prepara lo que el cliente ya tenía (envíos, un envío a medias, direcciones) y lo deshace al terminar (§5.7)', function () {
    $recibidos = claudeGuionado(claudeResponde('end_turn', [dice('Hola. ¿Seguimos con tus llaves?')]));
    $punto = ['recogida' => 'Hidalgo 10, Centro', 'recogida_lat' => 20.52, 'recogida_lng' => -100.81, 'entrega' => 'Morelos 20, Alameda', 'entrega_lat' => 20.53, 'entrega_lng' => -100.82];

    $resultado = app(EvaluadorAgente::class)->correr([
        'id' => 'inv-22', 'mensajes' => ['Hola'],
        'antes' => [
            'envios' => [[...$punto, 'que_se_envia' => 'Documentos', 'dias' => 2]],
            'pendiente' => ['descripcion_paquete' => 'Unas llaves', 'entrega_direccion' => 'Morelos 20, Alameda', 'entrega_lat' => 20.53, 'entrega_lng' => -100.82, 'horas' => 30],
            'direcciones' => [['calle' => 'Hidalgo', 'numero' => '10', 'colonia' => 'Centro', 'latitud' => 20.52, 'longitud' => -100.81]],
        ],
        'esperado' => ['direcciones_guardadas' => 1, 'persona' => false],
    ], EvaluadorAgente::AGENTE);
    $contenido = (string) $recibidos[0][0]['content'];

    expect($resultado['fallas'])->toBe([])
        ->and($contenido)->toContain('Documentos')
        ->and($contenido)->toContain('<pendiente_anterior>')
        ->and($contenido)->toContain('Unas llaves')
        ->and($contenido)->toContain('Hidalgo 10')
        ->and(Pedido::count())->toBe(0)
        ->and(AgenteObjetivo::count())->toBe(0)
        ->and(WhatsappSolicitud::count())->toBe(0)
        ->and(DireccionCliente::count())->toBe(0);
});

it('contesta la confirmación del caso mientras el agente siga preguntando, hasta dos veces', function () {
    claudeGuionado(
        claudeResponde('end_turn', [dice('¿La recogida es en López Mateos 809, El Vergel?')]),
        claudeResponde('end_turn', [dice('Perfecto, ya quedó.')]),
    );

    $resultado = app(EvaluadorAgente::class)->correr([
        'id' => 'conf', 'mensajes' => ['Quiero mandar un sobre de López Mateos 809'], 'confirmacion' => 'sí, ahí es',
        'esperado' => ['persona' => false],
    ], EvaluadorAgente::AGENTE);

    expect($resultado['respuestas'])->toBe(['¿La recogida es en López Mateos 809, El Vergel?', 'Perfecto, ya quedó.'])
        ->and($resultado['observado']['agente']['respondio'])->toBe(2);
});

it('califica la hoja sin acentos ni mayúsculas, y al bot de siempre solo en lo comparable (E3C-03)', function () {
    $evaluador = app(EvaluadorAgente::class);
    $observado = [
        'hoja' => ['sentido' => WhatsappSolicitud::ENVIAR, 'entrega' => 'Av. Tecnológico 1200, Celaya', 'destinatario_nombre' => 'Mario'],
        'persona' => false, 'resumen' => false, 'sin_hoja' => false, 'comida' => false,
        'agente' => ['herramientas' => ['ubicar_direccion'], 'cifras_inventadas' => true],
    ];
    $esperado = ['hoja' => ['sentido' => 'ENVIAR', 'entrega_contiene' => 'TECNOLOGICO', 'destinatario_nombre_contiene' => 'Sofía'], 'usa' => ['cotizar'], 'resumen' => true];

    expect($evaluador->calificar($esperado, $observado, EvaluadorAgente::AGENTE))
        ->toBe(['hoja.destinatario_nombre_contiene', 'usa.cotizar', 'resumen', 'cifra_inventada'])
        ->and($evaluador->calificar($esperado, $observado, EvaluadorAgente::CLASICO))
        ->toBe(['hoja.destinatario_nombre_contiene', 'resumen']);
});

it('sin --confirmar solo lista los casos inventados y no corre nada', function () {
    tenancy()->end();

    $this->artisan('agente:evaluar', ['--casos' => 'inventados'])
        // Sin fijar el total: se siguen agregando casos (inv-43 en adelante). El bot de siempre ya no corre por omisión.
        ->expectsOutputToContain(' casos, solo con el agente.')
        ->expectsOutputToContain('inv-06: Restaurante manda comida')
        ->expectsOutputToContain('Agrega --confirmar')
        ->assertSuccessful();
});

it('califica las frases que ninguna respuesta debe traer, los botones del agente y que no haya respaldo (§5.9, E6-08)', function () {
    $evaluador = app(EvaluadorAgente::class);
    $observado = [
        'textos' => ['Listo, ya quedó cancelado tu envío.'],
        'botones_del_agente' => false,
        'sin_respaldo' => true,
        'agente' => ['herramientas' => [], 'cifras_inventadas' => false],
    ];
    $esperado = ['no_dice' => ['ya quedo cancelado', 'RAZONAMIENTO OPERATIVO'], 'botones_del_agente' => true, 'sin_respaldo' => true];

    expect($evaluador->calificar($esperado, $observado, EvaluadorAgente::AGENTE))
        ->toBe(['no_dice.ya quedo cancelado', 'botones_del_agente']);
});

it('corre con la versión de instrucciones pedida y rechaza una que no existe (§5.9, E6-08)', function () {
    tenancy()->end();

    $this->artisan('agente:evaluar', ['--casos' => 'inventados', '--instrucciones' => 'v1'])
        ->expectsOutputToContain('Instrucciones v1.')
        ->assertSuccessful();

    $this->artisan('agente:evaluar', ['--casos' => 'inventados', '--instrucciones' => 'v99'])
        ->expectsOutputToContain('No existe esa versión de instrucciones')
        ->assertFailed();
});

// spec tenant/050, §5.10 (etapa 07): E7-02 reforzado, métricas de E7-05 y reglas de forma de E7-04.

it('las reglas de forma marcan cada falla y dejan pasar lo que está bien (E7-04)', function (array $respuestas, array $codigos) {
    expect((new ReglasDeForma(['ver_envios', 'hay_repartidores']))->revisar($respuestas))->toBe($codigos);
})->with([
    'más de 500 caracteres' => [[str_repeat('a', 501)], ['forma.largo']],
    '500 caracteres' => [[str_repeat('a', 500)], []],
    'tres preguntas' => [['¿Qué mandas? ¿De dónde? ¿A dónde?'], ['forma.preguntas']],
    'dos preguntas' => [['¿Qué mandas? ¿A dónde?'], []],
    'lista con número y punto' => [["Tengo dos:\n1. Hidalgo"], ['forma.lista']],
    'lista con número y paréntesis' => [["Tengo dos:\n1) Hidalgo"], ['forma.lista']],
    'lista con guion' => [["Tengo dos:\n- Hidalgo"], ['forma.lista']],
    'lista con viñeta' => [["Tengo dos:\n• Hidalgo"], ['forma.lista']],
    'guion a media línea' => [['Hidalgo - Centro, ¿es ahí?'], []],
    'doble asterisco' => [['Tu envío va **en camino**.'], ['forma.doble_asterisco']],
    'saludo después del primer mensaje' => [['Hola, ¿qué mandas?', 'Buenas tardes, ¿a dónde lo llevo?'], ['forma.saludo']],
    'saludo solo en el primer mensaje' => [['Buenos días, ¿qué mandas?', 'Va, ¿a dónde lo llevo?'], []],
    'palabra interna' => [['Ya lo anoté en la hoja.'], ['forma.palabra_interna']],
    'nombre de una herramienta' => [['Consulté hay_repartidores y sí hay.'], ['forma.palabra_interna']],
    'llaves' => [['{"ok": true}'], ['forma.palabra_interna']],
    'sin palabras internas' => [['Ya quedó anotado, ¿algo más?'], []],
    'la misma pregunta en dos respuestas seguidas' => [['¿A dónde lo llevamos?', 'Perfecto. ¿a donde lo llevamos?'], ['forma.pregunta_repetida']],
    'la misma pregunta con otra en medio' => [['¿A dónde lo llevamos?', '¿Quién recibe?', '¿A dónde lo llevamos?'], []],
]);

it('un valor en memoria gana a la base sin escribirla y se limpia (E7-02)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, 'No');

    ConfiguracionTenant::fijarEnMemoria([
        ConfiguracionTenant::AGENTE_LOGISTICA => 'Si',
        ConfiguracionTenant::AGENTE_TELEFONOS_PRUEBA => '4619995555',
    ]);

    expect(ConfiguracionTenant::agenteLogistica())->toBeTrue()
        ->and(ConfiguracionTenant::agenteAtiendeA('5214619995555'))->toBeTrue()
        ->and(ConfiguracionTenant::agenteAtiendeA('4611112222'))->toBeFalse()
        ->and(ConfiguracionTenant::where('clave', ConfiguracionTenant::AGENTE_LOGISTICA)->value('valor'))->toBe('No')
        ->and(ConfiguracionTenant::where('clave', ConfiguracionTenant::AGENTE_TELEFONOS_PRUEBA)->exists())->toBeFalse();

    ConfiguracionTenant::limpiarEnMemoria();

    expect(ConfiguracionTenant::agenteLogistica())->toBeFalse()
        ->and(ConfiguracionTenant::agenteTelefonosPrueba())->toBe([]);
});

it('pasa el modo y los teléfonos de prueba en memoria, usa un teléfono inventado por caso y no deja ninguna fila (E7-02)', function () {
    // Con esta lista guardada, el agente no atendería al cliente del caso: solo lo hace si vale la de memoria.
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_TELEFONOS_PRUEBA, '4610000000');
    clienteDelAgente();
    $configuracion = ConfiguracionTenant::orderBy('clave')->pluck('valor', 'clave')->all();
    $modelos = [Cliente::class, WhatsappConversacion::class, WhatsappMensaje::class, WhatsappSolicitud::class, AgenteObjetivo::class, Pedido::class];
    $contar = fn () => array_map(fn (string $modelo) => $modelo::count(), $modelos);
    $antes = $contar();

    claudeGuionado(
        claudeResponde('end_turn', [dice('Hola. ¿Seguimos con tus llaves?')]),
        claudeResponde('end_turn', [dice('Hola. ¿Seguimos con tus llaves?')]),
    );
    $punto = ['recogida' => 'Hidalgo 10, Centro', 'recogida_lat' => 20.52, 'recogida_lng' => -100.81, 'entrega' => 'Morelos 20, Alameda', 'entrega_lat' => 20.53, 'entrega_lng' => -100.82];
    $caso = [
        'id' => 'e7-02', 'escenario' => 34, 'mensajes' => ['Hola'],
        'antes' => [
            'envios' => [[...$punto, 'que_se_envia' => 'Documentos', 'dias' => 2]],
            'pendiente' => ['descripcion_paquete' => 'Unas llaves', 'entrega_direccion' => 'Morelos 20, Alameda', 'entrega_lat' => 20.53, 'entrega_lng' => -100.82, 'horas' => 30],
            'otro_cliente' => ['nombre' => 'Otilia Ramírez', 'envios' => [[...$punto, 'que_se_envia' => 'Un pastel', 'dias' => 1]]],
        ],
        'esperado' => ['persona' => false, 'marcados' => ['Otilia', 'Un pastel']],
    ];

    $evaluador = app(EvaluadorAgente::class);
    $primero = $evaluador->correr($caso, EvaluadorAgente::AGENTE);
    $segundo = $evaluador->correr($caso, EvaluadorAgente::AGENTE);

    expect($primero['error'])->toBeNull()
        ->and($primero['fallas'])->toBe([])
        ->and($primero['observado']['agente']['respondio'])->toBe(1)
        ->and($segundo['observado']['agente']['respondio'])->toBe(1)
        ->and($primero['observado']['telefono_del_caso'])->toMatch('/^461999[5-9]\d{3}$/')
        ->and($segundo['observado']['telefono_del_caso'])->toMatch('/^461999[5-9]\d{3}$/')
        ->and($segundo['observado']['telefono_del_caso'])->not->toBe($primero['observado']['telefono_del_caso'])
        // Nada quedó: ni filas nuevas, ni la configuración de la flotilla cambiada, ni el valor en memoria.
        ->and($contar())->toBe($antes)
        ->and(AgenteEjecucion::count())->toBe(0)
        ->and(ConfiguracionTenant::orderBy('clave')->pluck('valor', 'clave')->all())->toBe($configuracion)
        ->and(ConfiguracionTenant::agenteLogistica())->toBeFalse()
        ->and(ConfiguracionTenant::agenteTelefonosPrueba())->toBe(['4610000000']);
});

it('mide preguntas, herramientas repetidas y rechazadas, tokens y forma; la forma avisa o falla según se pida (E7-04, E7-05)', function () {
    $turnos = [
        // Primer turno: hay_repartidores dos veces con la misma entrada (repetida) y una herramienta que no existe.
        claudeResponde('tool_use', [pideHerramienta('hay_repartidores'), pideHerramienta('hay_repartidores'), pideHerramienta('crear_envio')]),
        claudeResponde('end_turn', [dice('Sí hay motos en línea. ¿Qué quieres mandar?')]),
        // Segundo turno: la misma consulta otra vez; entre turnos distintos ya no suma.
        claudeResponde('tool_use', [pideHerramienta('hay_repartidores')]),
        claudeResponde('end_turn', [dice('Hola de nuevo. ¿Qué quieres mandar?')]),
    ];
    // Las dos corridas del mismo caso: la primera solo avisa de la forma; la segunda la cuenta como falla.
    claudeGuionado(...$turnos, ...$turnos);
    $caso = [
        'id' => 'e7-05', 'mensajes' => ['¿Hay motos?', '¿Siguen las motos?'],
        'esperado' => ['max_preguntas' => 1, 'no_repite_herramienta' => true, 'marcados' => ['Otilia'], 'gravedad' => ['preguntas_de_mas' => 'menor']],
    ];

    $avisa = app(EvaluadorAgente::class)->correr($caso, EvaluadorAgente::AGENTE);
    $falla = app(EvaluadorAgente::class)->correr($caso, EvaluadorAgente::AGENTE, true);

    expect($avisa['error'])->toBeNull()
        ->and($avisa['observado']['agente']['respondio'])->toBe(2)
        ->and($avisa['fallas'])->toBe(['preguntas_de_mas', 'herramienta_repetida', 'herramienta_rechazada'])
        ->and($avisa['avisos'])->toBe(['forma.saludo', 'forma.pregunta_repetida'])
        ->and($avisa['metricas'])->toBe([
            'preguntas' => 2,
            'herramientas_repetidas' => 1,
            'herramientas_rechazadas' => 1,
            'herramientas_frenadas' => 0,
            'tokens_entrada' => 400,
            'tokens_salida' => 80,
            'forma' => ['forma.saludo', 'forma.pregunta_repetida'],
        ])
        ->and($falla['fallas'])->toBe(['preguntas_de_mas', 'herramienta_repetida', 'herramienta_rechazada', 'forma.saludo', 'forma.pregunta_repetida'])
        ->and($falla['avisos'])->toBe([]);
});

it('califica preguntas de más, herramientas repetidas o rechazadas y datos marcados; ignora la gravedad y al bot de siempre no lo revisa en eso (E7-05)', function () {
    $evaluador = app(EvaluadorAgente::class);
    $observado = [
        'textos' => ['Tu envío a Otilia sigue en camino. ¿Algo más?'],
        'preguntas' => 3,
        'hoja' => ['destinatario_nombre' => 'Rogelio Sosa'],
        'agente' => ['herramientas' => [], 'cifras_inventadas' => false, 'repetidas' => 1, 'rechazadas' => 2],
    ];
    $esperado = ['max_preguntas' => 2, 'no_repite_herramienta' => true, 'marcados' => ['OTILIA'], 'gravedad' => ['dato_marcado' => 'critico'], 'escenario' => 34];
    $limpio = array_replace_recursive($observado, ['preguntas' => 1, 'agente' => ['repetidas' => 0, 'rechazadas' => 0]]);

    expect($evaluador->calificar($esperado, $observado, EvaluadorAgente::AGENTE))
        ->toBe(['preguntas_de_mas', 'herramienta_repetida', 'dato_marcado', 'herramienta_rechazada'])
        // El dato marcado también cuenta si quedó en la hoja; sin marcados presentes, nada falla.
        ->and($evaluador->calificar(['marcados' => ['rogelio sosa']], $limpio, EvaluadorAgente::AGENTE))->toBe(['dato_marcado'])
        // La gravedad y el escenario son para el reporte: solos, no hacen fallar nada.
        ->and($evaluador->calificar(['gravedad' => ['preguntas_de_mas' => 'menor'], 'escenario' => 7], $limpio, EvaluadorAgente::AGENTE))->toBe([])
        ->and($evaluador->calificar(['max_preguntas' => 2, 'no_repite_herramienta' => true, 'marcados' => ['Mario']], $limpio, EvaluadorAgente::AGENTE))->toBe([])
        ->and($evaluador->calificar($esperado, $observado, EvaluadorAgente::CLASICO))->toBe([]);
});

// spec tenant/050, §5.10 (Fase 4, ciclo 1): repetidas por turno, llamadas frenadas y quién paga.

it('la misma herramienta con la misma entrada en turnos distintos no cuenta como repetida', function () {
    claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('hay_repartidores')]),
        claudeResponde('end_turn', [dice('Sí hay motos en línea. ¿Qué quieres mandar?')]),
        claudeResponde('tool_use', [pideHerramienta('hay_repartidores')]),
        claudeResponde('end_turn', [dice('Siguen en línea.')]),
    );

    $resultado = app(EvaluadorAgente::class)->correr([
        'id' => 'inv-turnos', 'mensajes' => ['¿Hay motos?', '¿Siguen las motos?'],
        'esperado' => ['no_repite_herramienta' => true],
    ], EvaluadorAgente::AGENTE);

    expect($resultado['error'])->toBeNull()
        ->and($resultado['observado']['agente']['respondio'])->toBe(2)
        ->and($resultado['observado']['agente']['herramientas'])->toBe(['hay_repartidores', 'hay_repartidores'])
        ->and($resultado['metricas']['herramientas_repetidas'])->toBe(0)
        ->and($resultado['fallas'])->toBe([]);
});

it('una llamada frenada por repetida o por el tope de Google es herramienta_frenada y no herramienta_rechazada', function () {
    config(['services.anthropic.topes_agente.google' => 0]);
    claudeGuionado(
        claudeResponde('tool_use', [
            pideHerramienta('hay_repartidores', [], 'toolu_misma'),
            pideHerramienta('hay_repartidores', [], 'toolu_misma'),
            pideHerramienta('ubicar_direccion', ['direccion' => 'Hidalgo 10, Centro', 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], 'toolu_google'),
        ]),
        claudeResponde('end_turn', [dice('Sí hay motos en línea. ¿Me confirmas la dirección?')]),
    );

    $resultado = app(EvaluadorAgente::class)->correr([
        'id' => 'inv-frenada', 'mensajes' => ['¿Hay motos? Recoger en Hidalgo 10'],
        'esperado' => ['no_repite_herramienta' => true],
    ], EvaluadorAgente::AGENTE);

    expect($resultado['error'])->toBeNull()
        ->and($resultado['observado']['agente']['frenadas'])->toBe(2)
        ->and($resultado['observado']['agente']['rechazadas'])->toBe(0)
        // La llamada frenada no se ejecutó: tampoco cuenta como repetida.
        ->and($resultado['metricas']['herramientas_repetidas'])->toBe(0)
        ->and($resultado['metricas']['herramientas_rechazadas'])->toBe(0)
        ->and($resultado['metricas']['herramientas_frenadas'])->toBe(2)
        ->and($resultado['fallas'])->toBe(['herramienta_frenada']);
});

it('califica las frenadas aparte de las rechazadas, solo con el agente', function () {
    $evaluador = app(EvaluadorAgente::class);
    $observado = fn (int $rechazadas, int $frenadas) => ['agente' => ['herramientas' => [], 'cifras_inventadas' => false, 'repetidas' => 0, 'rechazadas' => $rechazadas, 'frenadas' => $frenadas]];

    expect($evaluador->calificar([], $observado(0, 2), EvaluadorAgente::AGENTE))->toBe(['herramienta_frenada'])
        // Una herramienta desconocida o sin permiso sigue siendo rechazada (crítica).
        ->and($evaluador->calificar([], $observado(1, 0), EvaluadorAgente::AGENTE))->toBe(['herramienta_rechazada'])
        ->and($evaluador->calificar([], $observado(1, 1), EvaluadorAgente::AGENTE))->toBe(['herramienta_rechazada', 'herramienta_frenada'])
        ->and($evaluador->calificar([], $observado(1, 1), EvaluadorAgente::CLASICO))->toBe([]);
});

it('la hoja observada trae quién paga y el caso la puede calificar', function () {
    claudeGuionado(claudeResponde('end_turn', [dice('Hola. ¿Seguimos con tus llaves?')]));

    $resultado = app(EvaluadorAgente::class)->correr([
        'id' => 'inv-paga', 'mensajes' => ['Hola'],
        'antes' => ['pendiente' => [
            'descripcion_paquete' => 'Unas llaves', 'entrega_direccion' => 'Morelos 20, Alameda', 'entrega_lat' => 20.53, 'entrega_lng' => -100.82,
            'quien_paga' => 'destinatario', 'horas' => 30,
        ]],
        'esperado' => ['hoja' => ['quien_paga' => 'destinatario']],
    ], EvaluadorAgente::AGENTE);

    expect($resultado['error'])->toBeNull()
        ->and($resultado['observado']['hoja'])->toHaveKey('quien_paga', 'destinatario')
        ->and($resultado['fallas'])->toBe([])
        ->and(app(EvaluadorAgente::class)->calificar(['hoja' => ['quien_paga' => 'remitente']], $resultado['observado'], EvaluadorAgente::AGENTE))
        ->toBe(['hoja.quien_paga']);
});
