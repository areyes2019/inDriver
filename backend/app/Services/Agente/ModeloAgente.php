<?php

declare(strict_types=1);

namespace App\Services\Agente;

use Anthropic\Client;
use Anthropic\Messages\Message;

/**
 * La llamada a Claude por la API de Mensajes con tool calling nativo (spec tenant/050, T-01 y C-02).
 *
 * Las instrucciones van con caché (T-04): como las herramientas se envían antes que las
 * instrucciones, la caché cubre las dos. Lo que cambia en cada mensaje va en los mensajes.
 */
class ModeloAgente
{
    public const MAX_TOKENS = 4000;

    public function __construct(private readonly Client $cliente) {}

    /**
     * @param  list<array<string, mixed>>  $herramientas
     * @param  list<array<string, mixed>>  $mensajes
     */
    public function responder(string $sistema, array $herramientas, array $mensajes): Message
    {
        return $this->cliente->messages->create(
            model: (string) config('services.anthropic.modelo_agente'),
            maxTokens: self::MAX_TOKENS,
            system: [['type' => 'text', 'text' => $sistema, 'cacheControl' => ['type' => 'ephemeral']]],
            tools: $herramientas,
            messages: $mensajes,
            outputConfig: ['effort' => (string) config('services.anthropic.esfuerzo_agente')],
        );
    }
}
