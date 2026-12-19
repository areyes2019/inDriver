<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Services\LugaresGoogleService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Un enlace de Google Maps que manda el cliente como dirección (spec tenant/031 v1.9, RN-113 a
 * RN-116). El enlace corto se sigue sin la API de Google, solo hacia dominios de Google Maps, con
 * pocos saltos y poco tiempo, para que nadie use el bot para hacer que el servidor abra otras páginas.
 */
class EnlaceMapas
{
    private const MAX_SALTOS = 3;

    private const SEGUNDOS = 5;

    /** Los dominios que se siguen. Un subdominio de otro dominio no cuenta. */
    private const DOMINIOS = [
        'maps.app.goo.gl', 'goo.gl', 'google.com', 'www.google.com', 'maps.google.com',
        'google.com.mx', 'www.google.com.mx', 'maps.google.com.mx',
    ];

    public function __construct(
        private readonly LugaresGoogleService $lugares,
    ) {}

    /** El primer enlace de Google Maps del texto, o `null` si no trae ninguno. */
    public function buscarEnTexto(string $texto): ?string
    {
        if (preg_match_all('~https?://[^\s<>"]+~iu', $texto, $coincidencias) === false) {
            return null;
        }

        foreach ($coincidencias[0] as $url) {
            $url = rtrim($url, '.,);!?');

            if ($this->esDeMapas($url)) {
                return $url;
            }
        }

        return null;
    }

    public function quitarDelTexto(string $texto, string $url): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace($url, ' ', $texto)));
    }

    /**
     * El punto del enlace, o `null` si no abre, es de otro dominio o no trae un punto (RN-116).
     *
     * @return array{lat: float, lng: float, nombre: string|null}|null
     */
    public function resolver(string $url): ?array
    {
        $final = $this->seguir($url);

        return $final === null ? null : $this->puntoDe($final);
    }

    /** La URL larga a la que lleva el enlace, sin salir de Google Maps. */
    private function seguir(string $url): ?string
    {
        for ($salto = 0; $salto <= self::MAX_SALTOS; $salto++) {
            if (! $this->esDeMapas($url)) {
                return null;
            }

            // Un enlace largo ya trae el punto: no hace falta abrirlo.
            if ($this->traePunto($url)) {
                return $url;
            }

            try {
                $respuesta = Http::timeout(self::SEGUNDOS)
                    ->withOptions(['allow_redirects' => false])
                    ->get($url);
            } catch (\Throwable $e) {
                Log::info('WhatsApp: no se pudo abrir un enlace de Maps.', ['error' => $e->getMessage()]);

                return null;
            }

            $destino = $respuesta->header('Location');

            if (! $respuesta->redirect() || $destino === '') {
                return $this->traePunto($url) ? $url : null;
            }

            $url = $destino;
        }

        return null;
    }

    /**
     * RN-114: el pin del lugar, luego las coordenadas escritas, luego el nombre del lugar cerca de
     * la vista y, al final, las coordenadas de la vista.
     *
     * @return array{lat: float, lng: float, nombre: string|null}|null
     */
    private function puntoDe(string $url): ?array
    {
        $url = urldecode($url);
        $nombre = preg_match('~/maps/place/([^/@?]+)~u', $url, $lugar) === 1
            ? trim(str_replace('+', ' ', $lugar[1]))
            : null;

        if (preg_match('/!3d(-?\d+\.\d+)!4d(-?\d+\.\d+)/', $url, $pin) === 1) {
            return ['lat' => (float) $pin[1], 'lng' => (float) $pin[2], 'nombre' => $nombre];
        }

        if (preg_match('/[?&](?:q|ll|query)=(-?\d+\.\d+),\s*(-?\d+\.\d+)/', $url, $escritas) === 1
            || preg_match('~/maps/search/(-?\d+\.\d+),\s*(-?\d+\.\d+)~', $url, $escritas) === 1) {
            return ['lat' => (float) $escritas[1], 'lng' => (float) $escritas[2], 'nombre' => $nombre];
        }

        $vista = preg_match('/@(-?\d+\.\d+),(-?\d+\.\d+)/', $url, $arroba) === 1
            ? ['lat' => (float) $arroba[1], 'lng' => (float) $arroba[2]]
            : null;

        if ($nombre !== null && $nombre !== '') {
            $encontrado = $this->lugares->buscar($nombre, $vista)[0] ?? null;

            if ($encontrado !== null) {
                return ['lat' => $encontrado['lat'], 'lng' => $encontrado['lng'], 'nombre' => $encontrado['nombre'].', '.$encontrado['direccion']];
            }
        }

        return $vista === null ? null : [...$vista, 'nombre' => $nombre];
    }

    private function traePunto(string $url): bool
    {
        $url = urldecode($url);

        return preg_match('/!3d-?\d+\.\d+!4d-?\d+\.\d+|[?&](?:q|ll|query)=-?\d+\.\d+,|@-?\d+\.\d+,-?\d+\.\d+|\/maps\/search\/-?\d+\.\d+,/', $url) === 1;
    }

    private function esDeMapas(string $url): bool
    {
        $partes = parse_url($url);
        $host = strtolower((string) ($partes['host'] ?? ''));
        $ruta = (string) ($partes['path'] ?? '');

        if (! in_array($partes['scheme'] ?? '', ['http', 'https'], true) || ! in_array($host, self::DOMINIOS, true)) {
            return false;
        }

        return match (true) {
            $host === 'maps.app.goo.gl', str_starts_with($host, 'maps.google.') => true,
            $host === 'goo.gl' => str_starts_with($ruta, '/maps'),
            default => str_starts_with($ruta, '/maps') || str_contains($url, 'maps?'),
        };
    }
}
