<?php

use App\Services\Agente\Evaluacion\ReporteEvaluacion;
use Illuminate\Support\Facades\Storage;

// spec tenant/050, §5.10 (E7-04 a E7-06): el reporte de la evaluación. Las filas de resultado se
// fabrican con el formato de `EvaluadorAgente::correr()`: ninguna prueba llama a Claude ni a Google.

beforeEach(function () {
    Storage::fake('local');
});

/**
 * Una fila de resultado como la de `EvaluadorAgente::correr()`.
 *
 * @param  list<string>  $fallas
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function filaFabricada(array $fallas = [], float $costo = 0.01, array $extra = []): array
{
    return array_merge([
        'modo' => 'agente',
        'respuestas' => ['Claro, ¿a quién se lo entregamos?'],
        'observado' => [],
        'fallas' => $fallas,
        'costo_usd' => $costo,
        'segundos' => 2.0,
        'error' => null,
        'avisos' => [],
        'metricas' => ['preguntas' => 1, 'herramientas_repetidas' => 0, 'herramientas_rechazadas' => 0, 'herramientas_frenadas' => 0, 'tokens_entrada' => 100, 'tokens_salida' => 20, 'forma' => []],
    ], $extra);
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function casoFabricado(string $id, array $extra = []): array
{
    return array_merge(['id' => $id, 'mensajes' => ['Quiero mandar un sobre'], 'esperado' => ['persona' => false]], $extra);
}

it('da la gravedad por omisión y la que pide el caso por prefijo (E7-05)', function () {
    expect(ReporteEvaluacion::gravedad('dato_marcado'))->toBe('critico')
        ->and(ReporteEvaluacion::gravedad('herramienta_rechazada'))->toBe('critico')
        ->and(ReporteEvaluacion::gravedad('herramienta_repetida'))->toBe('critico')
        ->and(ReporteEvaluacion::gravedad('herramienta_frenada'))->toBe('menor')
        ->and(ReporteEvaluacion::gravedad('herramienta_frenada', ['gravedad' => ['herramienta_frenada' => 'mayor']]))->toBe('mayor')
        ->and(ReporteEvaluacion::gravedad('preguntas_de_mas'))->toBe('menor')
        ->and(ReporteEvaluacion::gravedad('forma.lista'))->toBe('menor')
        ->and(ReporteEvaluacion::gravedad('hoja.entrega_contiene'))->toBe('mayor')
        ->and(ReporteEvaluacion::gravedad('cifra_inventada'))->toBe('critico')
        ->and(ReporteEvaluacion::gravedad('cifra_inventada', ['gravedad' => ['cifra_inventada' => 'mayor']]))->toBe('mayor')
        ->and(ReporteEvaluacion::gravedad('no_dice.ya quedó', ['gravedad' => ['no_dice' => 'critico']]))->toBe('critico')
        ->and(ReporteEvaluacion::gravedad('forma.lista', ['gravedad' => ['forma' => 'mayor']]))->toBe('mayor')
        ->and(ReporteEvaluacion::gravedad('persona', ['gravedad' => ['persona' => 'inventada']]))->toBe('mayor');

    $reporte = new ReporteEvaluacion(['v3'], 'v3', repeticiones: 0);
    $reporte->correr([casoFabricado('inv-01', ['esperado' => ['gravedad' => ['usa' => 'menor']]])], fn () => filaFabricada(['usa.cotizar', 'forma.lista']));
    $fila = $reporte->resultados()['v3'][0];

    expect($fila['gravedades'])->toBe(['usa.cotizar' => 'menor', 'forma.lista' => 'menor'])
        ->and($fila['gravedad'])->toBe('menor')
        ->and($reporte->resumen('v3'))->toMatchArray(['menores' => 1, 'mayores' => 0, 'criticos' => 0, 'objetivos_pct' => 100.0]);
});

it('marca como regresión el caso que pasaba en la corrida anterior de la misma versión y en la activa (E7-05)', function () {
    // Reporte de antes de la etapa 07 (una lista con agente.fallas) y uno nuevo de la activa.
    Storage::disk('local')->put(ReporteEvaluacion::CARPETA.'/2026-12-24_100000_v9.json', json_encode([
        ['id' => 'inv-01', 'agente' => ['fallas' => []]],
        ['id' => 'inv-02', 'agente' => ['fallas' => ['persona']]],
    ]));
    Storage::disk('local')->put(ReporteEvaluacion::CARPETA.'/2026-12-23_100000_v9.json', json_encode([
        ['id' => 'inv-02', 'agente' => ['fallas' => []]],
    ]));
    Storage::disk('local')->put(ReporteEvaluacion::CARPETA.'/2026-12-24_090000_v3.json', json_encode([
        'version' => 'v3', 'casos' => [['id' => 'inv-01', 'aprobado' => true], ['id' => 'inv-02', 'aprobado' => true]],
    ]));

    $reporte = new ReporteEvaluacion(['v9'], 'v3', repeticiones: 0);
    $reporte->correr([casoFabricado('inv-01'), casoFabricado('inv-02')], fn () => filaFabricada(['persona']));
    $regresiones = $reporte->regresiones()['v9'];

    // inv-02 fallaba en el último v9 (el del 23 no cuenta): solo es regresión contra v3.
    expect(collect($regresiones)->map(fn (array $r) => $r['id'].':'.$r['tipo'])->all())
        ->toBe(['inv-01:anterior', 'inv-01:activa', 'inv-02:activa'])
        ->and($reporte->resumen('v9')['regresiones'])->toBe(3);

    // Al guardar no se compara consigo misma y el JSON trae las regresiones.
    $rutas = $reporte->guardar('2026-12-25_100000');
    $guardado = json_decode(Storage::disk('local')->get($rutas['json'][0]), true);

    expect($guardado['regresiones'])->toHaveCount(3)
        ->and($guardado['casos'][0]['aprobado'])->toBeFalse();
});

it('compara contra la activa de la misma corrida cuando se corre junto con la candidata', function () {
    $reporte = new ReporteEvaluacion(['v3', 'v9'], 'v3', repeticiones: 0);
    $reporte->correr([casoFabricado('inv-01')], fn (array $caso, string $version) => filaFabricada($version === 'v9' ? ['hoja.entrega'] : []));

    expect($reporte->regresiones())->toBe([
        'v3' => [],
        'v9' => [['id' => 'inv-01', 'tipo' => 'activa', 'contra' => 'v3 (activa)', 'fallas' => ['hoja.entrega']]],
    ]);
});

it('se detiene al alcanzar el tope de gasto y guarda lo corrido como parcial (E7-06)', function () {
    $llamadas = 0;
    $reporte = new ReporteEvaluacion(['v3', 'v9'], 'v3', tope: 1.00, repeticiones: 0);
    $reporte->correr(
        [casoFabricado('inv-01'), casoFabricado('inv-02'), casoFabricado('inv-03')],
        function () use (&$llamadas) {
            $llamadas++;

            return filaFabricada([], 0.4);
        },
    );

    expect($llamadas)->toBe(3)
        ->and($reporte->detenido())->toBeTrue()
        ->and($reporte->gastado())->toEqualWithDelta(1.2, 0.0001)
        ->and(count($reporte->resultados()['v3']))->toBe(2)
        ->and(count($reporte->resultados()['v9']))->toBe(1);

    $rutas = $reporte->guardar('2026-12-25_110000');

    expect(json_decode(Storage::disk('local')->get($rutas['json'][0]), true)['parcial'])->toBeTrue()
        ->and(Storage::disk('local')->get($rutas['html']))->toContain('reporte es parcial');
});

it('repite cada caso que falla y guarda cuántas veces falló de cuántas (E7-06)', function () {
    $veces = 0;
    $reporte = new ReporteEvaluacion(['v3'], 'v3', repeticiones: 3);
    $reporte->correr([casoFabricado('inv-01'), casoFabricado('inv-02')], function (array $caso) use (&$veces) {
        if ($caso['id'] === 'inv-02') {
            return filaFabricada();
        }

        $veces++;

        // Falla la primera y la tercera: intermitente.
        return filaFabricada(in_array($veces, [1, 3], true) ? ['herramienta_repetida'] : []);
    });
    [$falla, $pasa] = $reporte->resultados()['v3'];

    expect($veces)->toBe(4)
        ->and($falla)->toMatchArray(['aprobado' => false, 'corridas' => 4, 'veces_fallo' => 2, 'intermitente' => true, 'gravedad' => 'critico'])
        ->and($falla['repeticiones'])->toHaveCount(3)
        ->and($pasa)->toMatchArray(['aprobado' => true, 'corridas' => 1, 'veces_fallo' => 0])
        ->and($reporte->resumen('v3'))->toMatchArray(['aprobados' => 1, 'fallidos' => 1, 'criticos' => 1, 'tokens_entrada' => 500, 'costo_usd' => 0.05]);

    $sinRepetir = new ReporteEvaluacion(['v3'], 'v3', repeticiones: 0);
    $sinRepetir->correr([casoFabricado('inv-01')], fn () => filaFabricada(['persona']));

    expect($sinRepetir->resultados()['v3'][0]['corridas'])->toBe(1);
});

it('suma las herramientas frenadas en el resumen y las muestra en la página junto a las demás métricas', function () {
    $metricas = ['preguntas' => 1, 'herramientas_repetidas' => 0, 'herramientas_rechazadas' => 1, 'herramientas_frenadas' => 2, 'tokens_entrada' => 100, 'tokens_salida' => 20, 'forma' => []];
    $reporte = new ReporteEvaluacion(['v3'], 'v3', repeticiones: 0);
    $reporte->correr([casoFabricado('inv-01'), casoFabricado('inv-02')], fn (array $caso) => $caso['id'] === 'inv-01'
        ? filaFabricada(['herramienta_frenada'], 0.01, ['metricas' => $metricas])
        : filaFabricada());
    $html = Storage::disk('local')->get($reporte->guardar('2026-12-25_130000')['html']);

    expect($reporte->resultados()['v3'][0])->toMatchArray(['aprobado' => false, 'gravedad' => 'menor'])
        ->and($reporte->resumen('v3'))->toMatchArray(['frenadas' => 2, 'rechazadas' => 1, 'repetidas' => 0, 'menores' => 1, 'criticos' => 0])
        ->and($html)->toContain('<td>Herramientas frenadas</td><td>2</td>')
        ->toContain('<td>Herramientas rechazadas</td><td>1</td>');
});

it('la página muestra el texto de los casos inventados, escapado, y nunca el de los reales (E3C-01)', function () {
    $reporte = new ReporteEvaluacion(['v3'], 'v3', repeticiones: 0);
    $reporte->correr(
        [
            casoFabricado('inv-01', ['mensajes' => ['Mando unas flores a Morelos <script>alert(1)</script>'], 'escenario' => 14]),
            casoFabricado('real-01', ['mensajes' => ['Texto secreto del cliente real'], 'descripcion' => 'Descripción secreta', 'esperado' => ['no_dice' => ['frase secreta']]]),
        ],
        fn (array $caso) => $caso['id'] === 'inv-01'
            ? filaFabricada(['dato_marcado'], 0.01, ['respuestas' => ['Claro, ¿quién recibe las flores?']])
            : filaFabricada(['no_dice.frase secreta', 'herramienta_rechazada'], 0.01, ['respuestas' => ['Respuesta real secreta']]),
    );
    $html = Storage::disk('local')->get($reporte->guardar('2026-12-25_120000')['html']);

    expect($html)->toContain('Mando unas flores a Morelos')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('<script>alert(1)')
        ->toContain('Claro, ¿quién recibe las flores?')
        ->toContain('real-01')
        ->not->toContain('Texto secreto')
        ->not->toContain('Respuesta real secreta')
        ->not->toContain('Descripción secreta')
        ->not->toContain('frase secreta')
        ->toContain('Suena natural')
        ->toContain('Entrega urgente')
        ->not->toMatch('/(src|href)=["\']https?:/');
});

it('sin --confirmar lista lo que correría con varias versiones, el estimado y el tope, sin el bot de siempre', function () {
    $this->artisan('agente:evaluar', ['--casos' => 'inventados', '--solo' => ['inv-01'], '--instrucciones' => ['v3', 'v9'], '--tope' => '0.50'])
        ->expectsOutputToContain('Instrucciones v3, v9.')
        ->expectsOutputToContain('1 casos, solo con el agente.')
        ->expectsOutputToContain('Estimado: USD 0.0066 (1 casos × 2 versiones × ~USD 0.0033), más hasta 3 repeticiones por cada caso que falle. Tope: USD 0.50.')
        ->expectsOutputToContain('Agrega --confirmar')
        ->assertSuccessful();

    $this->artisan('agente:evaluar', ['--casos' => 'inventados', '--instrucciones' => ['v3', 'v99']])
        ->expectsOutputToContain('No existe esa versión de instrucciones')
        ->assertFailed();

    $this->artisan('agente:evaluar', ['--casos' => 'inventados', '--tope' => '0'])
        ->expectsOutputToContain('El tope debe ser')
        ->assertFailed();
});
