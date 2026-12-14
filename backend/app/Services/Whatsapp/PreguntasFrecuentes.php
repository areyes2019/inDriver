<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use RuntimeException;

/**
 * Las preguntas frecuentes del bot y sus respuestas fijas (spec tenant/042).
 *
 * Vienen de `resources/whatsapp/preguntas-frecuentes.json`, el mismo para todas las flotillas
 * (D-01). La IA solo elige un `id` (D-02); el texto que llega al cliente sale de aquí.
 */
class PreguntasFrecuentes
{
    /** Las variables que una respuesta puede usar, entre llaves. */
    public const VARIABLES = ['nombre_flotilla', 'telefono_flotilla', 'porcentaje_regreso'];

    /** @var array<string, array{pregunta: string, ejemplos: list<string>, respuesta: string}>|null */
    private ?array $preguntas = null;

    public function __construct(private readonly ?string $archivo = null) {}

    /**
     * @return array<string, array{pregunta: string, ejemplos: list<string>, respuesta: string}> id => pregunta
     */
    public function todas(): array
    {
        if ($this->preguntas !== null) {
            return $this->preguntas;
        }

        $ruta = $this->archivo ?? resource_path('whatsapp/preguntas-frecuentes.json');
        $datos = json_decode((string) file_get_contents($ruta), true);

        if (! is_array($datos) || ! is_array($datos['preguntas'] ?? null)) {
            throw new RuntimeException("El archivo de preguntas frecuentes no es válido: {$ruta}");
        }

        $preguntas = [];

        foreach ($datos['preguntas'] as $pregunta) {
            $preguntas[(string) $pregunta['id']] = [
                'pregunta' => (string) $pregunta['pregunta'],
                'ejemplos' => array_values(array_map('strval', $pregunta['ejemplos'] ?? [])),
                'respuesta' => (string) $pregunta['respuesta'],
            ];
        }

        return $this->preguntas = $preguntas;
    }

    /** RN-02: un `id` que no está en el archivo no existe, venga de donde venga. */
    public function existe(string $id): bool
    {
        return $id !== '' && array_key_exists($id, $this->todas());
    }

    /**
     * La lista que recibe la IA para elegir: un renglón por pregunta, con sus ejemplos.
     */
    public function paraIa(): string
    {
        return implode("\n", array_map(
            fn (string $id, array $pregunta) => "- {$id}: {$pregunta['pregunta']} (por ejemplo: ".implode(' / ', $pregunta['ejemplos']).')',
            array_keys($this->todas()),
            $this->todas(),
        ));
    }

    /**
     * RN-03: la respuesta con los datos de la flotilla. Sin teléfono, la oración que lo mencionaba
     * se cambia por `$sinTelefono`, para no dejar un hueco.
     */
    public function responder(string $id, ?string $telefonoFlotilla, string $nombreFlotilla, int $porcentajeRegreso, string $sinTelefono): string
    {
        $respuesta = $this->todas()[$id]['respuesta'];

        if ($telefonoFlotilla === null || $telefonoFlotilla === '') {
            $oraciones = preg_split('/(?<=[.!?])\s+/u', $respuesta) ?: [$respuesta];
            $respuesta = implode(' ', array_unique(array_map(
                fn (string $oracion) => str_contains($oracion, '{telefono_flotilla}') ? $sinTelefono : $oracion,
                $oraciones,
            )));
        }

        return strtr($respuesta, [
            '{telefono_flotilla}' => (string) $telefonoFlotilla,
            '{nombre_flotilla}' => $nombreFlotilla,
            '{porcentaje_regreso}' => (string) $porcentajeRegreso,
        ]);
    }
}
