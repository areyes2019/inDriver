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
use App\Models\Tenant\PedidoNota;
use App\Services\CambioEnvioService;
use App\Services\CotizacionPedidoService;
use App\Services\CreacionPedidoService;
use App\Services\ModificacionRuta\ModificacionRechazada;
use App\Services\PedidoEstadoService;
use App\Services\PedidoNotaService;
use App\Services\RutaService;
use App\Services\SelloCalculoPanel;
use App\Services\TarifaService;
use App\Support\HoraOperacion;
use App\Support\HorarioAtencion;
use App\Support\Programacion;
use App\Support\SaldoViajesTenant;
use App\Support\TelefonoMexicano;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PedidoController extends Controller
{
    /** Lo que dice el Panel cuando "Calcular envío" no puede dar un precio (spec tenant/006, NE-05). */
    private const MENSAJES_CALCULO = [
        CotizacionPedidoService::SIN_RUTA => 'No encontramos una ruta por calles entre los dos puntos.',
        CotizacionPedidoService::SIN_TARIFAS => 'El administrador del tenant debe configurar las tarifas antes de poder agendar pedidos.',
    ];

    public function __construct(
        private readonly PedidoEstadoService $estados,
        private readonly CambioEnvioService $cambios,
        private readonly CreacionPedidoService $creacion,
        private readonly TarifaService $tarifas,
        private readonly CotizacionPedidoService $cotizacion,
        private readonly SelloCalculoPanel $sellos,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Pedido::query()
            ->with(['cliente', 'despachador.usuario', 'conductor.usuario', 'vehiculo', 'promocionUso.promocion', 'modificacionPendiente'])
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
            ->with(['cliente', 'despachador.usuario', 'conductor.usuario', 'vehiculo', 'promocionUso.promocion', 'modificacionPendiente', 'estados', 'notas.usuario'])
            ->where(fn ($consulta) => $consulta
                ->whereIn('estado', PedidoEstadoService::ESTADOS_EN_TURNO)
                // spec tenant/047, RN-07: los que terminaron hoy (hora de la Ciudad de México) y
                // llegaron a tener repartidor siguen en Viajes tomados hasta que acabe el día.
                ->orWhere(fn ($terminados) => $terminados
                    ->whereIn('estado', PedidoEstadoService::ESTADOS_FINALES)
                    ->whereNotNull('id_conductor')
                    ->whereRaw('COALESCE(fecha_entrega, fecha_cancelacion) >= ?', [
                        Carbon::now('America/Mexico_City')->startOfDay()->utc()->toDateTimeString(),
                    ])))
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

    /**
     * Minutos para que el repartidor llegue al siguiente punto (spec tenant/047, D-36 y RN-09). Se
     * pide solo para el viaje seleccionado y la respuesta se guarda 60 segundos, así que una flotilla
     * con el Panel abierto en varias pantallas le pregunta a Google una vez por minuto, no una por
     * pantalla. Sin posición de los últimos 2 minutos, o con el viaje terminado, no hay ETA.
     */
    public function eta(Pedido $pedido, RutaService $rutas): JsonResponse
    {
        $destino = match ($pedido->estado) {
            'TOMADO', 'ARRIBADO', 'EN_REGRESO' => ['lat' => (float) $pedido->latitud_recogida, 'lng' => (float) $pedido->longitud_recogida],
            'EN_CAMINO', 'ARRIBADO_A_ENTREGA' => ['lat' => (float) $pedido->latitud_entrega, 'lng' => (float) $pedido->longitud_entrega],
            default => null,
        };

        $posicion = $pedido->conductor?->estadoActual;
        $reciente = $posicion?->ultima_posicion_en !== null
            && $posicion->ultima_posicion_en->greaterThanOrEqualTo(now()->subMinutes(2))
            && $posicion->ultima_latitud !== null
            && $posicion->ultima_longitud !== null;

        if ($destino === null || ! $reciente) {
            return response()->json(['minutos' => null, 'calculado_en' => null]);
        }

        $llave = 'eta:'.tenant()?->getTenantKey().":{$pedido->id_pedido}:{$pedido->estado}";

        return response()->json(Cache::remember($llave, 60, function () use ($rutas, $posicion, $destino): array {
            $medida = $rutas->medirPorCalle(
                ['lat' => (float) $posicion->ultima_latitud, 'lng' => (float) $posicion->ultima_longitud],
                $destino,
            );

            return [
                'minutos' => $medida['minutos'] ?? null,
                'calculado_en' => Carbon::now()->toIso8601String(),
            ];
        }));
    }

    public function show(Pedido $pedido): JsonResponse
    {
        $pedido->load(['cliente', 'despachador.usuario', 'conductor.usuario', 'vehiculo', 'promocionUso.promocion', 'modificacionPendiente', 'notas.usuario']);

        return response()->json(new PedidoResource($pedido));
    }

    /**
     * spec tenant/047 por la 031 v1.9 y v1.1 (RN-MD-05): al abrir la ficha, las notas del cliente y
     * las respuestas del repartidor quedan vistas y el pedido deja de marcarse en la lista.
     */
    public function verNotas(Pedido $pedido): JsonResponse
    {
        $pedido->notas()
            ->whereIn('origen', PedidoResource::ORIGENES_QUE_MARCAN)
            ->whereNull('visto_en')
            ->update(['visto_en' => now()]);

        return response()->json(['notas_sin_ver' => 0]);
    }

    /**
     * spec tenant/047 v1.1, RN-MD-01 a RN-MD-03: el despachador le escribe al repartidor del envío.
     * Solo con el envío vivo; sin repartidor todavía, lo ve quien lo tome.
     */
    public function escribirNota(Request $request, Pedido $pedido, PedidoNotaService $notas): JsonResponse
    {
        $datos = $request->validate([
            'texto' => ['required', 'string', 'max:'.PedidoNota::MAX_TEXTO],
        ], [
            'texto.required' => 'Escribe el mensaje.',
            'texto.max' => 'El mensaje no puede pasar de '.PedidoNota::MAX_TEXTO.' caracteres.',
        ]);

        if (in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true)) {
            throw ValidationException::withMessages(['texto' => 'El envío ya terminó; ya no se le puede escribir al repartidor.']);
        }

        $nota = $notas->agregar($pedido, $datos['texto'], PedidoNota::DESPACHADOR, $request->user('usuario')->id_usuario);

        return response()->json(PedidoResource::nota($nota->load('usuario')), 201);
    }

    public function store(Request $request): JsonResponse
    {
        $this->validarPuedeCrearPedido($request);
        $this->validarTarifasConfiguradas();
        $data = $this->validarDatos($request, creando: true);

        // spec tenant/006: qué se envía es obligatorio al crear, no al editar, porque los pedidos de
        // antes del 2026-12-14 no lo tienen.
        $data['descripcion_paquete'] = trim((string) $request->validate([
            'descripcion_paquete' => ['required', 'string', 'max:150'],
        ], [
            'descripcion_paquete.required' => 'Indica qué se envía.',
            'descripcion_paquete.max' => 'Qué se envía no puede pasar de 150 caracteres.',
        ])['descripcion_paquete']);

        $data = $this->validarProgramacion($data);

        // spec tenant/006, NE-11: quien recibe necesita un teléfono mexicano de 10 dígitos, como en la
        // app y en WhatsApp. Solo al crear: un envío viejo con un teléfono mal escrito se sigue editando.
        $telefonoRecibe = TelefonoMexicano::diezDigitos((string) $data['telefono_solicitante']);
        if ($telefonoRecibe === null) {
            throw ValidationException::withMessages([
                'telefono_solicitante' => 'El teléfono de quien recibe debe tener 10 dígitos.',
            ]);
        }
        $data['telefono_solicitante'] = $telefonoRecibe;

        // spec tenant/006, NE-06 y spec 045, RN-17 bis: solo se guarda el precio que calculó el
        // servidor para estos puntos y este horario.
        $calculo = $this->calculoSellado($request, $data);
        $momento = $this->momentoDelEnvio($data);

        if ($this->tarifas->hayQueRecotizar($calculo['calculado_en'], $calculo['nocturna'], $momento)) {
            $tarifas = $this->tarifas->vigentes($momento);
            $importe = $this->tarifas->importe($calculo['km'], $tarifas);

            return response()->json([
                'message' => 'El precio cambió a $'.number_format($importe, 2).'. Vuelve a calcular el envío.',
                'errors' => ['sello' => ['El precio cambió. Vuelve a calcular el envío.']],
                'importe_envio' => $importe,
                'tarifa_nocturna' => $tarifas['nocturna'],
            ], 422);
        }

        $data['importe_envio'] = $calculo['importe_envio'];
        $data['tarifa_nocturna'] = $calculo['nocturna'];
        $data['distancia_ruta_km'] = round($calculo['km'], 2);
        $data['minutos_estimados'] = $calculo['minutos'];

        $pedido = $this->creacion->crear([...$data, 'origen' => 'PANEL'], $request->user('usuario')->id_usuario);

        return response()->json(new PedidoResource($pedido), 201);
    }

    /**
     * "Calcular envío" de la ventana "Nuevo envío" (spec tenant/006, versión 2026-12-17): el servidor
     * mide la ruta por calles, revisa la zona y aplica la tarifa del momento, igual que WhatsApp y la
     * app (NE-04, NE-05; spec 045, RN-17 bis). Devuelve además la línea para el mapa y el sello que
     * "Agendar envío" tiene que traer de vuelta (NE-06).
     */
    public function calcular(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'recogida.lat' => ['required', 'numeric', 'between:-90,90'],
            'recogida.lng' => ['required', 'numeric', 'between:-180,180'],
            'entrega.lat' => ['required', 'numeric', 'between:-90,90'],
            'entrega.lng' => ['required', 'numeric', 'between:-180,180'],
            'lo_antes_posible' => ['sometimes', 'boolean'],
            'fecha_servicio' => ['nullable', 'date'],
            'hora_desde' => ['nullable', 'date_format:H:i'],
        ], [
            'recogida.*.required' => 'Elige la dirección de recogida.',
            'entrega.*.required' => 'Elige la dirección de entrega.',
        ]);

        $data = [
            'latitud_recogida' => (float) $datos['recogida']['lat'],
            'longitud_recogida' => (float) $datos['recogida']['lng'],
            'latitud_entrega' => (float) $datos['entrega']['lat'],
            'longitud_entrega' => (float) $datos['entrega']['lng'],
            'lo_antes_posible' => $request->boolean('lo_antes_posible'),
            'fecha_servicio' => $datos['fecha_servicio'] ?? null,
            'hora_desde' => $datos['hora_desde'] ?? null,
        ];

        $data = $this->validarProgramacion($data);

        $resultado = $this->cotizacion->cotizar(
            ['lat' => $data['latitud_recogida'], 'lng' => $data['longitud_recogida']],
            ['lat' => $data['latitud_entrega'], 'lng' => $data['longitud_entrega']],
            validarZona: true,
            momento: $this->momentoDelEnvio($data),
            conTrazo: true,
        );

        if (! $resultado->ok()) {
            $mensaje = $resultado->motivo === CotizacionPedidoService::FUERA_DE_ZONA
                ? ($resultado->punto === 'recogida' ? 'La recogida' : 'La entrega').' está fuera de la zona de servicio.'
                : self::MENSAJES_CALCULO[$resultado->motivo] ?? 'No se pudo calcular el envío.';

            return response()->json([
                'message' => $mensaje,
                'motivo' => $resultado->motivo,
                'punto' => $resultado->punto,
            ], 422);
        }

        $slug = (string) tenant()?->slug;

        return response()->json([
            'distancia_km' => round((float) $resultado->km, 2),
            'minutos' => $resultado->minutos,
            'importe_envio' => $resultado->importeEnvio,
            'tarifa_nocturna' => $resultado->nocturna,
            'trazo' => $resultado->trazo,
            'sello' => $this->sellos->sellar(
                $slug,
                $this->sellos->condiciones($data),
                (float) $resultado->km,
                $resultado->minutos,
                (float) $resultado->importeEnvio,
                $resultado->nocturna,
            ),
        ]);
    }

    /**
     * spec tenant/006 (versión 2026-12-20), RN-NE-08 y RN-NE-10: la hora del servidor y las horas
     * que se pueden programar hoy y mañana, para la lista de "Nuevo envío".
     */
    public function horasProgramables(): JsonResponse
    {
        return response()->json(Programacion::disponibles());
    }

    public function update(Request $request, Pedido $pedido): JsonResponse
    {
        if (in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true)) {
            throw ValidationException::withMessages([
                'estado' => "El pedido {$pedido->numero_pedido} ya está en un estado final ({$pedido->estado}) y no se puede editar.",
            ]);
        }

        $data = $this->validarDatos($request, pedido: $pedido);
        $this->rechazarCambioDeRuta($pedido, $data);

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
        $pedido->load(['cliente', 'despachador.usuario', 'conductor.usuario', 'vehiculo', 'promocionUso.promocion', 'modificacionPendiente']);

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
        $pedido->load(['cliente', 'despachador.usuario', 'conductor.usuario', 'vehiculo', 'promocionUso.promocion', 'modificacionPendiente']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'pedidos',
            'accion' => 'CAMBIO_ESTADO',
            'descripcion' => "Cambio de estado del pedido {$pedido->numero_pedido} a {$nuevoEstado}",
        ]);

        return response()->json(new PedidoResource($pedido));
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
     * El cálculo sellado que trae "Agendar envío" (spec tenant/006, NE-06), comprobado contra lo que
     * se va a guardar: auténtico, de esta flotilla, vigente, y con las mismas ubicaciones y horario.
     *
     * @param  array<string, mixed>  $data
     * @return array{km: float, minutos: int|null, importe_envio: float, condiciones: array<string, mixed>, nocturna: bool, calculado_en: Carbon}
     *
     * @throws ValidationException
     */
    private function calculoSellado(Request $request, array $data): array
    {
        $sello = $request->validate(
            ['sello' => ['required', 'string']],
            ['sello.required' => 'Actualiza la página para usar el nuevo formulario.'],
        )['sello'];

        $calculo = $this->sellos->abrir($sello, (string) tenant()?->slug, $motivo);

        if ($calculo === null) {
            throw ValidationException::withMessages([
                'sello' => $motivo === 'VENCIDO'
                    ? 'El cálculo venció. Vuelve a calcular el envío.'
                    : 'Vuelve a calcular el envío.',
            ]);
        }

        if ($calculo['condiciones'] !== $this->sellos->condiciones($data)) {
            throw ValidationException::withMessages([
                'sello' => 'Cambiaste la ruta o el horario. Vuelve a calcular el envío.',
            ]);
        }

        return $calculo;
    }

    /**
     * spec tenant/006 (versión 2026-12-20), RN-NE-08 a RN-NE-11: "lo antes posible" solo dentro del
     * horario de atención; un programado solo hoy o mañana, de 15 en 15, al menos 15 minutos después
     * de ahora y dentro del horario (`Programacion`). La hora final ya no la captura nadie: es la
     * hora elegida más la ventana de la flotilla. Lo usan "Calcular envío" y "Agendar envío".
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validarProgramacion(array $data): array
    {
        if ($data['lo_antes_posible']) {
            $horario = HorarioAtencion::deLaFlotilla();

            if (! $horario->abiertoAhora()) {
                throw ValidationException::withMessages([
                    'lo_antes_posible' => 'Ahora estamos fuera del horario de atención ('.$horario->texto().'). Programa el envío.',
                ]);
            }

            return $data;
        }

        if (empty($data['fecha_servicio'])) {
            throw ValidationException::withMessages([
                'fecha_servicio' => 'Elige hoy o mañana, o marca "Lo antes posible".',
            ]);
        }

        if (empty($data['hora_desde'])) {
            throw ValidationException::withMessages([
                'hora_desde' => 'Elige la hora del envío o marca "Lo antes posible".',
            ]);
        }

        $fecha = Carbon::parse((string) $data['fecha_servicio'])->toDateString();
        $hora = substr((string) $data['hora_desde'], 0, 5);

        Programacion::validar($fecha, $hora, 'fecha_servicio', 'hora_desde');

        $data['fecha_servicio'] = $fecha;
        $data['hora_desde'] = $hora;
        $data['hora_hasta'] = Programacion::horaHasta($fecha, $hora);

        return $data;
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
    /**
     * spec tenant/046, RN-63: los puntos y el precio solo cambian con la autorización del cliente, en
     * cualquier estado. El formulario manda los valores guardados tal cual; solo un valor distinto cuenta.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ModificacionRechazada
     */
    private function rechazarCambioDeRuta(Pedido $pedido, array $data): void
    {
        $textoDistinto = fn (string $campo) => array_key_exists($campo, $data) && trim((string) $data[$campo]) !== trim((string) $pedido->{$campo});
        $numeroDistinto = function (string $campo, float $tolerancia) use ($data, $pedido): bool {
            if (! array_key_exists($campo, $data)) {
                return false;
            }

            if ($data[$campo] === null || $pedido->{$campo} === null) {
                return ($data[$campo] === null) !== ($pedido->{$campo} === null);
            }

            return abs((float) $data[$campo] - (float) $pedido->{$campo}) > $tolerancia;
        };

        $cambia = $textoDistinto('direccion_recogida') || $textoDistinto('direccion_entrega')
            || $numeroDistinto('latitud_recogida', 0.000001) || $numeroDistinto('longitud_recogida', 0.000001)
            || $numeroDistinto('latitud_entrega', 0.000001) || $numeroDistinto('longitud_entrega', 0.000001)
            || $numeroDistinto('importe_envio', 0.001);

        if ($cambia) {
            throw new ModificacionRechazada(
                'USA_MODIFICAR_RUTA',
                'Las direcciones y el precio de un envío ya creado se cambian con "Modificar ruta", que pide la autorización del cliente.',
            );
        }
    }

    /**
     * @param  Pedido|null  $pedido  Al editar: la forma de pago de la comida (spec tenant/048, A-06) solo
     *                               nace por WhatsApp, así que el Panel la acepta únicamente en un pedido
     *                               que ya la tiene.
     */
    private function validarDatos(Request $request, bool $creando = false, ?Pedido $pedido = null): array
    {
        $modalidades = [Pedido::RECEPTOR_PAGA_ENVIO, Pedido::REMITENTE_PAGA_ENVIO, Pedido::RECEPTOR_PAGA_ENVIO_PRODUCTOS];

        if ($pedido?->modalidad_pago === Pedido::REMITENTE_PAGA_ENVIO_PRODUCTOS) {
            $modalidades[] = Pedido::REMITENTE_PAGA_ENVIO_PRODUCTOS;
        }

        $data = $request->validate([
            'id_cliente' => ['nullable', 'integer', 'exists:clientes,id_cliente'],
            'nombre_solicitante' => ['required', 'string', 'max:255'],
            'telefono_solicitante' => ['required', 'string', 'max:255'],
            // spec tenant/046, RN-04: quien contrata sin ser cliente registrado; los dos opcionales.
            'nombre_contratante' => ['nullable', 'string', 'max:120'],
            'telefono_contratante' => ['nullable', 'string', 'max:20'],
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
            'modalidad_pago' => ['required', Rule::in($modalidades)],
            // Siempre llega redondeado al múltiplo de $5 más cercano (spec 006).
            'importe_envio' => ['required', 'numeric', 'min:5', 'multiple_of:5'],
            'importe_cobro' => ['nullable', 'numeric', 'min:0'],
            // spec tenant/006, RN-IN-01 y RN-IN-02: las indicaciones de cada punto.
            'referencias_recogida' => ['nullable', 'string', 'max:'.PedidoNota::MAX_TEXTO],
            'referencias_entrega' => ['nullable', 'string', 'max:'.PedidoNota::MAX_TEXTO],
            'id_despachador' => ['nullable', 'integer', 'exists:despachadores,id_despachador'],
            'id_conductor' => ['nullable', 'integer', 'exists:conductores,id_conductor'],
            'id_vehiculo' => ['nullable', 'integer', 'exists:vehiculos,id_vehiculo'],
        ]);

        $loAntesPosible = $request->boolean('lo_antes_posible');

        if (! $loAntesPosible && empty($data['fecha_servicio'])) {
            throw ValidationException::withMessages([
                'fecha_servicio' => 'Indica la fecha del servicio o marca "Lo antes posible".',
            ]);
        }

        // Al crear, la hora final la pone el servidor (`validarProgramacion`). Editar sigue pidiendo
        // las dos horas: los envíos que ya existen se respetan como están (spec 006, RN-NE-12).
        if (! $loAntesPosible && ! $creando) {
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

        if (array_key_exists('telefono_contratante', $data) && $data['telefono_contratante'] !== null) {
            $diez = TelefonoMexicano::diezDigitos((string) $data['telefono_contratante']);

            if ($diez === null) {
                throw ValidationException::withMessages([
                    'telefono_contratante' => 'El WhatsApp del solicitante debe tener 10 dígitos.',
                ]);
            }

            $data['telefono_contratante'] = $diez;
        }

        $data['lo_antes_posible'] = $loAntesPosible;
        $data['fecha_servicio'] = $data['fecha_servicio'] ?? HoraOperacion::hoy();
        $data['importe_cobro'] = in_array($data['modalidad_pago'], [Pedido::RECEPTOR_PAGA_ENVIO_PRODUCTOS, Pedido::REMITENTE_PAGA_ENVIO_PRODUCTOS], true)
            ? ($data['importe_cobro'] ?? 0)
            : 0;

        return $data;
    }
}
