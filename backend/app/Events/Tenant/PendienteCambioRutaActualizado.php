<?php

declare(strict_types=1);

namespace App\Events\Tenant;

use App\Models\Tenant\CambioRutaPendiente;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Se creó o se resolvió un pendiente por cambio de ruta (spec tenant/046, §6.6 y §10). Un ajuste a
 * favor del repartidor lleva push al crearse y al saldarse (RN-35).
 */
class PendienteCambioRutaActualizado implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public readonly string $eventId;

    public function __construct(
        public readonly string $tenantSlug,
        public readonly int $idPendiente,
        public readonly string $tipo,
        public readonly string $estado,
        public readonly string $importe,
        public readonly int $idPedido,
        public readonly ?int $idConductor,
        /** Cuántos siguen sin resolver: el contador del menú del Panel (RN-32). */
        public readonly int $porResolver = 0,
    ) {
        $this->eventId = (string) Str::uuid();
    }

    public static function emitir(CambioRutaPendiente $pendiente): void
    {
        $slug = tenant()?->slug;

        if ($slug === null) {
            return;
        }

        try {
            self::dispatch(
                $slug,
                $pendiente->id_pendiente,
                $pendiente->tipo,
                $pendiente->estado,
                (string) $pendiente->importe,
                $pendiente->id_pedido,
                $pendiente->id_conductor,
                CambioRutaPendiente::where('estado', CambioRutaPendiente::PENDIENTE)->count(),
            );
        } catch (\Throwable $e) {
            Log::warning('No se pudo avisar un pendiente por cambio de ruta.', [
                'id_pendiente' => $pendiente->id_pendiente,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        // La app ("Mis ajustes") escucha el de conductores; el menú del Panel, el suyo (spec 031, D22).
        return [
            new PrivateChannel("tenant.{$this->tenantSlug}.conductores"),
            new PrivateChannel("tenant.{$this->tenantSlug}.panel"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'cambio-ruta.pendiente';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'id_pendiente' => $this->idPendiente,
            'tipo' => $this->tipo,
            'estado' => $this->estado,
            'importe' => $this->importe,
            'id_pedido' => $this->idPedido,
            'id_conductor' => $this->idConductor,
            'por_resolver' => $this->porResolver,
            'event_id' => $this->eventId,
        ];
    }
}
