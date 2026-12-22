<?php

declare(strict_types=1);

namespace App\Services\Agente;

/**
 * Una herramienta que solo se le ofrece al modelo cuando la flotilla tiene prendido lo que la hace
 * útil (spec tenant/050, §8): por ejemplo, `pasar_al_bot_comida` con el envío de comida encendido.
 */
interface HerramientaCondicional
{
    public function disponible(): bool;
}
