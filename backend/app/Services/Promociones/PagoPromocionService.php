<?php

declare(strict_types=1);

namespace App\Services\Promociones;

use App\Models\Tenant\Auditoria;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\Promocion;
use App\Models\Tenant\PromocionPago;
use App\Models\Tenant\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Único lugar que registra lo que el dueño le paga a un repartidor por una promoción (spec
 * tenant/044, RN-42). Mismo mecanismo que `LiquidacionComisionService`: con el conductor
 * bloqueado se relee el pendiente, así que dos registros simultáneos no pueden pagar de más.
 *
 * Es una cuenta aparte (RN-43): no toca comisiones, viajes prepagados ni `conductores.saldo`.
 */
class PagoPromocionService
{
    public function __construct(
        private readonly PromocionService $promociones,
    ) {}

    /**
     * @throws ValidationException en `monto` si es cero o negativo, o mayor que el pendiente.
     */
    public function registrar(Promocion $promocion, Conductor $conductor, float $monto, ?Usuario $registradoPor = null, ?string $nota = null): PromocionPago
    {
        $monto = round($monto, 2);

        if ($monto <= 0) {
            throw ValidationException::withMessages([
                'monto' => ['El monto del pago debe ser mayor a cero.'],
            ]);
        }

        return DB::transaction(function () use ($promocion, $conductor, $monto, $registradoPor, $nota) {
            Conductor::query()->lockForUpdate()->findOrFail($conductor->id_conductor);

            $pendiente = $this->promociones->cuentaDe($promocion, $conductor->id_conductor)['pendiente'];

            if ($monto > $pendiente) {
                throw ValidationException::withMessages([
                    'monto' => ['El monto excede lo pendiente con el repartidor ($'.number_format($pendiente, 2).').'],
                ]);
            }

            $pago = PromocionPago::create([
                'id_promocion' => $promocion->id_promocion,
                'id_conductor' => $conductor->id_conductor,
                'monto' => $monto,
                'nota' => $nota !== null && trim($nota) !== '' ? mb_substr(trim($nota), 0, 120) : null,
                'id_usuario' => $registradoPor?->id_usuario,
            ]);

            Auditoria::create([
                'id_usuario' => $registradoPor?->id_usuario,
                'tabla_afectada' => 'promocion_pagos',
                'accion' => 'ALTA',
                'descripcion' => "Pago de promoción {$promocion->codigo} por {$monto} al conductor {$conductor->id_conductor}",
            ]);

            return $pago;
        });
    }
}
