<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorMensaje;
use App\Services\ConductorMensajeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La tarjeta del repartidor en el mapa del Panel (spec tenant/047 v1.10, RN-MD-20 a RN-MD-27): la
 * conversación general de hoy, escribirle y quitar el 📝 de su globo.
 */
class ConductorMensajeController extends Controller
{
    /** RN-MD-20 y D-60: los mensajes de hoy, en orden. */
    public function index(Conductor $conductor): JsonResponse
    {
        $mensajes = ConductorMensaje::query()
            ->with('usuario')
            ->where('id_conductor', $conductor->id_conductor)
            ->deHoy()
            ->orderBy('id_mensaje')
            ->get();

        return response()->json([
            'data' => $mensajes->map(fn (ConductorMensaje $mensaje) => $mensaje->paraPanel())->values(),
        ]);
    }

    /** RN-MD-22 a RN-MD-24. */
    public function store(Request $request, Conductor $conductor, ConductorMensajeService $mensajes): JsonResponse
    {
        $datos = $request->validate([
            'texto' => ['required', 'string', 'max:'.ConductorMensaje::MAX_TEXTO],
        ], [
            'texto.required' => 'Escribe el mensaje.',
            'texto.max' => 'El mensaje no puede pasar de '.ConductorMensaje::MAX_TEXTO.' caracteres.',
        ]);

        $conductor->loadMissing('estadoActual');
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
