<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Placa de la moto de un conductor (spec tenant/037 v1.1, D17 y RN-35): se guarda en mayúsculas y
 * sin espacios ni guiones, y la unicidad se compara así también contra las placas que ya estaban
 * guardadas con otro formato, sin reescribirlas.
 */
final class Placa
{
    public static function normalizar(?string $placa): string
    {
        return Str::upper(preg_replace('/[\s\-]+/', '', (string) $placa) ?? '');
    }

    /**
     * Regla de validación: la placa normalizada no puede existir ya en `vehiculos`, salvo el propio
     * vehículo al editar. Espera la tenencia inicializada.
     */
    public static function unica(?int $ignorarVehiculoId = null): Closure
    {
        return function (string $atributo, mixed $valor, Closure $fallar) use ($ignorarVehiculoId): void {
            $normalizada = self::normalizar(is_string($valor) ? $valor : null);

            $existe = DB::table('vehiculos')
                ->whereRaw("UPPER(REPLACE(REPLACE(placa, ' ', ''), '-', '')) = ?", [$normalizada])
                ->when($ignorarVehiculoId !== null, fn ($q) => $q->where('id_vehiculo', '!=', $ignorarVehiculoId))
                ->exists();

            if ($existe) {
                $fallar('Esa placa ya está registrada en esta flotilla.');
            }
        };
    }
}
