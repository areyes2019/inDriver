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
    private function __construct(public string $nombre, public array $niveles, public bool $eventos = false) {}

    /** Etapa 01 (§5.3, E1-01 y E1-05): solo consultas; nada cambia. */
    public static function soloConsulta(): self
    {
        return new self('solo_consulta', [NivelHerramienta::Consulta]);
    }

    /**
     * Fase 2 (§5.5) y nivel v1 de la flotilla (§10.1): consultas, la hoja, el resumen y la atención
     * acotada. Nunca operaciones: el agente no crea, cancela ni cambia envíos (T-07).
     */
    public static function conversacion(): self
    {
        return new self('conversacion', [
            NivelHerramienta::Consulta,
            NivelHerramienta::Borrador,
            NivelHerramienta::Presentacion,
            NivelHerramienta::Atencion,
        ]);
    }

    /**
     * §5.8, E5-01: los avisos por eventos. Consulta el envío, el repartidor y quién está cerca, y deja
     * su aviso para el despachador (atención acotada). Solo sus herramientas: ninguna de la plática.
     */
    public static function eventos(): self
    {
        return new self('eventos', [NivelHerramienta::Consulta, NivelHerramienta::Atencion], eventos: true);
    }

    public function permite(Herramienta $herramienta): bool
    {
        return $herramienta instanceof HerramientaDeEventos === $this->eventos
            && in_array($herramienta->nivel(), $this->niveles, true);
    }
}
