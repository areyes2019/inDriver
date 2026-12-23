<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\Tenant\ConductorDesconectadoPorInactividad;
use App\Events\Tenant\MensajeDeDespachoParaRepartidor;
use App\Events\Tenant\ModificacionRutaActualizada;
use App\Events\Tenant\NotaPedidoAgregada;
use App\Events\Tenant\PedidoCanceladoParaConductor;
use App\Events\Tenant\PedidoCerradoPorIncidencia;
use App\Events\Tenant\PedidoDisponible;
use App\Events\Tenant\PedidoReprogramado;
use App\Events\Tenant\PendienteCambioRutaActualizado;
use App\Events\Tenant\SaldoAcreditado;
use App\Events\Tenant\SaldoCambiado;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorDispositivo;
use App\Models\Tenant\ConductorEstado;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;
use App\Services\FcmSender;
use App\Services\RutaService;

/**
 * Respaldo de push nativo para los eventos que un conductor no puede perderse (spec tenant/018,
 * RN-04): se dispara junto con el broadcast por socket, nunca en su lugar. Centraliza aquí quién
 * debe recibir cada aviso, para que ningún controlador necesite conocer la existencia de FCM.
 * Corre de forma síncrona, en la misma petición, para no perder el contexto de tenencia.
 */
class EnviarPushSiEsCritico
{
    /** Canal de Android que la App 1.6 crea al iniciar (spec tenant/018, RN-04b; spec tenant/041, D-49). */
    public const CANAL_OFERTAS = 'ofertas-viaje';

    /** Una sola notificación de oferta a la vez: la nueva reemplaza a la anterior (RN-04b). */
    public const ETIQUETA_OFERTA = 'oferta-viaje';

    /** Canal "Avisos del viaje" de la app (spec tenant/040): el del cambio de ruta y los ajustes (spec tenant/046, §10). */
    public const CANAL_AVISOS_VIAJE = 'avisos-viaje';

    /** Ventana de la oferta (spec tenant/020, RN-03): pasado esto FCM la descarta y no llega tarde. */
    public const VIDA_OFERTA = '45s';

    /** Una posición más vieja que esto ya no dice a cuánto está el conductor de la recogida. */
    private const MINUTOS_POSICION_VIGENTE = 10;

    public function __construct(
        private readonly FcmSender $fcm,
        private readonly RutaService $rutas,
    ) {}

    public function handle(PedidoDisponible|PedidoCanceladoParaConductor|PedidoCerradoPorIncidencia|PedidoReprogramado|SaldoAcreditado|SaldoCambiado|ConductorDesconectadoPorInactividad|ModificacionRutaActualizada|PendienteCambioRutaActualizado|NotaPedidoAgregada|MensajeDeDespachoParaRepartidor $event): void
    {
        if ($event instanceof PedidoDisponible) {
            $this->avisarOferta($event);

            return;
        }

        // spec tenant/046, D-07: del cambio de ruta solo llevan push "autorizado", "espera
        // instrucciones" y los ajustes a favor del repartidor.
        if (($event instanceof ModificacionRutaActualizada && ($event->aviso === null || $event->idConductor === null))
            || ($event instanceof PendienteCambioRutaActualizado && ($event->tipo !== 'AJUSTE_REPARTIDOR' || $event->idConductor === null))
            // spec 031 v1.9, RN-127: la nota solo va al repartidor que lleva el envío, y nunca la suya propia.
            || ($event instanceof NotaPedidoAgregada && ($event->idConductor === null || $event->origen === PedidoNota::REPARTIDOR))) {
            return;
        }

        [$idsConductor, $titulo, $cuerpo, $datos] = match (true) {
            $event instanceof ConductorDesconectadoPorInactividad => [
                [$event->idConductor],
                'Te desconectamos por falta de señal',
                'Abre la app para volver a conectarte.',
                ['event_id' => $event->eventId, 'tipo' => 'conductor.desconectado'],
            ],
            $event instanceof PedidoCanceladoParaConductor => [
                [$event->idConductor],
                'Pedido cancelado',
                'Uno de tus pedidos fue cancelado.',
                ['event_id' => $event->eventId, 'tipo' => 'pedido.cancelado'],
            ],
            $event instanceof PedidoCerradoPorIncidencia => [
                [$event->idConductor],
                'Viaje cerrado por incidencia',
                'El despachador cerró tu viaje. Comunícate con él.',
                ['event_id' => $event->eventId, 'tipo' => 'pedido.incidencia'],
            ],
            $event instanceof PedidoReprogramado => [
                [$event->idConductor],
                'Pedido reprogramado',
                'La fecha de uno de tus pedidos cambió.',
                ['event_id' => $event->eventId, 'tipo' => 'pedido.reprogramado'],
            ],
            $event instanceof SaldoAcreditado => [
                [$event->idConductor],
                'Saldo acreditado',
                "Se acreditaron {$event->viajesAcreditados} viaje(s) a tu saldo.",
                ['event_id' => $event->eventId, 'tipo' => 'saldo.acreditado'],
            ],
            $event instanceof ModificacionRutaActualizada && $event->aviso === ModificacionRutaActualizada::AVISO_AUTORIZADA => [
                [$event->idConductor],
                'Cambio de ruta autorizado',
                'El cliente autorizó un cambio en tu envío. Ábrelo para ver la ruta nueva.',
                ['event_id' => $event->eventId, 'tipo' => 'pedido.modificacion', 'id_pedido' => (string) $event->idPedido],
            ],
            $event instanceof ModificacionRutaActualizada => [
                [$event->idConductor],
                'Espera instrucciones',
                'El cliente está autorizando un cambio de ruta. Espera antes de cerrar este punto.',
                ['event_id' => $event->eventId, 'tipo' => 'pedido.modificacion', 'id_pedido' => (string) $event->idPedido],
            ],
            $event instanceof PendienteCambioRutaActualizado => [
                [$event->idConductor],
                $event->estado === 'RESUELTO' ? 'Ajuste saldado' : 'Ajuste a tu favor',
                $event->estado === 'RESUELTO'
                    ? "La flotilla marcó como saldado tu ajuste de \${$event->importe}."
                    : "La flotilla te debe \${$event->importe} por un cambio de ruta.",
                ['event_id' => $event->eventId, 'tipo' => 'cambio-ruta.pendiente'],
            ],
            $event instanceof NotaPedidoAgregada => [
                [$event->idConductor],
                // spec 020, versión 2026-12-18 (b), RN-MD-10: lo del despachador se distingue del cliente.
                $event->origen === PedidoNota::DESPACHADOR ? 'Mensaje de despacho' : "Nota nueva de tu envío {$event->numeroPedido}",
                mb_substr($event->texto, 0, 150),
                ['event_id' => $event->eventId, 'tipo' => 'pedido.nota', 'id_pedido' => (string) $event->idPedido],
            ],
            // spec 020, versión 2026-12-23, RN-MD-30: la conversación general, aunque no lleve viaje.
            $event instanceof MensajeDeDespachoParaRepartidor => [
                [$event->idConductor],
                'Mensaje de despacho',
                mb_substr($event->texto, 0, 150),
                ['event_id' => $event->eventId, 'tipo' => 'conductor.mensaje', 'id_mensaje' => (string) $event->idMensaje],
            ],
            $event instanceof SaldoCambiado => [
                [$event->movimiento->id_conductor],
                'Saldo actualizado',
                "Tu saldo cambió: {$event->movimiento->monto} ({$event->movimiento->tipo}).",
                ['event_id' => $event->eventId, 'tipo' => 'saldo.cambiado'],
            ],
        };

        $tokens = ConductorDispositivo::whereIn('id_conductor', $idsConductor)->pluck('fcm_token');
        $android = $event instanceof ModificacionRutaActualizada || $event instanceof PendienteCambioRutaActualizado || $event instanceof NotaPedidoAgregada || $event instanceof MensajeDeDespachoParaRepartidor
            ? ['priority' => 'HIGH', 'notification' => ['channel_id' => self::CANAL_AVISOS_VIAJE, 'sound' => 'default', 'visibility' => 'PUBLIC']]
            : [];

        foreach ($tokens as $token) {
            $this->fcm->enviar($token, $titulo, $cuerpo, $datos, $android);
        }
    }

    /**
     * Oferta a cada conductor en línea, con su propia distancia a la recogida (spec tenant/018,
     * RN-04b; spec tenant/041, D-49): "Nuevo viaje" y "$45 · 2.3 km a la recogida" en el canal
     * "Ofertas de viaje", que flota y suena aunque la App esté cerrada.
     */
    private function avisarOferta(PedidoDisponible $event): void
    {
        $pedido = $event->pedido;
        $idsConductor = Conductor::where('disponibilidad', 'DISPONIBLE')->pluck('id_conductor')->all();
        $tokensPorConductor = ConductorDispositivo::whereIn('id_conductor', $idsConductor)->get()->groupBy('id_conductor');

        if ($tokensPorConductor->isEmpty()) {
            return;
        }

        $estados = ConductorEstado::whereIn('id_conductor', $tokensPorConductor->keys())->get()->keyBy('id_conductor');
        $datos = ['event_id' => $event->eventId, 'tipo' => 'pedido.disponible', 'id_pedido' => (string) $pedido->id_pedido];
        $android = [
            'priority' => 'HIGH',
            'ttl' => self::VIDA_OFERTA,
            'notification' => [
                'channel_id' => self::CANAL_OFERTAS,
                'tag' => self::ETIQUETA_OFERTA,
                'sound' => 'default',
                'default_vibrate_timings' => true,
                'notification_priority' => 'PRIORITY_MAX',
                'visibility' => 'PUBLIC',
            ],
        ];

        foreach ($tokensPorConductor as $idConductor => $dispositivos) {
            $cuerpo = $this->cuerpoOferta($pedido, $estados->get($idConductor));

            foreach ($dispositivos as $dispositivo) {
                $this->fcm->enviar($dispositivo->fcm_token, 'Nuevo viaje', $cuerpo, $datos, $android);
            }
        }
    }

    /**
     * "$45 · 2.3 km a la recogida"; sin distancia si no hay posición reciente del conductor o la
     * recogida no tiene coordenadas.
     */
    private function cuerpoOferta(Pedido $pedido, ?ConductorEstado $estado): string
    {
        $importe = (float) $pedido->importe_envio;
        $pago = '$'.number_format($importe, fmod($importe, 1.0) === 0.0 ? 0 : 2);

        $posicionVigente = $estado?->ultima_latitud !== null
            && $estado->ultima_posicion_en?->greaterThan(now()->subMinutes(self::MINUTOS_POSICION_VIGENTE));

        if (! $posicionVigente || $pedido->latitud_recogida === null || $pedido->longitud_recogida === null) {
            return $pago;
        }

        $metros = $this->rutas->haversineM(
            ['lat' => (float) $estado->ultima_latitud, 'lng' => (float) $estado->ultima_longitud],
            ['lat' => (float) $pedido->latitud_recogida, 'lng' => (float) $pedido->longitud_recogida],
        );

        return $pago.' · '.number_format($metros / 1000, 1).' km a la recogida';
    }
}
