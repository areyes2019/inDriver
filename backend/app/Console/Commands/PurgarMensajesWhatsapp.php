<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant as TenantCentral;
use App\Models\Tenant\WhatsappMensaje;
use App\Services\Whatsapp\ArchivosWhatsapp;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Borra el texto y los archivos de los mensajes con más de 90 días (spec tenant/031, RN-30 y RN-98). La fila se conserva:
 * el id de Meta sigue evitando duplicados.
 */
#[Signature('whatsapp:purgar-mensajes')]
#[Description('Borra el texto y los archivos de los mensajes de WhatsApp con más de 90 días')]
class PurgarMensajesWhatsapp extends Command
{
    public const RETENCION_DIAS = 90;

    public function handle(ArchivosWhatsapp $archivos): int
    {
        $limite = now()->subDays(self::RETENCION_DIAS);

        TenantCentral::all()->each(function (TenantCentral $tenant) use ($limite, $archivos) {
            tenancy()->initialize($tenant);

            // Una ubicación compartida es tan personal como el texto.
            WhatsappMensaje::where('created_at', '<', $limite)
                ->where(fn ($q) => $q->whereNotNull('texto')->orWhereNotNull('latitud'))
                ->update(['texto' => null, 'latitud' => null, 'longitud' => null]);

            // RN-98: los archivos del chat, enviados y recibidos, se van igual que los textos.
            WhatsappMensaje::where('created_at', '<', $limite)
                ->whereNotNull('archivo_ruta')
                ->each(fn (WhatsappMensaje $mensaje) => $archivos->borrar($mensaje));

            tenancy()->end();
        });

        return self::SUCCESS;
    }
}
