<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

/**
 * Lo que el bot contesta: un texto y, si hace falta, botones de respuesta (RN-19) o un botón que
 * abre un enlace (spec tenant/043).
 */
final readonly class RespuestaBot
{
    /** El título del botón que abre un enlace (spec tenant/043, RN-20). */
    public const TITULO_ENLACE = 'Ver mi envío';

    /**
     * @param  array<string, string>  $botones  id => título
     * @param  string|null  $enlace  Si viene, el mensaje lleva el botón "Ver mi envío" con este enlace.
     */
    public function __construct(
        public string $texto,
        public array $botones = [],
        public ?string $enlace = null,
    ) {}
}
