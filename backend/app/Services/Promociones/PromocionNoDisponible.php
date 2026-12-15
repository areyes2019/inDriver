<?php

declare(strict_types=1);

namespace App\Services\Promociones;

/**
 * Al confirmar ya no queda envío gratis: tope lleno, promoción pausada o vencida, o el cliente ya
 * gastó los suyos (spec tenant/044, RN-20). El pedido no se crea.
 */
class PromocionNoDisponible extends \RuntimeException {}
