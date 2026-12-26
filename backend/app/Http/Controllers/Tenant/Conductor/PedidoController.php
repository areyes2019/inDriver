<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Conductor;

use App\Http\Controllers\Controller;
use App\Http\Resources\Tenant\Conductor\PedidoOfertaResource;
use App\Http\Resources\Tenant\Conductor\PedidoResource;
use App\Models\Tenant\Auditoria;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoEstado;
use App\Models\Tenant\PedidoNota;
use App\Models\Tenant\PedidoOferta;
use App\Services\CambioEnvioService;
use App\Services\ConductorMensajeService;
use App\Services\ModificacionRuta\ModificacionRutaService;
use App\Services\OfertaPedidoService;
use App\Services\PedidoEstadoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PedidoController extends Controller
{
    /** Hasta cuánto después de un cambio de estado su repetición se toma como reintento (spec tenant/041, RN-32). */
    private const VENTANA_REINTENTO_MINUTOS = 10;

    public function __construct(
        private readonly PedidoEstadoService $estados,
        private readonly OfertaPedidoService $ofertas,
        private readonly CambioEnvioService $cambios,
        private readonly ModificacionRutaService $modificaciones,
    ) {}

    /**
     * Pool del conductor (spec tenant/013, tenant/020): ya no es "todo lo PUBLICADO del tenant",
     * sino sus propias ofertas vigentes en `pedido_ofertas` — así nunca ve un pedido que ya
     * rechazó, perdió, o que no le corresponde en esta ronda (RN-05).
     */
    public function disponibles(Request $request): AnonymousResourceCollection
    {
        $ofertas = PedidoOferta::where('pedido_ofertas.id_conductor', $this->conductorActual($request)->id_conductor)
            ->where('pedido_ofertas.estado', 'PENDIENTE')
            ->where('pedido_ofertas.expira_en', '>', now())
            ->with('pedido')
            // Por antigüedad del PEDIDO, no de la oferta (spec tenant/026, RN-08): cuando un
            // conductor queda libre se le ofrece toda la cola de golpe y las ofertas nacen en el
            // mismo instante, así que `ofrecida_en` no diría nada sobre quién lleva más esperando.
            ->join('pedidos', 'pedidos.id_pedido', '=', 'pedido_ofertas.id_pedido')
            ->orderBy('pedidos.created_at')
            ->select('pedido_ofertas.*')
            ->get();

        return PedidoOfertaResource::collection($ofertas);
    }

    /**
     * Restaura el pedido activo del conductor al reabrir la app; `null` si no tiene ninguno.
     */
    public function activo(Request $request): JsonResponse
    {
        $pedido = Pedido::where('id_conductor', $this->conductorActual($request)->id_conductor)
            ->whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES)
            ->first();

        if (! $pedido) {
            // response()->json(null) no produce el JSON `null` literal: Symfony sustituye un data
            // nulo por un ArrayObject vacío (`{}`) al construir la respuesta. Se fuerza el body.
            return response()->json()->setContent('null');
        }

        return response()->json(new PedidoResource($pedido));
    }

    /**
     * Resuelve la carrera con `lockForUpdate` (spec tenant/020, RN-02): dos conductores pueden
     * llegar aquí casi al mismo tiempo, pero solo uno bloquea la fila primero y la encuentra
     * `PUBLICADO`; el otro la ve ya `TOMADO` y recibe el mismo error de siempre.
     *
     * Spec tenant/041: también bloquea al conductor y revisa su pedido activo **dentro** de la
     * transacción, para que dos aceptaciones simultáneas de pedidos distintos no le dejen dos envíos
     * (RN-31). El orden es siempre pedido → conductor, el mismo de la liquidación al entregar, para
     * no cruzar bloqueos. Si el pedido ya es suyo y sigue `TOMADO`, es el reintento de una aceptación
     * cuya respuesta se perdió: responde el pedido sin efectos (RN-36).
     */
    public function aceptar(Request $request, Pedido $pedido): JsonResponse
    {
        $conductor = $this->conductorActual($request);

        [$pedido, $aceptado] = DB::transaction(function () use ($pedido, $conductor): array {
            /** @var Pedido $pedidoBloqueado */
            $pedidoBloqueado = Pedido::query()->lockForUpdate()->findOrFail($pedido->id_pedido);

            if ($pedidoBloqueado->id_conductor === $conductor->id_conductor && $pedidoBloqueado->estado === 'TOMADO') {
                return [$pedidoBloqueado, false];
            }

            /** @var Conductor $conductorBloqueado */
            $conductorBloqueado = Conductor::query()->lockForUpdate()->findOrFail($conductor->id_conductor);

            if ($conductorBloqueado->tienePedidoActivo()) {
                throw ValidationException::withMessages([
                    'estado' => 'Ya tienes un pedido activo, no puedes aceptar otro.',
                ]);
            }

            if ($pedidoBloqueado->estado !== 'PUBLICADO' || $pedidoBloqueado->id_conductor !== null) {
                throw ValidationException::withMessages([
                    'estado' => 'Este pedido ya no está disponible.',
                ]);
            }

            $pedidoBloqueado->id_conductor = $conductor->id_conductor;
            $pedidoBloqueado->id_vehiculo = $conductor->vehiculo?->id_vehiculo;

            $this->estados->transicionar($pedidoBloqueado, 'TOMADO');
            $pedidoBloqueado->save();

            $this->ofertas->cerrarPorAceptacion($pedidoBloqueado, $conductor);

            return [$pedidoBloqueado, true];
        });

        if ($aceptado) {
            $this->registrarAuditoria($request, $pedido, "El conductor aceptó el pedido {$pedido->numero_pedido}");
        }

        return response()->json(new PedidoResource($pedido));
    }

    /**
     * Rechazo explícito, sin castigo (spec tenant/020, RN-07): a diferencia de dejar expirar, no
     * cuenta para el apagado automático por 3 expiraciones seguidas.
     */
    public function rechazar(Request $request, Pedido $pedido): JsonResponse
    {
        $this->ofertas->rechazar($pedido, $this->conductorActual($request));

        $this->registrarAuditoria($request, $pedido, "El conductor rechazó la oferta del pedido {$pedido->numero_pedido}");

        return response()->json(status: 204);
    }

    /**
     * Avanza el pedido del conductor por su propia máquina de transiciones (spec tenant/013): solo
     * hacia adelante, y solo sobre su propio pedido activo.
     *
     * Desde la spec tenant/039 la App manda además dónde estaba el conductor y, en las llegadas, a
     * cuántos metros del punto y cómo se marcó. Todo es opcional: una App anterior sigue mandando
     * solo `estado`. La distancia no se valida contra ningún radio (RN-14).
     *
     * Spec tenant/041: propiedad y transición se validan sobre la fila **bloqueada** dentro de la
     * transacción, así dos toques casi simultáneos se atienden uno tras otro y el segundo ve el
     * estado que dejó el primero (RN-30). Si el pedido ya está en el estado pedido y fue este mismo
     * usuario quien lo puso hace poco, es un reintento: responde el pedido sin efectos (RN-32).
     */
    public function cambiarEstado(Request $request, Pedido $pedido): JsonResponse
    {
        $conductor = $this->conductorActual($request);
        $this->verificarPropiedad($pedido, $conductor);

        $data = $request->validate([
            'estado' => ['required', Rule::in(array_keys(PedidoEstadoService::TRANSICIONES))],
            'latitud' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitud'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitud'],
            'distancia_metros' => ['nullable', 'integer', 'between:0,1000000'],
            'forma_llegada' => ['nullable', Rule::in(['BOTON', 'GEOCERCA'])],
        ]);

        $idUsuario = (int) $request->user('conductor-token')->id_usuario;

        // spec tenant/046, RN-49: con un cambio de ruta esperando respuesta, el punto que se quiere
        // cambiar no se puede completar. Fuera de la transacción vence la solicitud si ya toca.
        if (($pendiente = $this->modificaciones->bloqueoPara($pedido, $data['estado'])) !== null) {
            throw $this->modificaciones->errorDeBloqueo($pendiente);
        }

        [$pedido, $cambiado] = DB::transaction(function () use ($pedido, $conductor, $data, $idUsuario): array {
            /** @var Pedido $bloqueado */
            $bloqueado = Pedido::query()->lockForUpdate()->findOrFail($pedido->id_pedido);
            $this->verificarPropiedad($bloqueado, $conductor);

            if ($this->esReintento($bloqueado, $data['estado'], $idUsuario)) {
                return [$bloqueado, false];
            }

            $permitidos = PedidoEstadoService::TRANSICIONES_CONDUCTOR[$bloqueado->estado] ?? [];

            if (! in_array($data['estado'], $permitidos, true)) {
                throw ValidationException::withMessages([
                    'estado' => "No se puede pasar el pedido de {$bloqueado->estado} a {$data['estado']}.",
                ]);
            }

            if (($pendiente = $this->modificaciones->bloqueoVigente($bloqueado, $data['estado'])) !== null) {
                throw $this->modificaciones->errorDeBloqueo($pendiente);
            }

            $estadoAnterior = $bloqueado->estado;

            $this->estados->transicionar($bloqueado, $data['estado']);
            $bloqueado->save();

            PedidoEstado::create([
                'id_pedido' => $bloqueado->id_pedido,
                'id_usuario' => $idUsuario,
                'estado_anterior' => $estadoAnterior,
                'estado_nuevo' => $bloqueado->estado,
                'motivo' => $data['forma_llegada'] ?? null,
                'origen' => 'CONDUCTOR',
                'latitud' => $data['latitud'] ?? null,
                'longitud' => $data['longitud'] ?? null,
                'distancia_metros' => $data['distancia_metros'] ?? null,
            ]);

            return [$bloqueado, true];
        });

        if ($cambiado) {
            $this->registrarAuditoria($request, $pedido, "Cambio de estado del pedido {$pedido->numero_pedido} a {$data['estado']} (conductor)");
        }

        return response()->json(new PedidoResource($pedido));
    }

    /**
     * ¿Es la repetición de un cambio que ya se hizo? (spec tenant/041, RN-32). Los estados solo
     * avanzan, así que un pedido que ya está en `$estado` y cuya última fila de la bitácora la
     * escribió este usuario hace menos de la ventana, solo puede ser el mismo toque repetido.
     */
    private function esReintento(Pedido $pedido, string $estado, int $idUsuario): bool
    {
        if ($pedido->estado !== $estado) {
            return false;
        }

        $ultimo = PedidoEstado::query()
            ->where('id_pedido', $pedido->id_pedido)
            ->orderByDesc('id_estado')
            ->first();

        return $ultimo !== null
            && $ultimo->estado_nuevo === $estado
            && (int) $ultimo->id_usuario === $idUsuario
            && $ultimo->created_at->greaterThanOrEqualTo(now()->subMinutes(self::VENTANA_REINTENTO_MINUTOS));
    }

    /**
     * El conductor cancela en En recogida: el pedido regresa a `PUBLICADO` para que lo tomen otros
     * (spec tenant/006). No escribe `fecha_cancelacion`, así que la auditoría es lo que deja
     * constancia de quién canceló y en qué estado iba.
     */
    public function cancelar(Request $request, Pedido $pedido): JsonResponse
    {
        $conductor = $this->conductorActual($request);

        $this->verificarPropiedad($pedido, $conductor);

        $estadoAnterior = $pedido->estado;
        $devuelto = $this->estados->devolverPorConductor($pedido, $conductor);

        $this->registrarAuditoria(
            $request,
            $devuelto,
            "El conductor {$conductor->id_conductor} canceló el pedido {$devuelto->numero_pedido} en {$estadoAnterior}; regresó a PUBLICADO",
        );

        return response()->json(new PedidoResource($devuelto));
    }

    /**
     * El "ack" del sistema (spec tenant/022, RN-03/RN-16): confirma que la App vio el último
     * cambio (cancelación, reprogramación o reubicación) que le tocaba a este pedido.
     */
    public function notificado(Request $request, Pedido $pedido): JsonResponse
    {
        $this->cambios->confirmar($this->conductorActual($request), $pedido);
        $this->modificaciones->confirmarPorRepartidor($pedido);

        return response()->json(status: 204);
    }

    /**
     * spec tenant/020, versión 2026-12-18 (b), RN-MD-11 y RN-MD-12: la respuesta del viaje de las apps
     * 1.8.1 y anteriores. Desde la spec 047 v1.12 (RN-MD-56) se guarda en el chat único, ligada a este
     * envío, y no en `pedido_notas`.
     */
    public function responderNota(Request $request, Pedido $pedido, ConductorMensajeService $mensajes): JsonResponse
    {
        $conductor = $this->conductorActual($request);
        $this->verificarPropiedad($pedido, $conductor);

        if (in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true)) {
            abort(409, 'Este envío ya terminó.');
        }

        $datos = $request->validate([
            'texto' => ['required', 'string', 'max:'.PedidoNota::MAX_TEXTO_REPARTIDOR],
        ], [
            'texto.required' => 'Escribe la respuesta.',
            'texto.max' => 'La respuesta no puede pasar de '.PedidoNota::MAX_TEXTO_REPARTIDOR.' caracteres.',
        ]);

        $mensajes->escribirDelRepartidor($conductor, $datos['texto'], $pedido);

        return response()->json(new PedidoResource($pedido->fresh()), 201);
    }

    private function conductorActual(Request $request): Conductor
    {
        return $request->user('conductor-token')->conductor;
    }

    private function verificarPropiedad(Pedido $pedido, Conductor $conductor): void
    {
        if ($pedido->id_conductor !== $conductor->id_conductor) {
            abort(403, 'Este pedido no te pertenece.');
        }
    }

    private function registrarAuditoria(Request $request, Pedido $pedido, string $descripcion): void
    {
        Auditoria::create([
            'id_usuario' => $request->user('conductor-token')->id_usuario,
            'tabla_afectada' => 'pedidos',
            'accion' => 'CAMBIO_ESTADO',
            'descripcion' => $descripcion,
        ]);
    }
}
