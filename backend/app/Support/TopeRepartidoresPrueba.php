<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Tenant\Usuario;
use Illuminate\Validation\ValidationException;

/**
 * Una flotilla de prueba tiene hasta 10 repartidores (spec 051, A-12 y RN-15).
 *
 * Cuentan los que siguen dados de alta: activos, suspendidos y los que esperan autorización. No
 * cuentan los rechazados ni los inactivos. Con la flotilla convertida en cliente no hay tope.
 */
class TopeRepartidoresPrueba
{
    public const MENSAJE = 'Esta flotilla está en prueba y ya tiene 10 repartidores.';

    public static function alcanzado(): bool
    {
        $tenant = tenant();

        if ($tenant === null || $tenant->tipo !== 'Prueba') {
            return false;
        }

        $dadosDeAlta = Usuario::where('rol', 'Conductor')
            ->whereIn('estado', ['Activo', 'Suspendido', 'Pendiente'])
            ->count();

        return $dadosDeAlta >= (int) config('prueba.tope_repartidores');
    }

    /**
     * @throws ValidationException
     */
    public static function exigir(string $campo): void
    {
        if (self::alcanzado()) {
            throw ValidationException::withMessages([$campo => self::MENSAJE]);
        }
    }
}
