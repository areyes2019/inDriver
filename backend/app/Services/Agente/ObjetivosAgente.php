<?php

declare(strict_types=1);

namespace App\Services\Agente;

use App\Models\Tenant\AgenteObjetivo;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\Herramientas\HerramientaDeHoja;
use App\Services\Whatsapp\HojaEnvioService;
use Illuminate\Support\Collection;

/**
 * Los objetivos del cliente entre mensajes (spec tenant/050, §5.6, E3-01 y E3-02).
 *
 * Se retoman cuando el cliente vuelve a escribir: antes de cada mensaje se cierran los que llevan
 * 24 horas sin novedad y el de pedir un envío se pone al día con su hoja (confirmada, cancelada o
 * descartada). Ese objetivo no copia los datos de la hoja: lo que falta sale de la misma lista de
 * faltantes que usan las herramientas.
 */
class ObjetivosAgente
{
    public function __construct(private readonly HojaEnvioService $hojas) {}

    /**
     * Los objetivos abiertos de la conversación, ya al día, del más viejo al más nuevo.
     *
     * @return Collection<int, AgenteObjetivo>
     */
    public function abiertos(ContextoAgente $contexto): Collection
    {
        if ($contexto->conversacion === null) {
            return collect();
        }

        $abiertos = AgenteObjetivo::where('id_conversacion', $contexto->conversacion->id_conversacion)
            ->abiertos()
            ->orderBy('id_objetivo')
            ->get();

        return $abiertos->filter(fn (AgenteObjetivo $objetivo) => $this->ponerAlDia($objetivo))->values();
    }

    /**
     * Cierra el objetivo si ya no está vigente. Devuelve si sigue abierto.
     */
    public function ponerAlDia(AgenteObjetivo $objetivo): bool
    {
        if ($objetivo->updated_at !== null && $objetivo->updated_at->lt(now()->subHours(AgenteObjetivo::HORAS_SIN_NOVEDAD))) {
            $objetivo->update(['estado' => 'vencido', 'resultado' => 'Sin novedad en '.AgenteObjetivo::HORAS_SIN_NOVEDAD.' horas.']);

            return false;
        }

        $hoja = $objetivo->tipo === 'pedir_envio' && $objetivo->id_solicitud !== null ? $objetivo->hoja : null;

        if ($hoja === null) {
            return true;
        }

        if ($hoja->estado === WhatsappSolicitud::CONFIRMADA) {
            $objetivo->update([
                'estado' => 'resuelto',
                'folio' => $hoja->pedido?->numero_pedido,
                'resultado' => 'El cliente confirmó el envío'.($hoja->pedido !== null ? " {$hoja->pedido->numero_pedido}." : '.'),
            ]);

            return false;
        }

        if (in_array($hoja->estado, [WhatsappSolicitud::CANCELADA, WhatsappSolicitud::DESCARTADA], true)) {
            $objetivo->update(['estado' => 'descartado', 'resultado' => 'La hoja del envío se canceló o se descartó.']);

            return false;
        }

        return true;
    }

    /**
     * Restaura en el contexto los puntos que se ubicaron en mensajes anteriores.
     *
     * @param  Collection<int, AgenteObjetivo>  $abiertos
     */
    public function restaurarPuntos(ContextoAgente $contexto, Collection $abiertos): void
    {
        foreach ($abiertos as $objetivo) {
            $contexto->restaurarPuntos((array) $objetivo->puntos);
        }
    }

    /**
     * Guarda los puntos de la tarea en los objetivos abiertos de la conversación, para el siguiente
     * mensaje (pendiente 2 de la Fase 2).
     */
    public function guardarPuntos(ContextoAgente $contexto): void
    {
        if ($contexto->conversacion === null || $contexto->puntos() === []) {
            return;
        }

        AgenteObjetivo::where('id_conversacion', $contexto->conversacion->id_conversacion)
            ->abiertos()
            ->get()
            ->each(fn (AgenteObjetivo $objetivo) => $objetivo->update(['puntos' => $contexto->puntos()]));
    }

    /**
     * Lo que ve el modelo de un objetivo. Sin datos internos más que su identificador.
     *
     * @return array<string, mixed>
     */
    public function vista(AgenteObjetivo $objetivo, ContextoAgente $contexto): array
    {
        $faltantes = (array) $objetivo->faltantes;
        $hoja = $objetivo->tipo === 'pedir_envio' && $objetivo->id_solicitud !== null ? $objetivo->hoja : null;

        if ($hoja !== null) {
            $faltantes = array_map(
                fn (string $dato) => HerramientaDeHoja::FALTANTES[$dato] ?? $dato,
                $this->hojas->faltantes($hoja, $contexto->cliente),
            );
        }

        return array_filter([
            'id_objetivo' => $objetivo->id_objetivo,
            'tipo' => $objetivo->tipo,
            'descripcion' => $objetivo->descripcion,
            'prioridad' => $objetivo->prioridad,
            'estado' => $objetivo->estado,
            'folio' => $objetivo->folio,
            'datos_confirmados' => $hoja !== null ? 'los de la hoja de envío' : $objetivo->datos_confirmados,
            'faltantes' => $faltantes,
            'restricciones' => $objetivo->restricciones,
            'acciones_pendientes' => $objetivo->acciones_pendientes,
            'autorizaciones' => $objetivo->autorizaciones,
            'resultado' => $objetivo->resultado,
            'actualizado' => $objetivo->updated_at?->diffForHumans(),
        ], fn ($valor) => $valor !== null && $valor !== '' && $valor !== []);
    }
}
