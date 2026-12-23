<?php

declare(strict_types=1);

namespace App\Events\Tenant;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

/**
 * Llegó un mensaje a la conversación general de un repartidor (spec tenant/047 v1.10, RN-MD-24 y
 * RN-MD-25). Va solo al Panel, con el texto: la tarjeta lo agrega y el globo se marca con 📝.
 */
class ConductorMensajeAgregado implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public readonly string $eventId;

    /**
     * @param  array<string, mixed>  $mensaje  `ConductorMensaje::paraPanel()`
     */
    public function __construct(
        public readonly string $tenantSlug,
        public readonly array $mensaje,
    ) {
        $this->eventId = (string) Str::uuid();
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("tenant.{$this->tenantSlug}.panel")];
    }

    public function broadcastAs(): string
    {
        return 'conductor.mensaje';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [...$this->mensaje, 'event_id' => $this->eventId];
    }
}
