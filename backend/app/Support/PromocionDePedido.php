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
     * RN-31: lo que el repartidor cobra por el envío. Sin promoción, la tarifa; con envío gratis, solo
     * lo que un cambio de ruta le sumó (spec tenant/046, RN-22). Lo que va por acuerdo de pago nunca lo
     * cobra él (RN-30).
     */
    public static function importeACobrar(Pedido $pedido): string
    {
        $promocion = self::para($pedido);
        $centavos = static fn (mixed $valor): int => (int) round((float) $valor * 100);
        $cubierto = $promocion !== null ? $centavos($promocion['importe_normal']) : 0;
        $cobro = max(0, $centavos($pedido->importe_envio) - $cubierto - $centavos($pedido->adicional_acuerdo ?? 0));

        return number_format($cobro / 100, 2, '.', '');
    }
}
