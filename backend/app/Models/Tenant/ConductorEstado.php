<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['id_conductor', 'estado', 'ultima_conexion', 'ultima_desconexion', 'ultima_latitud', 'ultima_longitud', 'ultima_actualizacion', 'ultima_posicion_en', 'rechazos_consecutivos', 'motivo_desconexion'])]
class ConductorEstado extends Model
{
    /** Motivos de `motivo_desconexion` (spec tenant/019, RN-10; spec tenant/041, D-48). */
    public const MOTIVO_MANUAL = 'MANUAL';

    public const MOTIVO_INACTIVIDAD = 'INACTIVIDAD';

    public const MOTIVO_CIERRE_SESION = 'CIERRE_SESION';

    protected $table = 'conductor_estado';

    protected function casts(): array
    {
        return [
            'ultima_conexion' => 'datetime',
            'ultima_desconexion' => 'datetime',
            'ultima_latitud' => 'decimal:7',
            'ultima_longitud' => 'decimal:7',
            'ultima_actualizacion' => 'datetime',
            'ultima_posicion_en' => 'datetime',
        ];
    }

    public function conductor(): BelongsTo
    {
        return $this->belongsTo(Conductor::class, 'id_conductor', 'id_conductor');
    }
}
