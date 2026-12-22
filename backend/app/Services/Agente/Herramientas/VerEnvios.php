<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\Pedido;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\PedidoEstadoService;

/**
 * Envíos activos y los últimos envíos de quien escribe (spec tenant/050, §5.3: historial y envíos
 * activos). Solo los suyos.
 */
class VerEnvios extends HerramientaDeConsulta
{
    public const ULTIMOS = 5;

    public function __construct(private readonly ResumenDeEnvio $resumen) {}

    public function nombre(): string
    {
        return 'ver_envios';
    }

    public function descripcion(): string
    {
        return 'Envíos de la persona que escribe: los que siguen en curso y sus últimos '.self::ULTIMOS.' envíos, con folio, estado y cuándo. '
            .'Úsala para saber si tiene un envío activo o para repetir uno anterior.';
    }

    public function esquema(): array
    {
        return $this->sinEntrada();
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        if ($contexto->cliente === null && $contexto->conversacion === null) {
            return ResultadoHerramienta::sinDatos('La persona que escribe no tiene envíos con la flotilla.');
        }

        $activos = $contexto->pedidos()
            ->whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES)
            ->latest('id_pedido')
            ->get();

        $ultimos = $contexto->pedidos()
            ->latest('id_pedido')
            ->limit(self::ULTIMOS)
            ->get();

        if ($ultimos->isEmpty()) {
            return ResultadoHerramienta::sinDatos('La persona que escribe no tiene envíos con la flotilla.');
        }

        return ResultadoHerramienta::ok([
            'activos' => $activos->map(fn (Pedido $p) => $this->resumen->corto($p))->all(),
            'ultimos' => $ultimos->map(fn (Pedido $p) => $this->resumen->corto($p))->all(),
        ], [
            'Para cancelar o cambiar un envío ya creado, pasa a una persona: el despachador lo hace desde el Panel (T-07).',
            'No prometas tiempos de llegada (C-06).',
        ]);
    }
}
