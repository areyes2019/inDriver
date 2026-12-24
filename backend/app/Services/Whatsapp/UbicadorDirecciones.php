<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Services\GeocodificadorService;
use App\Services\LugaresGoogleService;
use App\Services\RutaService;
use Illuminate\Support\Carbon;

/**
 * Ubica un punto del envío con lo que dijo el cliente, separado en partes por la IA (spec
 * tenant/031 v1.9, RN-117 a RN-120 y RN-129 a RN-132).
 *
 * Solo la calle, el número y la colonia se geocodifican. Las calles de cruce comprueban el punto, y
 * un negocio o una dirección dudosa se buscan en Places. Una dirección sin cruce ni negocio cuesta
 * lo mismo que antes: una sola geocodificación.
 */
class UbicadorDirecciones
{
    /** RN-118: más lejos que esto del cruce, la dirección es dudosa. */
    public const METROS_CRUCE = 400.0;

    /** RN-130: cuántas sucursales se ofrecen como mucho. */
    public const MAX_OPCIONES = 5;

    /**
     * spec tenant/050 §5.9: tipos de Places que son un área y no un domicilio. Un lugar con solo
     * estos tipos (la colonia "3 Guerras", "Celaya") no sirve para recoger ni entregar.
     */
    private const TIPOS_DE_ZONA = [
        'political', 'geocode', 'country', 'colloquial_area', 'postal_code', 'route', 'intersection',
        'locality', 'sublocality', 'sublocality_level_1', 'sublocality_level_2', 'sublocality_level_3',
        'neighborhood', 'administrative_area_level_1', 'administrative_area_level_2', 'administrative_area_level_3',
    ];

    /** Lugares conocidos pero grandes: se aceptan, y se pregunta en qué parte. */
    private const TIPOS_AMPLIOS = [
        'park', 'plaza', 'shopping_mall', 'hospital', 'university', 'school', 'primary_school', 'secondary_school',
        'stadium', 'tourist_attraction', 'market', 'amusement_park', 'zoo', 'airport', 'bus_station',
        'cemetery', 'church', 'city_hall', 'local_government_office', 'sports_complex',
    ];

    public function __construct(
        private readonly GeocodificadorService $geocodificador,
        private readonly LugaresGoogleService $lugares,
        private readonly RutaService $rutas,
    ) {}

    /**
     * @param  array{lat: float, lng: float}|null  $cerca  La otra dirección del envío, si ya está (RN-130).
     */
    public function ubicar(string $direccion, string $entreCalles, string $lugar, string $zona, ?array $cerca): ResultadoUbicacion
    {
        $cruce = $direccion !== '' && $entreCalles !== '' ? $this->cruce($direccion, $entreCalles) : null;
        $soloZonas = false;

        if ($lugar !== '') {
            $resultado = $this->porLugar($lugar, $zona, $direccion, $cruce, $cerca, $soloZonas);

            if ($resultado !== null) {
                return $resultado;
            }
        }

        if ($direccion === '') {
            return new ResultadoUbicacion($soloZonas ? ResultadoUbicacion::IMPRECISO : ResultadoUbicacion::NO_ENCONTRADO, nombre: $lugar);
        }

        $encontrada = $this->geocodificador->geocodificar($direccion);

        if ($encontrada !== null && ($cruce === null || $this->metros($encontrada, $cruce) <= self::METROS_CRUCE)) {
            return ResultadoUbicacion::ubicado($encontrada['lat'], $encontrada['lng'], $encontrada['direccion']);
        }

        // RN-119: dudosa (no cuadra con el cruce) o imprecisa: se busca en Places, sin las colonias.
        $encontrados = $this->buscarLugares($direccion, $cruce ?? $cerca);
        $candidatos = $this->sinZonas($this->abiertos($encontrados));
        $soloZonas = $soloZonas || ($encontrados !== [] && $candidatos === [] && $this->abiertos($encontrados) !== []);

        if ($cruce !== null) {
            foreach ($candidatos as $candidato) {
                if ($this->metros($candidato, $cruce) <= self::METROS_CRUCE) {
                    return $this->ubicadoEn($candidato);
                }
            }

            // RN-120: nada cuadra; el cliente elige entre lo que se encontró.
            $opciones = [];

            if ($encontrada !== null) {
                $opciones[] = ['nombre' => $this->corto($encontrada['direccion']), 'direccion' => $encontrada['direccion'], 'lat' => $encontrada['lat'], 'lng' => $encontrada['lng']];
            }

            $opciones[] = ['nombre' => 'Por el cruce de '.$this->calleDe($direccion).' y '.$this->primeraCalle($entreCalles), 'direccion' => $cruce['direccion'], 'lat' => $cruce['lat'], 'lng' => $cruce['lng']];

            return ResultadoUbicacion::opciones($opciones);
        }

        return match (count($candidatos)) {
            0 => new ResultadoUbicacion($soloZonas ? ResultadoUbicacion::IMPRECISO : ResultadoUbicacion::NO_ENCONTRADO),
            1 => $this->ubicadoEn($candidatos[0]),
            default => ResultadoUbicacion::opciones($this->comoOpciones($candidatos, $cerca)),
        };
    }

    /**
     * RN-129 a RN-132. `null` si no hay nada y hay que seguir con la dirección.
     *
     * @param  array{lat: float, lng: float, direccion: string}|null  $cruce
     * @param  array{lat: float, lng: float}|null  $cerca
     */
    private function porLugar(string $lugar, string $zona, string $direccion, ?array $cruce, ?array $cerca, bool &$soloZonas): ?ResultadoUbicacion
    {
        $consulta = trim(implode(' ', array_filter([$lugar, $zona, $direccion])));
        // Con una pista de zona, el sesgo es la cobertura: el punto de la otra dirección la taparía.
        $encontrados = $this->buscarLugares($consulta, $cruce ?? ($zona === '' ? $cerca : null));
        $abiertos = $this->abiertos($encontrados);

        // Con la zona o la calle pegadas, Google puede traer solo la colonia: "Mercado de Abastos
        // Celaya" da la colonia Central de Abastos, y "Mercado de Abastos", los mercados. Se busca
        // otra vez el puro nombre, en la cobertura (spec tenant/050 §5.9, W10).
        if ($consulta !== $lugar && $abiertos !== [] && $this->sinZonas($abiertos) === []) {
            $encontrados = $this->buscarLugares($lugar, $cruce);
            $abiertos = $this->abiertos($encontrados);
        }

        if ($encontrados !== [] && $abiertos === []) {
            return new ResultadoUbicacion(ResultadoUbicacion::CERRADO_DEFINITIVO, nombre: $encontrados[0]['nombre']);
        }

        // Una colonia o una ciudad no es un lugar al que se pueda ir; se sigue con la dirección.
        $soloZonas = $abiertos !== [] && $this->sinZonas($abiertos) === [];
        $abiertos = $this->sinZonas($abiertos);

        if ($abiertos === []) {
            return null;
        }

        if ($cruce !== null) {
            foreach ($abiertos as $lugarEncontrado) {
                if ($this->metros($lugarEncontrado, $cruce) <= self::METROS_CRUCE) {
                    return $this->ubicadoEn($lugarEncontrado);
                }
            }
        }

        // RN-130: con pista (zona o calle) se toma el primero; sin pista y con varias, se pregunta.
        if ($zona !== '' || $direccion !== '' || count($abiertos) === 1) {
            return $this->ubicadoEn($abiertos[0]);
        }

        return ResultadoUbicacion::opciones($this->comoOpciones($abiertos, $cerca));
    }

    /**
     * @param  array{nombre: string, direccion: string, lat: float, lng: float, tipos?: list<string>, abierto: bool|null, abre: Carbon|null}  $lugar
     */
    private function ubicadoEn(array $lugar): ResultadoUbicacion
    {
        return ResultadoUbicacion::ubicado(
            $lugar['lat'],
            $lugar['lng'],
            $this->conNombre($lugar['nombre'], $lugar['direccion']),
            $lugar['abierto'] === false ? $lugar['nombre'] : null,
            $lugar['abierto'] === false ? $lugar['abre'] : null,
            array_intersect($lugar['tipos'] ?? [], self::TIPOS_AMPLIOS) !== [],
        );
    }

    /**
     * Places, sesgado al punto si lo hay. Si con el sesgo solo salen colonias, se busca otra vez en
     * toda la cobertura: cerca de Real del Seminario, "mercado de abastos" devuelve solo la colonia
     * Central de Abastos, y sin sesgo, los mercados (spec tenant/050 §5.9).
     *
     * @param  array{lat: float, lng: float}|null  $punto
     * @return list<array{nombre: string, direccion: string, lat: float, lng: float, tipos: list<string>, estado: string, abierto: bool|null, abre: Carbon|null}>
     */
    private function buscarLugares(string $consulta, ?array $punto): array
    {
        $encontrados = $this->lugares->buscar($consulta, $punto);

        if ($punto === null) {
            return $encontrados;
        }

        $abiertos = $this->abiertos($encontrados);

        return $abiertos !== [] && $this->sinZonas($abiertos) === [] ? $this->lugares->buscar($consulta) : $encontrados;
    }

    /**
     * Quita los lugares que solo son un área. Sin tipos (Google no los mandó) se conservan.
     *
     * @template T of array{tipos?: list<string>}
     *
     * @param  list<T>  $lugares
     * @return list<T>
     */
    private function sinZonas(array $lugares): array
    {
        return array_values(array_filter($lugares, fn (array $lugar) => ($lugar['tipos'] ?? []) === []
            || array_diff($lugar['tipos'], self::TIPOS_DE_ZONA) !== []));
    }

    /**
     * RN-130: las más cercanas a la otra dirección del envío; sin ella, en el orden de Google.
     *
     * @param  list<array{nombre: string, direccion: string, lat: float, lng: float}>  $lugares
     * @param  array{lat: float, lng: float}|null  $cerca
     * @return list<array{nombre: string, direccion: string, lat: float, lng: float}>
     */
    private function comoOpciones(array $lugares, ?array $cerca): array
    {
        if ($cerca !== null) {
            usort($lugares, fn (array $a, array $b) => $this->metros($a, $cerca) <=> $this->metros($b, $cerca));
        }

        return array_map(fn (array $lugar) => [
            'nombre' => $lugar['nombre'],
            'direccion' => $this->conNombre($lugar['nombre'], $lugar['direccion']),
            'lat' => $lugar['lat'],
            'lng' => $lugar['lng'],
        ], array_slice($lugares, 0, self::MAX_OPCIONES));
    }

    /**
     * @template T of array{estado?: string}
     *
     * @param  list<T>  $lugares
     * @return list<T>
     */
    private function abiertos(array $lugares): array
    {
        return array_values(array_filter($lugares, fn (array $lugar) => ($lugar['estado'] ?? '') !== LugaresGoogleService::CERRADO_DEFINITIVO));
    }

    /**
     * @return array{lat: float, lng: float, direccion: string}|null
     */
    private function cruce(string $direccion, string $entreCalles): ?array
    {
        $calle = $this->calleDe($direccion);
        $otra = $this->primeraCalle($entreCalles);

        return $calle !== '' && $otra !== '' ? $this->geocodificador->ubicarCruce($calle, $otra) : null;
    }

    /** "Av tecnológico #52, Valle Hermoso" → "Av tecnológico". */
    private function calleDe(string $direccion): string
    {
        $calle = explode(',', $direccion)[0];

        return trim((string) preg_replace('/\s*(#|n[oú]m\.?|n[uú]mero|no\.)?\s*\d+.*$/iu', '', $calle));
    }

    /** "entre calle Clavel y Margarita" → "calle Clavel". */
    private function primeraCalle(string $entreCalles): string
    {
        $sinEntre = (string) preg_replace('/^\s*entre\s+/iu', '', $entreCalles);

        return trim((string) (preg_split('/\s+y\s+|\s+e\s+|\s*,\s*/iu', $sinEntre)[0] ?? ''));
    }

    private function conNombre(string $nombre, string $direccion): string
    {
        return $direccion === '' || str_starts_with($direccion, $nombre) ? ($direccion ?: $nombre) : "{$nombre}, {$direccion}";
    }

    /** "Av Tecnológico 52, Cd Industrial, 38010 Celaya" → "Av Tecnológico 52, Cd Industrial". */
    private function corto(string $direccion): string
    {
        return implode(',', array_slice(explode(',', $direccion), 0, 2));
    }

    /**
     * @param  array{lat: float, lng: float}  $a
     * @param  array{lat: float, lng: float}  $b
     */
    private function metros(array $a, array $b): float
    {
        return $this->rutas->haversineM(['lat' => $a['lat'], 'lng' => $a['lng']], ['lat' => $b['lat'], 'lng' => $b['lng']]);
    }
}
