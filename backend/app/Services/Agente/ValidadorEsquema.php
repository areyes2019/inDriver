<?php

declare(strict_types=1);

namespace App\Services\Agente;

/**
 * Revisa en el servidor la entrada de una herramienta contra su JSON Schema (spec tenant/050, T-03).
 *
 * Las herramientas estrictas ya garantizan el esquema del lado de Anthropic; esto es la segunda
 * revisión. Cubre lo que usan las herramientas: objetos sin propiedades extra, textos con
 * enumeración y largo, enteros, números, booleanos y listas con tope de elementos.
 */
class ValidadorEsquema
{
    /**
     * @param  array<string, mixed>  $esquema
     * @return list<string> Los problemas encontrados; vacío si la entrada cumple.
     */
    public function validar(mixed $valor, array $esquema, string $ruta = 'entrada'): array
    {
        return match ($esquema['type'] ?? null) {
            'object' => $this->objeto($valor, $esquema, $ruta),
            'string' => $this->texto($valor, $esquema, $ruta),
            'integer' => is_int($valor) ? $this->rango($valor, $esquema, $ruta) : ["{$ruta} debe ser un entero"],
            'number' => is_int($valor) || is_float($valor) ? $this->rango($valor, $esquema, $ruta) : ["{$ruta} debe ser un número"],
            'boolean' => is_bool($valor) ? [] : ["{$ruta} debe ser verdadero o falso"],
            'array' => $this->lista($valor, $esquema, $ruta),
            default => ["{$ruta} tiene un tipo que el validador no conoce"],
        };
    }

    /**
     * @param  array<string, mixed>  $esquema
     * @return list<string>
     */
    private function objeto(mixed $valor, array $esquema, string $ruta): array
    {
        if (! is_array($valor) || ($valor !== [] && array_is_list($valor))) {
            return ["{$ruta} debe ser un objeto"];
        }

        $propiedades = $esquema['properties'] ?? [];
        $problemas = [];

        foreach ($esquema['required'] ?? [] as $requerida) {
            if (! array_key_exists($requerida, $valor)) {
                $problemas[] = "falta {$ruta}.{$requerida}";
            }
        }

        foreach ($valor as $clave => $dato) {
            if (! isset($propiedades[$clave])) {
                if (($esquema['additionalProperties'] ?? true) === false) {
                    $problemas[] = "{$ruta}.{$clave} no está permitido";
                }

                continue;
            }

            array_push($problemas, ...$this->validar($dato, $propiedades[$clave], "{$ruta}.{$clave}"));
        }

        return $problemas;
    }

    /**
     * @param  array<string, mixed>  $esquema
     * @return list<string>
     */
    private function lista(mixed $valor, array $esquema, string $ruta): array
    {
        if (! is_array($valor) || ! array_is_list($valor)) {
            return ["{$ruta} debe ser una lista"];
        }

        if (isset($esquema['maxItems']) && count($valor) > $esquema['maxItems']) {
            return ["{$ruta} pasa de {$esquema['maxItems']} elementos"];
        }

        $problemas = [];
        foreach ($valor as $i => $elemento) {
            array_push($problemas, ...$this->validar($elemento, $esquema['items'] ?? [], "{$ruta}[{$i}]"));
        }

        return $problemas;
    }

    /**
     * @param  array<string, mixed>  $esquema
     * @return list<string>
     */
    private function texto(mixed $valor, array $esquema, string $ruta): array
    {
        if (! is_string($valor)) {
            return ["{$ruta} debe ser texto"];
        }

        if (isset($esquema['enum']) && ! in_array($valor, $esquema['enum'], true)) {
            return ["{$ruta} debe ser uno de: ".implode(', ', $esquema['enum'])];
        }

        if (isset($esquema['maxLength']) && mb_strlen($valor) > $esquema['maxLength']) {
            return ["{$ruta} pasa de {$esquema['maxLength']} caracteres"];
        }

        if (isset($esquema['minLength']) && mb_strlen($valor) < $esquema['minLength']) {
            return ["{$ruta} debe tener al menos {$esquema['minLength']} caracteres"];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $esquema
     * @return list<string>
     */
    private function rango(int|float $valor, array $esquema, string $ruta): array
    {
        if (isset($esquema['minimum']) && $valor < $esquema['minimum']) {
            return ["{$ruta} debe ser al menos {$esquema['minimum']}"];
        }

        if (isset($esquema['maximum']) && $valor > $esquema['maximum']) {
            return ["{$ruta} debe ser a lo más {$esquema['maximum']}"];
        }

        return [];
    }
}
