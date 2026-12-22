<?php

declare(strict_types=1);

namespace App\Services\Agente;

/**
 * Qué niveles de herramienta puede usar el agente en una tarea (spec tenant/050, §10).
 *
 * El servidor la revisa antes de cada llamada (T-02): una herramienta fuera de la política ni
 * siquiera se le ofrece al modelo y, si la pide, se rechaza sin ejecutarla.
 */
final readonly class PoliticaAutonomia
{
    /**
     * @param  list<NivelHerramienta>  $niveles
     */
    private function __construct(public string $nombre, public array $niveles) {}

    /** Etapa 01 (§5.3, E1-01 y E1-05): solo consultas; nada cambia. */
    public static function soloConsulta(): self
    {
        return new self('solo_consulta', [NivelHerramienta::Consulta]);
    }

    public function permite(Herramienta $herramienta): bool
    {
        return in_array($herramienta->nivel(), $this->niveles, true);
    }
}
