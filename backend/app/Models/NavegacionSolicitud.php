<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/** Una pregunta "¿puedo pedir esta ruta?" de la app (spec tenant/041, §10.5 y §11.4). */
#[Fillable([
    'id', 'id_tenant', 'id_conductor', 'id_pedido', 'tramo', 'motivo', 'autorizada', 'motivo_rechazo',
    'estado_ruta', 'facturable_estimado', 'error', 'version_app', 'resuelta_en',
])]
class NavegacionSolicitud extends Model
{
    use CentralConnection;

    protected $table = 'navegacion_solicitudes';

    public $incrementing = false;

    protected $keyType = 'string';

    public const CREATED_AT = 'creada_en';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'autorizada' => 'boolean',
            'facturable_estimado' => 'boolean',
            'creada_en' => 'datetime',
            'resuelta_en' => 'datetime',
        ];
    }
}
