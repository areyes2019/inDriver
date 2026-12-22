<?php

declare(strict_types=1);

namespace App\Services\Agente;

/**
 * Cómo terminó una tarea del agente (spec tenant/050, §6.3 y §9.4).
 *
 * Solo `RESPONDIO` trae una respuesta utilizable; cualquier otro final es para el respaldo del bot
 * clásico (T-08) cuando el agente se conecte a WhatsApp.
 */
final readonly class ResultadoCiclo
{
    public const RESPONDIO = 'respondio';

    public const TOPE_VUELTAS = 'tope_vueltas';

    public const TOPE_TIEMPO = 'tope_tiempo';

    public const FALLA_API = 'falla_api';

    public const NEGATIVA = 'negativa';

    public const CORTADA = 'cortada';

    public const CIFRA_INVENTADA = 'cifra_inventada';

    public const SIN_TEXTO = 'sin_texto';

    /**
     * @param  list<EjecucionHerramienta>  $ejecuciones
     * @param  array{entrada: int, salida: int, cache_leida: int, cache_escrita: int}  $tokens
     * @param  list<string>  $cifrasInventadas
     */
    public function __construct(
        public string $final,
        public ?string $respuesta,
        public array $ejecuciones,
        public int $vueltas,
        public array $tokens,
        public int $milisegundos,
        public ?string $detalle = null,
        public array $cifrasInventadas = [],
    ) {}

    public function usable(): bool
    {
        return $this->final === self::RESPONDIO;
    }
}
