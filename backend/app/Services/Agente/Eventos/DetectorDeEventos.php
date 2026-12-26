<?php

declare(strict_types=1);

namespace App\Services\Agente\Eventos;

use App\Models\Tenant\AgenteAviso;
use App\Models\Tenant\ConductorEstado;
use App\Models\Tenant\ConductorMensaje;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoModificacion;
use App\Services\PedidoEstadoService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Las reglas fijas que detectan las situaciones operativas (spec tenant/050, §5.8, E5-03 y E5-06).
 *
 * Corre cada minuto y lee el estado actual de la base, no una cola de eventos: así un reinicio no
 * pierde nada y un evento que llega tarde o fuera de orden no confunde a nadie. Nunca llama a la IA
 * ni mira cada posición GPS: solo compara fechas guardadas contra los tiempos de la flotilla. Las
 * situaciones que no dejan rastro en la base (el repartidor devolvió el envío, se desconectó) las
 * registra `RegistrarAvisoDelAgente` al escuchar su evento.
 */
class DetectorDeEventos
{
    /** Solo situaciones de las últimas horas: al prender, lo viejo no inunda el Panel. */
    public const HORAS_HACIA_ATRAS = 12;

    /** Las respuestas rápidas del repartidor que dicen que no puede entregar (E5-03, evento 6). */
    public const NOTAS_DE_ENTREGA = ['No contesta el cliente', 'No encuentro la dirección'];

    /** Con el repartidor en camino a recoger o a entregar. */
    public const ESTADOS_EN_RUTA = ['TOMADO', 'ARRIBADO', 'EN_CAMINO', 'ARRIBADO_A_ENTREGA', 'EN_REGRESO'];

    public const ESTADOS_EN_ENTREGA = ['EN_CAMINO', 'ARRIBADO_A_ENTREGA'];

    public function __construct(private readonly AvisosAgente $avisos) {}

    /** @return int Cuántos avisos nuevos se registraron. */
    public function detectar(): int
    {
        $tiempos = ConfiguracionTenant::agenteEventosTiempos();

        return $this->sinRepartidor($tiempos)
            + $this->retrasos($tiempos)
            + $this->gpsPerdido($tiempos)
            + $this->desconectados()
            + $this->problemasDeEntrega()
            + $this->autorizacionesVencidas()
            + $this->cerradosConProblema();
    }

    /**
     * Eventos 1 y 8: publicado (o de vuelta para asignar a mano) y nadie lo toma.
     *
     * @param  array<string, int>  $tiempos
     */
    private function sinRepartidor(array $tiempos): int
    {
        $nuevos = 0;

        Pedido::query()
            ->whereNull('id_conductor')
            ->whereNotNull('fecha_publicacion')
            ->where(fn (Builder $q) => $q->where('estado', 'PUBLICADO')
                ->orWhere(fn (Builder $q) => $q->where('estado', 'PENDIENTE')->whereNotNull('sin_conductor_desde')))
            ->where('fecha_publicacion', '>=', $this->desde())
            ->get()
            ->each(function (Pedido $pedido) use ($tiempos, &$nuevos): void {
                $tipo = $pedido->lo_antes_posible ? AgenteAviso::SIN_REPARTIDOR : AgenteAviso::PROGRAMADO_SIN_TOMAR;
                $minutos = (int) $pedido->fecha_publicacion->diffInMinutes(now());

                if ($minutos < $tiempos[$tipo]) {
                    return;
                }

                $publicado = $this->avisos->marca($pedido->fecha_publicacion);
                $nuevos += (int) ($this->avisos->registrar($tipo, $pedido, null, (string) $publicado, [
                    'publicado' => $publicado,
                    'detalle' => "Lleva {$minutos} minutos publicado sin repartidor.",
                ]) !== null);
            });

        return $nuevos;
    }

    /**
     * Eventos 2 y 3: con repartidor, sin avanzar de estado.
     *
     * @param  array<string, int>  $tiempos
     */
    private function retrasos(array $tiempos): int
    {
        $nuevos = 0;

        Pedido::query()
            ->whereNotNull('id_conductor')
            ->whereIn('estado', [...PedidoEstadoService::ESTADOS_EN_RECOGIDA, ...self::ESTADOS_EN_ENTREGA])
            ->get()
            ->each(function (Pedido $pedido) use ($tiempos, &$nuevos): void {
                $desde = $pedido->estado_cambiado_en ?? $pedido->fecha_asignacion;

                if ($desde === null || $desde->lt($this->desde())) {
                    return;
                }

                $tipo = in_array($pedido->estado, PedidoEstadoService::ESTADOS_EN_RECOGIDA, true)
                    ? AgenteAviso::RETRASO_RECOGIDA
                    : AgenteAviso::RETRASO_ENTREGA;
                $minutos = (int) $desde->diffInMinutes(now());

                if ($minutos < $tiempos[$tipo]) {
                    return;
                }

                $nuevos += (int) ($this->avisos->registrar($tipo, $pedido, $pedido->id_conductor, $pedido->estado.':'.$this->avisos->marca($desde), [
                    'detalle' => "Lleva {$minutos} minutos en {$pedido->estado} sin avanzar.",
                ]) !== null);
            });

        return $nuevos;
    }

    /**
     * Evento 4: la app del repartidor sigue dando señal, pero no manda ubicación. Sin ninguna señal
     * es el evento 5 (desconectado).
     *
     * @param  array<string, int>  $tiempos
     */
    private function gpsPerdido(array $tiempos): int
    {
        $nuevos = 0;
        $limite = now()->subMinutes($tiempos['gps_perdido']);

        Pedido::query()
            ->whereNotNull('id_conductor')
            ->whereIn('estado', self::ESTADOS_EN_RUTA)
            ->where('estado_cambiado_en', '<=', $limite)
            ->get()
            ->each(function (Pedido $pedido) use ($limite, &$nuevos): void {
                $estado = ConductorEstado::where('id_conductor', $pedido->id_conductor)->first();

                if ($estado === null
                    || $estado->ultima_actualizacion === null
                    || $estado->ultima_actualizacion->lt($limite)
                    || ($estado->ultima_posicion_en !== null && $estado->ultima_posicion_en->gt($limite))) {
                    return;
                }

                $ultima = $this->avisos->marca($estado->ultima_posicion_en);
                $minutos = $estado->ultima_posicion_en !== null ? (int) $estado->ultima_posicion_en->diffInMinutes(now()) : null;

                $nuevos += (int) ($this->avisos->registrar(AgenteAviso::GPS_PERDIDO, $pedido, $pedido->id_conductor, (string) ($ultima ?? 'nunca'), [
                    'ultima_ubicacion' => $ultima,
                    'detalle' => $minutos !== null
                        ? "La app del repartidor sigue conectada, pero lleva {$minutos} minutos sin mandar ubicación."
                        : 'La app del repartidor sigue conectada, pero no ha mandado ubicación.',
                ]) !== null);
            });

        return $nuevos;
    }

    /**
     * Evento 5 (respaldo del que se escucha): desconectado por inactividad con un envío en curso.
     */
    public function desconectados(?int $soloConductor = null): int
    {
        $nuevos = 0;

        ConductorEstado::query()
            ->where('estado', '!=', 'ONLINE')
            ->where('motivo_desconexion', ConductorEstado::MOTIVO_INACTIVIDAD)
            ->where('ultima_desconexion', '>=', $this->desde())
            ->when($soloConductor !== null, fn (Builder $q) => $q->where('id_conductor', $soloConductor))
            ->get()
            ->each(function (ConductorEstado $estado) use (&$nuevos): void {
                Pedido::where('id_conductor', $estado->id_conductor)
                    ->whereIn('estado', self::ESTADOS_EN_RUTA)
                    ->get()
                    ->each(function (Pedido $pedido) use ($estado, &$nuevos): void {
                        $nuevos += (int) ($this->avisos->registrar(AgenteAviso::REPARTIDOR_DESCONECTADO, $pedido, $estado->id_conductor, (string) $this->avisos->marca($estado->ultima_desconexion), [
                            'detalle' => 'El repartidor dejó de dar señal y se le quitó el modo en línea con el envío en curso.',
                        ]) !== null);
                    });
            });

        return $nuevos;
    }

    /**
     * Evento 6: el repartidor avisa que no contestan o no encuentra la dirección. Desde la spec 047
     * v1.12 (§5.8 de la 050) lo escribe en el chat único, ligado a su viaje (RN-MD-50).
     */
    private function problemasDeEntrega(): int
    {
        $nuevos = 0;

        ConductorMensaje::query()
            ->where('origen', ConductorMensaje::REPARTIDOR)
            ->whereNotNull('id_pedido')
            ->whereIn('texto', self::NOTAS_DE_ENTREGA)
            ->where('created_at', '>=', $this->desde())
            ->get()
            ->each(function (ConductorMensaje $mensaje) use (&$nuevos): void {
                $pedido = Pedido::find($mensaje->id_pedido);

                if ($pedido === null || in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true)) {
                    return;
                }

                $nuevos += (int) ($this->avisos->registrar(AgenteAviso::DESTINATARIO_AUSENTE, $pedido, $pedido->id_conductor, 'mensaje'.$mensaje->id_mensaje, [
                    'detalle' => "El repartidor avisó: \"{$mensaje->texto}\".",
                ]) !== null);
            });

        return $nuevos;
    }

    /** Evento 7: la autorización de cambio de ruta venció sin respuesta. */
    private function autorizacionesVencidas(): int
    {
        $nuevos = 0;

        PedidoModificacion::query()
            ->where('estado', PedidoModificacion::EXPIRADA)
            ->where('updated_at', '>=', $this->desde())
            ->get()
            ->each(function (PedidoModificacion $modificacion) use (&$nuevos): void {
                $pedido = Pedido::find($modificacion->id_pedido);

                if ($pedido === null || in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true)) {
                    return;
                }

                $nuevos += (int) ($this->avisos->registrar(AgenteAviso::AUTORIZACION_VENCIDA, $pedido, $pedido->id_conductor, 'mod'.$modificacion->id_modificacion, [
                    'id_modificacion' => $modificacion->id_modificacion,
                    'detalle' => 'La solicitud de cambio de ruta venció sin que el cliente contestara.',
                ]) !== null);
            });

        return $nuevos;
    }

    /** Evento 9: cerrado por incidencia o devuelto; el aviso es un resumen, sin seguimiento. */
    private function cerradosConProblema(): int
    {
        $nuevos = 0;

        Pedido::query()
            ->whereIn('estado', ['INCIDENCIA', 'DEVUELTO'])
            ->where('estado_cambiado_en', '>=', $this->desde())
            ->get()
            ->each(function (Pedido $pedido) use (&$nuevos): void {
                $nuevos += (int) ($this->avisos->registrar(AgenteAviso::CERRADO_CON_PROBLEMA, $pedido, $pedido->id_conductor, $pedido->estado, [
                    'detalle' => $pedido->estado === 'INCIDENCIA' ? 'El envío se cerró por incidencia.' : 'El envío se devolvió a quien lo mandó.',
                ]) !== null);
            });

        return $nuevos;
    }

    private function desde(): Carbon
    {
        return now()->subHours(self::HORAS_HACIA_ATRAS);
    }
}
