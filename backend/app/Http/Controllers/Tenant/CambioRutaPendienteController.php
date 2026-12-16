<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\CambioRutaPendiente;
use App\Services\ModificacionRuta\ModificacionRutaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pendientes por cambios de ruta (spec tenant/046, §6.6): cobros de acuerdos con clientes y ajustes a
 * favor de repartidores. Solo registran y marcan; no mueven dinero.
 */
class CambioRutaPendienteController extends Controller
{
    public function __construct(private readonly ModificacionRutaService $modificaciones) {}

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'tipo' => ['nullable', Rule::in([CambioRutaPendiente::COBRO_CLIENTE, CambioRutaPendiente::AJUSTE_REPARTIDOR])],
            'estado' => ['nullable', Rule::in([CambioRutaPendiente::PENDIENTE, CambioRutaPendiente::RESUELTO])],
        ]);

        $pendientes = CambioRutaPendiente::query()
            ->with(['pedido:id_pedido,numero_pedido', 'conductor.usuario'])
            ->when($filtros['tipo'] ?? null, fn ($q, $tipo) => $q->where('tipo', $tipo))
            ->when($filtros['estado'] ?? null, fn ($q, $estado) => $q->where('estado', $estado))
            // RN-32: los pendientes primero.
            ->orderByRaw('CASE WHEN estado = ? THEN 0 ELSE 1 END', [CambioRutaPendiente::PENDIENTE])
            ->orderByDesc('id_pendiente')
            ->limit(500)
            ->get();

        return response()->json([
            'pendientes' => $pendientes->map(fn (CambioRutaPendiente $p) => $this->datos($p)),
            'por_resolver' => CambioRutaPendiente::where('estado', CambioRutaPendiente::PENDIENTE)->count(),
        ]);
    }

    public function resolver(Request $request, CambioRutaPendiente $pendiente): JsonResponse
    {
        $datos = $request->validate(['observaciones' => ['nullable', 'string', 'max:255']]);

        $resuelto = $this->modificaciones->resolverPendiente($pendiente, $request->user('usuario'), $datos['observaciones'] ?? null);

        return response()->json($this->datos($resuelto->load(['pedido:id_pedido,numero_pedido', 'conductor.usuario'])));
    }

    /**
     * @return array<string, mixed>
     */
    public static function datos(CambioRutaPendiente $pendiente): array
    {
        return [
            'id_pendiente' => $pendiente->id_pendiente,
            'tipo' => $pendiente->tipo,
            'id_pedido' => $pendiente->id_pedido,
            'numero_pedido' => $pendiente->pedido?->numero_pedido,
            'id_conductor' => $pendiente->id_conductor,
            'conductor_nombre' => $pendiente->conductor?->usuario?->nombre,
            'telefono_cliente' => $pendiente->telefono_cliente,
            'nombre_cliente' => $pendiente->nombre_cliente,
            'importe' => $pendiente->importe,
            'tarifa_anterior' => $pendiente->tarifa_anterior,
            'tarifa_nueva' => $pendiente->tarifa_nueva,
            'paga' => $pendiente->paga,
            'recibe' => $pendiente->recibe,
            'motivo' => $pendiente->motivo,
            'estado' => $pendiente->estado,
            'resuelto_en' => $pendiente->resuelto_en?->toIso8601String(),
            'observaciones' => $pendiente->observaciones,
            'created_at' => $pendiente->created_at?->toIso8601String(),
        ];
    }
}
