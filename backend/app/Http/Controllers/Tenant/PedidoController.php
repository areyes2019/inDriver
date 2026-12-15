<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Events\Tenant\PedidoReprogramado;
use App\Http\Controllers\Controller;
use App\Http\Resources\Tenant\PedidoResource;
use App\Models\Tenant\Auditoria;
use App\Models\Tenant\ConductorPosicion;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoCotizacion;
use App\Services\CambioEnvioService;
use App\Services\CreacionPedidoService;
use App\Services\PedidoEstadoService;
use App\Services\TarifaService;
use App\Support\HoraOperacion;
use App\Support\SaldoViajesTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PedidoController extends Controller
{
    public function __construct(
        private readonly PedidoEstadoService $estados,
        private readonly CambioEnvioService $cambios,
        private readonly CreacionPedidoService $creacion,
        private readonly TarifaService $tarifas,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Pedido::query()
            ->with(['cliente', 'despachador.usuario', 'conductor.usuario', 'vehiculo', 'promocionUso.promocion'])
            ->orderByDesc('id_pedido');

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('numero_pedido', 'like', "%{$search}%")
                    ->orWhere('nombre_solicitante', 'like', "%{$search}%")
                    ->orWhere('telefono_solicitante', 'like', "%{$search}%");
            });
        }

        if ($estado = $request->query('estado')) {
            $query->where('estado', $estado);
        }

        return PedidoResource::collection($query->paginate(15));
    }

    /**
     * Los envíos vivos del tenant, para el panel "Viajes en turno" (spec tenant/027).
     *
     * Sin paginar y filtrado en SQL, a propósito. Antes el Panel armaba esta misma lista
     * recorriendo **todas** las páginas de `index()` —historial completo, entregados y cancelados
     * incluidos— y descartando en el navegador lo que no estaba en turno; con eso, cada evento de
     * tiempo real costaba varias peticiones y el limitador acababa devolviendo 429 (RN-01, RN-03).
     *
     * Son los envíos abiertos de una operación, decenas como mucho: paginarlos es justo el error
     * que esta ruta corrige.
     */
    public function enTurno(): AnonymousResourceCollection
    {
        $pedidos = Pedido::query()
            ->with(['cliente', 'despachador.usuario', 'conductor.usuario', 'vehiculo', 'promocionUso.promocion'])
            ->whereIn('estado', PedidoEstadoService::ESTADOS_EN_TURNO)
            // El mismo orden que pinta el Panel: primero los "lo antes posible", después los
            // agendados por hora. MySQL ordena los nulos primero en ascendente, que es lo que hacía
            // el comparador del navegador con `hora_desde ?? ''`.
            ->orderByDesc('lo_antes_posible')
            ->orderBy('hora_desde')
            ->orderByDesc('id_pedido')
            ->get();

        // El saldo del tenant viaja en el `meta` (spec tenant/027 §12): el Panel lo necesita al
        // abrir y RN-01 promete dos peticiones, no tres. Mismo helper que Configuración.
        return PedidoResource::collection($pedidos)
            ->additional(['meta' => [
                'snapshot_en' => Carbon::now()->toIso8601String(),
                'saldo_viajes_tenant' => SaldoViajesTenant::actualONull(),
            ]]);
    }

    public function show(Pedido $pedido): JsonResponse
    {
        $pedido->load(['cliente', 'despachador.usuario', 'conductor.usuario', 'vehiculo', 'promocionUso.promocion']);

        return response()->json(new PedidoResource($pedido));
    }

    public function store(Request $request): JsonResponse
    {
        $this->validarPuedeCrearPedido($request);
        $this->validarTarifasConfiguradas();
        $data = $this->validarDatos($request);

        // spec tenant/006: qué se envía es obligatorio al crear, no al editar, porque los pedidos de
        // antes del 2026-12-14 no lo tienen.
        $data['descripcion_paquete'] = trim((string) $request->validate([
            'descripcion_paquete' => ['required', 'string', 'max:150'],
        ], [
            'descripcion_paquete.required' => 'Indica qué se envía.',
            'descripcion_paquete.max' => 'Qué se envía no puede pasar de 150 caracteres.',
        ])['descripcion_paquete']);

        // spec tenant/045, RN-17: el precio lo decide el servidor con su hora, no el navegador.
        $cotizacion = $this->cotizacionDelPanel($request, $data);
        if ($cotizacion !== null && (float) $data['importe_envio'] !== $cotizacion['importe_envio']) {
            return response()->json([
                'message' => 'El precio cambió a $'.number_format($cotizacion['importe_envio'], 2).'. Revísalo y guarda otra vez.',
                'errors' => ['importe_envio' => ['El precio cambió. Revísalo y guarda otra vez.']],
                ...$cotizacion,
            ], 422);
        }
        $data['tarifa_nocturna'] = $cotizacion['tarifa_nocturna']
            ?? $this->tarifas->esNocturno($this->momentoDelEnvio($data));

        $pedido = $this->creacion->crear([...$data, 'origen' => 'PANEL'], $request->user('usuario')->id_usuario);

        return response()->json(new PedidoResource($pedido), 201);
    }

    /**
     * El precio de un envío que se está capturando en el Panel (spec tenant/045, RN-17): la distancia
     * la mide el navegador; la tarifa y la hora, el servidor.
     */
    public function cotizar(Request $request): JsonResponse
    {
        $data = $request->validate([
            'distancia_km' => ['required', 'numeric', 'min:0'],
            'lo_antes_posible' => ['sometimes', 'boolean'],
            'fecha_servicio' => ['nullable', 'date'],
            'hora_desde' => ['nullable', 'date_format:H:i'],
        ]);
        $data['lo_antes_posible'] = $request->boolean('lo_antes_posible');

        $tarifas = $this->tarifas->vigentes($this->momentoDelEnvio($data));
        if ($tarifas === null) {
            throw ValidationException::withMessages([
                'importe_envio' => 'El administrador del tenant debe configurar las tarifas antes de poder agendar pedidos.',
            ]);
        }

        return response()->json([
            'importe_envio' => $this->tarifas->importe((float) $data['distancia_km'], $tarifas),
            'tarifa_nocturna' => $tarifas['nocturna'],
        ]);
    }

    public function update(Request $request, Pedido $pedido): JsonResponse
    {
        if (in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true)) {
            throw ValidationException::withMessages([
                'estado' => "El pedido {$pedido->numero_pedido} ya está en un estado final ({$pedido->estado}) y no se puede editar.",
            ]);
        }

        $data = $this->validarDatos($request);

        // Capturado antes de update() (spec tenant/018): si cambia la agenda de un pedido ya
        // asignado, se avisa al conductor por tiempo real (RN-04, evento "crítico" con push).
        // `fecha_servicio` se normaliza a string (cast a Carbon en el modelo, string en $data) para
        // no comparar tipos distintos y detectar un cambio falso siempre.
        $agendaAntes = [
            'fecha_servicio' => $pedido->fecha_servicio?->toDateString(),
            'hora_desde' => $pedido->hora_desde,
            'hora_hasta' => $pedido->hora_hasta,
            'lo_antes_posible' => $pedido->lo_antes_posible,
        ];
        $cambioAgenda = collect($agendaAntes)->contains(
            fn ($valorAnterior, string $campo) => array_key_exists($campo, $data) && $data[$campo] != $valorAnterior
        );

        // spec tenant/022, RN-07: con el paquete ya en la mano, se cancela o se entrega, no se
        // reprograma. RN-06: no tiene sentido reprogramar a un horario que ya casi llegó.
        if ($cambioAgenda) {
            if (in_array($pedido->estado, ['EN_CAMINO', 'ARRIBADO_A_ENTREGA', 'EN_REGRESO'], true)) {
                throw ValidationException::withMessages([
                    'fecha_servicio' => ['CANNOT_RESCHEDULE_IN_TRANSIT'],
                ]);
            }

            if (! $data['lo_antes_posible'] && HoraOperacion::momento($data['fecha_servicio'], $data['hora_desde'])->lt(now()->addMinutes(15))) {
                throw ValidationException::withMessages([
                    'hora_desde' => ['SCHEDULE_IN_PAST'],
                ]);
            }
        }

        $pedido->update($data);
        $pedido->load(['cliente', 'despachador.usuario', 'conductor.usuario', 'vehiculo', 'promocionUso.promocion']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'pedidos',
            'accion' => 'EDICION',
            'descripcion' => "Edición del pedido {$pedido->numero_pedido}",
        ]);

        if ($cambioAgenda && $pedido->id_conductor !== null) {
            $agendaDespues = [
                'fecha_servicio' => $pedido->fecha_servicio?->toDateString(),
                'hora_desde' => $pedido->hora_desde,
                'hora_hasta' => $pedido->hora_hasta,
                'lo_antes_posible' => $pedido->lo_antes_posible,
            ];

            $this->cambios->registrarCambio($pedido, 'REPROGRAMADO', $agendaAntes, $agendaDespues, 'ADMIN', $request->user('usuario')->id_usuario);
            $this->cambios->requiereConfirmacion($pedido);
            $pedido->save();

            if ($slug = tenant()?->slug) {
                PedidoReprogramado::dispatch(
                    $pedido->id_pedido,
                    $slug,
                    $pedido->id_conductor,
                    $agendaAntes['lo_antes_posible'] ? 'Lo antes posible' : "{$agendaAntes['fecha_servicio']} {$agendaAntes['hora_desde']}",
                    $agendaDespues['lo_antes_posible'] ? 'Lo antes posible' : "{$agendaDespues['fecha_servicio']} {$agendaDespues['hora_desde']}",
                );
            }
        }

        return response()->json(new PedidoResource($pedido));
    }

    /**
     * Cotiza el cambio de destino sin aplicarlo (spec tenant/022, RN-10/RN-11/RN-13/RN-15).
     */
    public function cotizarReubicacion(Request $request, Pedido $pedido): JsonResponse
    {
        if (in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true)) {
            throw ValidationException::withMessages([
                'estado' => ['DELIVERY_ALREADY_COMPLETED'],
            ]);
        }

        $this->rechazarReubicacionEnRegreso($pedido);

        $data = $request->validate([
            'direccion' => ['required', 'string', 'max:255'],
            'latitud' => ['required', 'numeric', 'between:-90,90'],
            'longitud' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $cotizacion = $this->cambios->cotizarReubicacion($pedido, (float) $data['latitud'], (float) $data['longitud'], $data['direccion']);

        return response()->json([
            'quote_id' => $cotizacion->id_cotizacion,
            'extra_distance_km' => (float) $cotizacion->distancia_extra_km,
            'extra_charge' => (float) $cotizacion->cargo_extra,
            'expires_at' => $cotizacion->expira_en,
        ]);
    }

    /**
     * Aplica una cotización vigente (spec tenant/022, RN-12/RN-16).
     */
    public function aplicarReubicacion(Request $request, Pedido $pedido): JsonResponse
    {
        $this->rechazarReubicacionEnRegreso($pedido);

        $data = $request->validate([
            'quote_id' => ['required', 'integer'],
        ]);

        $cotizacion = PedidoCotizacion::where('id_pedido', $pedido->id_pedido)->find($data['quote_id']);

        if (! $cotizacion) {
            throw ValidationException::withMessages([
                'quote_id' => ['QUOTE_NOT_FOUND'],
            ]);
        }

        $this->cambios->aplicarReubicacion($pedido, $cotizacion, $request->user('usuario'));

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'pedidos',
            'accion' => 'EDICION',
            'descripcion' => "Cambio de destino del pedido {$pedido->numero_pedido}",
        ]);

        return response()->json([
            'id_pedido' => $pedido->id_pedido,
            'direccion_entrega' => $pedido->direccion_entrega,
            'cargo_extra' => (float) $pedido->cargo_extra,
            'conteo_reubicaciones' => $pedido->conteo_reubicaciones,
        ]);
    }

    /**
     * Recorrido del envío para el mapa del Panel (spec tenant/021): mientras esté activo, es la
     * posición en vivo más el historial; a los 7 días de entregado, `conductor_posiciones` ya se
     * purgó y solo queda `resumen_ruta`.
     */
    public function recorrido(Pedido $pedido): JsonResponse
    {
        $puntos = ConductorPosicion::where('id_pedido', $pedido->id_pedido)
            ->orderBy('fecha_posicion')
            ->get(['latitud', 'longitud', 'fecha_posicion']);

        return response()->json([
            'data' => $puntos,
            'distancia_recorrida_km' => $pedido->distancia_recorrida_km,
            'resumen_ruta' => $pedido->resumen_ruta,
        ]);
    }

    public function cambiarEstado(Request $request, Pedido $pedido): JsonResponse
    {
        $data = $request->validate([
            'estado' => ['required', Rule::in(array_keys(PedidoEstadoService::TRANSICIONES))],
            // spec tenant/022: solo aplican al cancelar o cerrar por incidencia; se ignoran en
            // cualquier otra transición. La incidencia exige motivo (RN-17).
            'motivo' => ['nullable', 'string', 'max:120', 'required_if:estado,INCIDENCIA'],
            'cancelado_por' => ['nullable', Rule::in(['CLIENTE', 'ADMIN'])],
        ]);

        $nuevoEstado = $data['estado'];

        if ($nuevoEstado === 'CANCELADO') {
            $pedido->motivo_cancelacion = $data['motivo'] ?? null;
            $pedido->cancelado_por = $data['cancelado_por'] ?? 'ADMIN';
        }

        if ($nuevoEstado === 'INCIDENCIA') {
            $pedido->motivo_cancelacion = $data['motivo'];
            $pedido->cancelado_por = 'ADMIN';
        }

        $this->estados->transicionar($pedido, $nuevoEstado);

        $pedido->save();
        $pedido->load(['cliente', 'despachador.usuario', 'conductor.usuario', 'vehiculo', 'promocionUso.promocion']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'pedidos',
            'accion' => 'CAMBIO_ESTADO',
            'descripcion' => "Cambio de estado del pedido {$pedido->numero_pedido} a {$nuevoEstado}",
        ]);

        return response()->json(new PedidoResource($pedido));
    }

    /**
     * spec tenant/031: en regreso el paquete ya no va al comprador, así que no hay destino que mover.
     */
    private function rechazarReubicacionEnRegreso(Pedido $pedido): void
    {
        if ($pedido->estado === 'EN_REGRESO') {
            throw ValidationException::withMessages([
                'estado' => ['DELIVERY_RETURNING'],
            ]);
        }
    }

    /**
     * Solo un rol "opera" la creación de pedidos a la vez, según la configuración del tenant
     * (spec tenant/011): AdminCliente cuando el tenant no usa despachadores, Despachador cuando sí
     * los usa. Nunca ambos al mismo tiempo.
     */
    private function validarPuedeCrearPedido(Request $request): void
    {
        $usaDespachadores = ConfiguracionTenant::obtener(ConfiguracionTenant::USAR_DESPACHADORES, 'No') === 'Sí';
        $rol = $request->user('usuario')->rol;

        $puedeCrear = ($rol === 'Despachador' && $usaDespachadores) || ($rol === 'AdminCliente' && ! $usaDespachadores);

        if (! $puedeCrear) {
            abort(403, 'No puedes crear pedidos con la configuración actual de despachadores del tenant.');
        }
    }

    /**
     * El tenant debe tener configuradas las tres tarifas (spec 015) antes de poder crear pedidos:
     * sin ellas no hay un `importe_envio` calculado que tenga sentido guardar.
     */
    private function validarTarifasConfiguradas(): void
    {
        if ($this->tarifas->vigentes() === null) {
            throw ValidationException::withMessages([
                'importe_envio' => 'El administrador del tenant debe configurar las tarifas antes de poder agendar pedidos.',
            ]);
        }
    }

    /**
     * El precio que calcula el servidor para lo que se va a guardar, o `null` si el Panel no mandó
     * la distancia (una pestaña abierta desde antes de la spec 045): entonces se respeta el importe
     * que mandó, como antes, y solo se marca el horario.
     *
     * @param  array<string, mixed>  $data
     * @return array{importe_envio: float, tarifa_nocturna: bool}|null
     */
    private function cotizacionDelPanel(Request $request, array $data): ?array
    {
        $distancia = $request->validate([
            'distancia_km' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ])['distancia_km'] ?? null;

        if ($distancia === null) {
            return null;
        }

        $tarifas = $this->tarifas->vigentes($this->momentoDelEnvio($data));

        return [
            'importe_envio' => $this->tarifas->importe((float) $distancia, $tarifas),
            'tarifa_nocturna' => $tarifas['nocturna'],
        ];
    }

    /**
     * Ahora para "lo antes posible"; el inicio del horario para un programado (spec 045, RN-02).
     *
     * @param  array<string, mixed>  $data
     */
    private function momentoDelEnvio(array $data): Carbon
    {
        if (! empty($data['lo_antes_posible']) || empty($data['fecha_servicio']) || empty($data['hora_desde'])) {
            return now();
        }

        return HoraOperacion::momento(Carbon::parse($data['fecha_servicio'])->toDateString(), $data['hora_desde']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validarDatos(Request $request): array
    {
        $data = $request->validate([
            'id_cliente' => ['nullable', 'integer', 'exists:clientes,id_cliente'],
            'nombre_solicitante' => ['required', 'string', 'max:255'],
            'telefono_solicitante' => ['required', 'string', 'max:255'],
            'direccion_recogida' => ['required', 'string', 'max:255'],
            'latitud_recogida' => ['nullable', 'numeric', 'between:-90,90'],
            'longitud_recogida' => ['nullable', 'numeric', 'between:-180,180'],
            'direccion_entrega' => ['required', 'string', 'max:255'],
            'latitud_entrega' => ['nullable', 'numeric', 'between:-90,90'],
            'longitud_entrega' => ['nullable', 'numeric', 'between:-180,180'],
            'fecha_servicio' => ['nullable', 'date'],
            'lo_antes_posible' => ['sometimes', 'boolean'],
            'hora_desde' => ['nullable', 'date_format:H:i'],
            'hora_hasta' => ['nullable', 'date_format:H:i'],
            'modalidad_pago' => ['required', Rule::in([
                'RECEPTOR_PAGA_ENVIO',
                'REMITENTE_PAGA_ENVIO',
                'RECEPTOR_PAGA_ENVIO_PRODUCTOS',
            ])],
            // Siempre llega redondeado al múltiplo de $5 más cercano (spec 006).
            'importe_envio' => ['required', 'numeric', 'min:5', 'multiple_of:5'],
            'importe_cobro' => ['nullable', 'numeric', 'min:0'],
            'id_despachador' => ['nullable', 'integer', 'exists:despachadores,id_despachador'],
            'id_conductor' => ['nullable', 'integer', 'exists:conductores,id_conductor'],
            'id_vehiculo' => ['nullable', 'integer', 'exists:vehiculos,id_vehiculo'],
        ]);

        $loAntesPosible = $request->boolean('lo_antes_posible');

        if (! $loAntesPosible) {
            if (empty($data['fecha_servicio'])) {
                throw ValidationException::withMessages([
                    'fecha_servicio' => 'Indica la fecha del servicio o marca "Lo antes posible".',
                ]);
            }

            if (empty($data['hora_desde']) || empty($data['hora_hasta'])) {
                throw ValidationException::withMessages([
                    'hora_desde' => 'Indica el horario del servicio o marca "Lo antes posible".',
                ]);
            }

            if ($data['hora_hasta'] <= $data['hora_desde']) {
                throw ValidationException::withMessages([
                    'hora_hasta' => 'La hora hasta debe ser posterior a la hora desde.',
                ]);
            }
        }

        $data['lo_antes_posible'] = $loAntesPosible;
        $data['fecha_servicio'] = $data['fecha_servicio'] ?? HoraOperacion::hoy();
        $data['importe_cobro'] = $data['modalidad_pago'] === 'RECEPTOR_PAGA_ENVIO_PRODUCTOS'
            ? ($data['importe_cobro'] ?? 0)
            : 0;

        return $data;
    }
}
