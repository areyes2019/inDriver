<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Conductor;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\Pedido;
use App\Services\NavegacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Autorización de cada ruta del mapa integrado (spec tenant/041, §11.4). */
class NavegacionController extends Controller
{
    public function __construct(private readonly NavegacionService $navegacion) {}

    public function solicitar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'id' => ['required', 'uuid'],
            'id_pedido' => ['required', 'integer'],
            'tramo' => ['required', Rule::in(array_keys(NavegacionService::ESTADO_POR_TRAMO))],
            'motivo' => ['required', Rule::in(NavegacionService::MOTIVOS)],
        ]);

        $conductor = $this->conductorActual($request);
        $pedido = Pedido::query()->findOrFail($datos['id_pedido']);
        if ($pedido->id_conductor !== $conductor->id_conductor) {
            abort(403, 'Este pedido no te pertenece.');
        }

        return response()->json(
            $this->navegacion->autorizar($conductor, $pedido, $datos, self::versionApp($request)),
        );
    }

    public function resultado(Request $request, string $solicitud): JsonResponse
    {
        $datos = $request->validate([
            'estado_ruta' => ['required', 'string', 'max:40'],
            'error' => ['nullable', 'string', 'max:255'],
        ]);

        $registro = $this->navegacion->registrarResultado(
            $this->conductorActual($request),
            $solicitud,
            $datos['estado_ruta'],
            $datos['error'] ?? null,
        );

        return response()->json([
            'id' => $registro->id,
            'estado_ruta' => $registro->estado_ruta,
            'facturable_estimado' => $registro->facturable_estimado,
        ]);
    }

    /** `versionCode` de la app, que manda desde la 1.4 (spec tenant/039, D8). */
    public static function versionApp(Request $request): int
    {
        return (int) $request->header('X-App-Version', '0');
    }

    private function conductorActual(Request $request): Conductor
    {
        return $request->user('conductor-token')->conductor;
    }
}
