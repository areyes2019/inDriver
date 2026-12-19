<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Jobs\DescargarArchivoWhatsapp;
use App\Jobs\ProcesarMensajeWhatsapp;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\WhatsappNumero;
use App\Services\ModificacionRuta\ModificacionRutaService;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Guarda lo que llega por el webhook en la base de la flotilla dueña del número (spec tenant/031).
 *
 * Solo guarda y encola, para responderle a Meta enseguida: lo demás corre en `ProcesarMensajeWhatsapp`.
 * Un POST puede traer varias entradas, cambios y mensajes, incluso de números distintos.
 */
class ReceptorWebhook
{
    /** Los avisos de Meta pueden llegar desordenados: un "entregado" tardío no deshace un "leído". */
    private const AVANCE_ESTADO = ['sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function recibir(array $payload): void
    {
        foreach (Arr::wrap($payload['entry'] ?? []) as $entrada) {
            foreach (Arr::wrap($entrada['changes'] ?? []) as $cambio) {
                if (($cambio['field'] ?? null) === 'messages' && is_array($cambio['value'] ?? null)) {
                    $this->procesarCambio($cambio['value']);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $valor
     */
    private function procesarCambio(array $valor): void
    {
        $idTelefono = $valor['metadata']['phone_number_id'] ?? null;
        $numero = is_string($idTelefono)
            ? WhatsappNumero::with('tenant')->where('phone_number_id', $idTelefono)->where('estado', 'Activo')->first()
            : null;

        if ($numero === null) {
            Log::warning('WhatsApp: llegó un evento de un número sin conectar.', ['phone_number_id' => $idTelefono]);

            return;
        }

        if ($numero->tenant?->estado !== 'Activo') {
            Log::warning('WhatsApp: llegó un evento de una flotilla no activa.', ['id_tenant' => $numero->id_tenant]);

            return;
        }

        tenancy()->initialize($numero->tenant);

        try {
            foreach (Arr::wrap($valor['messages'] ?? []) as $mensaje) {
                $this->guardarMensaje($numero, $mensaje, Arr::wrap($valor['contacts'] ?? []));
            }

            foreach (Arr::wrap($valor['statuses'] ?? []) as $estado) {
                $this->actualizarEstado($estado);
            }
        } finally {
            tenancy()->end();
        }
    }

    /**
     * @param  array<string, mixed>  $mensaje
     * @param  array<int, array<string, mixed>>  $contactos
     */
    private function guardarMensaje(WhatsappNumero $numero, array $mensaje, array $contactos): void
    {
        $wamid = $mensaje['id'] ?? null;
        $telefono = $mensaje['from'] ?? null;
        $usuario = $mensaje['from_user_id'] ?? $telefono;

        if (! is_string($wamid) || ! is_string($usuario)) {
            Log::warning('WhatsApp: mensaje sin id o sin remitente.', ['tipo' => $mensaje['type'] ?? null]);

            return;
        }

        $contacto = collect($contactos)->first(
            fn ($c) => ($c['user_id'] ?? null) === $usuario || ($c['wa_id'] ?? null) === $telefono,
        );

        $conversacion = WhatsappConversacion::firstOrCreate(['usuario_whatsapp' => $usuario]);
        $conversacion->fill(array_filter([
            'telefono' => $telefono,
            'nombre_perfil' => $contacto['profile']['name'] ?? null,
        ]));
        $conversacion->ultimo_mensaje_en = now();
        $conversacion->save();

        $ubicacion = $mensaje['location'] ?? null;
        // Un botón de mensaje interactivo llega como `interactive.button_reply`; el de una plantilla,
        // como `button` con su `payload` (spec tenant/046, RN-37). Los dos se guardan igual.
        $boton = $mensaje['interactive']['button_reply']
            // spec tenant/031 v1.9, RN-130: la opción de una lista llega igual que un botón.
            ?? $mensaje['interactive']['list_reply']
            ?? (is_array($mensaje['button'] ?? null) ? ['id' => $mensaje['button']['payload'] ?? null, 'title' => $mensaje['button']['text'] ?? null] : null);

        // spec tenant/047, D-47 y spec 031, RN-96: la imagen o el documento se baja después, en la cola.
        // spec 031 v1.10, RN-147: el audio también, para escucharlo en el Panel.
        $tipo = (string) ($mensaje['type'] ?? 'desconocido');
        $archivo = in_array($tipo, [WhatsappMensaje::TIPO_IMAGEN, WhatsappMensaje::TIPO_DOCUMENTO, WhatsappMensaje::TIPO_AUDIO], true) && is_array($mensaje[$tipo] ?? null)
            ? $mensaje[$tipo]
            : null;

        $guardado = WhatsappMensaje::firstOrCreate(['wamid' => $wamid], [
            'id_conversacion' => $conversacion->id_conversacion,
            'direccion' => WhatsappMensaje::ENTRANTE,
            'tipo' => $tipo,
            // Un botón guarda su título como texto, para que la conversación se lea completa; un
            // archivo, su pie.
            'texto' => $mensaje['text']['body'] ?? $archivo['caption'] ?? (is_array($boton) ? ($boton['title'] ?? null) : null),
            'archivo_nombre' => is_string($archivo['filename'] ?? null) ? mb_substr($archivo['filename'], 0, 255) : null,
            'archivo_mime' => is_string($archivo['mime_type'] ?? null) ? mb_substr($archivo['mime_type'], 0, 120) : null,
            'archivo_id_meta' => is_string($archivo['id'] ?? null) ? mb_substr($archivo['id'], 0, 100) : null,
            'latitud' => is_array($ubicacion) && is_numeric($ubicacion['latitude'] ?? null) ? (float) $ubicacion['latitude'] : null,
            'longitud' => is_array($ubicacion) && is_numeric($ubicacion['longitude'] ?? null) ? (float) $ubicacion['longitude'] : null,
            'boton' => is_array($boton) && is_string($boton['id'] ?? null) ? $boton['id'] : null,
            'enviado_en' => isset($mensaje['timestamp']) ? Carbon::createFromTimestamp((int) $mensaje['timestamp']) : now(),
        ]);

        // Un reintento de Meta ya se atendió la primera vez (RN-21).
        if ($guardado->wasRecentlyCreated && is_string($archivo['id'] ?? null)) {
            DescargarArchivoWhatsapp::dispatch($numero->tenant, $numero->id_numero, $guardado->id_mensaje, $archivo['id']);
        }

        if ($guardado->wasRecentlyCreated) {
            ProcesarMensajeWhatsapp::dispatch($numero->tenant, $numero->id_numero, $guardado->id_mensaje);
        }
    }

    /**
     * Solo cambia el mensaje existente: tres avisos por mensaje no deben crear tres filas (RN-31).
     *
     * @param  array<string, mixed>  $estado
     */
    private function actualizarEstado(array $estado): void
    {
        $nuevo = $estado['status'] ?? null;

        if (! isset(self::AVANCE_ESTADO[$nuevo]) || ! is_string($estado['id'] ?? null)) {
            return;
        }

        $mensaje = WhatsappMensaje::where('wamid', $estado['id'])->first();

        if ($mensaje !== null && self::AVANCE_ESTADO[$nuevo] > (self::AVANCE_ESTADO[$mensaje->estado_envio] ?? 0)) {
            $mensaje->update(['estado_envio' => $nuevo]);
        }

        // spec tenant/046, RN-42 y RN-43: el plazo de un cambio de ruta corre desde "entregado", y un
        // "falló" al cliente lo cierra. Las plantillas no se guardan como mensaje: se busca por wamid.
        try {
            app(ModificacionRutaService::class)->registrarEstadoMensaje($estado['id'], $nuevo);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp: no se pudo registrar el estado de un mensaje de cambio de ruta.', ['error' => $e->getMessage()]);
        }
    }
}
