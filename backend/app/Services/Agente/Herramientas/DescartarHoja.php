<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ResultadoHerramienta;

/**
 * Descarta la hoja abierta cuando el cliente ya no quiere el envío, como el botón Cancelar del bot
 * (spec tenant/050, §8). Solo la hoja: nunca un envío creado, que solo cancela el despachador (T-07).
 */
class DescartarHoja extends HerramientaDeHoja
{
    public function nombre(): string
    {
        return 'descartar_hoja';
    }

    public function descripcion(): string
    {
        return 'Descarta la hoja del envío que se estaba pidiendo, cuando el cliente dice que ya no lo quiere. '
            .'No cancela envíos ya creados: para eso usa pasar_a_persona con el motivo pide_cancelar.';
    }

    public function esquema(): array
    {
        return ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $hoja = $this->hojaAbierta($contexto);

        if ($hoja instanceof ResultadoHerramienta) {
            return $hoja;
        }

        $hoja->update(['estado' => WhatsappSolicitud::CANCELADA]);

        return ResultadoHerramienta::ok(['descartada' => true], ['No se creó ni se canceló ningún envío.']);
    }
}
