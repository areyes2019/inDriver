<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Pasa a texto un audio del cliente con Gemini (spec tenant/031 v1.10, D33 y RN-142). Solo transcribe:
 * entender el pedido le sigue tocando a la IA del bot (`ExtractorPedidoIA`).
 */
class TranscriptorAudio
{
    /** Lo que Gemini contesta cuando en el audio no se oye a nadie hablar (RN-146). */
    public const SIN_VOZ = 'SIN_VOZ';

    /** Gemini cuenta 32 tokens por segundo de audio. */
    public const TOKENS_POR_SEGUNDO = 32;

    private const INSTRUCCION = 'Transcribe palabra por palabra lo que dice este audio, en español de México. '
        .'Es un cliente que pide un envío por WhatsApp. Devuelve solo lo que se dice, sin comillas, sin '
        .'comentarios y sin describir ruidos. Si no se escucha a nadie hablar o no se entiende nada, '
        .'responde exactamente: '.self::SIN_VOZ;

    /**
     * @return array{texto: string|null, segundos: int|null} `texto` nulo si no hay voz; `segundos`
     *                                                       según lo que Gemini cobró como audio.
     *
     * @throws RequestException si Gemini rechaza la petición.
     * @throws RuntimeException sin clave o si la respuesta no trae texto.
     */
    public function transcribir(string $contenido, string $mime): array
    {
        $clave = config('services.gemini.api_key');

        if (! is_string($clave) || $clave === '') {
            throw new RuntimeException('Falta GEMINI_API_KEY.');
        }

        $respuesta = Http::withHeaders(['x-goog-api-key' => $clave])
            ->timeout((int) config('services.gemini.timeout', 20))
            ->post(sprintf(
                'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
                config('services.gemini.modelo_audio'),
            ), [
                'contents' => [[
                    'role' => 'user',
                    'parts' => [
                        ['text' => self::INSTRUCCION],
                        ['inlineData' => ['mimeType' => $this->mimeLimpio($mime), 'data' => base64_encode($contenido)]],
                    ],
                ]],
                'generationConfig' => ['temperature' => 0, 'maxOutputTokens' => 1024],
            ])
            ->throw();

        $texto = collect($respuesta->json('candidates.0.content.parts', []))
            ->pluck('text')
            ->filter(fn ($parte) => is_string($parte))
            ->implode('');

        if (trim($texto) === '' && $respuesta->json('candidates.0') === null) {
            throw new RuntimeException('Gemini no devolvió texto.');
        }

        $tokens = collect($respuesta->json('usageMetadata.promptTokensDetails', []))
            ->firstWhere('modality', 'AUDIO')['tokenCount'] ?? null;

        $texto = trim($texto);

        return [
            'texto' => $texto === '' || str_contains($texto, self::SIN_VOZ) ? null : $texto,
            'segundos' => is_numeric($tokens) ? (int) round($tokens / self::TOKENS_POR_SEGUNDO) : null,
        ];
    }

    /** Meta manda `audio/ogg; codecs=opus`; Gemini quiere solo el tipo. */
    private function mimeLimpio(string $mime): string
    {
        $tipo = strtolower(trim(explode(';', $mime)[0]));

        return $tipo !== '' ? $tipo : 'audio/ogg';
    }
}
