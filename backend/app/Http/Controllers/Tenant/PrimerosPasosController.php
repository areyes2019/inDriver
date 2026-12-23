<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoEstado;
use App\Models\Tenant\Usuario;
use Illuminate\Http\JsonResponse;

/**
 * La lista de primeros pasos de una flotilla de prueba (spec 051, T-05 y §8.4). Cada paso se
 * palomea solo con lo que ya pasó en la flotilla.
 */
class PrimerosPasosController extends Controller
{
    public function show(): JsonResponse
    {
        if (tenant('tipo') !== 'Prueba') {
            return response()->json(['visible' => false, 'pasos' => []]);
        }

        $pasos = [
            'repartidor' => Usuario::where('rol', 'Conductor')->whereIn('estado', ['Activo', 'Suspendido', 'Pendiente'])->exists(),
            'envio' => Pedido::query()->exists(),
            'seguimiento' => PedidoEstado::where('estado_nuevo', 'EN_CAMINO')->exists(),
        ];

        return response()->json([
            'visible' => in_array(false, $pasos, true),
            'pasos' => $pasos,
        ]);
    }
}
