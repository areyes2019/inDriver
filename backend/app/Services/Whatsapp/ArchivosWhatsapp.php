<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Models\Tenant\WhatsappMensaje;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Guarda y borra los archivos del chat (spec tenant/047, D-45 a D-47; spec 031, RN-95 a RN-98).
 *
 * Van al disco `local`, que la tenencia ya separa por flotilla y que no tiene dirección pública
 * (RN-97): solo se entregan por `GET /whatsapp/archivos/{mensaje}`, con sesión.
 */
class ArchivosWhatsapp
{
    /** Topes del chat (decisión del 2026-12-18): 5 MB las imágenes, 20 MB los documentos. */
    public const MAX_IMAGEN_KB = 5 * 1024;

    public const MAX_DOCUMENTO_KB = 20 * 1024;

    /** Imágenes que Meta acepta como mensaje de imagen. */
    public const EXTENSIONES_IMAGEN = ['jpg', 'jpeg', 'png'];

    /** Documentos que se pueden mandar desde el Panel. */
    public const EXTENSIONES_DOCUMENTO = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt'];

    private const EXTENSION_POR_MIME = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
        // spec 031 v1.10, RN-147: los audios del cliente.
        'audio/ogg' => 'ogg',
        'audio/opus' => 'opus',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/aac' => 'aac',
        'audio/amr' => 'amr',
    ];

    /** Guarda el contenido junto al mensaje y lo anota en la fila. */
    public function guardar(WhatsappMensaje $mensaje, string $contenido, ?string $nombre, ?string $mime): void
    {
        $nombre = $this->nombreFinal($nombre, $mime, $mensaje);
        $ruta = sprintf(
            '%s/%d/%d-%s',
            WhatsappMensaje::CARPETA_ARCHIVOS,
            $mensaje->id_conversacion,
            $mensaje->id_mensaje,
            Str::slug(pathinfo($nombre, PATHINFO_FILENAME)).'.'.strtolower(pathinfo($nombre, PATHINFO_EXTENSION) ?: 'bin'),
        );

        Storage::disk('local')->put($ruta, $contenido);

        $mensaje->update([
            'archivo_ruta' => $ruta,
            'archivo_nombre' => mb_substr($nombre, 0, 255),
            'archivo_mime' => $mime !== null ? mb_substr($mime, 0, 120) : $mensaje->archivo_mime,
            'archivo_bytes' => strlen($contenido),
        ]);
    }

    /** RN-98: a los 90 días el archivo se borra; la fila se queda. */
    public function borrar(WhatsappMensaje $mensaje): void
    {
        if ($mensaje->archivo_ruta !== null) {
            Storage::disk('local')->delete($mensaje->archivo_ruta);
        }

        $mensaje->update(['archivo_ruta' => null]);
    }

    /** Las fotos del cliente llegan sin nombre: se les pone uno con la extensión de su tipo. */
    private function nombreFinal(?string $nombre, ?string $mime, WhatsappMensaje $mensaje): string
    {
        if ($nombre !== null && trim($nombre) !== '' && pathinfo($nombre, PATHINFO_EXTENSION) !== '') {
            return trim($nombre);
        }

        $prefijo = $mensaje->tipo === WhatsappMensaje::TIPO_AUDIO ? 'audio' : 'imagen';
        $base = $nombre !== null && trim($nombre) !== '' ? trim($nombre) : "{$prefijo}-{$mensaje->id_mensaje}";
        // Meta manda `audio/ogg; codecs=opus`: la extensión sale solo del tipo.
        $tipo = strtolower(trim(explode(';', $mime ?? '')[0]));

        return $base.'.'.(self::EXTENSION_POR_MIME[$tipo] ?? 'bin');
    }
}
