<?php

declare(strict_types=1);

namespace App\Services\Agente;

use App\Models\Tenant\AgenteObjetivo;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\Herramientas\HerramientaDeHoja;
use App\Services\Whatsapp\HojaEnvioService;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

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
    /** Los puntos ubicados duran lo que una hoja (031 RN-45): 2 horas desde el último mensaje. */
    public const MINUTOS_PUNTOS = 120;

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
     * Restaura en el contexto los puntos que se ubicaron en mensajes anteriores: los de la memoria de
     * la visita y, mientras queden, los que se guardaban en los objetivos (columna `puntos`, obsoleta
     * desde el ajuste 2 de la parte 3c; no borrar todavía).
     *
     * @param  Collection<int, AgenteObjetivo>  $abiertos
     */
    public function restaurarPuntos(ContextoAgente $contexto, Collection $abiertos): void
    {
        foreach ($abiertos as $objetivo) {
            $contexto->restaurarPuntos((array) $objetivo->puntos);
        }

        if ($contexto->conversacion !== null) {
            $contexto->restaurarPuntos((array) $this->cache()->get($this->llavePuntos($contexto), []));
        }
    }

    /**
     * Guarda los puntos de la tarea en la memoria de la visita, para el siguiente mensaje, haya o no
     * objetivos abiertos. Cada mensaje renueva las 2 horas.
     */
    public function guardarPuntos(ContextoAgente $contexto): void
    {
        if ($contexto->conversacion === null || $contexto->puntos() === []) {
            return;
        }

        $this->cache()->put($this->llavePuntos($contexto), $contexto->puntos(), now()->addMinutes(self::MINUTOS_PUNTOS));
    }

    /**
     * El objetivo de pedir un envío ligado a la hoja: si no hay uno abierto, el servidor lo crea, o
     * liga uno abierto que todavía no tenía hoja. `null` si la hoja la atiende el bot o el cliente ya
     * tiene el máximo de objetivos abiertos.
     */
    public function asegurarPedirEnvio(ContextoAgente $contexto, WhatsappSolicitud $hoja): ?AgenteObjetivo
    {
        if ($contexto->conversacion === null || ! $hoja->exists || $hoja->esComida() || $hoja->esComercial()) {
            return null;
        }

        $abiertos = $this->abiertos($contexto);
        $objetivo = $abiertos->first(fn (AgenteObjetivo $o) => $o->tipo === 'pedir_envio' && $o->id_solicitud === $hoja->id_solicitud)
            ?? $abiertos->first(fn (AgenteObjetivo $o) => $o->tipo === 'pedir_envio' && $o->id_solicitud === null);

        if ($objetivo !== null) {
            if ($objetivo->id_solicitud === null) {
                $objetivo->update(['id_solicitud' => $hoja->id_solicitud]);
                $contexto->marcarObjetivo($objetivo->id_objetivo);
            }

            return $objetivo;
        }

        if ($abiertos->count() >= AgenteObjetivo::MAX_ABIERTOS) {
            return null;
        }

        $objetivo = AgenteObjetivo::create([
            'id_conversacion' => $contexto->conversacion->id_conversacion,
            'id_cliente' => $contexto->cliente?->id_cliente,
            'id_solicitud' => $hoja->id_solicitud,
            'tipo' => 'pedir_envio',
            'descripcion' => 'Pedir un envío',
            'prioridad' => 'normal',
            'estado' => 'esperando_informacion',
        ]);
        $contexto->marcarObjetivo($objetivo->id_objetivo);

        return $objetivo;
    }

    /** El objetivo abierto de pedir un envío ligado a esa hoja, si lo hay. */
    public function pedirEnvioDe(ContextoAgente $contexto, ?WhatsappSolicitud $hoja): ?AgenteObjetivo
    {
        if ($hoja === null || ! $hoja->exists) {
            return null;
        }

        return $this->abiertos($contexto)->first(fn (AgenteObjetivo $o) => $o->tipo === 'pedir_envio' && $o->id_solicitud === $hoja->id_solicitud);
    }

    private function cache(): Repository
    {
        return Cache::store(config('cache.default'));
    }

    private function llavePuntos(ContextoAgente $contexto): string
    {
        return 'agente:'.tenant()?->getTenantKey().':puntos:'.$contexto->conversacion?->id_conversacion;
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
