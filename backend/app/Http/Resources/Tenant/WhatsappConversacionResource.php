<?php

declare(strict_types=1);

namespace App\Http\Resources\Tenant;

use App\Models\Tenant\WhatsappConversacion;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Una fila de la bandeja (spec tenant/031, RN-55). El detalle con los mensajes lo arma el
 * controlador encima de esto.
 *
 * @mixin WhatsappConversacion
 */
class WhatsappConversacionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $ultimo = $this->relationLoaded('ultimoMensaje') ? $this->ultimoMensaje : null;

        return [
            'id_conversacion' => $this->id_conversacion,
            'nombre' => $this->cliente?->nombreConNegocio() ?? $this->nombre_perfil ?? $this->telefono ?? 'Sin nombre',
            'telefono' => $this->telefono,
            'id_cliente' => $this->id_cliente,
            // spec tenant/047, D-42: la tiendita morada es para los números de un cliente registrado.
            'es_cliente' => $this->id_cliente !== null,
            // D-42 y D-43: los no leídos y hasta cuándo se le puede escribir; solo los trae la lista.
            'no_leidos' => $this->when(isset($this->no_leidos), fn () => (int) $this->no_leidos),
            'ventana_vence_en' => $this->when(
                array_key_exists('ultima_entrada', $this->resource->getAttributes()),
                fn () => $this->ultima_entrada !== null
                    ? Carbon::parse($this->ultima_entrada)->addHours(WhatsappConversacion::VENTANA_HORAS)->toIso8601String()
                    : null,
            ),
            // spec tenant/049, RN-55: la etapa comercial de quien todavía no es cliente.
            'estado_comercial' => $this->id_cliente === null ? $this->estado_comercial : null,
            'hoja_comercial' => $this->when(
                array_key_exists('hoja_comercial', $this->resource->getAttributes()),
                fn () => $this->hoja_comercial,
            ),
            'pide_persona' => $this->pide_persona_en !== null,
            'pide_persona_en' => $this->pide_persona_en,
            // spec 051, RN-21: por qué pasó a una persona sin que el cliente lo pidiera.
            'motivo_persona' => $this->pide_persona_en !== null ? $this->motivo_persona : null,
            // spec tenant/031 v1.9, RN-111: "Pide llamada" en la bandeja.
            'pide_llamada' => $this->pide_llamada_en !== null,
            'pide_llamada_en' => $this->pide_llamada_en,
            'bot_pausado_hasta' => $this->botPausado() ? $this->bot_pausado_hasta : null,
            'ultimo_mensaje' => $ultimo !== null ? [
                'texto' => $ultimo->texto,
                'tipo' => $ultimo->tipo,
                'entrante' => $ultimo->direccion === 'ENTRANTE',
                'enviado_en' => $ultimo->enviado_en,
            ] : null,
        ];
    }
}
