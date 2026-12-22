<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use App\Support\HoraOperacion;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * La traza de un mensaje que atendió el agente de logística (spec tenant/050, §9.4 y T-10): qué
 * herramientas usó, qué resultó, los tokens y el costo. Sin el razonamiento interno del modelo. Solo
 * se agrega; se borra a los 90 días.
 */
#[Fillable([
    'id_conversacion', 'id_mensaje', 'origen', 'modelo', 'resultado', 'detalle', 'pasos',
    'tokens_entrada', 'tokens_cache', 'tokens_salida', 'costo_usd', 'ms',
])]
class AgenteEjecucion extends Model
{
    public const UPDATED_AT = null;

    /** El agente contestó. */
    public const RESPONDIO = 'respondio';

    /** Contestó el bot de siempre (T-08); `detalle` dice por qué. */
    public const RESPALDO = 'respaldo';

    protected $table = 'agente_ejecuciones';

    protected $primaryKey = 'id_ejecucion';

    protected function casts(): array
    {
        return [
            'pasos' => 'array',
            'costo_usd' => 'float',
        ];
    }

    /** Lo que lleva gastado la flotilla hoy, en el día de la flotilla (C-03), en dólares. */
    public static function gastoDeHoy(): float
    {
        return (float) static::query()->where('created_at', '>=', now(HoraOperacion::zona())->startOfDay()->utc())->sum('costo_usd');
    }
}
