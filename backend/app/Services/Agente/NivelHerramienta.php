<?php

declare(strict_types=1);

namespace App\Services\Agente;

/**
 * Qué tanto puede cambiar una herramienta del agente (spec tenant/050, §8).
 *
 * Solo `Consulta` no cambia nada. En la etapa 01 (§5.3, E1-01) el agente únicamente usa consultas;
 * los otros niveles existen para las fases siguientes. No hay nivel de operación: el agente no crea,
 * cancela ni cambia envíos (T-07).
 */
enum NivelHerramienta: string
{
    /** L: lee datos, no cambia nada. */
    case Consulta = 'consulta';

    /** B: solo escribe en el borrador de la conversación. */
    case Borrador = 'borrador';

    /** P: manda al cliente un texto armado por el servidor. */
    case Presentacion = 'presentacion';

    /** A: efecto acotado y reversible (una nota, pasar a una persona). */
    case Atencion = 'atencion';

    public function modifica(): bool
    {
        return $this !== self::Consulta;
    }
}
