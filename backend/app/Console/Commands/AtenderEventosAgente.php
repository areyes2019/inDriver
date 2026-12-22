<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant as TenantCentral;
use App\Models\Tenant\ConfiguracionTenant;
use App\Services\Agente\Eventos\AvisosAgente;
use App\Services\Agente\Eventos\DetectorDeEventos;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Cada minuto, en las flotillas con los avisos del agente prendidos (spec tenant/050, §5.8): detecta
 * situaciones nuevas con reglas fijas y da seguimiento a los avisos abiertos. Sin IA: la
 * investigación va en la cola (`InvestigarAvisoAgente`).
 */
#[Signature('agente:atender-eventos')]
#[Description('Detecta situaciones operativas y da seguimiento a los avisos del agente')]
class AtenderEventosAgente extends Command
{
    public function handle(DetectorDeEventos $detector, AvisosAgente $avisos): int
    {
        TenantCentral::where('estado', 'Activo')->get()->each(function (TenantCentral $tenant) use ($detector, $avisos) {
            tenancy()->initialize($tenant);

            try {
                if (ConfiguracionTenant::agenteEventos()) {
                    $detector->detectar();
                    $avisos->darSeguimiento();
                }
            } catch (\Throwable $e) {
                Log::warning('Agente: los avisos por eventos fallaron en una flotilla.', [
                    'tenant' => $tenant->slug,
                    'error' => $e->getMessage(),
                ]);
            } finally {
                tenancy()->end();
            }
        });

        return self::SUCCESS;
    }
}
