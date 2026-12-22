<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant\AgenteAviso;
use App\Models\Tenant as TenantModel;
use App\Services\Agente\Eventos\AvisosAgente;
use App\Services\Agente\Eventos\InvestigadorDeAvisos;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Investiga un aviso del agente fuera del minuto del detector (spec tenant/050, §5.8).
 *
 * Un candado por envío evita que dos trabajos atiendan el mismo envío a la vez; el otro espera y
 * vuelve. Si la API falla, se reintenta con espera creciente hasta tres veces; la última vez el
 * aviso sale con texto fijo, así que nunca se queda sin llegar al despachador. Si el trabajo se
 * pierde por un reinicio, `AvisosAgente::darSeguimiento` lo vuelve a mandar.
 */
class InvestigarAvisoAgente implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Los intentos los cuenta el aviso; esto solo deja espacio a los reintentos por candado. */
    public int $tries = 6;

    /** El ciclo corta a los 45 segundos (§6.3). */
    public int $timeout = 75;

    /** Espera creciente entre intentos por falla de la API. */
    public const ESPERAS = [30, 120, 300];

    /** Lo que espera un trabajo cuando otro tiene el envío. */
    public const ESPERA_CANDADO = 20;

    public function __construct(
        private readonly TenantModel $tenant,
        private readonly int $idAviso,
        private readonly bool $escalar = false,
    ) {}

    public function handle(InvestigadorDeAvisos $investigador): void
    {
        $yaInicializado = tenancy()->initialized && tenancy()->tenant?->getTenantKey() === $this->tenant->getTenantKey();

        if (! $yaInicializado) {
            tenancy()->initialize($this->tenant);
        }

        try {
            $this->investigar($investigador);
        } finally {
            if (! $yaInicializado) {
                tenancy()->end();
            }
        }
    }

    private function investigar(InvestigadorDeAvisos $investigador): void
    {
        $aviso = AgenteAviso::find($this->idAviso);

        if ($aviso === null || ! $aviso->abierto()) {
            return;
        }

        $candado = Cache::store(config('cache.default'))
            ->lock('agente:'.$this->tenant->getTenantKey().':aviso-envio:'.($aviso->id_pedido ?? 'a'.$aviso->id_aviso), $this->timeout + 15);

        if (! $candado->get()) {
            $this->release(self::ESPERA_CANDADO);

            return;
        }

        try {
            $aviso->refresh();
            $aviso->increment('intentos');
            $ultimo = $aviso->intentos >= AvisosAgente::MAX_INTENTOS;

            if ($investigador->investigar($aviso, $this->escalar, $ultimo) === InvestigadorDeAvisos::REINTENTAR) {
                $this->release(self::ESPERAS[min($aviso->intentos, count(self::ESPERAS)) - 1]);
            }
        } finally {
            $candado->release();
        }
    }
}
