<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant\AgenteAviso;
use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\AgenteObjetivo;
use App\Models\Tenant as TenantCentral;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Borra la traza, los objetivos y los avisos del agente de logística con más de 90 días (spec tenant/050, T-10 y
 * §5.6 E3-01), como los textos de WhatsApp (031 RN-30).
 */
#[Signature('agente:purgar')]
#[Description('Borra la traza y los objetivos del agente de logística con más de 90 días')]
class PurgarAgente extends Command
{
    public const RETENCION_DIAS = 90;

    public function handle(): int
    {
        $limite = now()->subDays(self::RETENCION_DIAS);

        TenantCentral::all()->each(function (TenantCentral $tenant) use ($limite) {
            tenancy()->initialize($tenant);

            AgenteEjecucion::where('created_at', '<', $limite)->delete();
            AgenteObjetivo::where('updated_at', '<', $limite)->delete();
            AgenteAviso::where('created_at', '<', $limite)->delete();

            tenancy()->end();
        });

        return self::SUCCESS;
    }
}
