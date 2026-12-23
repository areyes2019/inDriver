<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Conductor;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorMensaje;
use App\Services\ConductorMensajeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La conversación general con despacho en la app (spec tenant/020, versión 2026-12-23, RN-MD-30 a
 * RN-MD-36). Solo la del repartidor de la sesión.
 */
class MensajeController extends Controller
{
    /** RN-MD-33: los mensajes de hoy y las respuestas de un toque. */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->conversacion($this->conductorActual($request)));
    }

    /** RN-MD-34: contesta a despacho; el servidor devuelve la conversación ya con la respuesta. */
    public function store(Request $request, ConductorMensajeService $mensajes): JsonResponse
    {
        $datos = $request->validate([
            'texto' => ['required', 'string', 'max:'.ConductorMensaje::MAX_TEXTO_REPARTIDOR],
        ], [
            'texto.required' => 'Escribe la respuesta.',
            'texto.max' => 'La respuesta no puede pasar de '.ConductorMensaje::MAX_TEXTO_REPARTIDOR.' caracteres.',
        ]);

        $conductor = $this->conductorActual($request);
        $mensajes->responder($conductor, $datos['texto']);

        return response()->json($this->conversacion($conductor), 201);
    }

    /** RN-MD-35: lo vio en pantalla. */
    public function vistos(Request $request, ConductorMensajeService $mensajes): JsonResponse
    {
        $datos = $request->validate(['hasta_id' => ['required', 'integer', 'min:1']]);

        $mensajes->marcarVistos($this->conductorActual($request), (int) $datos['hasta_id']);

        return response()->json(status: 204);
    }

    /**
     * @return array{mensajes: mixed, respuestas_rapidas: list<string>}
     */
    private function conversacion(Conductor $conductor): array
    {
        return [
            'mensajes' => ConductorMensaje::query()
                ->where('id_conductor', $conductor->id_conductor)
                ->deHoy()
                ->orderBy('id_mensaje')
                ->get()
                ->map(fn (ConductorMensaje $mensaje) => $mensaje->paraApp())
                ->values(),
            'respuestas_rapidas' => ConductorMensaje::RESPUESTAS_RAPIDAS,
        ];
    }

    private function conductorActual(Request $request): Conductor
    {
        return $request->user('conductor-token')->conductor;
    }
}
