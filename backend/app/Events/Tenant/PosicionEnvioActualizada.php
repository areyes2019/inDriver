<?php

declare(strict_types=1);

namespace App\Events\Tenant;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * La moto de un envío se movió (spec tenant/043, RN-10). Canal público con la clave del enlace: la
 * página no tiene sesión, y sin la clave nadie encuentra el canal. Solo lleva la posición.
 */
class PosicionEnvioActualizada implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public readonly string $tenantSlug,
        public readonly string $clave,
        public readonly float $latitud,
        public readonly float $longitud,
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
        return 'posicion';
    }

    /**
     * @return array{lat: float, lng: float}
     */
    public function broadcastWith(): array
    {
        return ['lat' => $this->latitud, 'lng' => $this->longitud];
    }
}
