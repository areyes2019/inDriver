<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lo que un cliente quiere lograr, mientras el agente de logística lo atiende (spec tenant/050, §5.6,
 * E3-01). Los estados son el avance del objetivo, no pasos obligatorios de la plática. El de pedir un
 * envío apunta a la hoja (`id_solicitud`) y no copia sus datos.
 */
#[Fillable([
    'id_conversacion', 'id_cliente', 'id_solicitud', 'tipo', 'descripcion', 'prioridad', 'estado', 'folio',
    'datos_confirmados', 'faltantes', 'restricciones', 'acciones_pendientes', 'autorizaciones', 'resultado', 'puntos',
])]
class AgenteObjetivo extends Model
{
    public const TIPOS = ['pedir_envio', 'cotizar', 'consultar_envio', 'cambiar_destino', 'cancelar_envio', 'nota_a_envio', 'informacion', 'persona', 'otro'];

    public const PRIORIDADES = ['alta', 'normal', 'baja'];

    /** Mientras está en uno de estos, el agente lo ve en cada mensaje y lo retoma (E3-02). */
    public const ABIERTOS = ['nuevo', 'investigando', 'planificando', 'esperando_informacion', 'esperando_autorizacion', 'ejecutando', 'supervisando'];

    public const CERRADOS = ['resuelto', 'escalado', 'no_resoluble', 'descartado', 'vencido'];

    /**
     * E4-03: un envío que se quedó a medias porque su hoja venció. No se ve como abierto, pero se le
     * ofrece al cliente cuando vuelve a escribir, hasta 7 días después de su último movimiento.
     */
    public const EN_PAUSA = 'en_pausa';

    public const DIAS_PARA_RETOMAR = 7;

    /** E3-02: un objetivo abierto sin novedad en este tiempo se cierra solo. */
    public const HORAS_SIN_NOVEDAD = 24;

    /** Un cliente no tiene más de estos abiertos a la vez. */
    public const MAX_ABIERTOS = 6;

    protected $table = 'agente_objetivos';

    protected $primaryKey = 'id_objetivo';

    protected function casts(): array
    {
        return [
            'datos_confirmados' => 'array',
            'faltantes' => 'array',
            'restricciones' => 'array',
            'acciones_pendientes' => 'array',
            'autorizaciones' => 'array',
            'puntos' => 'array',
        ];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeAbiertos(Builder $query): void
    {
        $query->whereIn('estado', self::ABIERTOS);
    }

    public function abierto(): bool
    {
        return in_array($this->estado, self::ABIERTOS, true);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeCerrados(Builder $query): void
    {
        $query->whereIn('estado', self::CERRADOS);
    }

    public function hoja(): BelongsTo
    {
        return $this->belongsTo(WhatsappSolicitud::class, 'id_solicitud', 'id_solicitud');
    }
}
