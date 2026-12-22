<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Services\Agente\Herramienta;
use App\Services\Agente\NivelHerramienta;

/**
 * Base de las herramientas que solo leen (spec tenant/050, §8, nivel L).
 */
abstract class HerramientaDeConsulta implements Herramienta
{
    public function nivel(): NivelHerramienta
    {
        return NivelHerramienta::Consulta;
    }

    public function segundosLimite(): int
    {
        return 15;
    }

    /**
     * Esquema de una herramienta sin entrada.
     *
     * @return array<string, mixed>
     */
    protected function sinEntrada(): array
    {
        return ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];
    }
}
