<?php

declare(strict_types=1);

namespace App\Services\Agente;

/**
 * Una herramienta del agente de logística (spec tenant/050, §8 y §5.3).
 *
 * Cada una usa un servicio que ya existe. Nunca recibe la flotilla, el cliente ni la conversación
 * como argumento del modelo: los toma de `ContextoAgente`, que arma el servidor.
 */
interface Herramienta
{
    /** El nombre que ve el modelo, en español y en minúsculas con guion bajo. */
    public function nombre(): string;

    /** Para qué sirve y cuándo usarla, en una o dos frases. */
    public function descripcion(): string;

    /**
     * JSON Schema de la entrada. Siempre un objeto con `additionalProperties: false` y todas sus
     * propiedades en `required` (T-03: herramientas estrictas).
     *
     * @return array<string, mixed>
     */
    public function esquema(): array;

    public function nivel(): NivelHerramienta;

    /** Segundos después de los cuales el resultado se descarta como tiempo agotado. */
    public function segundosLimite(): int;

    /**
     * La entrada ya pasó la validación del esquema.
     *
     * @param  array<string, mixed>  $entrada
     */
    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta;
}
