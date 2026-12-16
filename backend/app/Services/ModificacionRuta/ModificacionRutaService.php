<?php

declare(strict_types=1);

namespace App\Services\ModificacionRuta;

use App\Events\Tenant\ModificacionRutaActualizada;
use App\Events\Tenant\PendienteCambioRutaActualizado;
use App\Jobs\VencerModificacionRuta;
use App\Models\ConfiguracionGlobal;
use App\Models\Tenant\Auditoria;
use App\Models\Tenant\CambioRutaPendiente;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoModificacion;
use App\Models\Tenant\Usuario;
use App\Services\CambioEnvioService;
use App\Services\Seguimiento\SeguimientoEnlaceService;
use App\Support\PromocionDePedido;
use App\Support\TelefonoMexicano;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Modificar la ruta de un envío con autorización del cliente (spec tenant/046). Único lugar con la
 * máquina de estados de la solicitud: calcular, solicitar, responder, confirmar el acuerdo, vencer
 * y aplicar. Las llamadas a Google y a WhatsApp van siempre fuera de las transacciones (RN-57).
 */
class ModificacionRutaService
{
    /** RN-66: la app 1.7.0. */
    public const VERSION_MINIMA_APP = 11;

    /** RN-42, valores por omisión de la configuración global. */
    public const MINUTOS_RESPUESTA = 5;

    public const MINUTOS_TOPE = 10;

    /** El remitente ya pagó al recoger (RN-24). */
    private const MODALIDAD_REMITENTE = 'REMITENTE_PAGA_ENVIO';

    private const AVANCE_MENSAJE = ['sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4];

    private const NO_VIGENTE = 'Esta solicitud ya no está vigente; el envío sigue como estaba.';

    public function __construct(
        private readonly CalculadoraModificacion $calculadora,
        private readonly MensajesModificacion $mensajes,
        private readonly CambioEnvioService $cambios,
    ) {}

    // ── Quién y cuándo ───────────────────────────────────────────────────────────────────────────

    /**
     * Si el Panel puede ofrecer el botón (RN-65, RN-66 y §5). La falta de WhatsApp del solicitante no
     * apaga el botón: se captura en la pantalla (RN-04).
     *
     * @return array{puede: bool, codigo: string|null, mensaje: string|null}
     */
    public function disponibilidad(Pedido $pedido): array
    {
        try {
            $this->validarDisponible($pedido);
        } catch (ModificacionRechazada $e) {
            return ['puede' => false, 'codigo' => $e->codigo, 'mensaje' => $e->getMessage()];
        }

        return ['puede' => true, 'codigo' => null, 'mensaje' => null];
    }

    /** RN-03: el cliente registrado primero; si no, el WhatsApp capturado del solicitante. Nunca el del receptor. */
    public function telefonoSolicitante(Pedido $pedido): ?string
    {
        $registrado = $pedido->cliente?->telefono !== null ? TelefonoMexicano::diezDigitos((string) $pedido->cliente->telefono) : null;

        return $registrado ?? ($pedido->telefono_contratante !== null ? TelefonoMexicano::diezDigitos((string) $pedido->telefono_contratante) : null);
    }

    /** Quien recibe: sus datos viven en `telefono_solicitante` desde la spec 006 (RN-02). */
    public function telefonoReceptor(Pedido $pedido): ?string
    {
        return $pedido->telefono_solicitante !== null ? TelefonoMexicano::diezDigitos((string) $pedido->telefono_solicitante) : null;
    }

    public function pendienteDe(Pedido $pedido): ?PedidoModificacion
    {
        return PedidoModificacion::where('id_pedido_pendiente', $pedido->id_pedido)->first();
    }

    // ── Calcular y solicitar ─────────────────────────────────────────────────────────────────────

    /**
     * Lo que vería el despachador al apretar "Recalcular ruta" (§7.1). No guarda nada.
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    public function calcular(Pedido $pedido, array $datos): array
    {
        $this->validarDisponible($pedido);

        return $this->propuesta($pedido, $this->calculadora->calcular($pedido, $datos['recogida'] ?? null, $datos['entrega'] ?? null));
    }

    /**
     * Crea la solicitud y le escribe al cliente (§7.1). No cambia el envío.
     *
     * @param  array<string, mixed>  $datos
     *
     * @throws ModificacionRechazada
     */
    public function solicitar(Pedido $pedido, array $datos, Usuario $usuario): PedidoModificacion
    {
        $this->validarDisponible($pedido);

        if ($this->pendienteDe($pedido) !== null) {
            throw new ModificacionRechazada('MODIFICACION_PENDIENTE', 'Este envío ya tiene un cambio de ruta esperando respuesta.', 409);
        }

        $capturado = null;

        if ($this->telefonoSolicitante($pedido) === null) {
            $capturado = isset($datos['telefono_solicitante']) ? TelefonoMexicano::diezDigitos((string) $datos['telefono_solicitante']) : null;

            if ($capturado === null) {
                throw new ModificacionRechazada('SIN_WHATSAPP', 'Escribe el WhatsApp de quien pidió el envío para pedirle la autorización.');
            }
        }

        $calculo = $this->calculadora->calcular($pedido, $datos['recogida'] ?? null, $datos['entrega'] ?? null);
        $versionCalculada = (int) $pedido->version_ruta;
        $estadoCalculado = $pedido->estado;

        try {
            $solicitud = DB::transaction(function () use ($pedido, $datos, $usuario, $calculo, $capturado, $versionCalculada, $estadoCalculado): PedidoModificacion {
                /** @var Pedido $bloqueado */
                $bloqueado = Pedido::query()->lockForUpdate()->findOrFail($pedido->id_pedido);

                if ((int) $bloqueado->version_ruta !== $versionCalculada || $bloqueado->estado !== $estadoCalculado) {
                    throw new ModificacionRechazada('ENVIO_CAMBIO', 'El envío cambió mientras se calculaba. Vuelve a recalcular la ruta.', 409);
                }

                if ($capturado !== null) {
                    $bloqueado->telefono_contratante = $capturado;
                    $bloqueado->save();
                }

                $bloqueado->load('cliente');
                $telefonoCliente = (string) $this->telefonoSolicitante($bloqueado);
                $telefonoReceptor = $this->telefonoReceptor($bloqueado);

                return PedidoModificacion::create([
                    'uuid' => (string) Str::uuid(),
                    'id_pedido' => $bloqueado->id_pedido,
                    'id_pedido_pendiente' => $bloqueado->id_pedido,
                    'id_conductor' => $bloqueado->id_conductor,
                    'id_usuario' => $usuario->id_usuario,
                    'estado' => PedidoModificacion::PENDIENTE,
                    'paso' => PedidoModificacion::PASO_CLIENTE,
                    'motivo' => (string) $datos['motivo'],
                    'cambia_recogida' => $calculo['cambia_recogida'],
                    'cambia_entrega' => $calculo['cambia_entrega'],
                    'recogida_anterior' => $calculo['recogida_anterior'],
                    'recogida_nueva' => $calculo['recogida_nueva'],
                    'entrega_anterior' => $calculo['entrega_anterior'],
                    'entrega_nueva' => $calculo['entrega_nueva'],
                    'posicion_conductor' => $calculo['posicion_conductor'],
                    'trazo_propuesto' => $calculo['trazo_propuesto'],
                    'distancia_vigente_km' => $calculo['distancia_vigente_km'],
                    'km_consolidados_nuevos' => $calculo['km_consolidados_nuevos'],
                    'distancia_pendiente_km' => $calculo['distancia_pendiente_km'],
                    'distancia_nueva_km' => $calculo['distancia_nueva_km'],
                    'importe_anterior' => $calculo['importe_anterior'],
                    'adicional' => $calculo['adicional'],
                    'importe_nuevo' => $calculo['importe_nuevo'],
                    'tarifas' => $calculo['tarifas'],
                    'minutos_estimados' => $calculo['minutos_estimados'],
                    'modalidad_pago' => (string) $bloqueado->modalidad_pago,
                    'flujo' => $this->flujo($bloqueado, (float) $calculo['adicional']),
                    'version_ruta' => (int) $bloqueado->version_ruta,
                    'telefono_cliente' => $telefonoCliente,
                    'telefono_receptor' => $telefonoReceptor,
                    'vence_en' => now()->addMinutes($this->minutosTope()),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // RN-05: otra petición creó la pendiente en el mismo instante.
            throw new ModificacionRechazada('MODIFICACION_PENDIENTE', 'Este envío ya tiene un cambio de ruta esperando respuesta.', 409);
        }

        $this->escribirAlCliente($solicitud);

        VencerModificacionRuta::dispatch(tenant(), $solicitud->id_modificacion)->delay($solicitud->vence_en);
        $this->auditar($usuario->id_usuario, "Solicitó un cambio de ruta del pedido {$pedido->numero_pedido}");
        ModificacionRutaActualizada::emitir($solicitud->fresh('pedido'));

        return $solicitud;
    }

    public function retirar(PedidoModificacion $solicitud, Usuario $usuario): PedidoModificacion
    {
        $cerrada = $this->cerrar($solicitud, PedidoModificacion::CANCELADA, PedidoModificacion::RETIRADA);

        if ($cerrada === null) {
            throw new ModificacionRechazada('SOLICITUD_CERRADA', 'Esta solicitud ya no está pendiente.', 409);
        }

        $this->auditar($usuario->id_usuario, "Retiró el cambio de ruta del pedido {$cerrada->pedido->numero_pedido}");

        return $cerrada;
    }

    /**
     * RN-26: el despachador confirma que hay un acuerdo de pago; no significa que el dinero llegó.
     */
    public function confirmarAcuerdo(PedidoModificacion $solicitud, Usuario $usuario, ?string $observaciones): PedidoModificacion
    {
        if ($this->vencerSiToca($solicitud)) {
            throw new ModificacionRechazada('SOLICITUD_VENCIDA', 'El plazo para confirmar el acuerdo ya terminó; el envío sigue como estaba.', 409);
        }

        if (! $solicitud->estaPendiente() || $solicitud->paso !== PedidoModificacion::PASO_ACUERDO) {
            throw new ModificacionRechazada('PASO_INCORRECTO', 'Esta solicitud no está esperando la confirmación de un acuerdo.', 409);
        }

        $solicitud->update([
            'id_usuario_acuerdo' => $usuario->id_usuario,
            'acuerdo_en' => now(),
            'observaciones_acuerdo' => $observaciones !== null && trim($observaciones) !== '' ? mb_substr(trim($observaciones), 0, 255) : null,
        ]);

        $aplicada = $this->aplicar($solicitud, PedidoModificacion::CUBRE_ACUERDO);

        if ($aplicada) {
            $this->mensajes->avisar($solicitud->telefono_cliente, $this->textoConfirmacion($solicitud->fresh('pedido')));
        }

        $this->auditar($usuario->id_usuario, "Confirmó el acuerdo de pago del cambio de ruta del pedido {$solicitud->pedido->numero_pedido}");

        return $solicitud->fresh();
    }

    // ── Respuestas por WhatsApp ──────────────────────────────────────────────────────────────────

    public function esRespuesta(?string $carga): bool
    {
        return $carga !== null && str_starts_with($carga, MensajesModificacion::PREFIJO.':');
    }

    /**
     * Un botón `MR:{uuid}:{acción}` (RN-37 y RN-38). Devuelve el texto que se le contesta a quien lo
     * tocó; los avisos a otras personas salen desde aquí.
     */
    public function responder(string $carga, ?string $telefono, string $wamid): string
    {
        $partes = explode(':', $carga);
        $solicitud = count($partes) === 3 ? PedidoModificacion::with('pedido')->where('uuid', $partes[1])->first() : null;
        $accion = $partes[2] ?? '';
        $quien = $telefono !== null ? TelefonoMexicano::diezDigitos($telefono) : null;

        if ($solicitud === null || $this->vencerSiToca($solicitud) || ! $solicitud->estaPendiente()) {
            return self::NO_VIGENTE;
        }

        $esDelCliente = in_array($accion, [MensajesModificacion::AUTORIZAR, MensajesModificacion::RECHAZAR, MensajesModificacion::PAGA_RECEPTOR, MensajesModificacion::PAGO_ACUERDO], true);
        $esDelReceptor = in_array($accion, [MensajesModificacion::RECEPTOR_ACEPTA, MensajesModificacion::RECEPTOR_NO_ACEPTA], true);
        $pasoEsperado = $esDelReceptor ? PedidoModificacion::PASO_RECEPTOR : PedidoModificacion::PASO_CLIENTE;

        if ((! $esDelCliente && ! $esDelReceptor)
            || ($esDelCliente && $quien !== $solicitud->telefono_cliente)
            || ($esDelReceptor && $quien !== $solicitud->telefono_receptor)
            || $solicitud->paso !== $pasoEsperado) {
            return self::NO_VIGENTE;
        }

        $marca = $esDelReceptor
            ? ['receptor_respondio_en' => now(), 'wamid_respuesta_receptor' => $wamid]
            : ['respondida_en' => now(), 'wamid_respuesta_cliente' => $wamid];

        return match ($accion) {
            MensajesModificacion::AUTORIZAR => $this->alAutorizar($solicitud, $marca),
            MensajesModificacion::RECHAZAR => $this->alRechazar($solicitud, $marca, 'CLIENTE'),
            MensajesModificacion::PAGA_RECEPTOR => $this->alElegirReceptor($solicitud, $marca),
            MensajesModificacion::PAGO_ACUERDO => $this->alElegirAcuerdo($solicitud, $marca),
            MensajesModificacion::RECEPTOR_ACEPTA => $this->alAceptarReceptor($solicitud, $marca),
            MensajesModificacion::RECEPTOR_NO_ACEPTA => $this->alRechazar($solicitud, $marca, 'RECEPTOR'),
        };
    }

    /**
     * RN-39: con una solicitud esperando a este teléfono, el texto libre no cuenta. `null` si no hay
     * ninguna y el bot puede contestar como siempre.
     */
    public function textoSinBoton(?string $telefono): ?string
    {
        $quien = $telefono !== null ? TelefonoMexicano::diezDigitos($telefono) : null;

        if ($quien === null) {
            return null;
        }

        $esperando = PedidoModificacion::where('estado', PedidoModificacion::PENDIENTE)
            ->where('vence_en', '>', now())
            ->where(fn ($q) => $q->where(fn ($c) => $c->where('paso', PedidoModificacion::PASO_CLIENTE)->where('telefono_cliente', $quien))
                ->orWhere(fn ($r) => $r->where('paso', PedidoModificacion::PASO_RECEPTOR)->where('telefono_receptor', $quien)))
            ->exists();

        return $esperando ? 'Para responder al cambio de ruta, usa los botones del mensaje.' : null;
    }

    /** RN-42 y RN-43: los avisos de "entregado", "leído" y "falló" de los mensajes de la solicitud. */
    public function registrarEstadoMensaje(string $wamid, string $estado): void
    {
        if (! isset(self::AVANCE_MENSAJE[$estado])) {
            return;
        }

        $solicitud = PedidoModificacion::with('pedido')->where('wamid_cliente', $wamid)->orWhere('wamid_receptor', $wamid)->first();

        if ($solicitud === null) {
            return;
        }

        $campo = $solicitud->wamid_cliente === $wamid ? 'estado_mensaje_cliente' : 'estado_mensaje_receptor';

        if (self::AVANCE_MENSAJE[$estado] <= (self::AVANCE_MENSAJE[$solicitud->{$campo}] ?? 0)) {
            return;
        }

        $solicitud->{$campo} = $estado;

        if ($campo === 'estado_mensaje_cliente' && $estado !== 'failed' && $solicitud->entregado_en === null && $solicitud->estaPendiente()) {
            // RN-42: 5 minutos desde "entregado", sin pasar del tope.
            $solicitud->entregado_en = now();
            $limite = now()->addMinutes($this->minutosRespuesta());
            $solicitud->vence_en = $limite->lt($solicitud->vence_en) ? $limite : $solicitud->vence_en;
            VencerModificacionRuta::dispatch(tenant(), $solicitud->id_modificacion)->delay($solicitud->vence_en);
        }

        $solicitud->save();

        if ($campo === 'estado_mensaje_cliente' && $estado === 'failed' && $solicitud->estaPendiente() && $solicitud->paso === PedidoModificacion::PASO_CLIENTE) {
            $this->cerrar($solicitud, PedidoModificacion::CANCELADA, PedidoModificacion::MENSAJE_FALLIDO);

            return;
        }

        ModificacionRutaActualizada::emitir($solicitud);
    }

    // ── Vencimiento ──────────────────────────────────────────────────────────────────────────────

    /** Cierra la solicitud si ya pasó su plazo (RN-46). Devuelve si la venció ahora. */
    public function vencerSiToca(PedidoModificacion $solicitud): bool
    {
        if (! $solicitud->estaPendiente() || ! $solicitud->vencida()) {
            return false;
        }

        $pasoAntes = $solicitud->paso;
        $vencida = $this->cerrar($solicitud, PedidoModificacion::EXPIRADA, null);

        if ($vencida !== null && in_array($pasoAntes, [PedidoModificacion::PASO_RECEPTOR, PedidoModificacion::PASO_ACUERDO], true)) {
            // RN-47: el cliente ya había tocado un botón, así que su ventana está abierta.
            $this->mensajes->avisar($vencida->telefono_cliente, 'No se completó a tiempo; tu envío sigue igual.');
        }

        return $vencida !== null;
    }

    /** La revisión cada minuto (RN-46.2). */
    public function vencerVencidas(): int
    {
        $vencidas = 0;

        PedidoModificacion::where('estado', PedidoModificacion::PENDIENTE)
            ->where('vence_en', '<=', now())
            ->each(function (PedidoModificacion $solicitud) use (&$vencidas): void {
                $vencidas += $this->vencerSiToca($solicitud) ? 1 : 0;
            });

        return $vencidas;
    }

    // ── Lo que toca al repartidor y al envío ─────────────────────────────────────────────────────

    /**
     * RN-49: la solicitud que bloquea pasar el envío a `$estadoNuevo`, o `null`. Si ya venció, la cierra
     * aquí y deja pasar (RN-46.3). Va fuera de la transacción: vencer puede mandar un WhatsApp.
     */
    public function bloqueoPara(Pedido $pedido, string $estadoNuevo): ?PedidoModificacion
    {
        $pendiente = $this->pendienteDe($pedido);

        if ($pendiente !== null) {
            $this->vencerSiToca($pendiente);
        }

        return $this->bloqueoVigente($pedido, $estadoNuevo);
    }

    /**
     * La misma revisión sin efectos, para repetirla dentro de la transacción del cambio de estado. Una
     * pendiente cuyo plazo ya pasó no bloquea aunque todavía no se haya cerrado.
     */
    public function bloqueoVigente(Pedido $pedido, string $estadoNuevo): ?PedidoModificacion
    {
        $pendiente = $this->pendienteDe($pedido);

        if ($pendiente === null || $pendiente->vencida()) {
            return null;
        }

        $bloquea = ($pendiente->cambia_recogida && $estadoNuevo === 'EN_CAMINO')
            || ($pendiente->cambia_entrega && in_array($estadoNuevo, ['ENTREGADO', 'EN_REGRESO'], true));

        return $bloquea ? $pendiente : null;
    }

    /**
     * El error que recibe la app cuando el paso está bloqueado (RN-50).
     */
    public function errorDeBloqueo(PedidoModificacion $pendiente): ModificacionRechazada
    {
        return new ModificacionRechazada(
            'MODIFICACION_PENDIENTE',
            'Espera: la flotilla está pidiendo autorización al cliente para cambiar la ruta.',
            422,
            ['vence_en' => $pendiente->vence_en->toIso8601String()],
        );
    }

    /** RN-51: llegó al punto que se quiere cambiar mientras se espera; push "Espera instrucciones". */
    public function avisarSiLlegaAlPuntoBloqueado(Pedido $pedido): void
    {
        $pendiente = $this->pendienteDe($pedido);

        if ($pendiente === null) {
            return;
        }

        $llegoAlPunto = ($pedido->estado === 'ARRIBADO' && $pendiente->cambia_recogida)
            || ($pedido->estado === 'ARRIBADO_A_ENTREGA' && $pendiente->cambia_entrega);

        if ($llegoAlPunto) {
            ModificacionRutaActualizada::emitir($pendiente->setRelation('pedido', $pedido), ModificacionRutaActualizada::AVISO_ESPERA);
        }
    }

    /** RN-41: "Recogí" y los estados finales suben la versión de la ruta. No guarda. */
    public function alTransicionar(Pedido $pedido, string $nuevoEstado): void
    {
        if ($nuevoEstado === 'EN_CAMINO' || in_array($nuevoEstado, ['ENTREGADO', 'DEVUELTO', 'CANCELADO', 'INCIDENCIA'], true)) {
            $pedido->version_ruta = (int) $pedido->version_ruta + 1;
        }
    }

    /**
     * Al cerrarse el envío (ya guardado): la pendiente se cierra (RN-57) y, si hubo un acuerdo antes de
     * que alguien tomara el envío, nace el ajuste del repartidor que lo trabajó (RN-27).
     */
    public function alCerrarEnvio(Pedido $pedido, string $nuevoEstado): void
    {
        if (($pendiente = $this->pendienteDe($pedido)) !== null) {
            $motivo = in_array($nuevoEstado, ['CANCELADO', 'INCIDENCIA'], true) ? PedidoModificacion::ENVIO_CANCELADO : PedidoModificacion::NO_APLICABLE;
            $this->cerrar($pendiente, PedidoModificacion::CANCELADA, $motivo);
        }

        if (! in_array($nuevoEstado, ['ENTREGADO', 'DEVUELTO'], true) || $pedido->id_conductor === null) {
            return;
        }

        PedidoModificacion::where('id_pedido', $pedido->id_pedido)
            ->where('estado', PedidoModificacion::APLICADA)
            ->where('cubre_adicional', PedidoModificacion::CUBRE_ACUERDO)
            ->each(function (PedidoModificacion $solicitud) use ($pedido): void {
                $ajuste = $this->crearPendiente($solicitud, $pedido, CambioRutaPendiente::AJUSTE_REPARTIDOR);

                if ($ajuste?->wasRecentlyCreated) {
                    PendienteCambioRutaActualizado::emitir($ajuste);
                }
            });
    }

    /** RN-58: el repartidor confirmó que vio el cambio. */
    public function confirmarPorRepartidor(Pedido $pedido): void
    {
        $sinConfirmar = PedidoModificacion::where('id_pedido', $pedido->id_pedido)
            ->where('estado', PedidoModificacion::APLICADA)
            ->whereNull('confirmada_en')
            ->get();

        foreach ($sinConfirmar as $solicitud) {
            $solicitud->update(['confirmada_en' => now()]);
            ModificacionRutaActualizada::emitir($solicitud->setRelation('pedido', $pedido));
        }
    }

    /**
     * RN-30: lo que cobra el repartidor al recoger y al entregar, sin productos. Descuenta lo que
     * cubre una promoción (RN-22) y lo que va por acuerdo.
     *
     * @return array{en_recogida: float, en_entrega: float}
     */
    public function cobroConductor(Pedido $pedido): array
    {
        $base = (int) round((float) PromocionDePedido::importeACobrar($pedido) * 100);
        $receptor = (int) round((float) $pedido->adicional_receptor * 100);

        if ($pedido->modalidad_pago === self::MODALIDAD_REMITENTE) {
            return ['en_recogida' => (float) (max(0, $base - $receptor) / 100), 'en_entrega' => (float) ($receptor / 100)];
        }

        return ['en_recogida' => 0.0, 'en_entrega' => (float) ($base / 100)];
    }

    /**
     * Lo que la app necesita del cambio de ruta (§10): la pendiente, con lo que bloquea, y la última
     * aplicada que el repartidor no ha confirmado.
     *
     * @return array{pendiente: array<string, mixed>|null, por_confirmar: array<string, mixed>|null}
     */
    public function paraConductor(Pedido $pedido): array
    {
        $pendiente = $this->pendienteDe($pedido);
        $porConfirmar = PedidoModificacion::where('id_pedido', $pedido->id_pedido)
            ->where('estado', PedidoModificacion::APLICADA)
            ->whereNull('confirmada_en')
            ->latest('id_modificacion')
            ->first();

        return [
            'pendiente' => $pendiente !== null && ! $pendiente->vencida() ? [
                'uuid' => $pendiente->uuid,
                'bloquea_recogida' => $pendiente->cambia_recogida,
                'bloquea_entrega' => $pendiente->cambia_entrega,
                'vence_en' => $pendiente->vence_en->toIso8601String(),
                // RN-51: "Llamar al despachador" marca al teléfono de la flotilla.
                'telefono_flotilla' => tenant()?->telefono,
            ] : null,
            'por_confirmar' => $porConfirmar !== null ? [
                'uuid' => $porConfirmar->uuid,
                // La app muestra el texto de la dirección; las coordenadas ya vienen en el envío.
                'recogida_anterior' => $porConfirmar->recogida_anterior['direccion'] ?? null,
                'recogida_nueva' => $porConfirmar->recogida_nueva['direccion'] ?? null,
                'entrega_anterior' => $porConfirmar->entrega_anterior['direccion'] ?? null,
                'entrega_nueva' => $porConfirmar->entrega_nueva['direccion'] ?? null,
                'distancia_pendiente_km' => $porConfirmar->distancia_pendiente_km,
                'minutos_estimados' => $porConfirmar->minutos_estimados,
                'importe_anterior' => $porConfirmar->importe_anterior,
                'importe_nuevo' => $porConfirmar->importe_nuevo,
                'adicional' => $porConfirmar->adicional,
                'cubre_adicional' => $porConfirmar->cubre_adicional,
            ] : null,
        ];
    }

    /** RN-33: marcar un pendiente como cobrado o saldado. */
    public function resolverPendiente(CambioRutaPendiente $pendiente, Usuario $usuario, ?string $observaciones): CambioRutaPendiente
    {
        $resuelto = DB::transaction(function () use ($pendiente, $usuario, $observaciones): ?CambioRutaPendiente {
            /** @var CambioRutaPendiente $bloqueado */
            $bloqueado = CambioRutaPendiente::query()->lockForUpdate()->findOrFail($pendiente->id_pendiente);

            if ($bloqueado->estado !== CambioRutaPendiente::PENDIENTE) {
                return null;
            }

            $bloqueado->update([
                'estado' => CambioRutaPendiente::RESUELTO,
                'id_usuario_resuelve' => $usuario->id_usuario,
                'resuelto_en' => now(),
                'observaciones' => $observaciones !== null && trim($observaciones) !== '' ? mb_substr(trim($observaciones), 0, 255) : null,
            ]);

            return $bloqueado;
        });

        if ($resuelto === null) {
            throw new ModificacionRechazada('PENDIENTE_RESUELTO', 'Este pendiente ya estaba resuelto.', 409);
        }

        PendienteCambioRutaActualizado::emitir($resuelto);
        $this->auditar($usuario->id_usuario, "Marcó como resuelto el pendiente {$resuelto->id_pendiente} ({$resuelto->tipo}) del pedido {$resuelto->id_pedido}");

        return $resuelto;
    }

    // ── Internos ─────────────────────────────────────────────────────────────────────────────────

    /**
     * @throws ModificacionRechazada
     */
    private function validarDisponible(Pedido $pedido): void
    {
        if (! ConfiguracionTenant::modificarRutaActiva()) {
            throw new ModificacionRechazada('MODIFICACION_DESACTIVADA', 'Modificar la ruta no está activo en esta flotilla.', 403);
        }

        if (! in_array($pedido->estado, CalculadoraModificacion::ESTADOS_ENTREGA, true)) {
            throw new ModificacionRechazada('ESTADO_NO_MODIFICABLE', "Un envío en estado {$pedido->estado} ya no se puede modificar.");
        }

        if ($pedido->id_conductor !== null && (int) ($pedido->conductor?->version_app ?? 0) < self::VERSION_MINIMA_APP) {
            throw new ModificacionRechazada('APP_DESACTUALIZADA', 'El repartidor tiene una versión de la app que no soporta cambios de ruta. Pídele que actualice.');
        }
    }

    /**
     * RN-23 y RN-24: con adicional y alguien que ya pagó o que paga al recibir, el cliente elige quién
     * lo cubre.
     */
    private function flujo(Pedido $pedido, float $adicional): string
    {
        if ($adicional <= 0) {
            return PedidoModificacion::FLUJO_SIMPLE;
        }

        $remitenteYaPago = $pedido->modalidad_pago === self::MODALIDAD_REMITENTE
            && in_array($pedido->estado, CalculadoraModificacion::ESTADOS_CON_PAQUETE, true);
        $pagaElReceptor = $pedido->modalidad_pago !== self::MODALIDAD_REMITENTE;

        return $remitenteYaPago || $pagaElReceptor ? PedidoModificacion::FLUJO_OPCIONES : PedidoModificacion::FLUJO_SIMPLE;
    }

    /**
     * @param  array<string, mixed>  $calculo
     * @return array<string, mixed>
     */
    private function propuesta(Pedido $pedido, array $calculo): array
    {
        $flujo = $this->flujo($pedido, (float) $calculo['adicional']);
        $receptor = $this->telefonoReceptor($pedido);

        return [
            ...$calculo,
            'flujo' => $flujo,
            'opciones' => $flujo === PedidoModificacion::FLUJO_SIMPLE
                ? ['AUTORIZAR', 'RECHAZAR']
                : array_values(array_filter([$receptor !== null ? 'PAGA_RECEPTOR' : null, 'PAGO_ACUERDO', 'RECHAZAR'])),
            'telefono_solicitante' => $this->telefonoSolicitante($pedido),
            'telefono_receptor' => $receptor,
            'falta_telefono_solicitante' => $this->telefonoSolicitante($pedido) === null,
        ];
    }

    /**
     * Manda el primer mensaje. Si Meta lo rechaza, la solicitud se cierra y el Panel recibe el error.
     *
     * @throws ModificacionRechazada
     */
    private function escribirAlCliente(PedidoModificacion $solicitud): void
    {
        try {
            $envio = $this->mensajes->pedirAlCliente($solicitud, $solicitud->pedido, $solicitud->telefono_receptor !== null);
        } catch (RequestException|ModificacionRechazada|\RuntimeException $e) {
            Log::warning('WhatsApp: no se pudo pedir la autorización de un cambio de ruta.', [
                'id_modificacion' => $solicitud->id_modificacion,
                'error' => $e instanceof RequestException ? $e->response->json('error.message') : $e->getMessage(),
            ]);
            $this->cerrar($solicitud, PedidoModificacion::CANCELADA, PedidoModificacion::MENSAJE_FALLIDO);

            throw new ModificacionRechazada(
                'MENSAJE_FALLIDO',
                $e instanceof ModificacionRechazada ? $e->getMessage() : 'No se pudo enviar el WhatsApp al cliente. Si nunca le ha escrito a la flotilla, la plantilla tiene que estar aprobada por WhatsApp.',
            );
        }

        $solicitud->update(['wamid_cliente' => $envio['wamid'], 'via_cliente' => $envio['via'], 'estado_mensaje_cliente' => 'sent']);
    }

    /**
     * @param  array<string, mixed>  $marca
     */
    private function alAutorizar(PedidoModificacion $solicitud, array $marca): string
    {
        if ($solicitud->flujo !== PedidoModificacion::FLUJO_SIMPLE) {
            return self::NO_VIGENTE;
        }

        $solicitud->update($marca);

        return $this->aplicar($solicitud, PedidoModificacion::CUBRE_PRECIO)
            ? $this->textoConfirmacion($solicitud->fresh('pedido'))
            : $this->textoNoAplicable();
    }

    /**
     * @param  array<string, mixed>  $marca
     */
    private function alRechazar(PedidoModificacion $solicitud, array $marca, string $quien): string
    {
        $solicitud->update([...$marca, 'rechazada_por' => $quien]);

        if ($this->cerrar($solicitud, PedidoModificacion::RECHAZADA, null) === null) {
            return self::NO_VIGENTE;
        }

        if ($quien === 'RECEPTOR') {
            $this->mensajes->avisar($solicitud->telefono_cliente, 'El receptor no aceptó pagar la diferencia; tu envío sigue igual.');

            return 'Entendido, el envío sigue como estaba.';
        }

        return 'Listo, tu envío sigue igual.';
    }

    /**
     * @param  array<string, mixed>  $marca
     */
    private function alElegirReceptor(PedidoModificacion $solicitud, array $marca): string
    {
        if ($solicitud->flujo !== PedidoModificacion::FLUJO_OPCIONES || $solicitud->telefono_receptor === null) {
            return self::NO_VIGENTE;
        }

        // RN-25: mismo número, una sola solicitud; ya aceptó al elegir.
        if ($solicitud->telefono_receptor === $solicitud->telefono_cliente) {
            $solicitud->update([...$marca, 'receptor_respondio_en' => now()]);

            return $this->aplicar($solicitud, PedidoModificacion::CUBRE_RECEPTOR)
                ? $this->textoConfirmacion($solicitud->fresh('pedido'))
                : $this->textoNoAplicable();
        }

        $solicitud->update([...$marca, 'paso' => PedidoModificacion::PASO_RECEPTOR]);

        try {
            $envio = $this->mensajes->pedirAlReceptor($solicitud, $solicitud->pedido);
            $solicitud->update(['wamid_receptor' => $envio['wamid'], 'via_receptor' => $envio['via'], 'estado_mensaje_receptor' => 'sent']);
        } catch (\Throwable $e) {
            // RN-43: la solicitud sigue; el Panel ve que el mensaje al receptor falló.
            Log::warning('WhatsApp: no se pudo escribir al receptor de un cambio de ruta.', ['id_modificacion' => $solicitud->id_modificacion, 'error' => $e->getMessage()]);
            $solicitud->update(['estado_mensaje_receptor' => 'failed']);
        }

        ModificacionRutaActualizada::emitir($solicitud);

        return 'Le pedimos al receptor que acepte pagar '.$this->mensajes->dinero((float) $solicitud->adicional).' al recibir. Te avisamos.';
    }

    /**
     * @param  array<string, mixed>  $marca
     */
    private function alElegirAcuerdo(PedidoModificacion $solicitud, array $marca): string
    {
        if ($solicitud->flujo !== PedidoModificacion::FLUJO_OPCIONES) {
            return self::NO_VIGENTE;
        }

        $solicitud->update([...$marca, 'paso' => PedidoModificacion::PASO_ACUERDO]);
        ModificacionRutaActualizada::emitir($solicitud);

        return 'Gracias. La flotilla confirmará el acuerdo en unos momentos.';
    }

    /**
     * @param  array<string, mixed>  $marca
     */
    private function alAceptarReceptor(PedidoModificacion $solicitud, array $marca): string
    {
        $solicitud->update($marca);

        if (! $this->aplicar($solicitud, PedidoModificacion::CUBRE_RECEPTOR)) {
            return $this->textoNoAplicable();
        }

        $this->mensajes->avisar($solicitud->telefono_cliente, $this->textoConfirmacion($solicitud->fresh('pedido')));

        return 'Gracias. Al recibir el envío pagarás '.$this->mensajes->dinero((float) $solicitud->adicional).' adicionales al repartidor.';
    }

    /**
     * RN-54 a RN-57. Devuelve si se aplicó; si algo ya no cuadra, la cierra como `NO_APLICABLE`.
     */
    private function aplicar(PedidoModificacion $solicitud, string $cubre): bool
    {
        $resultado = DB::transaction(function () use ($solicitud, $cubre): array {
            /** @var Pedido $pedido */
            $pedido = Pedido::query()->lockForUpdate()->findOrFail($solicitud->id_pedido);
            /** @var PedidoModificacion $actual */
            $actual = PedidoModificacion::query()->lockForUpdate()->findOrFail($solicitud->id_modificacion);

            if (! $actual->estaPendiente()) {
                return ['aplicada' => false, 'cerrada' => false];
            }

            if (! $this->sigueAplicable($pedido, $actual)) {
                $this->marcarCerrada($actual, PedidoModificacion::CANCELADA, PedidoModificacion::NO_APLICABLE);

                return ['aplicada' => false, 'cerrada' => true];
            }

            $anterior = [
                'recogida' => ['direccion' => $pedido->direccion_recogida, 'lat' => (float) $pedido->latitud_recogida, 'lng' => (float) $pedido->longitud_recogida],
                'entrega' => ['direccion' => $pedido->direccion_entrega, 'lat' => (float) $pedido->latitud_entrega, 'lng' => (float) $pedido->longitud_entrega],
                'importe_envio' => (float) $pedido->importe_envio,
            ];

            if ($actual->cambia_recogida) {
                $pedido->direccion_recogida = $actual->recogida_nueva['direccion'];
                $pedido->latitud_recogida = $actual->recogida_nueva['lat'];
                $pedido->longitud_recogida = $actual->recogida_nueva['lng'];
            }

            if ($actual->cambia_entrega) {
                $pedido->direccion_entrega = $actual->entrega_nueva['direccion'];
                $pedido->latitud_entrega = $actual->entrega_nueva['lat'];
                $pedido->longitud_entrega = $actual->entrega_nueva['lng'];
            }

            $conPaquete = in_array($pedido->estado, CalculadoraModificacion::ESTADOS_CON_PAQUETE, true);
            $adicional = (float) $actual->adicional;

            $pedido->importe_envio = $actual->importe_nuevo;
            $pedido->distancia_ruta_km = $actual->distancia_nueva_km;
            $pedido->minutos_estimados = $actual->minutos_estimados;

            // RN-14: el tramo se consolida solo al aplicar.
            if ($conPaquete && $actual->posicion_conductor !== null) {
                $pedido->km_consolidados = $actual->km_consolidados_nuevos;
                $pedido->punto_consolidado = ['lat' => $actual->posicion_conductor['lat'], 'lng' => $actual->posicion_conductor['lng']];
            }

            if ($cubre === PedidoModificacion::CUBRE_RECEPTOR && $pedido->modalidad_pago === self::MODALIDAD_REMITENTE && $conPaquete) {
                $pedido->adicional_receptor = round((float) $pedido->adicional_receptor + $adicional, 2);
            }

            if ($cubre === PedidoModificacion::CUBRE_ACUERDO) {
                $pedido->adicional_acuerdo = round((float) $pedido->adicional_acuerdo + $adicional, 2);
            }

            $pedido->version_ruta = (int) $pedido->version_ruta + 1;

            if ($pedido->id_conductor !== null) {
                $this->cambios->requiereConfirmacion($pedido);
            }

            $pedido->save();

            $actual->update([
                'estado' => PedidoModificacion::APLICADA,
                'paso' => null,
                'id_pedido_pendiente' => null,
                'id_conductor' => $pedido->id_conductor,
                'cubre_adicional' => $cubre,
                'autorizada_en' => now(),
                'aplicada_en' => now(),
                'cerrada_en' => now(),
            ]);

            $this->cambios->registrarCambio($pedido, 'REUBICADO', $anterior, [
                'recogida' => ['direccion' => $pedido->direccion_recogida, 'lat' => (float) $pedido->latitud_recogida, 'lng' => (float) $pedido->longitud_recogida],
                'entrega' => ['direccion' => $pedido->direccion_entrega, 'lat' => (float) $pedido->latitud_entrega, 'lng' => (float) $pedido->longitud_entrega],
                'importe_envio' => (float) $pedido->importe_envio,
                'uuid' => $actual->uuid,
            ], 'ADMIN', $actual->id_usuario);

            $pendientes = [];

            if ($cubre === PedidoModificacion::CUBRE_ACUERDO && $adicional > 0) {
                $pendientes[] = $this->crearPendiente($actual, $pedido, CambioRutaPendiente::COBRO_CLIENTE);

                if ($pedido->id_conductor !== null) {
                    $pendientes[] = $this->crearPendiente($actual, $pedido, CambioRutaPendiente::AJUSTE_REPARTIDOR);
                }
            }

            return ['aplicada' => true, 'cerrada' => false, 'pendientes' => array_filter($pendientes)];
        });

        $solicitud->refresh()->load('pedido');

        if ($resultado['aplicada']) {
            ModificacionRutaActualizada::emitir($solicitud, $solicitud->pedido->id_conductor !== null ? ModificacionRutaActualizada::AVISO_AUTORIZADA : null);

            foreach ($resultado['pendientes'] as $pendiente) {
                PendienteCambioRutaActualizado::emitir($pendiente);
            }

            $this->actualizarSeguimiento($solicitud->pedido);
            $this->auditar($solicitud->id_usuario, "Se aplicó el cambio de ruta autorizado del pedido {$solicitud->pedido->numero_pedido}");
        } elseif ($resultado['cerrada']) {
            ModificacionRutaActualizada::emitir($solicitud);
        }

        return $resultado['aplicada'];
    }

    /** RN-54.1 y .2: el envío sigue en un estado que admite estos cambios y nadie movió la ruta. */
    private function sigueAplicable(Pedido $pedido, PedidoModificacion $solicitud): bool
    {
        if ((int) $pedido->version_ruta !== (int) $solicitud->version_ruta) {
            return false;
        }

        if ($solicitud->cambia_recogida && ! in_array($pedido->estado, CalculadoraModificacion::ESTADOS_RECOGIDA, true)) {
            return false;
        }

        return ! $solicitud->cambia_entrega || in_array($pedido->estado, CalculadoraModificacion::ESTADOS_ENTREGA, true);
    }

    /**
     * Cierra una pendiente con bloqueo, para que dos caminos (vencer y responder) no la cierren dos
     * veces. Devuelve la solicitud cerrada, o `null` si ya no estaba pendiente.
     */
    private function cerrar(PedidoModificacion $solicitud, string $estado, ?string $motivo): ?PedidoModificacion
    {
        $cerrada = DB::transaction(function () use ($solicitud, $estado, $motivo): ?PedidoModificacion {
            /** @var PedidoModificacion $actual */
            $actual = PedidoModificacion::query()->lockForUpdate()->findOrFail($solicitud->id_modificacion);

            if (! $actual->estaPendiente()) {
                return null;
            }

            $this->marcarCerrada($actual, $estado, $motivo);

            return $actual;
        });

        $solicitud->refresh()->load('pedido');

        if ($cerrada !== null) {
            ModificacionRutaActualizada::emitir($solicitud);
        }

        return $cerrada !== null ? $solicitud : null;
    }

    private function marcarCerrada(PedidoModificacion $solicitud, string $estado, ?string $motivo): void
    {
        $solicitud->update([
            'estado' => $estado,
            'paso' => null,
            'motivo_cierre' => $motivo,
            'id_pedido_pendiente' => null,
            'cerrada_en' => now(),
        ]);
    }

    private function crearPendiente(PedidoModificacion $solicitud, Pedido $pedido, string $tipo): ?CambioRutaPendiente
    {
        $esCobro = $tipo === CambioRutaPendiente::COBRO_CLIENTE;

        // RN-29: uno por tipo y por solicitud.
        return CambioRutaPendiente::firstOrCreate(
            ['id_modificacion' => $solicitud->id_modificacion, 'tipo' => $tipo],
            [
                'id_pedido' => $pedido->id_pedido,
                'id_conductor' => $esCobro ? null : $pedido->id_conductor,
                'telefono_cliente' => $esCobro ? $solicitud->telefono_cliente : null,
                'nombre_cliente' => $esCobro ? ($pedido->cliente?->nombre ?? $pedido->nombre_contratante) : null,
                'importe' => $solicitud->adicional,
                'tarifa_anterior' => $solicitud->importe_anterior,
                'tarifa_nueva' => $solicitud->importe_nuevo,
                'paga' => $esCobro ? 'CLIENTE' : 'FLOTILLA',
                'recibe' => $esCobro ? 'FLOTILLA' : 'REPARTIDOR',
                'motivo' => "Pago por acuerdo del cambio de ruta del pedido {$pedido->numero_pedido}",
                'estado' => CambioRutaPendiente::PENDIENTE,
            ],
        );
    }

    private function actualizarSeguimiento(Pedido $pedido): void
    {
        try {
            app(SeguimientoEnlaceService::class)->alCambiarRuta($pedido);
        } catch (\Throwable $e) {
            Log::warning('No se pudo actualizar el seguimiento tras un cambio de ruta.', ['id_pedido' => $pedido->id_pedido, 'error' => $e->getMessage()]);
        }
    }

    private function textoConfirmacion(PedidoModificacion $solicitud): string
    {
        $pedido = $solicitud->pedido;
        $destino = $solicitud->cambia_entrega ? (string) $pedido->direccion_entrega : (string) $pedido->direccion_recogida;
        $verbo = $solicitud->cambia_entrega ? 'va ahora a' : 'se recoge ahora en';
        $tarifa = (float) $solicitud->adicional > 0
            ? 'Total: '.$this->mensajes->dinero((float) $solicitud->importe_nuevo).' MXN.'
            : 'Sin cambio de tarifa.';

        return "Listo, tu envío {$pedido->numero_pedido} {$verbo} {$destino}. {$tarifa}";
    }

    private function textoNoAplicable(): string
    {
        return 'No pudimos aplicar el cambio; tu envío sigue como estaba. Te contactaremos.';
    }

    private function minutosRespuesta(): int
    {
        return max(1, (int) ConfiguracionGlobal::obtener(ConfiguracionGlobal::MODIFICAR_RUTA_MINUTOS_RESPUESTA, (string) self::MINUTOS_RESPUESTA));
    }

    private function minutosTope(): int
    {
        return max(1, (int) ConfiguracionGlobal::obtener(ConfiguracionGlobal::MODIFICAR_RUTA_MINUTOS_TOPE, (string) self::MINUTOS_TOPE));
    }

    private function auditar(int $idUsuario, string $descripcion): void
    {
        Auditoria::create([
            'id_usuario' => $idUsuario,
            'tabla_afectada' => 'pedido_modificaciones',
            'accion' => 'EDICION',
            'descripcion' => $descripcion,
        ]);
    }
}
