<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\Tenant\ConductorMensajeAgregado;
use App\Events\Tenant\ConductorMensajesActualizados;
use App\Events\Tenant\MensajeDeDespachoParaRepartidor;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorMensaje;
use Illuminate\Validation\ValidationException;

/**
 * La conversación general entre despacho y un repartidor, sin envío (spec tenant/047 v1.10,
 * RN-MD-20 a RN-MD-28; spec 020, versión 2026-12-23, RN-MD-30 a RN-MD-36).
 */
class ConductorMensajeService
{
    /** RN-MD-22: solo a quien está conectado (tiene globo en el mapa). */
    public function escribir(Conductor $conductor, string $texto, int $idUsuario): ConductorMensaje
    {
        if ($conductor->estadoActual?->estado !== 'ONLINE') {
            throw ValidationException::withMessages(['texto' => 'El repartidor no está conectado; no se le puede escribir.']);
        }

        $mensaje = ConductorMensaje::create([
            'id_conductor' => $conductor->id_conductor,
            'texto' => mb_substr(trim($texto), 0, ConductorMensaje::MAX_TEXTO),
            'origen' => ConductorMensaje::DESPACHADOR,
            'id_usuario' => $idUsuario,
        ])->load('usuario');

        if ($slug = tenant()?->slug) {
            ConductorMensajeAgregado::dispatch($slug, $mensaje->paraPanel());
            MensajeDeDespachoParaRepartidor::dispatch($slug, $conductor->id_conductor, $mensaje->id_mensaje, $mensaje->texto);
        }

        return $mensaje;
    }

    /** spec 020, RN-MD-34: el repartidor solo contesta; sin mensaje de despacho de hoy, no hay a qué. */
    public function responder(Conductor $conductor, string $texto): ConductorMensaje
    {
        $hayMensajeDeHoy = ConductorMensaje::query()
            ->where('id_conductor', $conductor->id_conductor)
            ->where('origen', ConductorMensaje::DESPACHADOR)
            ->deHoy()
            ->exists();

        if (! $hayMensajeDeHoy) {
            abort(409, 'Despacho no te ha escrito hoy.');
        }

        $mensaje = ConductorMensaje::create([
            'id_conductor' => $conductor->id_conductor,
            'texto' => mb_substr(trim($texto), 0, ConductorMensaje::MAX_TEXTO_REPARTIDOR),
            'origen' => ConductorMensaje::REPARTIDOR,
        ]);

        if ($slug = tenant()?->slug) {
            ConductorMensajeAgregado::dispatch($slug, $mensaje->paraPanel());
        }

        return $mensaje;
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
}
