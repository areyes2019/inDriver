<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Events\Tenant\ModificacionRutaActualizada;
use App\Http\Controllers\Controller;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoModificacion;
use App\Services\ModificacionRuta\ModificacionRutaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Modificar la ruta de un envío desde el Panel (spec tenant/046, §7.1 y §11). Calcular no guarda nada;
 * solicitar crea la solicitud y le escribe al cliente. El envío solo cambia cuando el cliente autoriza.
 */
class ModificacionRutaController extends Controller
{
    public function __construct(private readonly ModificacionRutaService $modificaciones) {}

    /** El historial del envío y si el botón está disponible (RN-62). */
    public function index(Pedido $pedido): JsonResponse
    {
        return response()->json([
            'disponibilidad' => $this->modificaciones->disponibilidad($pedido),
            'telefono_solicitante' => $this->modificaciones->telefonoSolicitante($pedido),
            'telefono_receptor' => $this->modificaciones->telefonoReceptor($pedido),
            'modificaciones' => $pedido->modificaciones()->with(['usuario', 'usuarioAcuerdo'])->get()->map(fn (PedidoModificacion $m) => $this->datos($m)),
        ]);
    }

    public function calcular(Request $request, Pedido $pedido): JsonResponse
    {
        return response()->json($this->modificaciones->calcular($pedido, $this->validarPuntos($request)));
    }

    public function store(Request $request, Pedido $pedido): JsonResponse
    {
        $datos = [
            ...$this->validarPuntos($request),
            ...$request->validate([
                'motivo' => ['required', 'string', 'min:5', 'max:200'],
                'telefono_solicitante' => ['nullable', 'string', 'max:20'],
            ], [
                'motivo.required' => 'Escribe el motivo del cambio.',
                'motivo.min' => 'El motivo debe tener al menos 5 caracteres.',
            ]),
        ];

        $solicitud = $this->modificaciones->solicitar($pedido, $datos, $request->user('usuario'));

        return response()->json($this->datos($solicitud->fresh(['pedido', 'usuario'])), 201);
    }

    public function confirmarAcuerdo(Request $request, string $uuid): JsonResponse
    {
        $datos = $request->validate(['observaciones' => ['nullable', 'string', 'max:255']]);
        $solicitud = PedidoModificacion::where('uuid', $uuid)->firstOrFail();

        $confirmada = $this->modificaciones->confirmarAcuerdo($solicitud, $request->user('usuario'), $datos['observaciones'] ?? null);

        return response()->json($this->datos($confirmada->load(['pedido', 'usuario', 'usuarioAcuerdo'])));
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $solicitud = PedidoModificacion::where('uuid', $uuid)->firstOrFail();
        $retirada = $this->modificaciones->retirar($solicitud, $request->user('usuario'));

        return response()->json($this->datos($retirada->load(['pedido', 'usuario'])));
    }

    /**
     * @return array<string, mixed>
     */
    private function validarPuntos(Request $request): array
    {
        $reglas = [];

        foreach (['recogida', 'entrega'] as $punto) {
            $reglas[$punto] = ['nullable', 'array'];
            $reglas["{$punto}.direccion"] = ["required_with:{$punto}", 'string', 'max:255'];
            $reglas["{$punto}.lat"] = ["required_with:{$punto}", 'numeric', 'between:-90,90'];
            $reglas["{$punto}.lng"] = ["required_with:{$punto}", 'numeric', 'between:-180,180'];
        }

        $datos = $request->validate($reglas);

        return array_map(
            fn (?array $punto) => $punto === null ? null : ['direccion' => trim((string) $punto['direccion']), 'lat' => (float) $punto['lat'], 'lng' => (float) $punto['lng']],
            ['recogida' => $datos['recogida'] ?? null, 'entrega' => $datos['entrega'] ?? null],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function datos(PedidoModificacion $solicitud): array
    {
        return [
            ...ModificacionRutaActualizada::datosDe($solicitud),
            'id_pedido' => $solicitud->id_pedido,
            'motivo' => $solicitud->motivo,
            'flujo' => $solicitud->flujo,
            'cubre_adicional' => $solicitud->cubre_adicional,
            'recogida_anterior' => $solicitud->recogida_anterior,
            'recogida_nueva' => $solicitud->recogida_nueva,
            'entrega_anterior' => $solicitud->entrega_anterior,
            'entrega_nueva' => $solicitud->entrega_nueva,
            'trazo_propuesto' => $solicitud->trazo_propuesto,
            'distancia_vigente_km' => $solicitud->distancia_vigente_km,
            'distancia_nueva_km' => $solicitud->distancia_nueva_km,
            'importe_anterior' => $solicitud->importe_anterior,
            'telefono_cliente' => $solicitud->telefono_cliente,
            'telefono_receptor' => $solicitud->telefono_receptor,
            'usuario' => $solicitud->usuario?->nombre,
            'usuario_acuerdo' => $solicitud->usuarioAcuerdo?->nombre,
            'acuerdo_en' => $solicitud->acuerdo_en?->toIso8601String(),
            'observaciones_acuerdo' => $solicitud->observaciones_acuerdo,
            'aplicada_en' => $solicitud->aplicada_en?->toIso8601String(),
            'confirmada_en' => $solicitud->confirmada_en?->toIso8601String(),
            'cerrada_en' => $solicitud->cerrada_en?->toIso8601String(),
            'created_at' => $solicitud->created_at?->toIso8601String(),
        ];
    }
}
