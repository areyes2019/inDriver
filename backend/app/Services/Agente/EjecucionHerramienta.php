<?php

declare(strict_types=1);

namespace App\Services\Agente;

/**
 * Un renglón de la traza: qué herramienta pidió el modelo, con qué, qué devolvió y cuánto tardó
 * (spec tenant/050, §9.4).
 */
final readonly class EjecucionHerramienta
{
    /**
     * @param  array<string, mixed>  $entrada
     */
    public function __construct(
        public string $idLlamada,
        public string $herramienta,
        public array $entrada,
        public ResultadoHerramienta $resultado,
        public int $milisegundos,
        public int $intentos,
        public bool $deMemoria = false,
    ) {}
}
