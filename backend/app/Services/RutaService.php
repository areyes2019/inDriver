<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Traduce "de aquí a allá" en una ruta real de calles (spec tenant/025).
 *
 * Devuelve la polilínea ya decodificada y con la **distancia acumulada** en cada vértice
 * (`{lat, lng, m}`).
 *
 * El llamador guarda el resultado, así que cada tramo se le pregunta a Google una sola vez.
 */
class RutaService
{
    private const RADIO_TIERRA_M = 6371000.0;

    /**
     * @param  array{lat: float, lng: float}  $origen
     * @param  array{lat: float, lng: float}  $destino
     * @return array<int, array{lat: float, lng: float, m: float}>
     */
    public function calcular(array $origen, array $destino): array
    {
        return $this->acumular($this->puntos($origen, $destino));
    }

    /**
     * Kilómetros por calle según Google, o `null` si no hay una ruta real (spec tenant/031, RN-02).
     *
     * Es para cobrar, por eso no usa `calcular()`: aquella cae a línea recta para no dejar muerto un
     * viaje de prueba, y una tarifa calculada así sale más barata sin que nadie se entere. Lee la
     * misma distancia que muestra el Panel (`leg.distance.value`).
     *
     * @param  array{lat: float, lng: float}  $origen
     * @param  array{lat: float, lng: float}  $destino
     */
    public function distanciaPorCalleKm(array $origen, array $destino): ?float
    {
        return $this->medirPorCalle($origen, $destino)['km'] ?? null;
    }

    /**
     * Ruta por calle para mostrarla en un mapa (spec tenant/043, RN-12): los puntos del trazo general
     * de Google y su duración. `null` si no hay una ruta real; quien llama decide qué dibujar (RN-14).
     *
     * @param  array{lat: float, lng: float}  $origen
     * @param  array{lat: float, lng: float}  $destino
     * @return array{puntos: array<int, array{lat: float, lng: float}>, segundos: int|null}|null
     */
    public function trazoPorCalle(array $origen, array $destino): ?array
    {
        $llave = config('services.google_maps.key');

        if (! is_string($llave) || $llave === '') {
            return null;
        }

        try {
            $respuesta = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/directions/json', [
                'origin' => "{$origen['lat']},{$origen['lng']}",
                'destination' => "{$destino['lat']},{$destino['lng']}",
                'mode' => 'driving',
                'key' => $llave,
            ]);
        } catch (\Throwable $e) {
            Log::warning('No se pudo pedir la ruta del seguimiento', ['error' => $e->getMessage()]);

            return null;
        }

        $polilinea = $respuesta->json('routes.0.overview_polyline.points');

        if ($respuesta->json('status') !== 'OK' || ! is_string($polilinea) || $polilinea === '') {
            return null;
        }

        $puntos = array_map(
            fn (array $punto) => ['lat' => round($punto['lat'], 6), 'lng' => round($punto['lng'], 6)],
            $this->decodificar($polilinea),
        );
        $segundos = $respuesta->json('routes.0.legs.0.duration.value');

        return count($puntos) >= 2
            ? ['puntos' => $puntos, 'segundos' => is_numeric($segundos) ? (int) $segundos : null]
            : null;
    }

    /**
     * Kilómetros, minutos y trazo por calle en una sola pregunta a Google (spec tenant/046, RN-08 y
     * §7.1), o `null` si no hay una ruta real: para cobrar nunca se cae a línea recta (RN-09).
     *
     * @param  array{lat: float, lng: float}  $origen
     * @param  array{lat: float, lng: float}  $destino
     * @return array{km: float, minutos: int|null, puntos: array<int, array{lat: float, lng: float}>}|null
     */
    public function medirConTrazo(array $origen, array $destino): ?array
    {
        $llave = config('services.google_maps.key');

        if (! is_string($llave) || $llave === '') {
            Log::warning('No se puede medir la distancia por calle: falta la llave de Google Maps');

            return null;
        }

        try {
            $respuesta = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/directions/json', [
                'origin' => "{$origen['lat']},{$origen['lng']}",
                'destination' => "{$destino['lat']},{$destino['lng']}",
                'mode' => 'driving',
                'key' => $llave,
            ]);
        } catch (\Throwable $e) {
            Log::warning('No se pudo medir la distancia por calle', ['error' => $e->getMessage()]);

            return null;
        }

        $metros = $respuesta->json('routes.0.legs.0.distance.value');

        if ($respuesta->json('status') !== 'OK' || ! is_numeric($metros)) {
            Log::warning('Directions no devolvió una distancia utilizable', [
                'status' => $respuesta->json('status'),
                'origen' => $origen,
                'destino' => $destino,
            ]);

            return null;
        }

        $segundos = $respuesta->json('routes.0.legs.0.duration.value');
        $polilinea = $respuesta->json('routes.0.overview_polyline.points');
        $puntos = is_string($polilinea) && $polilinea !== ''
            ? array_map(fn (array $p) => ['lat' => round($p['lat'], 6), 'lng' => round($p['lng'], 6)], $this->decodificar($polilinea))
            : [];

        return [
            'km' => (float) $metros / 1000,
            'minutos' => is_numeric($segundos) ? (int) ceil((float) $segundos / 60) : null,
            'puntos' => count($puntos) >= 2 ? $puntos : [$origen, $destino],
        ];
    }

    /**
     * Kilómetros y minutos por calle según Google (spec tenant/035), o `null` si no hay una ruta real.
     * Los minutos pueden faltar aunque haya distancia; los kilómetros nunca.
     *
     * @param  array{lat: float, lng: float}  $origen
     * @param  array{lat: float, lng: float}  $destino
     * @return array{km: float, minutos: int|null}|null
     */
    public function medirPorCalle(array $origen, array $destino): ?array
    {
        $llave = config('services.google_maps.key');

        if (! is_string($llave) || $llave === '') {
            Log::warning('No se puede medir la distancia por calle: falta la llave de Google Maps');

            return null;
        }

        try {
            $respuesta = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/directions/json', [
                'origin' => "{$origen['lat']},{$origen['lng']}",
                'destination' => "{$destino['lat']},{$destino['lng']}",
                'mode' => 'driving',
                'key' => $llave,
            ]);
        } catch (\Throwable $e) {
            Log::warning('No se pudo medir la distancia por calle', ['error' => $e->getMessage()]);

            return null;
        }

        $metros = $respuesta->json('routes.0.legs.0.distance.value');

        if ($respuesta->json('status') !== 'OK' || ! is_numeric($metros)) {
            Log::warning('Directions no devolvió una distancia utilizable', [
                'status' => $respuesta->json('status'),
                'origen' => $origen,
                'destino' => $destino,
            ]);

            return null;
        }

        $segundos = $respuesta->json('routes.0.legs.0.duration.value');

        return [
            'km' => (float) $metros / 1000,
            'minutos' => is_numeric($segundos) ? (int) ceil((float) $segundos / 60) : null,
        ];
    }

    /**
     * @param  array{lat: float, lng: float}  $origen
     * @param  array{lat: float, lng: float}  $destino
     * @return array<int, array{lat: float, lng: float}>
     */
    private function puntos(array $origen, array $destino): array
    {
        $llave = config('services.google_maps.key');

        if (! is_string($llave) || $llave === '') {
            return [$origen, $destino];
        }

        try {
            $respuesta = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/directions/json', [
                'origin' => "{$origen['lat']},{$origen['lng']}",
                'destination' => "{$destino['lat']},{$destino['lng']}",
                'mode' => 'driving',
                'key' => $llave,
            ]);

            $decodificada = $this->trazoDetallado($respuesta->json('routes.0.legs') ?? []);

            if (count($decodificada) < 2) {
                $polilinea = $respuesta->json('routes.0.overview_polyline.points');
                $decodificada = is_string($polilinea) && $polilinea !== '' ? $this->decodificar($polilinea) : [];
            }

            if (count($decodificada) >= 2) {
                return $decodificada;
            }
        } catch (\Throwable $e) {
            Log::warning('No se pudo calcular la ruta simulada, se usa línea recta', [
                'error' => $e->getMessage(),
            ]);

            return [$origen, $destino];
        }

        // Respondió, pero sin ruta utilizable: sin API key válida, cuota agotada, o Directions no
        // encontró camino entre los dos puntos. Mismo criterio que el respaldo de
        // `useMapController.js`: línea recta antes que dejar el viaje de prueba muerto (RN-15).
        Log::warning('Directions no devolvió una ruta utilizable, se usa línea recta', [
            'origen' => $origen,
            'destino' => $destino,
        ]);

        return [$origen, $destino];
    }

    /**
     * Une las polilíneas de cada paso (`legs[].steps[].polyline`). `overview_polyline` viene
     * simplificada —en una ruta urbana trae un tercio de los vértices— y al interpolar sobre ella el
     * móvil corta esquinas y atraviesa manzanas. Cada paso empieza donde terminó el anterior, así
     * que ese primer vértice repetido se omite.
     *
     * @param  array<int, mixed>  $legs
     * @return array<int, array{lat: float, lng: float}>
     */
    private function trazoDetallado(array $legs): array
    {
        $puntos = [];

        foreach ($legs as $leg) {
            foreach ($leg['steps'] ?? [] as $paso) {
                $polilinea = $paso['polyline']['points'] ?? null;

                if (! is_string($polilinea) || $polilinea === '') {
                    continue;
                }

                $tramo = $this->decodificar($polilinea);

                if ($puntos !== [] && $tramo !== [] && end($puntos) == $tramo[0]) {
                    array_shift($tramo);
                }

                array_push($puntos, ...$tramo);
            }
        }

        return $puntos;
    }

    /**
     * Anota en cada vértice cuántos metros van recorridos desde el arranque.
     *
     * @param  array<int, array{lat: float, lng: float}>  $puntos
     * @return array<int, array{lat: float, lng: float, m: float}>
     */
    private function acumular(array $puntos): array
    {
        $resultado = [];
        $acumulado = 0.0;

        foreach (array_values($puntos) as $i => $punto) {
            if ($i > 0) {
                $acumulado += $this->haversineM($puntos[$i - 1], $punto);
            }

            $resultado[] = [
                'lat' => (float) $punto['lat'],
                'lng' => (float) $punto['lng'],
                'm' => round($acumulado, 2),
            ];
        }

        return $resultado;
    }

    /**
     * @param  array{lat: float, lng: float}  $a
     * @param  array{lat: float, lng: float}  $b
     */
    public function haversineM(array $a, array $b): float
    {
        $lat1 = deg2rad((float) $a['lat']);
        $lat2 = deg2rad((float) $b['lat']);
        $deltaLat = deg2rad((float) $b['lat'] - (float) $a['lat']);
        $deltaLng = deg2rad((float) $b['lng'] - (float) $a['lng']);

        $formula = sin($deltaLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($deltaLng / 2) ** 2;

        return self::RADIO_TIERRA_M * 2 * atan2(sqrt($formula), sqrt(1 - $formula));
    }

    /**
     * "Encoded polyline" de Google Directions (algoritmo estándar:
     * https://developers.google.com/maps/documentation/utilities/polylinealgorithm).
     *
     * @return array<int, array{lat: float, lng: float}>
     */
    private function decodificar(string $codificado): array
    {
        $puntos = [];
        $index = 0;
        $len = strlen($codificado);
        $lat = 0;
        $lng = 0;

        while ($index < $len) {
            $lat += $this->decodificarValor($codificado, $index);
            $lng += $this->decodificarValor($codificado, $index);

            $puntos[] = ['lat' => $lat / 1e5, 'lng' => $lng / 1e5];
        }

        return $puntos;
    }

    private function decodificarValor(string $codificado, int &$index): int
    {
        $shift = 0;
        $resultado = 0;

        do {
            $byte = ord($codificado[$index++]) - 63;
            $resultado |= ($byte & 0x1F) << $shift;
            $shift += 5;
        } while ($byte >= 0x20);

        return ($resultado & 1) ? ~($resultado >> 1) : ($resultado >> 1);
    }
}
