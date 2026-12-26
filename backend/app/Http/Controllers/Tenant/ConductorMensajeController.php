<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorMensaje;
use App\Services\ConductorMensajeService;
use App\Support\ColorConductor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La tarjeta del repartidor en el mapa del Panel (spec tenant/047 v1.10, RN-MD-20 a RN-MD-27): la
 * conversación general de hoy, escribirle y quitar el 📝 de su globo. Desde la v1.11, también la lista
 * del botón 💬 de la barra (RN-MD-40 a RN-MD-47).
 */
class ConductorMensajeController extends Controller
{
    /**
     * spec 047 v1.11, RN-MD-40 a RN-MD-42: el botón 💬 de la barra. Los repartidores con mensajes de hoy
     * (conectados o no), con su último mensaje y cuántas respuestas suyas nadie ha abierto. El más
     * reciente primero.
     */
    public function conversaciones(): JsonResponse
    {
        $conductores = Conductor::query()
            ->deUsuariosAutorizados()
            ->with(['usuario', 'estadoActual'])
            ->whereHas('mensajes', fn ($q) => $q->deHoy())
            ->withCount(['mensajes as sin_leer' => fn ($q) => $q->deHoy()->sinLeerEnPanel()])
            ->get()
            ->keyBy('id_conductor');

        $ultimos = ConductorMensaje::query()
            ->with('pedido')
            ->whereIn('id_mensaje', ConductorMensaje::query()
                ->selectRaw('MAX(id_mensaje)')
                ->whereIn('id_conductor', $conductores->keys())
                ->deHoy()
                ->groupBy('id_conductor'))
            ->orderByDesc('id_mensaje')
            ->get();

        return response()->json([
            'data' => $ultimos->map(function (ConductorMensaje $ultimo) use ($conductores) {
                /** @var Conductor $conductor */
                $conductor = $conductores[$ultimo->id_conductor];

                return [
                    'id_conductor' => $conductor->id_conductor,
                    'nombre' => trim("{$conductor->usuario->nombre} {$conductor->usuario->apellido_paterno}"),
                    'color' => ColorConductor::para($conductor->id_conductor),
                    'conectado' => $conductor->estadoActual?->estado === 'ONLINE',
                    'sin_leer' => (int) $conductor->sin_leer,
                    'ultimo' => $ultimo->paraApp(),
                ];
            })->values(),
        ]);
    }

    /** RN-MD-20 y D-60: los mensajes de hoy, en orden. */
    public function index(Conductor $conductor): JsonResponse
    {
        $mensajes = ConductorMensaje::query()
            ->with(['usuario', 'pedido'])
            ->where('id_conductor', $conductor->id_conductor)
            ->deHoy()
            ->orderBy('id_mensaje')
            ->get();

        return response()->json([
            'data' => $mensajes->map(fn (ConductorMensaje $mensaje) => $mensaje->paraPanel())->values(),
        ]);
    }

    /** RN-MD-22 a RN-MD-24; desde la v1.12 también a quien está desconectado (RN-MD-54). */
    public function store(Request $request, Conductor $conductor, ConductorMensajeService $mensajes): JsonResponse
    {
        $datos = $request->validate([
            'texto' => ['required', 'string', 'max:'.ConductorMensaje::MAX_TEXTO],
        ], [
            'texto.required' => 'Escribe el mensaje.',
            'texto.max' => 'El mensaje no puede pasar de '.ConductorMensaje::MAX_TEXTO.' caracteres.',
        ]);

        $mensaje = $mensajes->escribir($conductor, $datos['texto'], $request->user('usuario')->id_usuario);

        return response()->json($mensaje->paraPanel(), 201);
    }

    /** RN-MD-25: al abrir la tarjeta, las respuestas del repartidor quedan leídas para toda la flotilla. */
    public function leidos(Conductor $conductor, ConductorMensajeService $mensajes): JsonResponse
    {
        $mensajes->marcarLeidos($conductor);

        return response()->json(['mensajes_sin_leer' => 0]);
    }
}
