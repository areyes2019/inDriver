<?php

declare(strict_types=1);

namespace App\Events\Tenant;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * El envío del enlace de seguimiento cambió de estado o tiene ruta nueva (spec tenant/043). No lleva
 * datos: la página vuelve a pedirlos, con las mismas reglas de lo que se puede mostrar (RN-06).
 */
class EnvioActualizado implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public readonly string $tenantSlug,
        public readonly string $clave,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new Channel("envio.{$this->tenantSlug}.{$this->clave}")];
    }

    public function broadcastAs(): string
    {
        return 'actualizado';
    }

    /**
     * @return array<string, never>
     */
    public function broadcastWith(): array
    {
        return [];
    }
}
