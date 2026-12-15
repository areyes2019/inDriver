<?php

declare(strict_types=1);

namespace App\Services\Promociones;

use App\Models\Tenant\Promocion;

/**
 * Lo que pasó al escribir un código en WhatsApp (spec tenant/044, RN-11).
 */
final class ActivacionPromocion
{
    public const ACTIVADA = 'activada';

    public const YA_ACTIVA = 'ya_activa';

    public const TERMINADA = 'terminada';

    public const AGOTADA_CLIENTE = 'agotada_cliente';

    public function __construct(
        public readonly string $resultado,
        public readonly Promocion $promocion,
        public readonly int $restantes,
    ) {}

    public function activa(): bool
    {
        return in_array($this->resultado, [self::ACTIVADA, self::YA_ACTIVA], true);
    }
}
