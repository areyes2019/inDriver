<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LogCentral;
use App\Models\Tenant;
use App\Models\Tenant\ConfiguracionTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Interruptor de promociones por flotilla (spec tenant/044, D-07). Solo Moto Panda lo cambia:
 * es quien decide qué flotillas pueden crear promociones. Apagado por defecto.
 */
class PromocionesTenantController extends Controller
{
    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $data = $request->validate([
            'habilitado' => ['required', 'boolean'],
        ]);

        $habilitado = (bool) $data['habilitado'];

        tenancy()->initialize($tenant);

        try {
            ConfiguracionTenant::establecer(ConfiguracionTenant::PROMOCIONES, $habilitado ? 'Si' : 'No');
        } finally {
            tenancy()->end();
        }

        LogCentral::create([
            'id_tenant' => $tenant->id_tenant,
            'id_admin' => $request->user('admin')->id_admin,
            'tipo' => 'PROMOCIONES',
            'accion' => 'CAMBIO_ESTADO',
            'descripcion' => ($habilitado ? 'Habilitó' : 'Deshabilitó')." las promociones de {$tenant->nombre_comercial}",
        ]);

        return response()->json(['promociones_habilitadas' => $habilitado]);
    }
}
