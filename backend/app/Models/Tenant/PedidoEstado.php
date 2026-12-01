<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bitácora de los cambios de estado de un pedido (spec tenant/039, RN-13). En las llegadas guarda
 * dónde estaba el conductor y a cuántos metros del punto; `motivo` dice si la marcó él (`BOTON`) o
 * la geocerca (`GEOCERCA`).
 */
#[Fillable(['id_pedido', 'id_usuario', 'estado_anterior', 'estado_nuevo', 'motivo', 'origen', 'latitud', 'longitud', 'distancia_metros'])]
class PedidoEstado extends Model
{
    protected $table = 'pedido_estados';

    protected $primaryKey = 'id_estado';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'latitud' => 'decimal:7',
            'longitud' => 'decimal:7',
            'distancia_metros' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'id_pedido', 'id_pedido');
    }
}
