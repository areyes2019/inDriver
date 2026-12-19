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
 * Se agregó una nota a un envío (spec tenant/031 v1.9, RN-126 a RN-128). Llega al Panel y a la app;
 * con repartidor asignado sale también por push vía `EnviarPushSiEsCritico` (RN-127).
 */
class NotaPedidoAgregada implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public readonly string $eventId;

    public function __construct(
        public readonly int $idPedido,
        public readonly string $tenantSlug,
        public readonly ?int $idConductor,
        public readonly string $numeroPedido,
        public readonly string $texto,
        public readonly string $origen,
        public readonly ?int $idNota = null,
        public readonly ?string $nombreUsuario = null,
    ) {
        $this->eventId = (string) Str::uuid();
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("tenant.{$this->tenantSlug}.panel"),
            new PrivateChannel("tenant.{$this->tenantSlug}.conductores"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'pedido.nota';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'id_pedido' => $this->idPedido,
            'id_nota' => $this->idNota,
            'id_conductor' => $this->idConductor,
            'numero_pedido' => $this->numeroPedido,
            'texto' => $this->texto,
            'created_at' => now()->toIso8601String(),
            'origen' => $this->origen,
            'nombre_usuario' => $this->nombreUsuario,
            'event_id' => $this->eventId,
        ];
    }
}
