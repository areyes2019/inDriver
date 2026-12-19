<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\Tenant\NotaPedidoAgregada;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;

/**
 * Agrega notas a un envío ya creado (spec tenant/006, RN-IN-03; spec 031 v1.9, RN-126 a RN-128) y
 * avisa al Panel y al repartidor asignado.
 */
class PedidoNotaService
{
    public function agregar(Pedido $pedido, string $texto, string $origen, ?int $idUsuario = null): PedidoNota
    {
        $nota = PedidoNota::create([
            'id_pedido' => $pedido->id_pedido,
            'texto' => mb_substr(trim($texto), 0, PedidoNota::MAX_TEXTO),
            'origen' => $origen,
            'id_usuario' => $idUsuario,
        ]);

        if ($slug = tenant()?->slug) {
            // RN-127: el push solo tiene sentido mientras el repartidor lleva el envío.
            $conductor = in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true) ? null : $pedido->id_conductor;

            NotaPedidoAgregada::dispatch(
                $pedido->id_pedido,
                $slug,
                $conductor,
                (string) $pedido->numero_pedido,
                $nota->texto,
                $origen,
                $nota->id_nota,
                $nota->nombreDeQuienEscribio(),
            );
        }

        return $nota;
    }
}
