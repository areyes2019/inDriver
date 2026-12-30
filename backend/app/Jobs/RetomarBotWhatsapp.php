<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant as TenantModel;
use App\Models\Tenant\WhatsappMensaje;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * spec tenant/031 v1.9, RN-138: el cliente escribió durante la pausa del bot. Si a los 10 minutos
 * ninguna persona le contestó, la pausa termina y el bot le contesta; la conversación sigue
 * marcada en la bandeja. Si alguien contestó antes, no hace nada.
 */
class RetomarBotWhatsapp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const MINUTOS = 10;

    public function __construct(
        private readonly TenantModel $tenant,
        private readonly int $idNumero,
        private readonly int $idMensaje,
    ) {
        $this->onQueue(ProcesarMensajeWhatsapp::COLA);
    }

    public function handle(): void
    {
        // Mismo cuidado que `ProcesarMensajeWhatsapp`: con `sync` corre dentro del tenant ya abierto.
        $yaInicializado = tenancy()->initialized && tenancy()->tenant?->getTenantKey() === $this->tenant->getTenantKey();

        if (! $yaInicializado) {
            tenancy()->initialize($this->tenant);
        }

        try {
            $mensaje = WhatsappMensaje::with('conversacion')->find($this->idMensaje);
            $conversacion = $mensaje?->conversacion;

            if ($conversacion === null || ! $conversacion->botPausado()) {
                return;
            }

            $contestado = WhatsappMensaje::where('id_conversacion', $conversacion->id_conversacion)
                ->where('direccion', WhatsappMensaje::SALIENTE)
                ->where('tipo', '!=', WhatsappMensaje::TIPO_AVISO)
                ->where('id_mensaje', '>', $mensaje->id_mensaje)
                ->exists();

            if ($contestado) {
                return;
            }

            $conversacion->update(['bot_pausado_hasta' => null]);
            $ultimo = (int) WhatsappMensaje::where('id_conversacion', $conversacion->id_conversacion)
                ->where('direccion', WhatsappMensaje::ENTRANTE)
                // spec 031 v1.21, RN-193: retoma por lo que escribió una persona.
                ->sinAutomaticos()
                ->max('id_mensaje');

            ProcesarMensajeWhatsapp::dispatch($this->tenant, $this->idNumero, $ultimo, true);
        } finally {
            if (! $yaInicializado) {
                tenancy()->end();
            }
        }
    }
}
