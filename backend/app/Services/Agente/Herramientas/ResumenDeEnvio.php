<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\Pedido;
use App\Support\HoraOperacion;

/**
 * Cómo ven las herramientas un envío: folio, estado en palabras y cuándo, sin teléfonos, sin
 * repartidor, sin comisiones ni coordenadas (spec tenant/050, §8).
 */
class ResumenDeEnvio
{
    public const ESTADOS = [
        'PENDIENTE' => 'registrado, todavía sin publicar a los repartidores',
        'PUBLICADO' => 'buscando repartidor',
        'TOMADO' => 'con repartidor asignado, va a recoger',
        'ARRIBADO' => 'el repartidor llegó a recoger',
        'EN_CAMINO' => 'en camino a entregar',
        'ARRIBADO_A_ENTREGA' => 'el repartidor llegó a entregar',
        'EN_REGRESO' => 'el repartidor regresa el paquete',
        'ENTREGADO' => 'entregado',
        'CANCELADO' => 'cancelado',
        'INCIDENCIA' => 'cerrado por una incidencia',
        'DEVUELTO' => 'devuelto',
    ];

    /**
     * @return array{folio: string, estado: string, estado_en_palabras: string, cuando: string, recogida: string, entrega: string, que_se_envia: string|null, registrado_en: string}
     */
    public function corto(Pedido $pedido): array
    {
        return [
            'folio' => (string) $pedido->numero_pedido,
            'estado' => (string) $pedido->estado,
            'estado_en_palabras' => self::ESTADOS[$pedido->estado] ?? strtolower((string) $pedido->estado),
            'cuando' => $this->cuando($pedido),
            'recogida' => (string) $pedido->direccion_recogida,
            'entrega' => (string) $pedido->direccion_entrega,
            'que_se_envia' => $pedido->descripcion_paquete,
            'registrado_en' => (string) $pedido->created_at?->setTimezone(HoraOperacion::zona())->format('Y-m-d H:i'),
        ];
    }

    private function cuando(Pedido $pedido): string
    {
        if ($pedido->lo_antes_posible || $pedido->fecha_servicio === null || $pedido->hora_desde === null) {
            return 'lo antes posible';
        }

        return 'programado: '.HoraOperacion::enPalabras($pedido->fecha_servicio->toDateString(), (string) $pedido->hora_desde);
    }
}
