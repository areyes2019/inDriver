<?php

declare(strict_types=1);

namespace App\Events\Tenant;

use App\Models\Tenant\PedidoModificacion;
use App\Services\ModificacionRuta\ModificacionRutaService;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Cambió una solicitud de cambio de ruta (spec tenant/046, §10): un solo evento para todos sus
 * estados. Va al canal de la flotilla; la app filtra por su `id_conductor` (spec 018, RN-09).
 * `aviso` dice si además lleva push al repartidor (D-07): `AUTORIZADA` o `ESPERA`.
 */
class ModificacionRutaActualizada implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public const AVISO_AUTORIZADA = 'AUTORIZADA';

    public const AVISO_ESPERA = 'ESPERA';

    public readonly string $eventId;

    /**
     * @param  array<string, mixed>  $datos
     */
    public function __construct(
        public readonly string $tenantSlug,
        public readonly int $idPedido,
        public readonly ?int $idConductor,
        public readonly array $datos,
        public readonly ?string $aviso = null,
    ) {
        $this->eventId = (string) Str::uuid();
    }

    /** Con el broker caído la solicitud sigue igual; solo se pierde el aviso (spec 018, RN-08). */
    public static function emitir(PedidoModificacion $solicitud, ?string $aviso = null): void
    {
        $slug = tenant()?->slug;

        if ($slug === null) {
            return;
        }

        try {
            self::dispatch($slug, $solicitud->id_pedido, $solicitud->pedido?->id_conductor ?? $solicitud->id_conductor, self::datosDe($solicitud), $aviso);
        } catch (\Throwable $e) {
            Log::warning('No se pudo avisar el cambio de una solicitud de cambio de ruta.', [
                'id_modificacion' => $solicitud->id_modificacion,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function datosDe(PedidoModificacion $solicitud): array
    {
        return [
            'uuid' => $solicitud->uuid,
            'estado' => $solicitud->estado,
            'paso' => $solicitud->paso,
            'motivo_cierre' => $solicitud->motivo_cierre,
            'rechazada_por' => $solicitud->rechazada_por,
            'cambia_recogida' => $solicitud->cambia_recogida,
            'cambia_entrega' => $solicitud->cambia_entrega,
            'estado_mensaje_cliente' => $solicitud->estado_mensaje_cliente,
            'estado_mensaje_receptor' => $solicitud->estado_mensaje_receptor,
            'vence_en' => $solicitud->vence_en?->toIso8601String(),
            'importe_nuevo' => $solicitud->importe_nuevo,
            'adicional' => $solicitud->adicional,
            'version_ruta' => $solicitud->pedido?->version_ruta,
            // §10: al aplicarse, la app recibe lo que cobra ahora (RN-30).
            'cobro_conductor' => $solicitud->estado === PedidoModificacion::APLICADA && $solicitud->pedido !== null
                ? app(ModificacionRutaService::class)->cobroConductor($solicitud->pedido)
                : null,
        ];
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
        return 'pedido.modificacion';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'id_pedido' => $this->idPedido,
            'id_conductor' => $this->idConductor,
            ...$this->datos,
            'event_id' => $this->eventId,
        ];
    }
}
