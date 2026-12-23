<?php

declare(strict_types=1);

namespace App\Support;

/**
 * El WhatsApp de soporte del dueño (spec 051, D-07, RN-26 a RN-29). Vacío en la configuración: no
 * hay enlace y las pantallas no lo muestran.
 */
class SoporteWhatsapp
{
    public static function numero(): ?string
    {
        $numero = preg_replace('/\D/', '', (string) config('prueba.soporte_whatsapp'));

        return $numero !== '' ? $numero : null;
    }

    /** "461 358 1090", para leerlo en un texto. */
    public static function visible(): ?string
    {
        $numero = self::numero();

        if ($numero === null) {
            return null;
        }

        $nacional = substr($numero, -10);

        return substr($nacional, 0, 3).' '.substr($nacional, 3, 3).' '.substr($nacional, 6);
    }

    public static function enlace(string $mensaje): ?string
    {
        $numero = self::numero();

        return $numero !== null ? "https://wa.me/{$numero}?text=".rawurlencode($mensaje) : null;
    }
}
