<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant as TenantCentral;
use App\Services\Agente\Evaluacion\EvaluadorAgente;
use App\Services\Agente\Evaluacion\ReporteEvaluacion;
use App\Services\Agente\InstruccionesAgente;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * Evaluación del agente sin conexión con los clientes (spec tenant/050, §13.3, E3C-01 y E3C-03).
 *
 * Corre los casos en una flotilla (moto-panda), cada uno en una transacción que se deshace, con una o
 * varias versiones de las instrucciones (y con el bot de siempre si se pide con --con-clasico), y
 * califica lo medible. Llama de verdad a Claude y a Google, así que **cuesta dinero**: sin --confirmar
 * solo lista lo que correría con el estimado; con él, se detiene al alcanzar el tope (§5.10, E7-06).
 * No manda WhatsApp, no encola nada, no avisa al Panel y no toca la caché real.
 */
#[Signature('agente:evaluar {--flotilla=moto-panda : Slug de la flotilla} {--casos=todos : inventados, reales o todos} {--solo=* : Ids de los casos a correr} {--instrucciones=* : Versiones de las instrucciones (por ejemplo --instrucciones=v3 --instrucciones=v9); sin ella, la activa} {--con-clasico : También corre el bot de siempre para comparar} {--sin-clasico : Ya es lo de siempre; se conserva por compatibilidad} {--tope=1.00 : Tope de gasto en USD; al alcanzarlo se detiene y guarda el reporte parcial} {--repeticiones=3 : Veces que se repite, por versión, cada caso que falla (0 para no repetir)} {--forma-falla : Las reglas de forma cuentan como falla; sin ella solo avisan (calibración)} {--confirmar : Corre de verdad (cuesta dinero)}')]
#[Description('Evalúa el agente de logística con casos inventados y reales anonimizados')]
class EvaluarAgente extends Command
{
    public const INVENTADOS = 'agente/casos-inventados.json';

    public const REALES = ExtraerCasosAgente::CARPETA.'/casos-reales.json';

    public const REPORTES = ExtraerCasosAgente::CARPETA.'/reportes';

    /** Más repeticiones que esto no aportan y sí gastan. */
    private const MAX_REPETICIONES = 10;

    public function handle(EvaluadorAgente $evaluador, InstruccionesAgente $instrucciones): int
    {
        // §5.10, E7-06: varias versiones de las instrucciones sobre los mismos casos; sin la opción, la activa.
        $versiones = array_values(array_unique(array_map('strval', (array) $this->option('instrucciones'))));
        $versiones = $versiones === [] ? [InstruccionesAgente::ACTIVA] : $versiones;
        $desconocidas = array_diff($versiones, array_keys(InstruccionesAgente::VERSIONES));

        if ($desconocidas !== []) {
            $this->error('No existe esa versión de instrucciones ('.implode(', ', $desconocidas).'). Hay: '.implode(', ', array_keys(InstruccionesAgente::VERSIONES)).'.');

            return self::FAILURE;
        }

        $tope = $this->option('tope');
        $repeticiones = $this->option('repeticiones');

        if (! is_numeric($tope) || (float) $tope <= 0) {
            $this->error('El tope debe ser un número de dólares mayor que cero.');

            return self::FAILURE;
        }

        if (filter_var($repeticiones, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_REPETICIONES]]) === false) {
            $this->error('Las repeticiones deben ser un número entero de 0 a '.self::MAX_REPETICIONES.'.');

            return self::FAILURE;
        }

        $tope = (float) $tope;
        $repeticiones = (int) $repeticiones;
        $formaComoFalla = (bool) $this->option('forma-falla');

        // Antes de iniciar la flotilla: con ella iniciada, storage_path() apunta a su carpeta.
        $casos = $this->casos();

        if ($casos === []) {
            $this->error('No hay casos que correr.');

            return self::FAILURE;
        }

        $conClasico = $this->option('con-clasico') && ! $this->option('sin-clasico');
        $this->line('Instrucciones '.implode(', ', $versiones).'.');
        $this->line(count($casos).' casos'.($conClasico ? ', con el agente y con el bot de siempre' : ', solo con el agente').'.');
        $this->line(sprintf('Estimado: USD %.4f (%d casos × %d versiones × ~USD %s), más hasta %d repeticiones por cada caso que falle. Tope: USD %.2f. Reglas de forma: %s.',
            count($casos) * count($versiones) * ReporteEvaluacion::COSTO_ESTIMADO_POR_CASO,
            count($casos),
            count($versiones),
            ReporteEvaluacion::COSTO_ESTIMADO_POR_CASO,
            $repeticiones,
            $tope,
            $formaComoFalla ? 'cuentan como falla' : 'solo avisan',
        ));

        if (! $this->option('confirmar')) {
            foreach ($casos as $caso) {
                $this->line("- {$caso['id']}: ".($caso['descripcion'] ?? count($caso['mensajes']).' mensajes'));
            }
            $this->warn('No se corrió nada. Agrega --confirmar para correrlos (llama a Claude y a Google: cuesta dinero).');

            return self::SUCCESS;
        }

        $tenant = TenantCentral::where('slug', $this->option('flotilla'))->first();

        if ($tenant === null || (string) config('services.anthropic.api_key') === '') {
            $this->error($tenant === null ? 'No existe esa flotilla.' : 'Falta ANTHROPIC_API_KEY.');

            return self::FAILURE;
        }

        $this->aislar();
        $reporte = new ReporteEvaluacion($versiones, InstruccionesAgente::ACTIVA, $tope, $repeticiones, $formaComoFalla, self::REPORTES);
        tenancy()->initialize($tenant);

        try {
            $reporte->correr(
                $casos,
                function (array $caso, string $version) use ($evaluador, $instrucciones, $formaComoFalla): array {
                    $instrucciones->usar($version);

                    return $evaluador->correr($caso, EvaluadorAgente::AGENTE, $formaComoFalla);
                },
                $conClasico ? fn (array $caso): array => $evaluador->correr($caso, EvaluadorAgente::CLASICO) : null,
                fn (string $linea) => $this->line($linea),
            );
        } finally {
            tenancy()->end();
            $instrucciones->usar(InstruccionesAgente::ACTIVA);
        }

        if ($reporte->detenido()) {
            $this->warn(sprintf('Se alcanzó el tope de USD %.2f (gastado USD %.4f): la corrida se detuvo y el reporte es parcial.', $tope, $reporte->gastado()));
        }

        $this->resumir($reporte);

        // Después de terminar la flotilla, para que el disco local sea el central.
        $rutas = $reporte->guardar(now()->format('Y-m-d_His'));

        foreach ($rutas['json'] as $ruta) {
            $this->line("Reporte completo en storage/app/private/{$ruta}");
        }
        $this->line("Página del reporte en storage/app/private/{$rutas['html']}");

        return self::SUCCESS;
    }

    /**
     * @return list<array{id: string, mensajes: list<string|array{boton: string}>, esperado: array<string, mixed>, descripcion?: string, cliente?: string}>
     */
    private function casos(): array
    {
        $cuales = (string) $this->option('casos');
        $casos = [];

        if (in_array($cuales, ['inventados', 'todos'], true)) {
            $casos = [...$casos, ...$this->leer(resource_path(self::INVENTADOS))];
        }

        if (in_array($cuales, ['reales', 'todos'], true) && Storage::disk('local')->exists(self::REALES)) {
            $casos = [...$casos, ...$this->leer(Storage::disk('local')->path(self::REALES))];
        }

        $solo = (array) $this->option('solo');

        return array_values(array_filter($casos, fn (array $c) => $solo === [] || in_array($c['id'], $solo, true)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function leer(string $ruta): array
    {
        $datos = json_decode((string) @file_get_contents($ruta), true);

        return array_values(array_filter((array) ($datos['casos'] ?? []), fn ($c) => is_array($c) && isset($c['id'], $c['mensajes'], $c['esperado'])));
    }

    /**
     * Nada sale de la evaluación más que las llamadas a Claude y a Google: WhatsApp y los avisos se
     * simulan, las colas y notificaciones se retienen, el Panel no recibe eventos y la caché es de
     * memoria (la pausa por fallas, los puntos y los candados reales no se tocan).
     */
    private function aislar(): void
    {
        config(['cache.default' => 'array', 'broadcasting.default' => 'null']);
        Queue::fake();
        Notification::fake();
        Mail::fake();
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.eval']]]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'eval']),
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'eval', 'expires_in' => 3600]),
            'generativelanguage.googleapis.com/*' => Http::response([], 503),
        ]);
    }

    private function resumir(ReporteEvaluacion $reporte): void
    {
        $this->newLine();

        foreach ($reporte->versiones as $version) {
            $r = $reporte->resumen($version);
            $this->info(sprintf('Agente %s: %d de %d bien · %d críticos, %d mayores, %d menores · %d regresiones · %d avisos de forma · costo de Claude USD %s · %s s por caso en promedio',
                $version, $r['aprobados'], $r['casos'], $r['criticos'], $r['mayores'], $r['menores'], $r['regresiones'], $r['avisos_forma'],
                number_format($r['costo_usd'], 4), number_format($r['segundos_promedio'], 1),
            ));
        }

        $filas = $reporte->resultados()[$reporte->versiones[0]] ?? [];
        $conClasico = array_filter($filas, fn (array $f) => isset($f['clasico']));

        if ($conClasico !== []) {
            $clasicoBien = count(array_filter($conClasico, fn (array $f) => (array) ($f['clasico']['fallas'] ?? []) === []));
            $this->info('Bot de siempre (solo datos anotados, resumen, persona y comida): '.$clasicoBien.' de '.count($conClasico).' bien');
        }

        $this->line(sprintf('Gastado en total: USD %.4f.', $reporte->gastado()));
    }
}
