<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * El enlace de seguimiento de un pedido de WhatsApp y la ruta que comparten todos los que lo abren
 * (spec tenant/043, §8).
 *
 * @property array<int, array{lat: float, lng: float}>|null $ruta_puntos
 */
#[Fillable(['id_pedido', 'clave', 'tramo', 'ruta_puntos', 'ruta_segundos', 'ruta_calculada_en', 'recalculos', 'vence_en'])]
class PedidoSeguimiento extends Model
{
    public const TRAMO_RECOGIDA = 'RECOGIDA';

    public const TRAMO_ENTREGA = 'ENTREGA';

    public const TRAMO_REGRESO = 'REGRESO';

    protected $table = 'pedido_seguimientos';

    protected $primaryKey = 'id_seguimiento';

    protected function casts(): array
    {
        return [
            'ruta_puntos' => 'array',
            'ruta_segundos' => 'integer',
            'ruta_calculada_en' => 'datetime',
            'recalculos' => 'integer',
            'vence_en' => 'datetime',
        ];
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'id_pedido', 'id_pedido');
    }

    /** D-04: vence 30 minutos después de que el pedido termina. */
    public function vencido(): bool
    {
        return $this->vence_en !== null && $this->vence_en->isPast();
    }
}
