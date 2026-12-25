<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\Tenant\NotaPedidoAgregada;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;

/**
 * Agrega notas a un envío ya creado (spec tenant/006, RN-IN-03; spec 031 v1.9, RN-126 a RN-128) y
 * avisa al Panel y al repartidor asignado.
 */
class PedidoNotaService
{
    /**
     * spec tenant/050, §5.10 (etapa 07, defecto 1): el tiempo en que la misma nota del cliente no se
     * repite. Cubre los reintentos de `ProcesarMensajeWhatsapp` (3 intentos de hasta 120 s, con 45 s de
     * espera del candado y 10 s + 30 s entre intentos: menos de 9 minutos en el peor caso).
     */
    public const MINUTOS_SIN_REPETIR = 10;

    /**
     * Solo lo que llega a nombre del cliente (el bot, el agente y `pasar_a_persona`): lo escribe una
     * máquina que se puede reintentar. Lo que escriben a propósito el despachador en el Panel o el
     * repartidor en la app (sus respuestas rápidas se repiten de verdad) se guarda siempre.
     *
     * @var list<string>
     */
    private const ORIGENES_SIN_REPETIR = [PedidoNota::CLIENTE];

    public function agregar(Pedido $pedido, string $texto, string $origen, ?int $idUsuario = null): PedidoNota
    {
        $texto = mb_substr(trim($texto), 0, PedidoNota::MAX_TEXTO);

        // La nota que ya se dejó y su aviso se quedan como estaban; no se crea otra ni se vuelve a avisar.
        if ($repetida = $this->repetidaReciente($pedido, $texto, $origen)) {
            return $repetida;
        }

        $nota = PedidoNota::create([
            'id_pedido' => $pedido->id_pedido,
            'texto' => $texto,
            'origen' => $origen,
            'id_usuario' => $idUsuario,
        ]);

        if ($slug = tenant()?->slug) {
            // RN-127: el push solo tiene sentido mientras el repartidor lleva el envío.
            $conductor = in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true) ? null : $pedido->id_conductor;

            NotaPedidoAgregada::dispatch(
                $pedido->id_pedido,
                $slug,
                $conductor,
                (string) $pedido->numero_pedido,
                $nota->texto,
                $origen,
                $nota->id_nota,
                $nota->nombreDeQuienEscribio(),
            );
        }

        return $nota;
    }

    /**
     * La misma nota (mismo texto ya recortado, mismo origen) en el mismo envío dentro de
     * `MINUTOS_SIN_REPETIR`. El texto se compara en PHP y no en SQL para que no dependa de la
     * intercalación de la base (MySQL ignora mayúsculas y espacios finales; SQLite no).
     */
    private function repetidaReciente(Pedido $pedido, string $texto, string $origen): ?PedidoNota
    {
        if (! in_array($origen, self::ORIGENES_SIN_REPETIR, true)) {
            return null;
        }

        return PedidoNota::where('id_pedido', $pedido->id_pedido)
            ->where('origen', $origen)
            ->where('created_at', '>=', now()->subMinutes(self::MINUTOS_SIN_REPETIR))
            ->latest('id_nota')
            ->get()
            ->first(fn (PedidoNota $nota) => $nota->texto === $texto);
    }
}
