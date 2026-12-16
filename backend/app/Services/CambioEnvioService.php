<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\AvisarSinConfirmar;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoCambio;

/**
 * Incidencias sobre un envío ya asignado — cancelación y reprogramación (spec tenant/022). El cierre
 * del ciclo vive en `Tenant\PedidoController` y `PedidoEstadoService`; aquí está lo que le es propio
 * a esta spec: la bitácora y el "ack" de la App. El cambio de destino de la 022 se retiró: lo
 * reemplaza la modificación de ruta con autorización del cliente (spec tenant/046, RN-64).
 */
class CambioEnvioService
{
    public function registrarCambio(
        Pedido $pedido,
        string $tipo,
        ?array $anterior,
        ?array $nuevo,
        string $actorTipo,
        ?int $idUsuario,
    ): PedidoCambio {
        return PedidoCambio::create([
            'id_pedido' => $pedido->id_pedido,
            'tipo' => $tipo,
            'valor_anterior' => $anterior,
            'valor_nuevo' => $nuevo,
            'actor_tipo' => $actorTipo,
            'id_usuario' => $idUsuario,
        ]);
    }

    /**
     * Abre la ventana de 60s para que la App confirme (RN-03): limpia el ack anterior y programa
     * el aviso al Panel si no llega a tiempo. Solo tiene sentido si el envío tiene conductor. No
     * llama a `save()` — igual que `PedidoEstadoService::transicionar()`, deja que el llamador
     * decida cuándo persistir, para poder guardarlo junto con el resto del cambio.
     */
    public function requiereConfirmacion(Pedido $pedido): void
    {
        $pedido->notificado_conductor_en = null;

        if ($slug = tenant()?->slug) {
            AvisarSinConfirmar::dispatch(tenant(), $pedido->id_pedido)->delay(now()->addSeconds(60));
        }
    }

    /**
     * El "ack" del sistema (RN-16): la App solo confirma que vio el cambio, nunca lo rechaza — el
     * servidor ya lo validó antes de aplicarlo.
     */
    public function confirmar(Conductor $conductor, Pedido $pedido): void
    {
        if ($pedido->id_conductor !== $conductor->id_conductor) {
            abort(403, 'Este pedido no te pertenece.');
        }

        $pedido->notificado_conductor_en = now();
        $pedido->save();
    }
}
