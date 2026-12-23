<?php

declare(strict_types=1);

namespace App\Services\Prueba;

/**
 * "Llegó por" (spec 051, T-04 y RN-25): `utm_source` si viene; si no, el sitio de donde llegó;
 * si no, "Directo".
 */
class OrigenProspecto
{
    /** dominio => nombre visible */
    private const SITIOS = [
        'facebook' => 'Facebook',
        'fb.' => 'Facebook',
        'instagram' => 'Instagram',
        'google' => 'Google',
        'whatsapp' => 'WhatsApp',
        'wa.me' => 'WhatsApp',
        'tiktok' => 'TikTok',
    ];

    public static function decidir(?string $utmSource, ?string $referente): string
    {
        $utm = trim((string) $utmSource);

        if ($utm !== '') {
            return mb_substr(self::nombre($utm) ?? $utm, 0, 60);
        }

        $sitio = parse_url(trim((string) $referente), PHP_URL_HOST);

        if (is_string($sitio) && $sitio !== '') {
            return self::nombre($sitio) ?? 'Directo';
        }

        return 'Directo';
    }

    private static function nombre(string $texto): ?string
    {
        $texto = mb_strtolower($texto);

        foreach (self::SITIOS as $clave => $nombre) {
            if (str_contains($texto, $clave) || $texto === rtrim($clave, '.')) {
                return $nombre;
            }
        }

        return null;
    }
}
