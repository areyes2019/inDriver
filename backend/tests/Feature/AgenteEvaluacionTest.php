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
        ->and(Cliente::where('telefono', EvaluadorAgente::TELEFONO_DE_PRUEBA)->exists())->toBeFalse()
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
        ->expectsOutputToContain('42 casos, con el agente y con el bot de siempre.')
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
