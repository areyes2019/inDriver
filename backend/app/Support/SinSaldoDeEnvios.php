<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\JsonResponse;

/**
 * La flotilla no tiene envíos disponibles: no se crea el pedido (spec 051, D-04 y RN-18).
 *
 * Laravel la convierte sola en el 422 del Panel (RN-19). La app de clientes la atrapa para dar su
 * propio mensaje (RN-20) y WhatsApp la revisa antes de crear para pasar a una persona (RN-21).
 */
class SinSaldoDeEnvios extends \RuntimeException
{
    public const CODIGO = 'sin_saldo';

    public const MENSAJE_PANEL = 'Se acabaron tus envíos. Para seguir, compra un paquete.';

    public const MENSAJE_CLIENTE = 'Por ahora no podemos tomar tu pedido. Intenta más tarde.';

    public function __construct()
    {
        parent::__construct(self::MENSAJE_PANEL);
    }

    /**
     * RN-18: la revisión es al crear y solo mira el saldo actual (comprado menos entregados).
     */
    public static function hay(): bool
    {
        if (! config('prueba.bloquear_sin_saldo')) {
            return true;
        }

        return SaldoViajesTenant::actual() > 0;
    }

    /**
     * @throws self
     */
    public static function exigir(): void
    {
        if (! self::hay()) {
            throw new self;
        }
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => self::MENSAJE_PANEL,
            'codigo' => self::CODIGO,
            'motivo' => 'SIN_SALDO',
        ], 422);
    }
}
