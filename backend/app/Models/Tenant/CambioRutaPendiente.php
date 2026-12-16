<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un pendiente por cambio de ruta (spec tenant/046, §6.6 y §8.3): el cobro de un pago por acuerdo
 * al cliente o el ajuste a favor del repartidor. Solo registra la obligación y su liquidación
 * declarada; Moto Panda no mueve dinero.
 */
#[Fillable([
    'tipo', 'id_pedido', 'id_modificacion', 'id_conductor', 'telefono_cliente', 'nombre_cliente', 'importe',
    'tarifa_anterior', 'tarifa_nueva', 'paga', 'recibe', 'motivo', 'estado', 'id_usuario_resuelve',
    'resuelto_en', 'observaciones',
])]
class CambioRutaPendiente extends Model
{
    public const COBRO_CLIENTE = 'COBRO_CLIENTE';

    public const AJUSTE_REPARTIDOR = 'AJUSTE_REPARTIDOR';

    public const PENDIENTE = 'PENDIENTE';

    /** Se muestra como "Cobrado" en un cobro y como "Saldado" en un ajuste. */
    public const RESUELTO = 'RESUELTO';

    protected $table = 'cambio_ruta_pendientes';

    protected $primaryKey = 'id_pendiente';

    protected function casts(): array
    {
        return [
            'importe' => 'decimal:2',
            'tarifa_anterior' => 'decimal:2',
            'tarifa_nueva' => 'decimal:2',
            'resuelto_en' => 'datetime',
        ];
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'id_pedido', 'id_pedido');
    }

    public function modificacion(): BelongsTo
    {
        return $this->belongsTo(PedidoModificacion::class, 'id_modificacion', 'id_modificacion');
    }

    public function conductor(): BelongsTo
    {
        return $this->belongsTo(Conductor::class, 'id_conductor', 'id_conductor');
    }

    public function usuarioResuelve(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario_resuelve', 'id_usuario');
    }
}
