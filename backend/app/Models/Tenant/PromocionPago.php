<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lo que el dueño le pagó a un repartidor por una promoción (spec tenant/044, RN-42). Registro
 * interno: el sistema no mueve dinero. No se edita ni se borra.
 */
#[Fillable([
    'id_promocion',
    'id_conductor',
    'monto',
    'nota',
    'id_usuario',
])]
class PromocionPago extends Model
{
    protected $table = 'promocion_pagos';

    protected $primaryKey = 'id_pago';

    protected function casts(): array
    {
        return [
            'monto' => 'decimal:2',
        ];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario', 'id_usuario');
    }
}
