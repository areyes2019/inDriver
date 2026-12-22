<?php

declare(strict_types=1);

namespace App\Events\Tenant;

use App\Models\Tenant\AgenteAviso;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Un aviso del agente se abrió, cambió o se cerró (spec tenant/050, §5.8, E5-05).
 *
 * Va solo al canal del Panel: el repartidor nunca recibe estos avisos. No lleva el texto: el Panel
 * vuelve a pedir la lista, así que el socket solo dice "mira esta" y cuántos siguen abiertos.
 */
class AvisoAgenteActualizado implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public readonly int $idAviso,
        public readonly ?int $idPedido,
        public readonly string $tenantSlug,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("tenant.{$this->tenantSlug}.panel")];
    }

    public function broadcastAs(): string
    {
        return 'agente.aviso';
    }

    /**
     * @return array{id_aviso: int, id_pedido: int|null, abiertos: int}
     */
    public function broadcastWith(): array
    {
        return [
            'id_aviso' => $this->idAviso,
            'id_pedido' => $this->idPedido,
            'abiertos' => AgenteAviso::abiertos()->count(),
        ];
    }
}
