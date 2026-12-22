<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\AgenteAviso;
use App\Services\Agente\Eventos\AvisosAgente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Los avisos del agente en el Panel (spec tenant/050, §5.8, E5-05): la lista con los abiertos primero
 * por prioridad, los del día ya cerrados, y marcarlos como atendidos. AdminCliente y Despachador.
 */
class AgenteAvisoController extends Controller
{
    private const ORDEN_PRIORIDAD = [AgenteAviso::ALTA => 0, AgenteAviso::MEDIA => 1, AgenteAviso::BAJA => 2];

    /** Los cerrados que se siguen mostrando. */
    public const HORAS_DE_CERRADOS = 24;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['id_pedido' => ['nullable', 'integer']]);

        $avisos = AgenteAviso::query()
            ->with('pedido:id_pedido,numero_pedido,estado')
            ->when(isset($data['id_pedido']), fn ($q) => $q->where('id_pedido', $data['id_pedido']))
            ->where(fn ($q) => $q->abiertos()->orWhere('cerrado_en', '>=', now()->subHours(self::HORAS_DE_CERRADOS)))
            ->latest('id_aviso')
            ->limit(200)
            ->get()
            ->sortBy(fn (AgenteAviso $a) => [$a->abierto() ? 0 : 1, self::ORDEN_PRIORIDAD[$a->prioridad] ?? 3, -$a->id_aviso])
            ->values();

        return response()->json([
            'abiertos' => AgenteAviso::abiertos()->count(),
            'avisos' => $avisos->map(fn (AgenteAviso $a) => $this->vista($a))->all(),
        ]);
    }

    public function atender(Request $request, AgenteAviso $aviso, AvisosAgente $avisos): JsonResponse
    {
        if (! $aviso->abierto()) {
            throw ValidationException::withMessages(['aviso' => 'Este aviso ya está cerrado.']);
        }

        $usuario = $request->user('usuario');
        $avisos->cerrar($aviso, AgenteAviso::ATENDIDO, 'Lo marcó como atendido '.trim("{$usuario->nombre} {$usuario->apellido_paterno}").'.', $usuario->id_usuario);

        return response()->json($this->vista($aviso->fresh('pedido')));
    }

    /** @return array<string, mixed> */
    private function vista(AgenteAviso $a): array
    {
        return [
            'id_aviso' => $a->id_aviso,
            'tipo' => $a->tipo,
            'titulo' => $a->titulo(),
            'prioridad' => $a->prioridad,
            'estado' => $a->estado,
            'abierto' => $a->abierto(),
            'id_pedido' => $a->id_pedido,
            'folio' => $a->pedido?->numero_pedido ?? ($a->contexto['folio'] ?? null),
            'estado_envio' => $a->pedido?->estado,
            'correlacion' => $a->correlacion,
            'detalle' => $a->contexto['detalle'] ?? null,
            'resumen' => $a->resumen,
            'opciones' => $a->opciones ?? [],
            'con_ia' => $a->con_ia,
            'revisiones' => $a->revisiones,
            'detectado_en' => $a->detectado_en?->toIso8601String(),
            'cerrado_en' => $a->cerrado_en?->toIso8601String(),
            'cierre' => $a->cierre,
        ];
    }
}
