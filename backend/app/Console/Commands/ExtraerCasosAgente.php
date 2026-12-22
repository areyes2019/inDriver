<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant as TenantCentral;
use App\Services\Agente\Evaluacion\AnonimizadorCasos;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Saca y anonimiza en el servidor las visitas de WhatsApp para la evaluación del agente (spec
 * tenant/050, §5.6, E3C-01 y E3C-02). El archivo queda en storage/app/private/agente-evaluacion,
 * fuera de git. En pantalla solo salen conteos: nunca texto de las pláticas.
 */
#[Signature('agente:casos {flotillas* : Slugs de las flotillas}')]
#[Description('Saca y anonimiza las pláticas de WhatsApp para evaluar el agente (sin enviar nada)')]
class ExtraerCasosAgente extends Command
{
    public const CARPETA = 'agente-evaluacion';

    public function handle(): int
    {
        $todas = [];
        $fugas = ['telefonos' => 0, 'nombres' => 0];

        foreach ((array) $this->argument('flotillas') as $slug) {
            $tenant = TenantCentral::where('slug', $slug)->first();

            if ($tenant === null) {
                $this->error("No existe la flotilla {$slug}.");

                return self::FAILURE;
            }

            tenancy()->initialize($tenant);

            try {
                $anonimizador = new AnonimizadorCasos;
                $visitas = $anonimizador->visitas((string) $slug);
                $deEsta = $anonimizador->fugas($visitas);
            } finally {
                tenancy()->end();
            }

            $fugas['telefonos'] += $deEsta['telefonos'];
            $fugas['nombres'] += $deEsta['nombres'];
            $todas = [...$todas, ...$visitas];

            $this->line(sprintf('%s: %d visitas, %d mensajes del cliente, %d ubicaciones, audios o archivos sin copiar',
                $slug,
                count($visitas),
                collect($visitas)->sum(fn (array $v) => count(array_filter($v['turnos'], fn (array $t) => isset($t['cliente']) || isset($t['boton'])))),
                collect($visitas)->sum('omitidos'),
            ));
        }

        $ruta = self::CARPETA.'/visitas-anonimizadas.json';
        Storage::disk('local')->put($ruta, (string) json_encode(['generado' => now()->toIso8601String(), 'visitas' => $todas], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $this->line("Guardado en storage/app/private/{$ruta}");

        if ($fugas['telefonos'] > 0 || $fugas['nombres'] > 0) {
            $this->warn("Revisión: quedaron {$fugas['telefonos']} teléfonos y {$fugas['nombres']} nombres conocidos sin cambiar. No uses el archivo hasta corregirlo.");

            return self::FAILURE;
        }

        $this->info('Revisión: no quedó ningún teléfono ni nombre conocido.');

        return self::SUCCESS;
    }
}
