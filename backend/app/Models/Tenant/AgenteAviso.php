<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un aviso del agente de logística para el despachador (spec tenant/050, §5.8): una situación
 * operativa que detectó Laravel, lo que el agente investigó y propone, y su seguimiento hasta que
 * se resuelve o necesita una persona. Nunca cambia el envío ni le escribe a nadie (E5-01).
 *
 * @property int $id_aviso
 * @property string $tipo
 * @property string $estado
 * @property array<string, mixed>|null $contexto
 * @property list<string>|null $opciones
 */
#[Fillable([
    'tipo', 'llave', 'correlacion', 'id_pedido', 'id_conductor', 'prioridad', 'estado', 'contexto',
    'resumen', 'opciones', 'con_ia', 'revisiones', 'intentos', 'ultimo_error', 'detectado_en',
    'proxima_revision', 'cerrado_en', 'cierre', 'id_usuario_atendio',
])]
class AgenteAviso extends Model
{
    /** E5-03: los nueve eventos, con el (5) partido en desconectado y devuelto. */
    public const SIN_REPARTIDOR = 'sin_repartidor';

    public const RETRASO_RECOGIDA = 'retraso_recogida';

    public const RETRASO_ENTREGA = 'retraso_entrega';

    public const GPS_PERDIDO = 'gps_perdido';

    public const REPARTIDOR_DESCONECTADO = 'repartidor_desconectado';

    public const DEVUELTO_POR_REPARTIDOR = 'devuelto_por_repartidor';

    public const DESTINATARIO_AUSENTE = 'destinatario_ausente';

    public const AUTORIZACION_VENCIDA = 'autorizacion_vencida';

    public const PROGRAMADO_SIN_TOMAR = 'programado_sin_tomar';

    public const CERRADO_CON_PROBLEMA = 'cerrado_con_problema';

    /** E5-06: la prioridad de cada tipo. */
    public const PRIORIDADES = [
        self::SIN_REPARTIDOR => self::MEDIA,
        self::RETRASO_RECOGIDA => self::MEDIA,
        self::RETRASO_ENTREGA => self::ALTA,
        self::GPS_PERDIDO => self::ALTA,
        self::REPARTIDOR_DESCONECTADO => self::MEDIA,
        self::DEVUELTO_POR_REPARTIDOR => self::MEDIA,
        self::DESTINATARIO_AUSENTE => self::ALTA,
        self::AUTORIZACION_VENCIDA => self::MEDIA,
        self::PROGRAMADO_SIN_TOMAR => self::MEDIA,
        self::CERRADO_CON_PROBLEMA => self::BAJA,
    ];

    /** Cómo se ve cada tipo en el Panel. */
    public const TITULOS = [
        self::SIN_REPARTIDOR => 'Sin repartidor',
        self::RETRASO_RECOGIDA => 'Retraso en la recogida',
        self::RETRASO_ENTREGA => 'Retraso en la entrega',
        self::GPS_PERDIDO => 'Sin ubicación del repartidor',
        self::REPARTIDOR_DESCONECTADO => 'Repartidor desconectado',
        self::DEVUELTO_POR_REPARTIDOR => 'El repartidor devolvió el envío',
        self::DESTINATARIO_AUSENTE => 'Problema en la entrega',
        self::AUTORIZACION_VENCIDA => 'Autorización vencida',
        self::PROGRAMADO_SIN_TOMAR => 'Programado sin tomar',
        self::CERRADO_CON_PROBLEMA => 'Cerrado con problema',
    ];

    public const ALTA = 'alta';

    public const MEDIA = 'media';

    public const BAJA = 'baja';

    /** Detectado; falta que el agente lo investigue. */
    public const NUEVO = 'nuevo';

    /** El despachador ya tiene el aviso; se revisa cada cierto tiempo. */
    public const ABIERTO = 'abierto';

    /** Siguió igual tras las revisiones: ya no se revisa, le toca a una persona. */
    public const NECESITA_PERSONA = 'necesita_persona';

    /** Los datos muestran que se resolvió (el envío avanzó, se entregó, se canceló...). */
    public const RESUELTO = 'resuelto';

    /** Al ir a investigarlo ya no pasaba: no llegó a avisarse. */
    public const DESCARTADO = 'descartado';

    /** El despachador lo marcó como atendido. */
    public const ATENDIDO = 'atendido';

    /** Pasaron las horas de vida sin que nadie lo marcara ni se viera resuelto. */
    public const VENCIDO = 'vencido';

    /** Un aviso abierto se cierra solo pasado esto. */
    public const HORAS_DE_VIDA = 24;

    public const ABIERTOS = [self::NUEVO, self::ABIERTO, self::NECESITA_PERSONA];

    protected $table = 'agente_avisos';

    protected $primaryKey = 'id_aviso';

    protected function casts(): array
    {
        return [
            'contexto' => 'array',
            'opciones' => 'array',
            'con_ia' => 'boolean',
            'revisiones' => 'integer',
            'intentos' => 'integer',
            'detectado_en' => 'datetime',
            'proxima_revision' => 'datetime',
            'cerrado_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<Pedido, $this> */
    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'id_pedido', 'id_pedido');
    }

    /** @param  Builder<AgenteAviso>  $query */
    public function scopeAbiertos(Builder $query): void
    {
        $query->whereIn('estado', self::ABIERTOS);
    }

    public function abierto(): bool
    {
        return in_array($this->estado, self::ABIERTOS, true);
    }

    public function titulo(): string
    {
        return self::TITULOS[$this->tipo] ?? $this->tipo;
    }
}
