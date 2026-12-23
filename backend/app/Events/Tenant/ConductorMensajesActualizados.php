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
 * Cambió una marca de la conversación general de un repartidor (spec tenant/047 v1.10). Va solo al
 * Panel:
 *
 * - `VISTOS`: el repartidor vio los mensajes de despacho hasta `hasta_id` (✓✓, RN-MD-26).
 * - `LEIDOS`: alguien del Panel abrió su tarjeta; el 📝 del globo se quita en todas las pantallas
 *   (RN-MD-25).
 */
class ConductorMensajesActualizados implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public const VISTOS = 'VISTOS';

    public const LEIDOS = 'LEIDOS';

    public readonly string $eventId;

    public function __construct(
        public readonly string $tenantSlug,
        public readonly int $idConductor,
        public readonly string $tipo,
        public readonly ?int $hastaId = null,
        public readonly ?string $en = null,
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
        return 'conductor.mensajes-actualizados';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'id_conductor' => $this->idConductor,
            'tipo' => $this->tipo,
            'hasta_id' => $this->hastaId,
            'en' => $this->en,
            'event_id' => $this->eventId,
        ];
    }
}
