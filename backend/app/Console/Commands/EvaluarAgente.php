<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant as TenantCentral;
use App\Services\Agente\Evaluacion\EvaluadorAgente;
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
 * Corre los casos en una flotilla (moto-panda), cada uno en una transacción que se deshace, con el
 * agente y con el bot de siempre, y califica lo medible. Llama de verdad a Claude y a Google, así que
 * **cuesta dinero**: sin --confirmar solo lista lo que correría. No manda WhatsApp, no encola nada,
 * no avisa al Panel y no toca la caché real.
 */
#[Signature('agente:evaluar {--flotilla=moto-panda : Slug de la flotilla} {--casos=todos : inventados, reales o todos} {--solo=* : Ids de los casos a correr} {--sin-clasico : No corre el bot de siempre para comparar} {--instrucciones= : Versión de las instrucciones del agente (v1, v2); sin ella, la activa} {--confirmar : Corre de verdad (cuesta dinero)}')]
#[Description('Evalúa el agente de logística con casos inventados y reales anonimizados')]
class EvaluarAgente extends Command
{
    public const INVENTADOS = 'agente/casos-inventados.json';

    public const REALES = ExtraerCasosAgente::CARPETA.'/casos-reales.json';

    public function handle(EvaluadorAgente $evaluador, InstruccionesAgente $instrucciones): int
    {
        // §5.9, E6-08: comparar versiones de las instrucciones con los mismos casos.
        if ($this->option('instrucciones') !== null) {
            if (! isset(InstruccionesAgente::VERSIONES[(string) $this->option('instrucciones')])) {
                $this->error('No existe esa versión de instrucciones. Hay: '.implode(', ', array_keys(InstruccionesAgente::VERSIONES)).'.');

                return self::FAILURE;
            }

            $instrucciones->usar((string) $this->option('instrucciones'));
        }

        // Antes de iniciar la flotilla: con ella iniciada, storage_path() apunta a su carpeta.
        $casos = $this->casos();

        if ($casos === []) {
            $this->error('No hay casos que correr.');

            return self::FAILURE;
        }

        $conClasico = ! $this->option('sin-clasico');
        $this->line('Instrucciones '.$instrucciones->version().'.');
        $this->line(count($casos).' casos'.($conClasico ? ', con el agente y con el bot de siempre' : ', solo con el agente').'.');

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
        $resultados = [];
        tenancy()->initialize($tenant);

        try {
            foreach ($casos as $caso) {
                $fila = ['id' => $caso['id'], 'descripcion' => $caso['descripcion'] ?? '', 'mensajes' => $caso['mensajes'], 'esperado' => $caso['esperado']];
                $fila['agente'] = $evaluador->correr($caso, EvaluadorAgente::AGENTE);

                if ($conClasico) {
                    $fila['clasico'] = $evaluador->correr($caso, EvaluadorAgente::CLASICO);
                }

                $resultados[] = $fila;
                $this->line(sprintf('%s  agente: %s%s',
                    $caso['id'],
                    $fila['agente']['fallas'] === [] ? 'bien' : 'falla en '.implode(', ', $fila['agente']['fallas']),
                    $conClasico ? '  ·  bot de siempre: '.($fila['clasico']['fallas'] === [] ? 'bien' : 'falla en '.implode(', ', $fila['clasico']['fallas'])) : '',
                ));
            }
        } finally {
            tenancy()->end();
        }

        $this->resumir($resultados, $conClasico);

        $ruta = ExtraerCasosAgente::CARPETA.'/reportes/'.now()->format('Y-m-d_His').'_'.$instrucciones->version().'.json';
        Storage::disk('local')->put($ruta, (string) json_encode($resultados, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $this->line("Reporte completo en storage/app/private/{$ruta}");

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

    /**
     * @param  list<array<string, mixed>>  $resultados
     */
    private function resumir(array $resultados, bool $conClasico): void
    {
        $total = count($resultados);
        $agenteBien = count(array_filter($resultados, fn (array $r) => $r['agente']['fallas'] === []));
        $costo = array_sum(array_map(fn (array $r) => $r['agente']['costo_usd'], $resultados));
        $segundos = $total > 0 ? array_sum(array_map(fn (array $r) => $r['agente']['segundos'], $resultados)) / $total : 0;

        $this->newLine();
        $this->info("Agente: {$agenteBien} de {$total} bien · costo de Claude USD ".number_format($costo, 4).' · '.number_format($segundos, 1).' s por caso en promedio');

        if ($conClasico) {
            $clasicoBien = count(array_filter($resultados, fn (array $r) => $r['clasico']['fallas'] === []));
            $this->info("Bot de siempre (solo datos anotados, resumen, persona y comida): {$clasicoBien} de {$total} bien");
        }
    }
}
