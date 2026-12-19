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
     * @param  array<string, string>  $botones  id => título. Con más de 3 sale como lista (spec 031 v1.9, RN-130).
     * @param  string|null  $enlace  Si viene, el mensaje lleva el botón "Ver mi envío" con este enlace.
     * @param  list<string>  $previos  Textos que salen antes, cada uno en su mensaje (RN-101: el saludo; RN-140: el aviso).
     */
    public function __construct(
        public string $texto,
        public array $botones = [],
        public ?string $enlace = null,
        public array $previos = [],
    ) {}

    /**
     * La misma respuesta con otros mensajes antes.
     *
     * @param  list<string>  $previos
     */
    public function conPrevios(array $previos): self
    {
        return new self($this->texto, $this->botones, $this->enlace, [...$previos, ...$this->previos]);
    }
}
