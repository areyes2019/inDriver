<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Una promoción de envíos gratis con código (spec tenant/044). "Terminada" no se guarda: se
 * deduce por fecha o tope (RN-05).
 *
 * @property Carbon $fecha_inicio
 * @property Carbon $fecha_fin
 */
#[Fillable([
    'nombre',
    'codigo',
    'envios_por_cliente',
    'tope_envios',
    'fecha_inicio',
    'fecha_fin',
    'estado',
    'id_usuario',
])]
class Promocion extends Model
{
    public const ACTIVA = 'ACTIVA';

    public const PAUSADA = 'PAUSADA';

    protected $table = 'promociones';

    protected $primaryKey = 'id_promocion';

    protected function casts(): array
    {
        return [
            'envios_por_cliente' => 'integer',
            'tope_envios' => 'integer',
            'fecha_inicio' => 'date',
            'fecha_fin' => 'date',
        ];
    }

    public function usos(): HasMany
    {
        return $this->hasMany(PromocionUso::class, 'id_promocion', 'id_promocion');
    }

    public function clientes(): HasMany
    {
        return $this->hasMany(PromocionCliente::class, 'id_promocion', 'id_promocion');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(PromocionPago::class, 'id_promocion', 'id_promocion');
    }
}
