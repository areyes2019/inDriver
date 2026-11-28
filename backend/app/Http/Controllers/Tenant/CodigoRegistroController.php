<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\Tenant\Auditoria;
use App\Support\CodigoRegistro;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * El código con el que los repartidores se registran en la flotilla (spec tenant/037, RN-03 y
 * RN-06). Solo AdminCliente.
 */
class CodigoRegistroController extends Controller
{
    public function show(): JsonResponse
    {
        // La liga de Google Play va con el código para armar el mensaje de WhatsApp (RN-06).
        return response()->json([
            'codigo' => tenant('codigo_registro'),
            'nombre_comercial' => tenant('nombre_comercial'),
            'play_store_url' => config('services.panda_express.play_store_url') ?: null,
        ]);
    }

    /**
     * El código anterior deja de servir en ese momento. Las sesiones y logins guardados en la app
     * no se ven afectados, porque la app guarda el slug y no el código (D12). El código actual
     * cuenta como ocupado, así que el nuevo siempre es distinto.
     */
    public function regenerar(Request $request): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = tenant();

        for ($intento = 0; ; $intento++) {
            try {
                $tenant->codigo_registro = CodigoRegistro::generarUnico($tenant->nombre_comercial);
                $tenant->save();
                break;
            } catch (UniqueConstraintViolationException $e) {
                // Otra flotilla tomó el mismo código entre la consulta y el guardado (RN-01).
                if ($intento >= 2) {
                    throw $e;
                }
            }
        }

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'tenants',
            'accion' => 'EDICION',
            'descripcion' => 'Se regeneró el código de registro',
        ]);

        return response()->json(['codigo' => $tenant->codigo_registro]);
    }
}
