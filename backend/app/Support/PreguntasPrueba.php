<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Las respuestas cerradas del paso 2 del formulario de prueba (spec 051, A-05, P-01 y P-02). Se
 * guardan por su clave; el texto es para los correos y el panel central.
 */
final class PreguntasPrueba
{
    public const REPARTIDORES_HOY = [
        'ninguno' => 'Ninguno',
        '1-5' => '1 a 5',
        '6-10' => '6 a 10',
        'mas-10' => 'Más de 10',
    ];

    public const NUMERO_EXCLUSIVO = [
        'ya-lo-tengo' => 'Sí, ya lo tengo',
        'puedo-conseguirlo' => 'Sí, puedo conseguirlo',
        'no' => 'No',
    ];

    public const QUIEN_DESPACHA = [
        'despachador' => 'Tiene una persona dedicada a despachar',
        'yo-en-la-calle' => 'Despacha desde su WhatsApp mientras anda en la calle',
        'sin-repartidores' => 'Todavía no tiene repartidores',
    ];

    /**
     * @param  array<string, string>  $opciones
     */
    public static function texto(array $opciones, ?string $clave): string
    {
        return $clave !== null ? ($opciones[$clave] ?? $clave) : '—';
    }
}
