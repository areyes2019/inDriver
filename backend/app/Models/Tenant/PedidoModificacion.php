<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una solicitud de cambio de ruta (spec tenant/046, §7 y §8.1). Tiene su propia máquina de estados,
 * independiente de la del envío, y solo la mueve `ModificacionRutaService`. Nunca se borra (RN-62).
 */
#[Fillable([
    'uuid', 'id_pedido', 'id_pedido_pendiente', 'id_conductor', 'id_usuario', 'estado', 'paso', 'motivo',
    'motivo_cierre', 'rechazada_por', 'cambia_recogida', 'cambia_entrega', 'recogida_anterior',
    'recogida_nueva', 'entrega_anterior', 'entrega_nueva', 'posicion_conductor', 'trazo_propuesto',
    'distancia_vigente_km', 'km_consolidados_nuevos', 'distancia_pendiente_km', 'distancia_nueva_km',
    'importe_anterior', 'adicional', 'importe_nuevo', 'tarifas', 'minutos_estimados', 'modalidad_pago',
    'flujo', 'cubre_adicional', 'version_ruta', 'telefono_cliente', 'telefono_receptor', 'via_cliente',
    'via_receptor', 'wamid_cliente', 'wamid_receptor', 'wamid_respuesta_cliente', 'wamid_respuesta_receptor',
    'estado_mensaje_cliente', 'estado_mensaje_receptor', 'id_usuario_acuerdo', 'acuerdo_en',
    'observaciones_acuerdo', 'entregado_en', 'vence_en', 'respondida_en', 'receptor_respondio_en',
    'autorizada_en', 'aplicada_en', 'confirmada_en', 'cerrada_en',
])]
class PedidoModificacion extends Model
{
    public const PENDIENTE = 'pendiente';

    public const AUTORIZADA = 'autorizada';

    public const APLICADA = 'aplicada';

    public const RECHAZADA = 'rechazada';

    public const EXPIRADA = 'expirada';

    public const CANCELADA = 'cancelada';

    /** Pasos de una solicitud pendiente (§7.2). */
    public const PASO_CLIENTE = 'CLIENTE';

    public const PASO_RECEPTOR = 'RECEPTOR';

    public const PASO_ACUERDO = 'ACUERDO';

    /** RN-23 y RN-24. */
    public const FLUJO_SIMPLE = 'SIMPLE';

    public const FLUJO_OPCIONES = 'OPCIONES';

    /** Quién cubre el adicional. */
    public const CUBRE_PRECIO = 'PRECIO';

    public const CUBRE_RECEPTOR = 'RECEPTOR';

    public const CUBRE_ACUERDO = 'ACUERDO';

    /** Motivos de cierre de una solicitud cancelada (§7.2). */
    public const RETIRADA = 'RETIRADA';

    public const ENVIO_CANCELADO = 'ENVIO_CANCELADO';

    public const MENSAJE_FALLIDO = 'MENSAJE_FALLIDO';

    public const NO_APLICABLE = 'NO_APLICABLE';

    public const FINALES = [self::APLICADA, self::RECHAZADA, self::EXPIRADA, self::CANCELADA];

    protected $table = 'pedido_modificaciones';

    protected $primaryKey = 'id_modificacion';

    protected function casts(): array
    {
        return [
            'cambia_recogida' => 'boolean',
            'cambia_entrega' => 'boolean',
            'recogida_anterior' => 'array',
            'recogida_nueva' => 'array',
            'entrega_anterior' => 'array',
            'entrega_nueva' => 'array',
            'posicion_conductor' => 'array',
            'trazo_propuesto' => 'array',
            'tarifas' => 'array',
            'distancia_vigente_km' => 'decimal:2',
            'km_consolidados_nuevos' => 'decimal:2',
            'distancia_pendiente_km' => 'decimal:2',
            'distancia_nueva_km' => 'decimal:2',
            'importe_anterior' => 'decimal:2',
            'adicional' => 'decimal:2',
            'importe_nuevo' => 'decimal:2',
            'acuerdo_en' => 'datetime',
            'entregado_en' => 'datetime',
            'vence_en' => 'datetime',
            'respondida_en' => 'datetime',
            'receptor_respondio_en' => 'datetime',
            'autorizada_en' => 'datetime',
            'aplicada_en' => 'datetime',
            'confirmada_en' => 'datetime',
            'cerrada_en' => 'datetime',
        ];
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'id_pedido', 'id_pedido');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario', 'id_usuario');
    }

    public function usuarioAcuerdo(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario_acuerdo', 'id_usuario');
    }

    public function estaPendiente(): bool
    {
        return $this->estado === self::PENDIENTE;
    }

    /** La hora del servidor manda (RN-45). */
    public function vencida(): bool
    {
        return $this->vence_en->lte(now());
    }
}
