<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use App\Models\Scopes\OcultarEnviosDePrueba;
use App\Observers\PedidoObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'numero_pedido',
    'id_cliente',
    'nombre_solicitante',
    'telefono_solicitante',
    'descripcion_paquete',
    'direccion_recogida',
    'latitud_recogida',
    'longitud_recogida',
    'direccion_entrega',
    'latitud_entrega',
    'longitud_entrega',
    'fecha_servicio',
    'hora_desde',
    'hora_hasta',
    'lo_antes_posible',
    'modalidad_pago',
    'importe_envio',
    'tarifa_nocturna',
    'importe_cobro',
    'prepago_descontado',
    'comision_calculada',
    'id_despachador',
    'id_conductor',
    'id_vehiculo',
    'estado',
    'fecha_publicacion',
    'fecha_asignacion',
    'fecha_entrega',
    'fecha_cancelacion',
    'veces_ofertado',
    'distancia_recorrida_km',
    'resumen_ruta',
    'cancelado_por',
    'motivo_cancelacion',
    'notificado_conductor_en',
    'conteo_reubicaciones',
    'cargo_extra',
    'pago_extra',
    'tarifa_regreso',
    'sin_conductor_desde',
    'ultima_reoferta_automatica',
    'estado_cambiado_en',
    'aviso_atorado_en',
    'origen',
    'tipo_servicio',
    'contacto_recogida_nombre',
    'contacto_recogida_telefono',
    'referencias_recogida',
    'referencias_entrega',
    'version_ruta',
    'distancia_ruta_km',
    'km_consolidados',
    'punto_consolidado',
    'minutos_estimados',
    'nombre_contratante',
    'telefono_contratante',
    'adicional_receptor',
    'adicional_acuerdo',
])]
#[ScopedBy([OcultarEnviosDePrueba::class])]
#[ObservedBy([PedidoObserver::class])]
class Pedido extends Model
{
    /**
     * El modo TEST se eliminó: todo envío nace `live` (el default de la columna). `test` solo
     * marca envíos de prueba antiguos, que `OcultarEnviosDePrueba` deja fuera de toda consulta.
     */
    public const AMBIENTE_LIVE = 'live';

    public const AMBIENTE_TEST = 'test';

    /** Formas de pago (spec tenant/031 §4). Quien recibe paga el envío. */
    public const RECEPTOR_PAGA_ENVIO = 'RECEPTOR_PAGA_ENVIO';

    /** Quien entrega paga el envío. */
    public const REMITENTE_PAGA_ENVIO = 'REMITENTE_PAGA_ENVIO';

    /** Contra entrega: quien recibe paga el envío y un producto que el repartidor adelanta. */
    public const RECEPTOR_PAGA_ENVIO_PRODUCTOS = 'RECEPTOR_PAGA_ENVIO_PRODUCTOS';

    /**
     * spec tenant/048, D-03: quien entrega paga el envío y al que recibe se le cobra un producto. El
     * repartidor adelanta el producto menos el envío al recoger y cobra el producto al entregar.
     */
    public const REMITENTE_PAGA_ENVIO_PRODUCTOS = 'REMITENTE_PAGA_ENVIO_PRODUCTOS';

    protected $table = 'pedidos';

    protected $primaryKey = 'id_pedido';

    /**
     * Avisos de tiempo real que no pueden salir hasta que la fila esté escrita (spec tenant/027).
     *
     * `PedidoEstadoService::transicionar()` no guarda —el llamador decide cuándo— y las cargas de
     * esos eventos se arman releyendo el pedido de la base (`DatosDeEventoPanel`), así que
     * dispararlos ahí mismo mandaba el estado **anterior**: el Panel recibía `pedido.tomado` con
     * `id_conductor` nulo y `seguimiento` nulo, y por eso no dibujaba la línea del tramo H1.
     *
     * Los llena `PedidoEstadoService` y los vacía `PedidoObserver::saved()`. Si el llamador nunca
     * guarda —una transición que aborta— no se manda nada, que es justo lo correcto.
     *
     * @var array<int, \Closure>
     */
    public array $avisosDiferidos = [];

    protected function casts(): array
    {
        return [
            'fecha_servicio' => 'date',
            'latitud_recogida' => 'decimal:7',
            'longitud_recogida' => 'decimal:7',
            'latitud_entrega' => 'decimal:7',
            'longitud_entrega' => 'decimal:7',
            'lo_antes_posible' => 'boolean',
            'importe_envio' => 'decimal:2',
            'tarifa_nocturna' => 'boolean',
            'importe_cobro' => 'decimal:2',
            'prepago_descontado' => 'boolean',
            'comision_calculada' => 'decimal:2',
            'fecha_publicacion' => 'datetime',
            'fecha_asignacion' => 'datetime',
            'fecha_entrega' => 'datetime',
            'fecha_cancelacion' => 'datetime',
            'distancia_recorrida_km' => 'decimal:2',
            'resumen_ruta' => 'array',
            'notificado_conductor_en' => 'datetime',
            'cargo_extra' => 'decimal:2',
            'pago_extra' => 'decimal:2',
            'tarifa_regreso' => 'decimal:2',
            'sin_conductor_desde' => 'datetime',
            'ultima_reoferta_automatica' => 'datetime',
            'estado_cambiado_en' => 'datetime',
            'aviso_atorado_en' => 'datetime',
            'version_ruta' => 'integer',
            'distancia_ruta_km' => 'decimal:2',
            'km_consolidados' => 'decimal:2',
            'punto_consolidado' => 'array',
            'adicional_receptor' => 'decimal:2',
            'adicional_acuerdo' => 'decimal:2',
        ];
    }

    /** spec tenant/048 §7: el envío lo paga quien entrega en la recogida, haya producto o no. */
    public function remitentePagaEnvio(): bool
    {
        return in_array($this->modalidad_pago, [self::REMITENTE_PAGA_ENVIO, self::REMITENTE_PAGA_ENVIO_PRODUCTOS], true);
    }

    /** Hay un producto que el repartidor adelanta y le cobra a quien recibe (spec 031 D9, spec 048 D-03). */
    public function cobraProducto(): bool
    {
        return in_array($this->modalidad_pago, [self::RECEPTOR_PAGA_ENVIO_PRODUCTOS, self::REMITENTE_PAGA_ENVIO_PRODUCTOS], true);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'id_cliente', 'id_cliente');
    }

    public function despachador(): BelongsTo
    {
        return $this->belongsTo(Despachador::class, 'id_despachador', 'id_despachador');
    }

    public function conductor(): BelongsTo
    {
        return $this->belongsTo(Conductor::class, 'id_conductor', 'id_conductor');
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function ofertas(): HasMany
    {
        return $this->hasMany(PedidoOferta::class, 'id_pedido', 'id_pedido');
    }

    /**
     * El viaje que este envío consumió del saldo del tenant, si lo consumió (spec tenant/015,
     * corrección "el saldo del tenant se consume por envío entregado"). Solo envíos LIVE entregados.
     */
    public function consumoViajeTenant(): HasOne
    {
        return $this->hasOne(ConsumoViajeTenant::class, 'id_pedido', 'id_pedido');
    }

    /** La comisión que este envío generó a su conductor, si el tenant estaba en Comisión (spec tenant/030). */
    public function comision(): HasOne
    {
        return $this->hasOne(ComisionConductor::class, 'id_pedido', 'id_pedido');
    }

    /**
     * El envío gratis del pedido, si lo tiene y no se liberó (spec tenant/044, §8).
     */
    public function promocionUso(): HasOne
    {
        return $this->hasOne(PromocionUso::class, 'id_pedido', 'id_pedido')
            ->whereIn('estado', PromocionUso::VIGENTES);
    }

    public function posiciones(): HasMany
    {
        return $this->hasMany(ConductorPosicion::class, 'id_pedido', 'id_pedido');
    }

    /** Bitácora de estados (spec tenant/039); de aquí salen las horas de los hitos (spec 047, RN-08). */
    public function estados(): HasMany
    {
        return $this->hasMany(PedidoEstado::class, 'id_pedido', 'id_pedido');
    }

    public function cambios(): HasMany
    {
        return $this->hasMany(PedidoCambio::class, 'id_pedido', 'id_pedido');
    }

    public function cotizaciones(): HasMany
    {
        return $this->hasMany(PedidoCotizacion::class, 'id_pedido', 'id_pedido');
    }

    /**
     * spec tenant/006, RN-IN-03: las notas que se agregan después de crear el envío, en orden. Desde la
     * spec 047 v1.12 (D-72) solo las del cliente: los mensajes viejos del chat del envío entre despacho
     * y el repartidor siguen guardados en `pedido_notas`, pero ninguna pantalla ni respuesta los enseña.
     */
    public function notas(): HasMany
    {
        return $this->hasMany(PedidoNota::class, 'id_pedido', 'id_pedido')
            ->where('origen', PedidoNota::CLIENTE)
            ->orderBy('id_nota');
    }

    /** Las solicitudes de cambio de ruta, de la más nueva a la más vieja (spec tenant/046). */
    public function modificaciones(): HasMany
    {
        return $this->hasMany(PedidoModificacion::class, 'id_pedido', 'id_pedido')->orderByDesc('id_modificacion');
    }

    /** La solicitud de cambio de ruta esperando respuesta, si hay (spec tenant/046, RN-05). */
    public function modificacionPendiente(): HasOne
    {
        return $this->hasOne(PedidoModificacion::class, 'id_pedido_pendiente', 'id_pedido');
    }
}
