<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\PedidoEstado;
use App\Models\Tenant\PedidoSeguimiento;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\PedidoEstadoService;
use App\Services\Seguimiento\SeguimientoEnlaceService;
use App\Support\HoraOperacion;

/**
 * Estado, hitos del viaje y enlace de seguimiento de un envío de quien escribe (spec tenant/050,
 * §5.3: estado de envío, hitos y ubicación autorizada del repartidor, E1-03).
 *
 * La ubicación del repartidor nunca llega al modelo: solo el enlace de seguimiento de la spec 043,
 * que el cliente abre para ver la moto. El enlace se lee, no se crea (nace cuando un repartidor toma
 * el envío).
 */
class VerEnvio extends HerramientaDeConsulta
{
    public function __construct(
        private readonly ResumenDeEnvio $resumen,
        private readonly SeguimientoEnlaceService $seguimientos,
    ) {}

    public function nombre(): string
    {
        return 'ver_envio';
    }

    public function descripcion(): string
    {
        return 'Detalle de un envío de la persona que escribe: estado, hitos del viaje con su hora y, si ya tiene repartidor, '
            .'el enlace de seguimiento donde ve la moto en el mapa. Con folio vacío devuelve su envío activo más reciente.';
    }

    public function esquema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'folio' => ['type' => 'string', 'maxLength' => 20, 'description' => 'Folio como PED-000047, o vacío para el envío activo más reciente.'],
            ],
            'required' => ['folio'],
            'additionalProperties' => false,
        ];
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $folio = strtoupper(trim((string) $entrada['folio']));

        $pedido = $folio === ''
            ? $contexto->pedidos()->whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES)->latest('id_pedido')->first()
            : $contexto->pedidos()->where('numero_pedido', $folio)->first();

        if ($pedido === null) {
            // No se dice si el folio existe para otro cliente.
            return $folio === ''
                ? ResultadoHerramienta::sinDatos('La persona que escribe no tiene envíos en curso.')
                : ResultadoHerramienta::error('ENVIO_NO_ENCONTRADO', "No hay un envío {$folio} de esta persona.", true);
        }

        $hitos = PedidoEstado::where('id_pedido', $pedido->id_pedido)
            ->orderBy('id_estado')
            ->get()
            ->map(fn (PedidoEstado $e) => [
                'estado' => $e->estado_nuevo,
                'en_palabras' => ResumenDeEnvio::ESTADOS[$e->estado_nuevo] ?? strtolower((string) $e->estado_nuevo),
                'hora' => $e->created_at?->setTimezone(HoraOperacion::zona())->format('Y-m-d H:i'),
            ])
            ->all();

        $enlace = null;
        if (in_array($pedido->estado, SeguimientoEnlaceService::ESTADOS_CON_REPARTIDOR, true) && $this->seguimientos->aplica($pedido)) {
            $seguimiento = PedidoSeguimiento::where('id_pedido', $pedido->id_pedido)->first();
            $enlace = $seguimiento !== null ? $this->seguimientos->url($contexto->slug, $seguimiento->clave) : null;
        }

        return ResultadoHerramienta::ok([
            ...$this->resumen->corto($pedido),
            'hitos' => $hitos,
            'enlace_seguimiento' => $enlace,
        ], [
            'Nunca des la ubicación ni los datos del repartidor; si hay enlace de seguimiento, compártelo tal cual (E1-03).',
            'No prometas tiempos de llegada (C-06).',
        ]);
    }
}
