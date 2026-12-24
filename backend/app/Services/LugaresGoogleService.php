<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Tenant\ZonaServicio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Busca negocios por su nombre con Places Text Search (spec tenant/031 v1.9, RN-119 y RN-129 a
 * RN-132). Solo pide nombre, dirección, coordenadas, tipos, estado y horario, para que cada búsqueda
 * cueste lo menos posible, y solo devuelve lugares dentro de la cobertura. Los tipos dicen si lo
 * encontrado es una colonia o una ciudad y no un domicilio (spec tenant/050 §5.9).
 */
class LugaresGoogleService
{
    public const ABIERTO = 'OPERATIONAL';

    public const CERRADO_DEFINITIVO = 'CLOSED_PERMANENTLY';

    private const MAX_RESULTADOS = 5;

    /** Radio del sesgo alrededor de un punto conocido (el cruce, la otra dirección). */
    private const RADIO_SESGO_M = 3000.0;

    public function __construct(
        private readonly GeocodificadorService $geocodificador,
    ) {}

    /**
     * Los lugares que coinciden, en el orden de Google. Incluye los cerrados definitivamente, para
     * que quien llama pueda decirlo (RN-132).
     *
     * @param  array{lat: float, lng: float}|null  $cerca  Sesga la búsqueda a este punto; sin él, a la cobertura.
     * @return list<array{nombre: string, direccion: string, lat: float, lng: float, tipos: list<string>, estado: string, abierto: bool|null, abre: Carbon|null}>
     */
    public function buscar(string $texto, ?array $cerca = null): array
    {
        $llave = config('services.google_maps.key');

        if (! is_string($llave) || $llave === '' || trim($texto) === '') {
            return [];
        }

        $cuerpo = [
            'textQuery' => trim($texto),
            'languageCode' => 'es',
            'regionCode' => 'MX',
            'maxResultCount' => self::MAX_RESULTADOS,
        ];

        $limites = $this->geocodificador->limitesDeOperacion();

        if ($cerca !== null) {
            $cuerpo['locationBias'] = ['circle' => [
                'center' => ['latitude' => $cerca['lat'], 'longitude' => $cerca['lng']],
                'radius' => self::RADIO_SESGO_M,
            ]];
        } elseif ($limites !== null) {
            $cuerpo['locationBias'] = ['rectangle' => [
                'low' => ['latitude' => $limites['south'], 'longitude' => $limites['west']],
                'high' => ['latitude' => $limites['north'], 'longitude' => $limites['east']],
            ]];
        }

        try {
            $respuesta = Http::timeout(10)
                ->withHeaders([
                    'X-Goog-Api-Key' => $llave,
                    'X-Goog-FieldMask' => 'places.displayName,places.formattedAddress,places.location,places.types,places.businessStatus,places.currentOpeningHours.openNow,places.currentOpeningHours.nextOpenTime',
                ])
                ->post('https://places.googleapis.com/v1/places:searchText', $cuerpo);
        } catch (\Throwable $e) {
            Log::warning('No se pudo buscar un lugar en Places', ['error' => $e->getMessage()]);

            return [];
        }

        if (! $respuesta->successful()) {
            Log::warning('Places no respondió OK', ['status' => $respuesta->status(), 'error' => $respuesta->json('error.message')]);

            return [];
        }

        $lugares = [];

        foreach ((array) $respuesta->json('places', []) as $lugar) {
            $lat = $lugar['location']['latitude'] ?? null;
            $lng = $lugar['location']['longitude'] ?? null;

            if (! is_numeric($lat) || ! is_numeric($lng) || ! ZonaServicio::cubrePunto((float) $lat, (float) $lng)) {
                continue;
            }

            $abre = $lugar['currentOpeningHours']['nextOpenTime'] ?? null;

            $lugares[] = [
                'nombre' => (string) ($lugar['displayName']['text'] ?? $texto),
                'direccion' => (string) ($lugar['formattedAddress'] ?? ''),
                'lat' => (float) $lat,
                'lng' => (float) $lng,
                'tipos' => array_values(array_filter((array) ($lugar['types'] ?? []), 'is_string')),
                'estado' => (string) ($lugar['businessStatus'] ?? self::ABIERTO),
                'abierto' => isset($lugar['currentOpeningHours']['openNow']) ? (bool) $lugar['currentOpeningHours']['openNow'] : null,
                'abre' => is_string($abre) ? Carbon::parse($abre) : null,
            ];
        }

        return $lugares;
    }
}
