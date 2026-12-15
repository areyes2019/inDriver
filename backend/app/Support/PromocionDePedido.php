<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Tenant\Pedido;

/**
 * El envío gratis de un pedido como lo ven el Panel, la app del repartidor y Ver mi envío (spec
 * tenant/044, RN-30 a RN-32 y §6). Un solo lugar, para que las tres respuestas no discrepen.
 */
final class PromocionDePedido
{
    /**
     * `null` si el pedido no tiene envío gratis apartado o confirmado.
     *
     * @return array{codigo: string, importe_normal: string}|null
     */
    public static function para(Pedido $pedido): ?array
    {
        $uso = $pedido->promocionUso;

        if ($uso === null || $uso->promocion === null) {
            return null;
        }

        return [
            'codigo' => $uso->promocion->codigo,
            'importe_normal' => $uso->importe_normal,
        ];
    }

    /**
     * RN-31: lo que el repartidor cobra por el envío. `0.00` con envío gratis; la tarifa normal sin él.
     */
    public static function importeACobrar(Pedido $pedido): string
    {
        return self::para($pedido) !== null ? '0.00' : (string) $pedido->importe_envio;
    }
}
