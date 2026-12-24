<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use Illuminate\Support\Carbon;

/**
 * Lo que encontró `UbicadorDirecciones` para un punto del envío (spec tenant/031 v1.9).
 */
final readonly class ResultadoUbicacion
{
    public const UBICADO = 'ubicado';

    /** RN-120 y RN-130: varias opciones; el cliente elige. */
    public const OPCIONES = 'opciones';

    public const NO_ENCONTRADO = 'no_encontrado';

    /** RN-132: el negocio cerró definitivamente. */
    public const CERRADO_DEFINITIVO = 'cerrado_definitivo';

    /** spec tenant/050 §5.9: solo se encontró una zona (colonia, ciudad, calle sin número). */
    public const IMPRECISO = 'impreciso';

    /**
     * @param  list<array{nombre: string, direccion: string, lat: float, lng: float}>  $opciones
     * @param  string|null  $cerradoAhora  RN-132: el nombre del negocio, si está cerrado en este momento.
     * @param  bool  $amplio  Un parque, una plaza o un hospital: hace falta saber en qué parte.
     */
    public function __construct(
        public string $tipo,
        public ?float $lat = null,
        public ?float $lng = null,
        public string $direccion = '',
        public array $opciones = [],
        public ?string $nombre = null,
        public ?string $cerradoAhora = null,
        public ?Carbon $abre = null,
        public bool $amplio = false,
    ) {}

    public static function ubicado(float $lat, float $lng, string $direccion, ?string $cerradoAhora = null, ?Carbon $abre = null, bool $amplio = false): self
    {
        return new self(self::UBICADO, $lat, $lng, $direccion, cerradoAhora: $cerradoAhora, abre: $abre, amplio: $amplio);
    }

    /**
     * @param  list<array{nombre: string, direccion: string, lat: float, lng: float}>  $opciones
     */
    public static function opciones(array $opciones): self
    {
        return new self(self::OPCIONES, opciones: $opciones);
    }
}
