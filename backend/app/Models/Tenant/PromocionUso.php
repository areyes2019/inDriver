<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un envío gratis (spec tenant/044, §8). Nace `APARTADO` al confirmar el pedido (RN-20), pasa a
 * `CONFIRMADO` con el viaje trabajado (RN-21) o a `LIBERADO` si no se hizo (RN-22). Solo lo mueve
 * `PromocionService`.
 */
#[Fillable([
    'id_promocion',
    'id_pedido',
    'telefono',
    'id_conductor',
    'importe_normal',
    'estado',
    'confirmado_en',
    'liberado_en',
])]
class PromocionUso extends Model
{
    public const APARTADO = 'APARTADO';

    public const CONFIRMADO = 'CONFIRMADO';

    public const LIBERADO = 'LIBERADO';

    /** Los usos que gastan un envío del tope. */
    public const VIGENTES = [self::APARTADO, self::CONFIRMADO];

    protected $table = 'promocion_usos';

    protected $primaryKey = 'id_uso';

    protected function casts(): array
    {
        return [
            'importe_normal' => 'decimal:2',
            'confirmado_en' => 'datetime',
            'liberado_en' => 'datetime',
        ];
    }

    public function promocion(): BelongsTo
    {
        return $this->belongsTo(Promocion::class, 'id_promocion', 'id_promocion');
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'id_pedido', 'id_pedido');
    }

    public function conductor(): BelongsTo
    {
        return $this->belongsTo(Conductor::class, 'id_conductor', 'id_conductor');
    }
}
