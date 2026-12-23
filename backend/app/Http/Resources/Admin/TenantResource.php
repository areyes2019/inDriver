<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use App\Models\Tenant;
use App\Support\SaldoViajesTenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Tenant
 */
class TenantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id_tenant' => $this->id_tenant,
            'nombre_comercial' => $this->nombre_comercial,
            'slug' => $this->slug,
            'codigo_registro' => $this->codigo_registro,
            'razon_social' => $this->razon_social,
            'rfc' => $this->rfc,
            'telefono' => $this->telefono,
            'email' => $this->email,
            'estado' => $this->estado,
            'modo_estado' => $this->modo_estado,
            // spec 051, §8.6.
            'tipo' => $this->tipo ?? 'Cliente',
            'origen_registro' => $this->origen_registro,
            'utm_campaign' => $this->utm_campaign,
            'prueba_repartidores_hoy' => $this->prueba_repartidores_hoy,
            'prueba_numero_exclusivo' => $this->prueba_numero_exclusivo,
            'prueba_quien_despacha' => $this->prueba_quien_despacha,
            'creditos_restantes' => $this->creditosRestantes(),
            'created_at' => $this->created_at,
        ];
    }

    /**
     * Solo para las pruebas, que son pocas: abrir la base de cada flotilla de la página cuesta. Si
     * falla, la lista sale igual, sin el número.
     */
    private function creditosRestantes(): ?int
    {
        if ($this->tipo !== 'Prueba' || tenancy()->initialized) {
            return null;
        }

        try {
            tenancy()->initialize($this->resource);

            return SaldoViajesTenant::actualONull();
        } catch (\Throwable) {
            return null;
        } finally {
            tenancy()->end();
        }
    }
}
