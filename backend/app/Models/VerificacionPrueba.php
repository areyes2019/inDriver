<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * Una solicitud de código por WhatsApp del formulario "Quiero una prueba" (spec 051, §11.2).
 *
 * `datos` guarda los pasos 1-3 cifrados: nombre, apellidos, correo, celular, negocio, ciudad, las
 * respuestas del paso 2, el origen y la contraseña ya con hash.
 *
 * @property array{nombre: string, apellidos: string, email: string, telefono: string, negocio: string, ciudad: string, repartidores_hoy: string, numero_exclusivo: string, quien_despacha: string, password_hash: string, origen: string, utm_campaign: ?string} $datos
 */
#[Fillable([
    'uuid', 'telefono', 'email', 'datos', 'codigo_hash', 'intentos', 'envios', 'expira_en', 'enviado_en',
    'verificado_en', 'slug_reservado', 'codigo_flotilla_reservado', 'id_tenant', 'entrada_hash',
    'entrada_usada_en', 'ip',
])]
#[Hidden(['datos', 'codigo_hash', 'entrada_hash'])]
class VerificacionPrueba extends Model
{
    use CentralConnection;

    protected $table = 'verificaciones_prueba';

    protected $primaryKey = 'id_verificacion';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'datos' => 'encrypted:array',
            'intentos' => 'integer',
            'envios' => 'integer',
            'expira_en' => 'datetime',
            'enviado_en' => 'datetime',
            'verificado_en' => 'datetime',
            'entrada_usada_en' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'id_tenant', 'id_tenant');
    }
}
