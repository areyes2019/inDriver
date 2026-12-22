<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\OfertaPedidoService;

/**
 * Si hay repartidores libres en este momento, solo sí o no (spec tenant/050, §5.3 y C-06).
 */
class HayRepartidores extends HerramientaDeConsulta
{
    public function __construct(private readonly OfertaPedidoService $ofertas) {}

    public function nombre(): string
    {
        return 'hay_repartidores';
    }

    public function descripcion(): string
    {
        return 'Dice si en este momento hay repartidores en línea y libres. Solo sí o no: sin cuántos ni quiénes.';
    }

    public function esquema(): array
    {
        return $this->sinEntrada();
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        return ResultadoHerramienta::ok(
            ['hay_repartidores_libres' => $this->ofertas->hayConductoresDisponibles()],
            ['Di solo si hay o no; no digas cuántos ni quiénes, ni prometas tiempos (C-06).'],
        );
    }
}
