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
    'modo', 'nombre_contacto', 'ficha_ofrecida',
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

    /** spec tenant/049, D-02 y D-05: un envío de verdad, el de siempre. */
    public const REAL = 'REAL';

    /** spec tenant/049, D-02: un envío de prueba; confirmarlo no tiene ningún efecto real (RN-31). */
    public const SIMULACION = 'SIMULACION';

    /** spec tenant/049, D-05: solo dos direcciones y el precio; no crea nada. */
    public const COTIZACION = 'COTIZACION';

    /** spec tenant/049, RN-42: el envío de prueba y la cotización duran 7 días sin mensajes. */
    public const DIAS_DE_VIDA_COMERCIAL = 7;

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
            'ficha_ofrecida' => 'boolean',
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

    /** spec tenant/049: el modo de una hoja vieja, sin la columna llena, es el de siempre. */
    public function modoDeHoja(): string
    {
        return $this->modo ?? self::REAL;
    }

    /** spec tenant/049, RN-32: solo una hoja real puede crear un pedido. */
    public function esReal(): bool
    {
        return $this->modoDeHoja() === self::REAL;
    }

    public function esPrueba(): bool
    {
        return $this->modoDeHoja() === self::SIMULACION;
    }

    public function esCotizacion(): bool
    {
        return $this->modoDeHoja() === self::COTIZACION;
    }

    /** spec tenant/049: un envío de prueba o una cotización. */
    public function esComercial(): bool
    {
        return ! $this->esReal();
    }

    /** RN-45 y spec tenant/049, RN-42: en cuántas horas sin mensajes se descarta. */
    public function horasDeVida(): int
    {
        return $this->esComercial() ? self::DIAS_DE_VIDA_COMERCIAL * 24 : self::HORAS_DE_VIDA;
    }

    public function tieneRecogida(): bool
    {
        return $this->recogida_lat !== null && $this->recogida_lng !== null;
    }
}
