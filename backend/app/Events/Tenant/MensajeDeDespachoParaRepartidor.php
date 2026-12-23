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
 * Despacho le escribió a un repartidor por la conversación general (spec tenant/020, versión
 * 2026-12-23, RN-MD-30). El canal de la app es uno por flotilla, así que el aviso por socket **no
 * lleva el texto**: la app de ese repartidor lo pide a `/conductor/mensajes`. El texto solo sale en
 * el push, que va únicamente a sus dispositivos (`EnviarPushSiEsCritico`).
 */
class MensajeDeDespachoParaRepartidor implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public readonly string $eventId;

    public function __construct(
        public readonly string $tenantSlug,
        public readonly int $idConductor,
        public readonly int $idMensaje,
        public readonly string $texto,
    ) {
        $this->eventId = (string) Str::uuid();
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("tenant.{$this->tenantSlug}.conductores")];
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
        return [
            'id_conductor' => $this->idConductor,
            'id_mensaje' => $this->idMensaje,
            'event_id' => $this->eventId,
        ];
    }
}
