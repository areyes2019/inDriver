<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * La hoja del pedido que se arma por WhatsApp (spec tenant/031, D18).
 */
#[Fillable([
    'id_conversacion', 'estado', 'paso', 'id_promocion', 'destinatario_nombre', 'destinatario_telefono', 'descripcion_paquete',
    'fecha_servicio', 'hora_desde', 'pide_hora',
    'entrega_texto', 'entrega_direccion', 'entrega_lat', 'entrega_lng',
    'recogida_texto', 'recogida_direccion', 'recogida_lat', 'recogida_lng', 'id_direccion_ofrecida',
    'quien_paga', 'cobro_producto', 'importe_producto', 'importe_envio', 'cotizado_en', 'tarifa_nocturna', 'km', 'cliente_telefono', 'id_pedido',
    'sentido', 'contacto_recogida_nombre', 'contacto_recogida_telefono', 'recogida_referencias', 'entrega_referencias',
    'indicaciones_preguntadas', 'opciones', 'quien_entrega', 'paso_al_cliente_dicho',
    'nombre_negocio', 'minutos_preparacion', 'lista_en',
])]
class WhatsappSolicitud extends Model
{
    public const ABIERTA = 'ABIERTA';

    public const CONFIRMANDO = 'CONFIRMANDO';

    public const CONFIRMADA = 'CONFIRMADA';

    public const CANCELADA = 'CANCELADA';

    public const DESCARTADA = 'DESCARTADA';

    /** spec tenant/031, RN-104: el cliente manda algo desde su lugar. */
    public const ENVIAR = 'ENVIAR';

    /** RN-104: el cliente quiere que le traigan algo; él es quien recibe. */
    public const RECIBIR = 'RECIBIR';

    /**
     * spec tenant/048, RN-03: un restaurante manda un pedido de comida a su cliente. El restaurante es
     * quien entrega en la recogida.
     */
    public const COMIDA = 'COMIDA';

    /** spec tenant/031 v1.11, RN-153: al enviar, el cliente le da el paquete al repartidor. */
    public const ENTREGA_CLIENTE = 'CLIENTE';

    /** RN-153: al enviar, el paquete lo entrega otra persona. */
    public const ENTREGA_OTRA = 'OTRA';

    /** RN-45. */
    public const HORAS_DE_VIDA = 2;

    protected $table = 'whatsapp_solicitudes';

    protected $primaryKey = 'id_solicitud';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entrega_lat' => 'float',
            'entrega_lng' => 'float',
            'recogida_lat' => 'float',
            'recogida_lng' => 'float',
            'importe_producto' => 'float',
            'importe_envio' => 'float',
            'cotizado_en' => 'datetime',
            'tarifa_nocturna' => 'boolean',
            'km' => 'float',
            'pide_hora' => 'boolean',
            'indicaciones_preguntadas' => 'boolean',
            'paso_al_cliente_dicho' => 'boolean',
            'opciones' => 'array',
            'minutos_preparacion' => 'integer',
            'lista_en' => 'datetime',
        ];
    }

    /** spec tenant/031, RN-68: con fecha y hora el pedido se crea programado. */
    public function programada(): bool
    {
        return $this->fecha_servicio !== null && $this->hora_desde !== null;
    }

    public function conversacion(): BelongsTo
    {
        return $this->belongsTo(WhatsappConversacion::class, 'id_conversacion', 'id_conversacion');
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'id_pedido', 'id_pedido');
    }

    public function tieneEntrega(): bool
    {
        return $this->entrega_lat !== null && $this->entrega_lng !== null;
    }

    public function recibe(): bool
    {
        return $this->sentido === self::RECIBIR;
    }

    /** spec tenant/048: la modalidad de comida. */
    public function esComida(): bool
    {
        return $this->sentido === self::COMIDA;
    }

    /** spec tenant/048, RN-17: ya se sabe cuándo estará lista la comida. */
    public function preparacionConocida(): bool
    {
        return $this->lista_en !== null;
    }

    /** RN-153: al enviar, quien le da el paquete al repartidor es otra persona. En comida es el restaurante. */
    public function entregaOtraPersona(): bool
    {
        return ! $this->recibe() && ! $this->esComida() && $this->quien_entrega === self::ENTREGA_OTRA;
    }

    public function tieneRecogida(): bool
    {
        return $this->recogida_lat !== null && $this->recogida_lng !== null;
    }
}
