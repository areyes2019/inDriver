<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Auditoria;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Promocion;
use App\Models\Tenant\PromocionCliente;
use App\Models\Tenant\PromocionPago;
use App\Models\Tenant\PromocionUso;
use App\Services\Promociones\PagoPromocionService;
use App\Services\Promociones\PromocionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Promociones de envío gratis desde el Panel, solo AdminCliente (spec tenant/044, §6.2 y §9). Los
 * números salen de `PromocionService`; Vue solo los pinta.
 */
class PromocionController extends Controller
{
    public function __construct(
        private readonly PromocionService $promociones,
        private readonly PagoPromocionService $pagos,
    ) {}

    public function index(): JsonResponse
    {
        $this->exigirHabilitada();

        $lista = Promocion::query()
            ->orderByDesc('id_promocion')
            ->get()
            ->map(fn (Promocion $promocion) => $this->resumenDe($promocion));

        return response()->json(['data' => $lista]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->exigirHabilitada();

        $data = $this->validar($request, null);

        $promocion = Promocion::create([
            ...$data,
            'estado' => Promocion::ACTIVA,
            'id_usuario' => $request->user('usuario')?->id_usuario,
        ]);

        $this->auditar($request, 'ALTA', "Alta de la promoción {$promocion->codigo}");

        return response()->json(['data' => $this->resumenDe($promocion)], 201);
    }

    public function show(Promocion $promocion): JsonResponse
    {
        $this->exigirHabilitada();

        $reporte = $this->promociones->reporte($promocion);
        $nombres = $this->nombresDeConductores(array_column($reporte['conductores'], 'id_conductor'));

        $reporte['conductores'] = array_map(
            fn (array $fila) => [...$fila, 'nombre' => $nombres[$fila['id_conductor']] ?? 'Repartidor'],
            $reporte['conductores'],
        );

        $clientes = PromocionCliente::where('id_promocion', $promocion->id_promocion)
            ->with('cliente')
            ->orderByDesc('activada_en')
            ->get()
            ->map(fn (PromocionCliente $activacion) => [
                'telefono' => str_starts_with($activacion->telefono, 'wa:') ? null : $activacion->telefono,
                'nombre' => $activacion->cliente?->nombre,
                'activada_en' => $activacion->activada_en,
                'usados' => $promocion->envios_por_cliente - $this->promociones->restantesDe($promocion, $activacion->telefono),
            ]);

        return response()->json([
            'data' => [
                ...$this->resumenDe($promocion),
                'reporte' => $reporte,
                'clientes' => $clientes,
            ],
        ]);
    }

    /**
     * RN-04: con usos, el código y los envíos por cliente quedan fijos, y el tope no baja de lo
     * ya usado.
     */
    public function update(Request $request, Promocion $promocion): JsonResponse
    {
        $this->exigirHabilitada();

        $data = $this->validar($request, $promocion);
        $tieneUsos = PromocionUso::where('id_promocion', $promocion->id_promocion)->exists();

        if ($tieneUsos) {
            if ($data['codigo'] !== $promocion->codigo || (int) $data['envios_por_cliente'] !== $promocion->envios_por_cliente) {
                throw ValidationException::withMessages([
                    'codigo' => ['La promoción ya tiene envíos: el código y los envíos por cliente ya no se pueden cambiar.'],
                ]);
            }

            $vigentes = $this->promociones->vigentes($promocion);

            if ((int) $data['tope_envios'] < $vigentes) {
                throw ValidationException::withMessages([
                    'tope_envios' => ["El tope no puede quedar por debajo de los {$vigentes} envíos ya usados o en camino."],
                ]);
            }
        }

        $promocion->update($data);

        $this->auditar($request, 'EDICION', "Edición de la promoción {$promocion->codigo}");

        return response()->json(['data' => $this->resumenDe($promocion->fresh())]);
    }

    /** RN-03: pausar no toca los envíos ya apartados. */
    public function cambiarEstado(Request $request, Promocion $promocion): JsonResponse
    {
        $this->exigirHabilitada();

        $promocion->update([
            'estado' => $promocion->estado === Promocion::ACTIVA ? Promocion::PAUSADA : Promocion::ACTIVA,
        ]);

        $this->auditar($request, 'CAMBIO_ESTADO', "La promoción {$promocion->codigo} quedó {$promocion->estado}");

        return response()->json(['data' => $this->resumenDe($promocion)]);
    }

    public function conductor(Promocion $promocion, Conductor $conductor): JsonResponse
    {
        $this->exigirHabilitada();

        $envios = PromocionUso::where('id_promocion', $promocion->id_promocion)
            ->where('id_conductor', $conductor->id_conductor)
            ->where('estado', PromocionUso::CONFIRMADO)
            ->with(['pedido' => fn ($q) => $q->withoutGlobalScopes()->with('cliente')])
            ->orderByDesc('confirmado_en')
            ->get()
            ->map(fn (PromocionUso $uso) => [
                'id_pedido' => $uso->id_pedido,
                'numero_pedido' => $uso->pedido?->numero_pedido,
                'cliente' => $uso->pedido?->cliente?->nombre,
                'importe_normal' => $uso->importe_normal,
                'confirmado_en' => $uso->confirmado_en,
            ]);

        $pagos = PromocionPago::where('id_promocion', $promocion->id_promocion)
            ->where('id_conductor', $conductor->id_conductor)
            ->with('usuario')
            ->orderByDesc('id_pago')
            ->get()
            ->map(fn (PromocionPago $pago) => [
                'id_pago' => $pago->id_pago,
                'monto' => $pago->monto,
                'nota' => $pago->nota,
                'registrado_por' => $pago->usuario !== null ? trim("{$pago->usuario->nombre} {$pago->usuario->apellido_paterno}") : null,
                'created_at' => $pago->created_at,
            ]);

        return response()->json([
            'data' => [
                'conductor' => ['id_conductor' => $conductor->id_conductor, 'nombre' => $this->nombresDeConductores([$conductor->id_conductor])[$conductor->id_conductor] ?? 'Repartidor'],
                'cuenta' => $this->promociones->cuentaDe($promocion, $conductor->id_conductor),
                'envios' => $envios,
                'pagos' => $pagos,
            ],
        ]);
    }

    /**
     * RN-42: el tope contra el pendiente lo aplica el servicio, dentro del bloqueo.
     */
    public function pagar(Request $request, Promocion $promocion, Conductor $conductor): JsonResponse
    {
        $this->exigirHabilitada();

        $data = $request->validate([
            'monto' => ['required', 'numeric', 'min:0.01'],
            'nota' => ['nullable', 'string', 'max:120'],
        ]);

        $pago = $this->pagos->registrar($promocion, $conductor, (float) $data['monto'], $request->user('usuario'), $data['nota'] ?? null);

        return response()->json([
            'data' => [
                'id_pago' => $pago->id_pago,
                'monto' => $pago->monto,
                'cuenta' => $this->promociones->cuentaDe($promocion, $conductor->id_conductor),
            ],
        ], 201);
    }

    /**
     * @return array{nombre: string, codigo: string, envios_por_cliente: int, tope_envios: int, fecha_inicio: string, fecha_fin: string}
     */
    private function validar(Request $request, ?Promocion $promocion): array
    {
        $request->merge(['codigo' => $this->promociones->normalizar((string) $request->input('codigo', ''))]);

        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:80'],
            // RN-01, con al menos una letra para que un número de calle o de teléfono no lo active.
            'codigo' => [
                'required', 'string', 'min:4', 'max:20', 'regex:/^(?=.*[A-Z])[A-Z0-9]+$/',
                Rule::unique('promociones', 'codigo')->ignore($promocion?->id_promocion, 'id_promocion'),
            ],
            'envios_por_cliente' => ['required', 'integer', 'min:1', 'max:100'],
            'tope_envios' => ['required', 'integer', 'min:1', 'max:100000'],
            'fecha_inicio' => ['required', 'date'],
            'fecha_fin' => ['required', 'date', 'after_or_equal:fecha_inicio'],
        ], [
            'codigo.regex' => 'El código lleva solo letras y números, con al menos una letra.',
            'codigo.unique' => 'Ya hay una promoción con ese código.',
        ]);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function resumenDe(Promocion $promocion): array
    {
        $reporte = $this->promociones->reporte($promocion);

        return [
            'id_promocion' => $promocion->id_promocion,
            'nombre' => $promocion->nombre,
            'codigo' => $promocion->codigo,
            'envios_por_cliente' => $promocion->envios_por_cliente,
            'tope_envios' => $promocion->tope_envios,
            'fecha_inicio' => $promocion->fecha_inicio->toDateString(),
            'fecha_fin' => $promocion->fecha_fin->toDateString(),
            'estado' => $promocion->estado,
            'estado_visible' => $this->promociones->estadoDe($promocion),
            // RN-04: con usos, el formulario bloquea el código y los envíos por cliente.
            'tiene_usos' => PromocionUso::where('id_promocion', $promocion->id_promocion)->exists(),
            'en_camino' => $reporte['en_camino'],
            'usados' => $reporte['usados'],
            'disponibles' => $reporte['disponibles'],
            'generado' => $reporte['generado'],
            'pagado' => $reporte['pagado'],
            'pendiente' => $reporte['pendiente'],
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function nombresDeConductores(array $ids): array
    {
        return Conductor::with('usuario')
            ->whereIn('id_conductor', $ids)
            ->get()
            ->mapWithKeys(fn (Conductor $conductor) => [
                $conductor->id_conductor => trim("{$conductor->usuario?->nombre} {$conductor->usuario?->apellido_paterno}") ?: 'Repartidor',
            ])
            ->all();
    }

    private function exigirHabilitada(): void
    {
        abort_unless(ConfiguracionTenant::promocionesHabilitadas(), 403, 'Las promociones no están habilitadas para esta flotilla.');
    }

    private function auditar(Request $request, string $accion, string $descripcion): void
    {
        Auditoria::create([
            'id_usuario' => $request->user('usuario')?->id_usuario,
            'tabla_afectada' => 'promociones',
            'accion' => $accion,
            'descripcion' => $descripcion,
        ]);
    }
}
