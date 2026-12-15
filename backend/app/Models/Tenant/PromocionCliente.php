<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un teléfono que activó el código de una promoción (spec tenant/044, RN-11). Activar no gasta
 * envíos: los gasta `PromocionUso`.
 */
#[Fillable([
    'id_promocion',
    'telefono',
    'id_cliente',
    'activada_en',
])]
class PromocionCliente extends Model
{
    protected $table = 'promocion_clientes';

    protected function casts(): array
    {
        return [
            'activada_en' => 'datetime',
        ];
    }

    public function promocion(): BelongsTo
    {
        return $this->belongsTo(Promocion::class, 'id_promocion', 'id_promocion');
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'id_cliente', 'id_cliente');
    }
}
