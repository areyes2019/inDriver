<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\Tenant\ConductorDesconectadoPorInactividad;
use App\Events\Tenant\PedidoDevuelto;
use App\Models\Tenant\AgenteAviso;
use App\Models\Tenant\Pedido;
use App\Services\Agente\Eventos\AvisosAgente;
use App\Services\Agente\Eventos\DetectorDeEventos;
use Illuminate\Support\Facades\Log;

/**
 * Registra los avisos de las situaciones que no dejan rastro en la base para el detector (spec
 * tenant/050, §5.8, E5-03 evento 5): el repartidor devolvió el envío o se le desconectó con uno en
 * curso. Solo guarda el aviso y manda la investigación a la cola; nunca llama a la IA aquí. Si los
 * avisos están apagados no hace nada. Una falla aquí nunca tumba a quien disparó el evento.
 */
class RegistrarAvisoDelAgente
{
    public function __construct(
        private readonly AvisosAgente $avisos,
        private readonly DetectorDeEventos $detector,
    ) {}

    public function handle(PedidoDevuelto|ConductorDesconectadoPorInactividad $event): void
    {
        if (! tenancy()->initialized) {
            return;
        }

        try {
            if ($event instanceof ConductorDesconectadoPorInactividad) {
                $this->detector->desconectados($event->idConductor);

                return;
            }

            $pedido = Pedido::find($event->idPedido);

            if ($pedido !== null) {
                $this->avisos->registrar(AgenteAviso::DEVUELTO_POR_REPARTIDOR, $pedido, $event->idConductorAnterior, (string) $this->avisos->marca($pedido->fecha_publicacion), [
                    'publicado' => $this->avisos->marca($pedido->fecha_publicacion),
                    'detalle' => 'El repartidor devolvió el envío y se volvió a publicar.',
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Agente: no se pudo registrar el aviso de un evento.', ['evento' => $event::class, 'error' => $e->getMessage()]);
        }
    }
}
