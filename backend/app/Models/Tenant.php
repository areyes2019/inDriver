<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\CodigoRegistro;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase;

    protected $primaryKey = 'id_tenant';

    /**
     * Toda flotilla nace con su código de registro (spec tenant/037, RN-01), venga del Admin
     * central, de un seeder o de una prueba.
     */
    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant) {
            if (blank($tenant->codigo_registro)) {
                $tenant->codigo_registro = CodigoRegistro::generarUnico((string) $tenant->nombre_comercial);
            }
        });
    }

    /** spec 051: una flotilla de prueba tiene tope de repartidores (RN-15). */
    public function esPrueba(): bool
    {
        return $this->tipo === 'Prueba';
    }

    public function getTenantKeyName(): string
    {
        return 'id_tenant';
    }

    /**
     * Todas las columnas reales de la tabla (spec db/01) deben listarse aquí:
     * VirtualColumn redirige a la columna `data` (json) cualquier atributo que no aparezca en esta lista.
     */
    public static function getCustomColumns(): array
    {
        return [
            'id_tenant',
            'nombre_comercial',
            'slug',
            'codigo_registro',
            'razon_social',
            'rfc',
            'telefono',
            'email',
            'calle',
            'numero_int',
            'numero_ext',
            'colonia',
            'cp',
            'ciudad',
            'estado_direccion',
            'pais',
            'estado',
            'modo_estado',
            // spec 051, §11.1.
            'tipo',
            'origen_registro',
            'utm_campaign',
            'prueba_repartidores_hoy',
            'prueba_numero_exclusivo',
            'prueba_quien_despacha',
            'fecha_inicio',
            'fecha_vencimiento',
            'database_nombre',
            'database_host',
            'database_puerto',
            'database_usuario',
            'database_password',
            'created_at',
            'updated_at',
        ];
    }
}
