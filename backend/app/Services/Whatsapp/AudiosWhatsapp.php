<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\WhatsappNumero;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Deja listos los audios del cliente antes de que el bot conteste (spec tenant/031 v1.10, D33 y
 * RN-141 a RN-147). Lo que sale del audio va en `texto`, y la conversación lo lee como si el cliente
 * lo hubiera escrito. Lo que no se pudo pasar a texto queda marcado para que una persona lo atienda.
 */
class AudiosWhatsapp
{
    /** RN-144: más largo que esto no se pasa a texto. */
    public const MAX_SEGUNDOS = 120;

    /**
     * Un audio que no es OGG no dice cuánto dura: por encima de este peso se trata como largo (unos 2
     * minutos de MP3 a 128 kbps).
     */
    public const MAX_BYTES_SIN_DURACION = 2 * 1024 * 1024;

    public function __construct(
        private readonly WhatsappClient $cliente,
        private readonly ArchivosWhatsapp $archivos,
        private readonly TranscriptorAudio $transcriptor,
        private readonly DuracionAudio $duracion,
    ) {}

    /**
     * RN-149: con el interruptor apagado no se toca nada y el bot contesta la frase de siempre.
     *
     * @param  Collection<int, WhatsappMensaje>  $pendientes
     */
    public function preparar(Collection $pendientes, WhatsappNumero $numero): void
    {
        if (! ConfiguracionTenant::audiosWhatsapp()) {
            return;
        }

        $pendientes
            ->filter(fn (WhatsappMensaje $m) => $m->tipo === WhatsappMensaje::TIPO_AUDIO
                && $m->direccion === WhatsappMensaje::ENTRANTE
                && $m->audio_estado === null)
            ->each(fn (WhatsappMensaje $m) => $this->prepararUno($m, $numero));
    }

    private function prepararUno(WhatsappMensaje $mensaje, WhatsappNumero $numero): void
    {
        try {
            $contenido = $this->contenido($mensaje, $numero);
        } catch (\Throwable $e) {
            $this->marcar($mensaje, WhatsappMensaje::AUDIO_FALLO, null, 'no se pudo bajar de Meta', $e);

            return;
        }

        $segundos = $this->duracion->segundos($contenido);

        if ($segundos !== null ? $segundos > self::MAX_SEGUNDOS : strlen($contenido) > self::MAX_BYTES_SIN_DURACION) {
            $this->marcar($mensaje, WhatsappMensaje::AUDIO_LARGO, $segundos);

            return;
        }

        try {
            $resultado = $this->transcriptor->transcribir($contenido, (string) ($mensaje->archivo_mime ?? 'audio/ogg'));
        } catch (\Throwable $e) {
            $this->marcar($mensaje, WhatsappMensaje::AUDIO_FALLO, $segundos, 'Gemini no lo pasó a texto', $e);

            return;
        }

        $segundos ??= $resultado['segundos'];

        if ($resultado['texto'] === null) {
            $this->marcar($mensaje, WhatsappMensaje::AUDIO_VACIO, $segundos);

            return;
        }

        $mensaje->update([
            'texto' => mb_substr($resultado['texto'], 0, 4000),
            'audio_estado' => WhatsappMensaje::AUDIO_TRANSCRITO,
            'audio_segundos' => $segundos !== null ? (int) ceil($segundos) : null,
        ]);
    }

    /** El audio ya bajado para el Panel (RN-147) o, si todavía no, se baja aquí y se guarda. */
    private function contenido(WhatsappMensaje $mensaje, WhatsappNumero $numero): string
    {
        if ($mensaje->archivo_ruta !== null && Storage::disk('local')->exists($mensaje->archivo_ruta)) {
            return (string) Storage::disk('local')->get($mensaje->archivo_ruta);
        }

        if ($mensaje->archivo_id_meta === null) {
            throw new \RuntimeException('El mensaje no trae el id del audio en Meta.');
        }

        $descarga = $this->cliente->descargarArchivo($numero, $mensaje->archivo_id_meta);
        $this->archivos->guardar($mensaje, $descarga['contenido'], $mensaje->archivo_nombre, $descarga['mime'] ?? $mensaje->archivo_mime);

        return $descarga['contenido'];
    }

    private function marcar(WhatsappMensaje $mensaje, string $estado, ?float $segundos, ?string $motivo = null, ?\Throwable $e = null): void
    {
        $mensaje->update([
            'audio_estado' => $estado,
            'audio_segundos' => $segundos !== null ? (int) min(65535, ceil($segundos)) : null,
        ]);

        if ($motivo !== null) {
            Log::warning("WhatsApp: un audio del cliente {$motivo}.", [
                'id_mensaje' => $mensaje->id_mensaje,
                'error' => $e?->getMessage(),
            ]);
        }
    }
}
