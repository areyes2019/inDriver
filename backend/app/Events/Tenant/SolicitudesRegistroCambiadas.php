<?php

declare(strict_types=1);

namespace App\Events\Tenant;

use App\Models\Tenant\Usuario;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Llegó, se autorizó o se rechazó una solicitud de registro (spec tenant/037, D11 y RN-13). Va al
 * canal del Panel, como el contador de la bandeja de WhatsApp: la app de los repartidores no lo
 * escucha.
 */
class SolicitudesRegistroCambiadas implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public readonly string $tenantSlug) {}

    /**
     * El contador es una ayuda: si Reverb no responde, el registro o la autorización ya quedaron
     * guardados y no deben responder con error (el repartidor reintentaría y chocaría con su propio
     * correo). El Panel vuelve a leer el contador al cambiar de pantalla.
     */
    public static function avisar(string $tenantSlug): void
    {
        rescue(fn () => self::dispatch($tenantSlug), report: true);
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
        return 'solicitudes-registro.cambiadas';
    }

    /**
     * @return array{pendientes: int}
     */
    public function broadcastWith(): array
    {
        return ['pendientes' => Usuario::solicitudesPendientes()];
    }
}
