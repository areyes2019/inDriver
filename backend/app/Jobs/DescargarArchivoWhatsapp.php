<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant as TenantModel;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\WhatsappNumero;
use App\Services\Whatsapp\ArchivosWhatsapp;
use App\Services\Whatsapp\WhatsappClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Baja de Meta la imagen o el documento que mandó un cliente y lo guarda en el almacenamiento
 * privado de la flotilla (spec tenant/047, D-47; spec 031, RN-96). Mientras corre, el chat dice
 * "Descargando imagen…". Va en la cola `whatsapp`, como el resto de lo que llega por WhatsApp.
 */
class DescargarArchivoWhatsapp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 90;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public function __construct(
        private readonly TenantModel $tenant,
        private readonly int $idNumero,
        private readonly int $idMensaje,
        private readonly string $idArchivo,
    ) {
        $this->onQueue(ProcesarMensajeWhatsapp::COLA);
    }

    public function handle(WhatsappClient $cliente, ArchivosWhatsapp $archivos): void
    {
        // Mismo cuidado que `ProcesarMensajeWhatsapp`: con `sync` el tenant ya está abierto.
        $yaInicializado = tenancy()->initialized && tenancy()->tenant?->getTenantKey() === $this->tenant->getTenantKey();

        if (! $yaInicializado) {
            tenancy()->initialize($this->tenant);
        }

        try {
            $mensaje = WhatsappMensaje::find($this->idMensaje);
            $numero = WhatsappNumero::find($this->idNumero);

            if ($mensaje === null || $numero === null || $mensaje->archivo_ruta !== null) {
                return;
            }

            $descarga = $cliente->descargarArchivo($numero, $this->idArchivo);
            $archivos->guardar($mensaje, $descarga['contenido'], $mensaje->archivo_nombre, $descarga['mime'] ?? $mensaje->archivo_mime);
        } finally {
            if (! $yaInicializado) {
                tenancy()->end();
            }
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('WhatsApp: no se pudo descargar un archivo del cliente.', [
            'id_tenant' => $this->tenant->getTenantKey(),
            'id_mensaje' => $this->idMensaje,
            'error' => $e->getMessage(),
        ]);
    }
}
