<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant as TenantCentral;
use App\Services\ModificacionRuta\ModificacionRutaService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * La revisión cada minuto de las solicitudes de cambio de ruta vencidas (spec tenant/046, RN-46.2):
 * la red de seguridad por si el despertador de la cola no corrió.
 */
#[Signature('modificaciones:vencer')]
#[Description('Cierra las solicitudes de cambio de ruta cuyo plazo ya terminó')]
class VencerModificacionesRuta extends Command
{
    public function handle(): int
    {
        TenantCentral::where('estado', 'Activo')->get()->each(function (TenantCentral $tenant) {
            tenancy()->initialize($tenant);

            try {
                app(ModificacionRutaService::class)->vencerVencidas();
            } catch (\Throwable $e) {
                Log::warning('No se pudieron vencer los cambios de ruta de una flotilla.', [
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
