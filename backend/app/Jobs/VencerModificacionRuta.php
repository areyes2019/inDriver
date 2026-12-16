<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant as TenantModel;
use App\Models\Tenant\PedidoModificacion;
use App\Services\ModificacionRuta\ModificacionRutaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * El despertador de una solicitud de cambio de ruta (spec tenant/046, RN-46.1): a la hora de su
 * vencimiento la cierra si sigue pendiente. Si el plazo se movió (llegó "entregado"), se programa
 * otro; este no hace nada si todavía no vence.
 */
class VencerModificacionRuta implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        private readonly TenantModel $tenant,
        private readonly int $idModificacion,
    ) {}

    public function handle(ModificacionRutaService $modificaciones): void
    {
        $yaInicializado = tenancy()->initialized && tenancy()->tenant?->getTenantKey() === $this->tenant->getTenantKey();

        if (! $yaInicializado) {
            tenancy()->initialize($this->tenant);
        }

        try {
            $solicitud = PedidoModificacion::find($this->idModificacion);

            if ($solicitud !== null) {
                $modificaciones->vencerSiToca($solicitud);
            }
        } catch (\Throwable $e) {
            Log::error('No se pudo vencer una solicitud de cambio de ruta', [
                'id_modificacion' => $this->idModificacion,
                'error' => $e->getMessage(),
            ]);
        } finally {
            if (! $yaInicializado) {
                tenancy()->end();
            }
        }
    }
}
