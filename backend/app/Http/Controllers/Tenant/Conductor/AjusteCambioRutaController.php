<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Conductor;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Tenant\CambioRutaPendienteController;
use App\Models\Tenant\CambioRutaPendiente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Mis ajustes" de la app (spec tenant/046, RN-34): lo que la flotilla le debe al repartidor por cambios
 * de ruta con pago por acuerdo. Solo consulta.
 */
class AjusteCambioRutaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $conductor = $request->user('conductor-token')->conductor;

        $ajustes = CambioRutaPendiente::query()
            ->with('pedido:id_pedido,numero_pedido')
            ->where('tipo', CambioRutaPendiente::AJUSTE_REPARTIDOR)
            ->where('id_conductor', $conductor->id_conductor)
            ->orderByRaw('CASE WHEN estado = ? THEN 0 ELSE 1 END', [CambioRutaPendiente::PENDIENTE])
            ->orderByDesc('id_pendiente')
            ->limit(100)
            ->get();

        return response()->json([
            'ajustes' => $ajustes->map(fn (CambioRutaPendiente $a) => CambioRutaPendienteController::datos($a)),
            'total_pendiente' => round((float) $ajustes->where('estado', CambioRutaPendiente::PENDIENTE)->sum('importe'), 2),
        ]);
    }
}
