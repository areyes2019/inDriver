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
 * El chat único con despacho en la app (spec tenant/020, versiones 2026-12-23 y 2026-12-26; spec 047
 * v1.12). Solo el del repartidor de la sesión.
 */
class MensajeController extends Controller
{
    public function __construct(private readonly ConductorMensajeService $mensajes) {}

    /** RN-MD-33 y RN-MD-61: los mensajes de hoy y las respuestas de un toque según el viaje. */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->conversacion($this->conductorActual($request)));
    }

    /**
     * D-69: escribe primero o contesta, en todo momento. El servidor devuelve la conversación ya con
     * el mensaje; 429 al pasar el freno (RN-MD-57).
     */
    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'texto' => ['required', 'string', 'max:'.ConductorMensaje::MAX_TEXTO_REPARTIDOR],
        ], [
            'texto.required' => 'Escribe la respuesta.',
            'texto.max' => 'La respuesta no puede pasar de '.ConductorMensaje::MAX_TEXTO_REPARTIDOR.' caracteres.',
        ]);

        $conductor = $this->conductorActual($request);
        $this->mensajes->escribirDelRepartidor($conductor, $datos['texto']);

        return response()->json($this->conversacion($conductor), 201);
    }

    /** RN-MD-35: lo vio en pantalla. */
    public function vistos(Request $request): JsonResponse
    {
        $datos = $request->validate(['hasta_id' => ['required', 'integer', 'min:1']]);

        $this->mensajes->marcarVistos($this->conductorActual($request), (int) $datos['hasta_id']);

        return response()->json(status: 204);
    }

    /**
     * @return array{mensajes: mixed, respuestas_rapidas: list<string>}
     */
    private function conversacion(Conductor $conductor): array
    {
        return [
            'mensajes' => ConductorMensaje::query()
                ->with('pedido')
                ->where('id_conductor', $conductor->id_conductor)
                ->deHoy()
                ->orderBy('id_mensaje')
                ->get()
                ->map(fn (ConductorMensaje $mensaje) => $mensaje->paraApp())
                ->values(),
            'respuestas_rapidas' => $this->mensajes->viajeActivo($conductor) !== null
                ? ConductorMensaje::RESPUESTAS_RAPIDAS_CON_VIAJE
                : ConductorMensaje::RESPUESTAS_RAPIDAS,
        ];
    }

    private function conductorActual(Request $request): Conductor
    {
        return $request->user('conductor-token')->conductor;
    }
}
