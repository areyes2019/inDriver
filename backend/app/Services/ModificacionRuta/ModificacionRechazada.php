<?php

declare(strict_types=1);

namespace App\Services\ModificacionRuta;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Una modificación de ruta que no se puede calcular, solicitar o aplicar (spec tenant/046, §11). Lleva
 * el código para el Panel y un texto que se le puede mostrar al despachador tal cual.
 */
class ModificacionRechazada extends RuntimeException
{
    public function __construct(
        public readonly string $codigo,
        string $mensaje,
        public readonly int $estadoHttp = 422,
        /** @var array<string, mixed> */
        public readonly array $datos = [],
    ) {
        parent::__construct($mensaje);
    }

    public function render(): JsonResponse
    {
        return response()->json(['codigo' => $this->codigo, 'message' => $this->getMessage(), ...$this->datos], $this->estadoHttp);
    }
}
