<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\Tenant\ConductorMensajeAgregado;
use App\Events\Tenant\ConductorMensajesActualizados;
use App\Events\Tenant\MensajeDeDespachoParaRepartidor;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorMensaje;
use App\Models\Tenant\Pedido;
use Illuminate\Support\Facades\RateLimiter;

/**
 * El chat único entre despacho y un repartidor (spec tenant/047 v1.10, RN-MD-20 a RN-MD-28; v1.12,
 * D-67 a D-72 y RN-MD-50 a RN-MD-58; spec 020, versiones 2026-12-23 y 2026-12-26).
 */
class ConductorMensajeService
{
    /**
     * RN-MD-54 y D-71: también a quien está desconectado; le llega por push. El mensaje queda ligado al
     * viaje que lleve en ese momento (RN-MD-50).
     */
    public function escribir(Conductor $conductor, string $texto, int $idUsuario): ConductorMensaje
    {
        $mensaje = ConductorMensaje::create([
            'id_conductor' => $conductor->id_conductor,
            'texto' => mb_substr(trim($texto), 0, ConductorMensaje::MAX_TEXTO),
            'origen' => ConductorMensaje::DESPACHADOR,
            'id_usuario' => $idUsuario,
            'id_pedido' => $this->viajeActivo($conductor)?->id_pedido,
        ])->load(['usuario', 'pedido']);

        if ($slug = tenant()?->slug) {
            ConductorMensajeAgregado::dispatch($slug, $mensaje->paraPanel());
            MensajeDeDespachoParaRepartidor::dispatch($slug, $conductor->id_conductor, $mensaje->id_mensaje, $mensaje->texto);
        }

        return $mensaje;
    }

    /**
     * Lo que escribe el repartidor: contesta o escribe primero, en todo momento (D-69). Ligado a su
     * viaje activo, o al envío que se indique (RN-MD-56, la ruta de las apps viejas).
     */
    public function escribirDelRepartidor(Conductor $conductor, string $texto, ?Pedido $pedido = null): ConductorMensaje
    {
        $this->frenar($conductor);

        // RN-MD-52: escribe primero si no hay un mensaje de despacho de hoy sin contestar.
        $escribePrimero = ! $this->hayMensajeDeDespachoSinContestar($conductor);

        $mensaje = ConductorMensaje::create([
            'id_conductor' => $conductor->id_conductor,
            'texto' => mb_substr(trim($texto), 0, ConductorMensaje::MAX_TEXTO_REPARTIDOR),
            'origen' => ConductorMensaje::REPARTIDOR,
            'id_pedido' => ($pedido ?? $this->viajeActivo($conductor))?->id_pedido,
        ])->load('pedido');

        if ($slug = tenant()?->slug) {
            // RN-MD-53: el Panel hace el tono solo cuando escribe primero.
            ConductorMensajeAgregado::dispatch($slug, [...$mensaje->paraPanel(), 'escribe_primero' => $escribePrimero]);
        }

        return $mensaje;
    }

    /**
     * RN-MD-50: el envío que lleva el repartidor; con varios, el último que tomó.
     */
    public function viajeActivo(Conductor $conductor): ?Pedido
    {
        return Pedido::query()
            ->where('id_conductor', $conductor->id_conductor)
            ->whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES)
            ->orderByDesc('fecha_asignacion')
            ->orderByDesc('id_pedido')
            ->first();
    }

    /** spec 020, RN-MD-35: la app vio en pantalla los mensajes de despacho hasta `$hastaId`. */
    public function marcarVistos(Conductor $conductor, int $hastaId): void
    {
        $ahora = now();
        $cuantos = ConductorMensaje::query()
            ->where('id_conductor', $conductor->id_conductor)
            ->where('origen', ConductorMensaje::DESPACHADOR)
            ->where('id_mensaje', '<=', $hastaId)
            ->whereNull('visto_repartidor_en')
            ->update(['visto_repartidor_en' => $ahora]);

        if ($cuantos > 0 && ($slug = tenant()?->slug)) {
            ConductorMensajesActualizados::dispatch($slug, $conductor->id_conductor, ConductorMensajesActualizados::VISTOS, $hastaId, $ahora->toIso8601String());
        }
    }

    /** spec 047, RN-MD-25: alguien abrió la tarjeta; las respuestas del repartidor quedan leídas. */
    public function marcarLeidos(Conductor $conductor): void
    {
        $cuantos = ConductorMensaje::query()
            ->where('id_conductor', $conductor->id_conductor)
            ->where('origen', ConductorMensaje::REPARTIDOR)
            ->whereNull('leido_panel_en')
            ->update(['leido_panel_en' => now()]);

        if ($cuantos > 0 && ($slug = tenant()?->slug)) {
            ConductorMensajesActualizados::dispatch($slug, $conductor->id_conductor, ConductorMensajesActualizados::LEIDOS);
        }
    }

    /** Un mensaje de despacho de hoy posterior a la última respuesta del repartidor. */
    private function hayMensajeDeDespachoSinContestar(Conductor $conductor): bool
    {
        $ultimaRespuesta = ConductorMensaje::query()
            ->where('id_conductor', $conductor->id_conductor)
            ->where('origen', ConductorMensaje::REPARTIDOR)
            ->deHoy()
            ->max('id_mensaje');

        return ConductorMensaje::query()
            ->where('id_conductor', $conductor->id_conductor)
            ->where('origen', ConductorMensaje::DESPACHADOR)
            ->deHoy()
            ->when($ultimaRespuesta !== null, fn ($q) => $q->where('id_mensaje', '>', $ultimaRespuesta))
            ->exists();
    }

    /** RN-MD-57: como mucho 10 mensajes del repartidor por minuto; después, 429. */
    private function frenar(Conductor $conductor): void
    {
        $llave = 'conductor-mensajes:'.(tenant()?->getTenantKey() ?? 'central').':'.$conductor->id_conductor;

        if (RateLimiter::tooManyAttempts($llave, ConductorMensaje::MAX_POR_MINUTO_REPARTIDOR)) {
            abort(429, ConductorMensaje::MENSAJE_FRENO);
        }

        RateLimiter::hit($llave, 60);
    }
}
