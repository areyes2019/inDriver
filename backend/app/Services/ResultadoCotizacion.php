<?php

declare(strict_types=1);

namespace App\Services;

/** Lo que devuelve `CotizacionPedidoService`: un precio, o por qué no lo hay. */
final class ResultadoCotizacion
{
    private function __construct(
        public readonly ?float $km,
        public readonly ?int $minutos,
        public readonly ?float $importeEnvio,
        public readonly ?string $motivo,
        /** Con `FUERA_DE_ZONA`: `recogida` o `entrega`. */
        public readonly ?string $punto,
        /** Se cotizó con la tarifa nocturna (spec tenant/045). */
        public readonly bool $nocturna = false,
        /**
         * La ruta por calles, solo si se pidió con trazo (ventana "Nuevo envío", spec tenant/006).
         *
         * @var array<int, array{lat: float, lng: float}>
         */
        public readonly array $trazo = [],
    ) {}

    /**
     * @param  array<int, array{lat: float, lng: float}>  $trazo
     */
    public static function lista(float $km, ?int $minutos, float $importeEnvio, bool $nocturna = false, array $trazo = []): self
    {
        return new self($km, $minutos, $importeEnvio, null, null, $nocturna, $trazo);
    }

    public static function falla(string $motivo, ?string $punto = null): self
    {
        return new self(null, null, null, $motivo, $punto);
    }

    public function ok(): bool
    {
        return $this->motivo === null;
    }
}
