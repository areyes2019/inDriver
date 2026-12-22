<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\AgenteObjetivo;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\Herramienta;
use App\Services\Agente\HerramientaCondicional;
use App\Services\Agente\NivelHerramienta;
use App\Services\Agente\ResultadoCiclo;
use App\Services\Agente\ResultadoHerramienta;

/**
 * Le deja al bot de siempre un envío de comida de un restaurante (spec tenant/031 v1.18, RN-177;
 * spec 048 RN-02). Solo con el envío de comida encendido. Si ya había una hoja de envío, la pasa a
 * comida como el botón "🍔 Enviar comida" (031 RN-102), con lo que ya tenía, y cierra su objetivo.
 * El ciclo termina ahí y el mismo mensaje sigue en el bot.
 */
class PasarAlBotComida implements Herramienta, HerramientaCondicional
{
    public function nombre(): string
    {
        return 'pasar_al_bot_comida';
    }

    public function descripcion(): string
    {
        return 'Úsala cuando quien escribe manda comida de un restaurante o negocio de alimentos a su cliente: '
            .'"soy de Pizza Dely", "mando un pedido de comida", "envío de mi restaurante", "tengo un pedido de mi negocio de comida", '
            .'"es comida de mi local para un cliente". Ese envío lo atiende el sistema con sus propias preguntas: '
            .'no contestes nada después de usarla. No la uses si la persona lleva comida como paquete personal '
            .'("le llevo comida a mi mamá", "mando unos tamales a mi hermana").';
    }

    public function esquema(): array
    {
        return ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];
    }

    public function nivel(): NivelHerramienta
    {
        return NivelHerramienta::Atencion;
    }

    public function segundosLimite(): int
    {
        return 10;
    }

    public function disponible(): bool
    {
        return ConfiguracionTenant::envioComidaWhatsapp();
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        if (! $this->disponible()) {
            return ResultadoHerramienta::rechazado('COMIDA_APAGADA', 'Esta flotilla no tiene el envío de comida: atiéndelo como un envío normal.');
        }

        $hoja = $contexto->hojaAbierta();

        if ($hoja !== null && ! $hoja->esComida()) {
            if ($hoja->esComercial()) {
                return ResultadoHerramienta::rechazado('HOJA_DEL_BOT', 'Esa hoja es de prueba o de cotización y la atiende el bot de siempre.');
            }

            if ($hoja->estado === WhatsappSolicitud::CONFIRMANDO) {
                return ResultadoHerramienta::rechazado('HOJA_EN_RESUMEN', 'El cliente ya tiene el resumen de un envío. Pídele que toque Corregir o pásalo a una persona.');
            }

            $hoja->update(['sentido' => WhatsappSolicitud::COMIDA]);

            AgenteObjetivo::abiertos()
                ->where('id_solicitud', $hoja->id_solicitud)
                ->get()
                ->each(function (AgenteObjetivo $objetivo) use ($contexto): void {
                    $objetivo->update(['estado' => 'descartado', 'resultado' => 'Lo atiende el bot de comida.']);
                    $contexto->marcarObjetivo($objetivo->id_objetivo);
                });
        }

        $contexto->cederAlBot(ResultadoCiclo::COMIDA);

        return ResultadoHerramienta::ok(['lo_atiende' => 'el bot de comida'], ['No contestes: el sistema le hace al cliente las preguntas de la comida.']);
    }
}
