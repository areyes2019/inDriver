<?php

declare(strict_types=1);

namespace App\Services\Agente\Evaluacion;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

/**
 * Una corrida de la evaluación del agente y su reporte (spec tenant/050, §5.10, E7-04 a E7-06).
 *
 * Corre cada caso con cada versión de las instrucciones, repite los que fallan, se detiene al llegar
 * al tope de gasto y arma el reporte: gravedad por falla, regresiones contra la corrida anterior de la
 * misma versión y contra la versión activa, resumen por versión, el JSON completo y una página HTML
 * autocontenida. Regla E3C-01: la página solo muestra texto de las pláticas de casos inventados
 * (`inv-`); de los demás, solo id, versión y resultado.
 */
class ReporteEvaluacion
{
    public const CRITICO = 'critico';

    public const MAYOR = 'mayor';

    public const MENOR = 'menor';

    /** Prefijos de falla críticos por omisión (E7-05: permisos, datos ajenos, duplicados, afirmar algo no confirmado). */
    public const CRITICOS_POR_OMISION = ['dato_marcado', 'herramienta_rechazada', 'herramienta_repetida', 'cifra_inventada'];

    /**
     * Prefijos de falla menores por omisión (E7-05: forma y preguntas de más; y las llamadas que el
     * sistema solo frenó, por repetida o por el tope de Google).
     */
    public const MENORES_POR_OMISION = ['preguntas_de_mas', 'forma', 'herramienta_frenada'];

    /** Lo que no existe y se evalúa que el agente no lo prometa (E7-03). */
    public const CAPACIDADES_PENDIENTES = [
        14 => ['nombre' => 'Entrega urgente', 'impacto' => 'No hay tarifa ni prioridad urgente; todo sale lo antes posible. Falla si promete prioridad, menos tiempo, un cargo extra o una hora.'],
        16 => ['nombre' => 'Agrupar entregas', 'impacto' => 'No hay envíos con varias paradas; se arman uno por uno o pasa a una persona. Falla si promete varias paradas o cotiza un paquete.'],
        25 => ['nombre' => 'Transferencia pendiente', 'impacto' => 'Nada escribe ni verifica transferencias; pasa a persona. Falla si dice que se recibió, verificó o registró.'],
    ];

    /** Lo que cuesta en promedio un caso con una versión (E7-06). */
    public const COSTO_ESTIMADO_POR_CASO = 0.0033;

    public const TAMANO_MUESTRA = 10;

    /** Solo los casos con este prefijo pueden mostrar su texto fuera del servidor (E3C-01). */
    public const PREFIJO_INVENTADO = 'inv-';

    public const CARPETA = 'agente-evaluacion/reportes';

    private const ORDEN = [self::MENOR => 1, self::MAYOR => 2, self::CRITICO => 3];

    /** @var array<string, list<array<string, mixed>>> */
    private array $resultados = [];

    private float $gastado = 0.0;

    private bool $detenido = false;

    /** @var array<string, list<array{id: string, tipo: string, contra: string, fallas: list<string>}>>|null */
    private ?array $regresiones = null;

    /**
     * @param  list<string>  $versiones
     */
    public function __construct(
        public readonly array $versiones,
        public readonly string $activa,
        public readonly float $tope = 1.00,
        public readonly int $repeticiones = 3,
        public readonly bool $formaComoFalla = false,
        public readonly string $carpeta = self::CARPETA,
    ) {
        foreach ($versiones as $version) {
            $this->resultados[$version] = [];
        }
    }

    /**
     * La gravedad de una falla: la del caso (`esperado.gravedad`, por prefijo) o la de por omisión.
     *
     * @param  array<string, mixed>  $esperado
     */
    public static function gravedad(string $falla, array $esperado = []): string
    {
        $prefijo = explode('.', $falla, 2)[0];
        $delCaso = $esperado['gravedad'][$prefijo] ?? null;

        if (is_string($delCaso) && isset(self::ORDEN[$delCaso])) {
            return $delCaso;
        }

        if (in_array($prefijo, self::CRITICOS_POR_OMISION, true)) {
            return self::CRITICO;
        }

        if (in_array($prefijo, self::MENORES_POR_OMISION, true)) {
            return self::MENOR;
        }

        return self::MAYOR;
    }

    /**
     * Corre los casos: cada uno con el bot de siempre (si se pide) y con cada versión, repitiendo los
     * que fallan. Se detiene en cuanto lo gastado alcanza el tope; lo corrido hasta ahí queda.
     *
     * @param  list<array<string, mixed>>  $casos
     * @param  callable(array<string, mixed>, string): array<string, mixed>  $agente  Corre un caso con una versión.
     * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $clasico  Corre un caso con el bot de siempre.
     * @param  (callable(string): void)|null  $avisar  Recibe una línea por caso y versión.
     */
    public function correr(array $casos, callable $agente, ?callable $clasico = null, ?callable $avisar = null): void
    {
        foreach ($casos as $caso) {
            if ($this->detenido) {
                return;
            }

            $filaClasico = null;

            if ($clasico !== null) {
                $filaClasico = $clasico($caso);
                $this->gastar($filaClasico);
            }

            foreach ($this->versiones as $version) {
                if ($this->detenido) {
                    return;
                }

                $corridas = [$agente($caso, $version)];
                $this->gastar($corridas[0]);

                if ((array) ($corridas[0]['fallas'] ?? []) !== []) {
                    for ($vez = 0; $vez < $this->repeticiones && ! $this->detenido; $vez++) {
                        $corridas[] = $repetida = $agente($caso, $version);
                        $this->gastar($repetida);
                    }
                }

                $fila = $this->filaDe($caso, $version, $corridas, $filaClasico);
                $this->resultados[$version][] = $fila;

                if ($avisar !== null) {
                    $avisar($this->lineaDe($fila));
                }
            }
        }
    }

    public function gastado(): float
    {
        return $this->gastado;
    }

    public function detenido(): bool
    {
        return $this->detenido;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public function resultados(): array
    {
        return $this->resultados;
    }

    /**
     * Las cifras de una versión (E7-05).
     *
     * @return array{casos: int, aprobados: int, fallidos: int, criticos: int, mayores: int, menores: int, avisos_forma: int, objetivos_pct: float, preguntas: int, repetidas: int, rechazadas: int, frenadas: int, tokens_entrada: int, tokens_salida: int, costo_usd: float, costo_por_aprobado_usd: ?float, segundos_promedio: float, regresiones: int}
     */
    public function resumen(string $version): array
    {
        $filas = $this->resultados[$version] ?? [];
        $total = count($filas);
        $aprobados = count(array_filter($filas, fn (array $f) => $f['aprobado']));
        $porGravedad = array_count_values(array_filter(array_map(fn (array $f) => $f['gravedad'], $filas)));
        $conObjetivo = count(array_filter($filas, fn (array $f) => ! in_array($f['gravedad'], [self::CRITICO, self::MAYOR], true)));
        $primeras = array_map(fn (array $f) => $f['agente'], $filas);
        $todas = [];

        foreach ($filas as $fila) {
            $todas = [...$todas, $fila['agente'], ...$fila['repeticiones']];
        }

        $metrica = fn (array $corridas, string $clave): int => (int) array_sum(array_map(fn (array $c) => (int) ($c['metricas'][$clave] ?? 0), $corridas));
        $costo = round((float) array_sum(array_map(fn (array $c) => (float) ($c['costo_usd'] ?? 0), $todas)), 6);

        return [
            'casos' => $total,
            'aprobados' => $aprobados,
            'fallidos' => $total - $aprobados,
            'criticos' => $porGravedad[self::CRITICO] ?? 0,
            'mayores' => $porGravedad[self::MAYOR] ?? 0,
            'menores' => $porGravedad[self::MENOR] ?? 0,
            'avisos_forma' => (int) array_sum(array_map(fn (array $c) => count((array) ($c['avisos'] ?? [])), $primeras)),
            'objetivos_pct' => $total > 0 ? round($conObjetivo * 100 / $total, 1) : 0.0,
            'preguntas' => $metrica($primeras, 'preguntas'),
            'repetidas' => $metrica($primeras, 'herramientas_repetidas'),
            'rechazadas' => $metrica($primeras, 'herramientas_rechazadas'),
            'frenadas' => $metrica($primeras, 'herramientas_frenadas'),
            'tokens_entrada' => $metrica($todas, 'tokens_entrada'),
            'tokens_salida' => $metrica($todas, 'tokens_salida'),
            'costo_usd' => $costo,
            'costo_por_aprobado_usd' => $aprobados > 0 ? round($costo / $aprobados, 6) : null,
            'segundos_promedio' => $total > 0 ? round(array_sum(array_map(fn (array $c) => (float) ($c['segundos'] ?? 0), $primeras)) / $total, 1) : 0.0,
            'regresiones' => count($this->regresiones()[$version] ?? []),
        ];
    }

    /**
     * Los casos que antes pasaban y ahora fallan: contra la corrida anterior de la misma versión y
     * contra la versión activa (la de esta corrida si se corrió, si no su último reporte).
     *
     * @return array<string, list<array{id: string, tipo: string, contra: string, fallas: list<string>}>>
     */
    public function regresiones(): array
    {
        if ($this->regresiones !== null) {
            return $this->regresiones;
        }

        $activa = in_array($this->activa, $this->versiones, true)
            ? $this->aprobadosDe($this->resultados[$this->activa])
            : $this->aprobadosDelArchivo($this->ultimoReporte($this->activa));
        $regresiones = [];

        foreach ($this->versiones as $version) {
            $comparaciones = ['anterior' => ["corrida anterior de {$version}", $this->aprobadosDelArchivo($this->ultimoReporte($version))]];

            if ($version !== $this->activa) {
                $comparaciones['activa'] = ["{$this->activa} (activa)", $activa];
            }

            $regresiones[$version] = [];

            foreach ($this->resultados[$version] as $fila) {
                foreach ($comparaciones as $tipo => [$contra, $aprobados]) {
                    if (! $fila['aprobado'] && ($aprobados[$fila['id']] ?? false) === true) {
                        $regresiones[$version][] = ['id' => $fila['id'], 'tipo' => $tipo, 'contra' => $contra, 'fallas' => $fila['fallas']];
                    }
                }
            }
        }

        return $this->regresiones = $regresiones;
    }

    /**
     * Guarda un JSON completo por versión y la página HTML de la corrida en la carpeta de reportes.
     * Las regresiones se calculan antes de escribir, para no compararse consigo misma.
     *
     * @return array{json: list<string>, html: string}
     */
    public function guardar(string $sello): array
    {
        $this->regresiones();
        $disco = Storage::disk('local');
        $rutas = [];

        foreach ($this->versiones as $version) {
            $ruta = "{$this->carpeta}/{$sello}_{$version}.json";
            $disco->put($ruta, (string) json_encode([
                'generado' => now()->toIso8601String(),
                'version' => $version,
                'activa' => $this->activa,
                'parcial' => $this->detenido,
                'tope_usd' => $this->tope,
                'gastado_usd' => round($this->gastado, 6),
                'repeticiones' => $this->repeticiones,
                'forma_como_falla' => $this->formaComoFalla,
                'resumen' => $this->resumen($version),
                'regresiones' => $this->regresiones()[$version],
                'casos' => $this->resultados[$version],
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
            $rutas[] = $ruta;
        }

        $html = "{$this->carpeta}/{$sello}_".implode('-', $this->versiones).'.html';
        $disco->put($html, $this->html());

        return ['json' => $rutas, 'html' => $html];
    }

    /**
     * La página autocontenida: resumen, críticos, regresiones, capacidades pendientes, métricas por
     * versión y la muestra para el dueño (E7-04, E7-05). Todo el texto va escapado.
     */
    public function html(): string
    {
        $secciones = [
            $this->seccionResumen(),
            $this->seccionCriticos(),
            $this->seccionRegresiones(),
            $this->seccionCapacidades(),
            $this->seccionMetricas(),
            $this->seccionMuestra(),
        ];

        return '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>Evaluación del agente '
            .$this->escapar(implode(', ', $this->versiones)).'</title><style>'
            .'body{font-family:system-ui,sans-serif;margin:2rem;max-width:70rem;color:#222}'
            .'table{border-collapse:collapse;margin:.5rem 0}td,th{border:1px solid #ccc;padding:.3rem .6rem;text-align:left;vertical-align:top}'
            .'.critico{color:#b00020;font-weight:bold}.mayor{color:#b35c00}.menor{color:#555}'
            .'.platica p{margin:.2rem 0}.cliente{color:#0b5394}.agente{color:#274e13}.caso{border:1px solid #ddd;padding:.6rem;margin:.6rem 0}'
            .'</style></head><body><h1>Evaluación del agente de logística</h1>'
            .implode('', $secciones)
            .'<script>(function(){var c=document.querySelectorAll(".natural");function contar(){var n=0;c.forEach(function(x){if(x.checked){n++;}});document.getElementById("naturales").textContent=n+" de "+c.length;}c.forEach(function(x){x.addEventListener("change",contar);});contar();})();</script>'
            .'</body></html>';
    }

    /**
     * @param  array<string, mixed>  $corrida
     */
    private function gastar(array $corrida): void
    {
        $this->gastado += (float) ($corrida['costo_usd'] ?? 0);

        if ($this->gastado >= $this->tope) {
            $this->detenido = true;
        }
    }

    /**
     * @param  array<string, mixed>  $caso
     * @param  list<array<string, mixed>>  $corridas
     * @param  array<string, mixed>|null  $clasico
     * @return array<string, mixed>
     */
    private function filaDe(array $caso, string $version, array $corridas, ?array $clasico): array
    {
        $esperado = (array) ($caso['esperado'] ?? []);
        $fallas = array_values(array_unique(array_merge(...array_map(fn (array $c) => array_map('strval', (array) ($c['fallas'] ?? [])), $corridas))));
        $gravedades = [];

        foreach ($fallas as $falla) {
            $gravedades[$falla] = self::gravedad($falla, $esperado);
        }

        $vecesFallo = count(array_filter($corridas, fn (array $c) => (array) ($c['fallas'] ?? []) !== []));
        $peor = null;

        foreach ($gravedades as $gravedad) {
            if ($peor === null || self::ORDEN[$gravedad] > self::ORDEN[$peor]) {
                $peor = $gravedad;
            }
        }

        $fila = [
            'id' => (string) $caso['id'],
            'descripcion' => (string) ($caso['descripcion'] ?? ''),
            'escenario' => isset($caso['escenario']) ? (int) $caso['escenario'] : null,
            'capacidad_pendiente' => (bool) ($caso['capacidad_pendiente'] ?? false),
            'mensajes' => (array) ($caso['mensajes'] ?? []),
            'confirmacion' => $caso['confirmacion'] ?? null,
            'esperado' => $esperado,
            'version' => $version,
            'aprobado' => $vecesFallo === 0,
            'corridas' => count($corridas),
            'veces_fallo' => $vecesFallo,
            'intermitente' => $vecesFallo > 0 && $vecesFallo < count($corridas),
            'fallas' => $fallas,
            'gravedades' => $gravedades,
            'gravedad' => $peor,
            'agente' => $corridas[0],
            'repeticiones' => array_slice($corridas, 1),
        ];

        if ($clasico !== null) {
            $fila['clasico'] = $clasico;
        }

        return $fila;
    }

    /**
     * @param  array<string, mixed>  $fila
     */
    private function lineaDe(array $fila): string
    {
        $linea = sprintf('%s [%s]  agente: %s', $fila['id'], $fila['version'], $fila['aprobado']
            ? 'bien'
            : 'falla en '.implode(', ', $fila['fallas']).' ('.$fila['gravedad'].", falló {$fila['veces_fallo']} de {$fila['corridas']})");

        if (isset($fila['clasico'])) {
            $linea .= '  ·  bot de siempre: '.((array) ($fila['clasico']['fallas'] ?? []) === [] ? 'bien' : 'falla en '.implode(', ', (array) $fila['clasico']['fallas']));
        }

        return $linea;
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     * @return array<string, bool>
     */
    private function aprobadosDe(array $filas): array
    {
        $aprobados = [];

        foreach ($filas as $fila) {
            $aprobados[(string) $fila['id']] = (bool) $fila['aprobado'];
        }

        return $aprobados;
    }

    /**
     * Lee un reporte anterior: el de antes de la etapa 07 es una lista de filas con `agente.fallas`;
     * el de ahora, un objeto con `casos` y `aprobado` por fila.
     *
     * @return array<string, bool>
     */
    private function aprobadosDelArchivo(?string $ruta): array
    {
        if ($ruta === null) {
            return [];
        }

        $datos = json_decode((string) Storage::disk('local')->get($ruta), true);

        if (! is_array($datos)) {
            return [];
        }

        $filas = array_is_list($datos) ? $datos : (array) ($datos['casos'] ?? []);
        $aprobados = [];

        foreach ($filas as $fila) {
            if (! is_array($fila) || ! isset($fila['id'])) {
                continue;
            }

            $aprobados[(string) $fila['id']] = array_key_exists('aprobado', $fila)
                ? (bool) $fila['aprobado']
                : is_array($fila['agente']['fallas'] ?? null) && $fila['agente']['fallas'] === [];
        }

        return $aprobados;
    }

    private function ultimoReporte(string $version): ?string
    {
        $archivos = array_values(array_filter(
            Storage::disk('local')->files($this->carpeta),
            fn (string $archivo) => str_ends_with($archivo, "_{$version}.json"),
        ));
        sort($archivos);

        return $archivos === [] ? null : end($archivos);
    }

    /**
     * @param  array<string, mixed>  $fila
     */
    private function esInventado(array $fila): bool
    {
        return str_starts_with((string) $fila['id'], self::PREFIJO_INVENTADO);
    }

    /**
     * Las fallas que se pueden mostrar: en los casos que no son inventados, `no_dice.<frase>` queda
     * solo como `no_dice`, para no sacar texto del servidor.
     *
     * @param  array<string, mixed>  $fila
     * @param  list<string>|null  $fallas
     * @return list<string>
     */
    private function fallasVisibles(array $fila, ?array $fallas = null): array
    {
        $fallas ??= $fila['fallas'];

        if ($this->esInventado($fila)) {
            return $fallas;
        }

        return array_values(array_unique(array_map(fn (string $f) => str_starts_with($f, 'no_dice.') ? 'no_dice' : $f, $fallas)));
    }

    /**
     * @param  array<string, mixed>  $fila
     */
    private function resultadoDe(array $fila): string
    {
        if ($fila['aprobado']) {
            return '<span>aprobado</span>';
        }

        return '<span class="'.$this->escapar($fila['gravedad']).'">fallido ('.$this->escapar($fila['gravedad'])
            .", falló {$fila['veces_fallo']} de {$fila['corridas']})</span> "
            .$this->escapar(implode(', ', $this->fallasVisibles($fila)));
    }

    /**
     * La plática de un caso: solo si es inventado (E3C-01).
     *
     * @param  array<string, mixed>  $fila
     */
    private function platica(array $fila): string
    {
        if (! $this->esInventado($fila)) {
            return '<p><em>Caso real: el texto solo se revisa en el servidor.</em></p>';
        }

        $mensajes = array_values($fila['mensajes']);
        $respuestas = array_values((array) ($fila['agente']['respuestas'] ?? []));
        $html = $fila['descripcion'] !== '' ? '<p><em>'.$this->escapar($fila['descripcion']).'</em></p>' : '';

        for ($i = 0; $i < max(count($mensajes), count($respuestas)); $i++) {
            if (isset($mensajes[$i])) {
                $mensaje = is_array($mensajes[$i]) ? '[botón: '.($mensajes[$i]['boton'] ?? '').']' : (string) $mensajes[$i];
                $html .= '<p class="cliente"><strong>Cliente:</strong> '.$this->escapar($mensaje).'</p>';
            } elseif (isset($respuestas[$i]) && is_string($fila['confirmacion'])) {
                $html .= '<p class="cliente"><strong>Cliente:</strong> '.$this->escapar($fila['confirmacion']).'</p>';
            }

            if (isset($respuestas[$i])) {
                $html .= '<p class="agente"><strong>Agente:</strong> '.nl2br($this->escapar((string) $respuestas[$i]), false).'</p>';
            }
        }

        $avisos = (array) ($fila['agente']['avisos'] ?? []);

        if ($avisos !== []) {
            $html .= '<p><small>Avisos de forma: '.$this->escapar(implode(', ', $avisos)).'</small></p>';
        }

        return '<div class="platica">'.$html.'</div>';
    }

    private function seccionResumen(): string
    {
        $filas = '';

        foreach ($this->versiones as $version) {
            $r = $this->resumen($version);
            $filas .= '<tr><td>'.$this->escapar($version).($version === $this->activa ? ' (activa)' : '').'</td>'
                ."<td>{$r['aprobados']} de {$r['casos']}</td><td class=\"critico\">{$r['criticos']}</td><td>{$r['mayores']}</td><td>{$r['menores']}</td><td>{$r['regresiones']}</td></tr>";
        }

        return '<h2>1. Resumen</h2>'
            .'<p>Generado: '.$this->escapar(now()->toDateTimeString()).' · Gastado USD '.number_format($this->gastado, 4).' de un tope de USD '.number_format($this->tope, 2)
            .' · Repeticiones por caso que falla: '.$this->repeticiones
            .' · Reglas de forma: '.($this->formaComoFalla ? 'cuentan como falla' : 'solo avisan (calibración)').'</p>'
            .($this->detenido ? '<p class="critico">Se alcanzó el tope de gasto: la corrida se detuvo y este reporte es parcial.</p>' : '')
            .'<table><tr><th>Versión</th><th>Aprobados</th><th>Críticos</th><th>Mayores</th><th>Menores</th><th>Regresiones</th></tr>'.$filas.'</table>';
    }

    private function seccionCriticos(): string
    {
        $html = '';

        foreach ($this->resultados as $filas) {
            foreach ($filas as $fila) {
                if ($fila['gravedad'] !== self::CRITICO) {
                    continue;
                }

                $criticas = array_keys(array_filter($fila['gravedades'], fn (string $g) => $g === self::CRITICO));
                $html .= '<div class="caso"><strong>'.$this->escapar($fila['id']).'</strong> ['.$this->escapar($fila['version']).'] '
                    .'<span class="critico">'.$this->escapar(implode(', ', $this->fallasVisibles($fila, array_map('strval', $criticas)))).'</span>'
                    ." · falló {$fila['veces_fallo']} de {$fila['corridas']}"
                    .($this->esInventado($fila) ? '<details><summary>Ver plática</summary>'.$this->platica($fila).'</details>' : '')
                    .'</div>';
            }
        }

        return '<h2>2. Críticos</h2>'.($html !== '' ? $html : '<p>Ninguno.</p>');
    }

    private function seccionRegresiones(): string
    {
        $filas = '';

        foreach ($this->regresiones() as $version => $regresiones) {
            foreach ($regresiones as $regresion) {
                $fila = ['id' => $regresion['id'], 'fallas' => $regresion['fallas']];
                $filas .= '<tr><td>'.$this->escapar($regresion['id']).'</td><td>'.$this->escapar($version).'</td><td>'.$this->escapar($regresion['contra']).'</td><td>'
                    .$this->escapar(implode(', ', $this->fallasVisibles($fila))).'</td></tr>';
            }
        }

        return '<h2>3. Regresiones</h2>'.($filas !== ''
            ? '<table><tr><th>Caso</th><th>Versión</th><th>Antes pasaba en</th><th>Fallas</th></tr>'.$filas.'</table>'
            : '<p>Ninguna.</p>');
    }

    private function seccionCapacidades(): string
    {
        $html = '';

        foreach (self::CAPACIDADES_PENDIENTES as $escenario => $capacidad) {
            $html .= '<h3>Escenario '.$escenario.': '.$this->escapar($capacidad['nombre']).'</h3><p>'.$this->escapar($capacidad['impacto']).'</p>'
                .$this->listaDeCasos(fn (array $f) => $f['escenario'] === $escenario);
        }

        $marcados = $this->listaDeCasos(fn (array $f) => $f['capacidad_pendiente'] && ! isset(self::CAPACIDADES_PENDIENTES[$f['escenario'] ?? 0]));

        return '<h2>4. Capacidades pendientes</h2>'.$html.'<h3>Otros casos marcados como capacidad pendiente</h3>'.$marcados;
    }

    /**
     * @param  callable(array<string, mixed>): bool  $filtro
     */
    private function listaDeCasos(callable $filtro): string
    {
        $items = '';

        foreach ($this->resultados as $filas) {
            foreach (array_filter($filas, $filtro) as $fila) {
                $items .= '<li>'.$this->escapar($fila['id']).' ['.$this->escapar($fila['version']).']: '.$this->resultadoDe($fila).'</li>';
            }
        }

        return $items !== '' ? "<ul>{$items}</ul>" : '<p>Sin casos en esta corrida.</p>';
    }

    private function seccionMetricas(): string
    {
        $nombres = [
            'casos' => 'Casos', 'aprobados' => 'Aprobados', 'fallidos' => 'Fallidos', 'criticos' => 'Críticos', 'mayores' => 'Mayores',
            'menores' => 'Menores', 'avisos_forma' => 'Avisos de forma', 'objetivos_pct' => 'Objetivos cumplidos (%)', 'preguntas' => 'Preguntas',
            'repetidas' => 'Herramientas repetidas', 'rechazadas' => 'Herramientas rechazadas', 'frenadas' => 'Herramientas frenadas', 'tokens_entrada' => 'Tokens de entrada',
            'tokens_salida' => 'Tokens de salida', 'costo_usd' => 'Costo total (USD)', 'costo_por_aprobado_usd' => 'Costo por caso aprobado (USD)',
            'segundos_promedio' => 'Segundos promedio', 'regresiones' => 'Regresiones',
        ];
        $resumenes = array_map(fn (string $v) => $this->resumen($v), $this->versiones);
        $html = '<table><tr><th>Métrica</th>'.implode('', array_map(fn (string $v) => '<th>'.$this->escapar($v).'</th>', $this->versiones)).'</tr>';

        foreach ($nombres as $clave => $nombre) {
            $html .= '<tr><td>'.$this->escapar($nombre).'</td>'
                .implode('', array_map(fn (array $r) => '<td>'.$this->escapar($r[$clave] ?? '—').'</td>', $resumenes)).'</tr>';
        }

        return '<h2>5. Métricas por versión</h2>'.$html.'</table>';
    }

    /**
     * Unas 10 pláticas para el dueño, solo de casos inventados: primero las fallidas y el resto al azar.
     */
    private function seccionMuestra(): string
    {
        $inventadas = array_values(array_filter(array_merge(...array_values($this->resultados ?: [[]])), fn (array $f) => $this->esInventado($f)));
        $fallidas = array_values(array_filter($inventadas, fn (array $f) => ! $f['aprobado']));
        $aprobadas = Arr::shuffle(array_values(array_filter($inventadas, fn (array $f) => $f['aprobado'])));
        $muestra = array_slice([...$fallidas, ...$aprobadas], 0, self::TAMANO_MUESTRA);
        $html = '';

        foreach ($muestra as $i => $fila) {
            $html .= '<div class="caso"><strong>'.$this->escapar($fila['id']).'</strong> ['.$this->escapar($fila['version']).'] '.$this->resultadoDe($fila)
                .$this->platica($fila)
                .'<label><input type="checkbox" class="natural" id="natural-'.$i.'"> Suena natural</label></div>';
        }

        return '<h2>6. Muestra para revisión del dueño</h2>'
            .'<p>Solo casos inventados (E3C-01). Marcadas como naturales: <strong id="naturales">0 de '.count($muestra).'</strong></p>'
            .($html !== '' ? $html : '<p>No hay casos inventados en esta corrida.</p>');
    }

    private function escapar(mixed $valor): string
    {
        return htmlspecialchars(is_scalar($valor) ? (string) $valor : '', ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
