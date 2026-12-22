<?php

declare(strict_types=1);

namespace App\Services\Agente;

/**
 * Cómo terminó una tarea del agente (spec tenant/050, §6.3 y §9.4).
 *
 * Solo `RESPONDIO` trae una respuesta utilizable; con cualquier otro final contesta el bot de
 * siempre (T-08).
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

    /** Etapa 03 (§5.6): topes configurables por mensaje (services.anthropic.topes_agente). */
    public const TOPE_TOKENS = 'tope_tokens';

    public const TOPE_COSTO = 'tope_costo';

    public const TOPE_HERRAMIENTAS = 'tope_herramientas';

    /** La misma herramienta con la misma entrada falló dos veces: reintentar no lleva a nada. */
    public const SIN_PROGRESO = 'sin_progreso';

    /** Un envío de comida de un restaurante: lo atiende el bot de siempre (031 v1.18, RN-177). */
    public const COMIDA = 'comida';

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

    /** Lo que costó la tarea en dólares, con los precios de `services.anthropic.precios_agente`. */
    public function costoUsd(): float
    {
        return self::costo($this->tokens);
    }

    /**
     * @param  array{entrada: int, salida: int, cache_leida: int, cache_escrita: int}  $tokens
     */
    public static function costo(array $tokens, ?string $modelo = null): float
    {
        $modelo ??= (string) config('services.anthropic.modelo_agente');
        $tabla = (array) config('services.anthropic.precios_agente');

        // Un modelo sin precio anotado se cuenta con el más caro, para que el tope del día no quede abierto.
        $precios = $tabla[$modelo] ?? collect($tabla)->sortByDesc('salida')->first()
            ?? ['entrada' => 0.0, 'salida' => 0.0, 'cache_leida' => 0.0, 'cache_escrita' => 0.0];

        return ($tokens['entrada'] * $precios['entrada']
            + $tokens['salida'] * $precios['salida']
            + $tokens['cache_leida'] * $precios['cache_leida']
            + $tokens['cache_escrita'] * $precios['cache_escrita']) / 1_000_000;
    }
}
