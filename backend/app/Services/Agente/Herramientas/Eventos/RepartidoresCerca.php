<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas\Eventos;

use App\Models\Tenant\Conductor;
use App\Models\Tenant\Pedido;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\HerramientaDeEventos;
use App\Services\Agente\Herramientas\HerramientaDeConsulta;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\PedidoEstadoService;
use App\Services\RutaService;

/**
 * Quién podría llevar el envío del aviso (spec tenant/050, §5.8): los repartidores libres y en
 * línea, con su distancia en línea recta a la recogida si su ubicación es reciente. Solo los
 * kilómetros, nunca coordenadas.
 */
class RepartidoresCerca extends HerramientaDeConsulta implements HerramientaDeEventos
{
    /** Una ubicación más vieja que esto ya no dice dónde está. */
    public const MINUTOS_UBICACION_VIGENTE = 15;

    public const MAXIMO = 5;

    public function __construct(private readonly RutaService $rutas) {}

    public function nombre(): string
    {
        return 'repartidores_cerca';
    }

    public function descripcion(): string
    {
        return 'Repartidores libres y en línea en este momento, con su distancia en línea recta a la recogida del envío del aviso (los 5 más cercanos), y cuántos hay en total.';
    }

    public function esquema(): array
    {
        return $this->sinEntrada();
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $pedido = $contexto->aviso?->id_pedido !== null ? Pedido::find($contexto->aviso->id_pedido) : null;

        $libres = Conductor::with(['usuario', 'estadoActual'])
            ->where('disponibilidad', 'DISPONIBLE')
            ->whereHas('estadoActual', fn ($q) => $q->where('estado', 'ONLINE'))
            ->whereDoesntHave('pedidos', fn ($q) => $q->whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES))
            ->get();

        $origen = $pedido?->latitud_recogida !== null
            ? ['lat' => (float) $pedido->latitud_recogida, 'lng' => (float) $pedido->longitud_recogida]
            : null;

        $lista = $libres->map(function (Conductor $c) use ($origen) {
            $estado = $c->estadoActual;
            $vigente = $estado?->ultima_latitud !== null
                && $estado->ultima_posicion_en !== null
                && $estado->ultima_posicion_en->greaterThan(now()->subMinutes(self::MINUTOS_UBICACION_VIGENTE));

            return [
                'nombre' => trim("{$c->usuario?->nombre} {$c->usuario?->apellido_paterno}"),
                'km_a_la_recogida' => $origen !== null && $vigente
                    ? round($this->rutas->haversineM($origen, ['lat' => (float) $estado->ultima_latitud, 'lng' => (float) $estado->ultima_longitud]) / 1000, 1)
                    : null,
            ];
        })->sortBy(fn (array $r) => $r['km_a_la_recogida'] ?? PHP_FLOAT_MAX)->values();

        return ResultadoHerramienta::ok([
            'libres_en_linea' => $lista->count(),
            'mas_cercanos' => $lista->take(self::MAXIMO)->all(),
        ], ['km_a_la_recogida es en línea recta; null si no hay ubicación reciente.']);
    }
}
