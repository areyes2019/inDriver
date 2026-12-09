<?php

declare(strict_types=1);

namespace App\Events\Tenant;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Str;

/**
 * `conductor:apagar-inactivos` desconectó al conductor por pasar 10 minutos sin señales (spec
 * tenant/019, RN-04; spec tenant/041, D-48). Solo va por push (spec tenant/018, RN-04): el teléfono
 * que perdió la señal tampoco tiene socket, así que el aviso le llega cuando recupera internet.
 */
class ConductorDesconectadoPorInactividad
{
    use Dispatchable;

    public readonly string $eventId;

    public function __construct(public readonly int $idConductor)
    {
        $this->eventId = (string) Str::uuid();
    }
}
