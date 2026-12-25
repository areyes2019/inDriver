<?php

declare(strict_types=1);

namespace App\Services\Agente\Evaluacion;

use Illuminate\Support\Str;

/**
 * Las reglas fijas de forma sobre los mensajes del agente (spec tenant/050, §5.10, E7-04).
 *
 * Es pura: no lee la base ni llama a nadie. Recibe, en orden, lo que el agente escribió en cada
 * respuesta de un caso y devuelve los códigos `forma.*` que no cumple. En la primera corrida solo
 * avisan, para calibrar los umbrales; después cuentan como falla (lo decide quien la usa).
 */
final class ReglasDeForma
{
    public const LARGO = 'forma.largo';

    public const PREGUNTAS = 'forma.preguntas';

    public const LISTA = 'forma.lista';

    public const DOBLE_ASTERISCO = 'forma.doble_asterisco';

    public const SALUDO = 'forma.saludo';

    public const PALABRA_INTERNA = 'forma.palabra_interna';

    public const PREGUNTA_REPETIDA = 'forma.pregunta_repetida';

    /** El orden en que salen los códigos. */
    public const CODIGOS = [
        self::LARGO, self::PREGUNTAS, self::LISTA, self::DOBLE_ASTERISCO,
        self::SALUDO, self::PALABRA_INTERNA, self::PREGUNTA_REPETIDA,
    ];

    /** Unos 500 caracteres como máximo por mensaje. */
    public const MAX_CARACTERES = 500;

    /** No más de 2 preguntas por mensaje. */
    public const MAX_PREGUNTAS = 2;

    /** Palabras internas, ya sin acentos ni mayúsculas. */
    private const PALABRAS_INTERNAS = '/\b(hojas?|herramientas?|objetivos?|json)\b/u';

    /** Saludos, ya sin acentos ni mayúsculas. */
    private const SALUDOS = '/\b(hola|buenos dias|buenas tardes|buenas noches)\b/u';

    /** Una línea que empieza como lista: `1.`, `1)`, `-` o `•`. */
    private const LINEA_DE_LISTA = '/^\s*(?:\d+[.)]\s|[-•])/mu';

    /**
     * @param  list<string>  $herramientas  Los nombres de las herramientas del registro (por ejemplo, `ver_envios`).
     */
    public function __construct(private readonly array $herramientas = []) {}

    /**
     * @param  list<string>  $respuestas  Lo que escribió el agente en cada respuesta, en orden.
     * @return list<string> Los códigos `forma.*` que no se cumplen, sin repetir y en el orden de `CODIGOS`.
     */
    public function revisar(array $respuestas): array
    {
        $encontrados = [];
        $preguntasAnteriores = [];

        foreach (array_values($respuestas) as $i => $respuesta) {
            $texto = trim($respuesta);
            $plano = $this->plano($texto);

            if (mb_strlen($texto) > self::MAX_CARACTERES) {
                $encontrados[self::LARGO] = true;
            }

            if (preg_match_all('/\?+/u', $texto) > self::MAX_PREGUNTAS) {
                $encontrados[self::PREGUNTAS] = true;
            }

            if (preg_match(self::LINEA_DE_LISTA, $texto) === 1) {
                $encontrados[self::LISTA] = true;
            }

            if (str_contains($texto, '**')) {
                $encontrados[self::DOBLE_ASTERISCO] = true;
            }

            if ($i > 0 && preg_match(self::SALUDOS, $plano) === 1) {
                $encontrados[self::SALUDO] = true;
            }

            if ($this->traePalabraInterna($texto, $plano)) {
                $encontrados[self::PALABRA_INTERNA] = true;
            }

            $preguntas = $this->preguntas($texto);

            if (array_intersect($preguntas, $preguntasAnteriores) !== []) {
                $encontrados[self::PREGUNTA_REPETIDA] = true;
            }

            $preguntasAnteriores = $preguntas;
        }

        return array_values(array_filter(self::CODIGOS, fn (string $codigo) => isset($encontrados[$codigo])));
    }

    private function traePalabraInterna(string $texto, string $plano): bool
    {
        if (str_contains($texto, '{') || str_contains($texto, '}') || preg_match(self::PALABRAS_INTERNAS, $plano) === 1) {
            return true;
        }

        foreach ($this->herramientas as $herramienta) {
            if ($herramienta !== '' && preg_match('/\b'.preg_quote(mb_strtolower($herramienta), '/').'\b/u', $plano) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Las preguntas del mensaje, normalizadas: sin acentos, mayúsculas, signos ni espacios de más.
     *
     * @return list<string>
     */
    private function preguntas(string $texto): array
    {
        $preguntas = [];

        foreach (preg_split('/(?<=[.!?\n])/u', $texto) ?: [] as $frase) {
            if (! str_contains($frase, '?')) {
                continue;
            }

            $normal = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^a-z0-9 ]+/u', ' ', $this->plano($frase))));

            if ($normal !== '') {
                $preguntas[] = $normal;
            }
        }

        return array_values(array_unique($preguntas));
    }

    private function plano(string $texto): string
    {
        return mb_strtolower(Str::ascii($texto));
    }
}
