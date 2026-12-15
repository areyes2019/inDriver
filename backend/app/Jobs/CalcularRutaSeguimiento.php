<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant as TenantModel;
use App\Models\Tenant\Pedido;
use App\Services\Seguimiento\SeguimientoEnlaceService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Pide a Google la ruta del tramo nuevo del enlace de seguimiento (spec tenant/043, RN-12).
 *
 * Va en un job y no en el cambio de estado: la consulta a Google tarda, y quien cambió el estado es
 * el repartidor desde la app, que no tiene por qué esperarla.
 */
class CalcularRutaSeguimiento implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 30;

    public function __construct(
        private readonly TenantModel $tenant,
        private readonly int $idPedido,
    ) {}

    public function handle(SeguimientoEnlaceService $seguimientos): void
    {
        $yaInicializado = tenancy()->initialized && tenancy()->tenant?->getTenantKey() === $this->tenant->getTenantKey();

        if (! $yaInicializado) {
            tenancy()->initialize($this->tenant);
        }

        try {
            $pedido = Pedido::with('conductor.estadoActual')->find($this->idPedido);

            if ($pedido !== null) {
                $seguimientos->rutaDelTramo($pedido);
                $seguimientos->avisarPagina($pedido);
            }
        } finally {
            if (! $yaInicializado) {
                tenancy()->end();
            }
        }
    }
}
