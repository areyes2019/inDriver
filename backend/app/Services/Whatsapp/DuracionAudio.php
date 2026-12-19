<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

/**
 * Cuánto dura un audio OGG (spec tenant/031 v1.10, RN-144). Meta no lo dice en el webhook, y las notas
 * de voz de WhatsApp siempre llegan como OGG con Opus: la duración sale de la última página del
 * archivo, sin instalar nada en el servidor.
 */
class DuracionAudio
{
    /** Opus siempre cuenta a 48 kHz, sin importar con qué frecuencia se grabó. */
    private const MUESTRAS_OPUS = 48000;

    /** Segundos, o nulo si no es un OGG que se pueda leer. */
    public function segundos(string $contenido): ?float
    {
        if (! str_starts_with($contenido, 'OggS')) {
            return null;
        }

        $ultimaPagina = strrpos($contenido, 'OggS');

        if ($ultimaPagina === false || strlen($contenido) < $ultimaPagina + 14) {
            return null;
        }

        /** @var array{1: int} $granulo */
        $granulo = unpack('P', substr($contenido, $ultimaPagina + 6, 8));
        $posicion = $granulo[1];

        if ($posicion <= 0) {
            return null;
        }

        $opus = strpos($contenido, 'OpusHead');

        if ($opus !== false && strlen($contenido) >= $opus + 12) {
            /** @var array{1: int} $preskip */
            $preskip = unpack('v', substr($contenido, $opus + 10, 2));

            return max(0.0, ($posicion - $preskip[1]) / self::MUESTRAS_OPUS);
        }

        $vorbis = strpos($contenido, "\x01vorbis");

        if ($vorbis !== false && strlen($contenido) >= $vorbis + 16) {
            /** @var array{1: int} $frecuencia */
            $frecuencia = unpack('V', substr($contenido, $vorbis + 12, 4));

            return $frecuencia[1] > 0 ? $posicion / $frecuencia[1] : null;
        }

        return null;
    }
}
