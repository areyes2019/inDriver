<?php

declare(strict_types=1);

namespace App\Http\Resources\Tenant;

use App\Events\Tenant\ModificacionRutaActualizada;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;
use App\Support\PromocionDePedido;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Pedido
 */
class PedidoResource extends JsonResource
{
    /**
     * spec 047 v1.1, RN-MD-05: lo que marca el viaje en la lista hasta que se abre su ficha. Desde la
     * v1.12 (RN-MD-55) solo las notas del cliente; las respuestas del repartidor cuentan en el botón 💬.
     */
    public const ORIGENES_QUE_MARCAN = [PedidoNota::CLIENTE];

    /**
     * Una nota tal como la pinta el Panel (spec 047 v1.1, RN-MD-04).
     *
     * @return array{id_nota: int, texto: string, origen: string, nombre_usuario: string|null, visto_en: string|null, created_at: string|null}
     */
    public static function nota(PedidoNota $nota): array
    {
        return [
            'id_nota' => $nota->id_nota,
            'texto' => $nota->texto,
            'origen' => $nota->origen,
            'nombre_usuario' => $nota->nombreDeQuienEscribio(),
            'visto_en' => $nota->visto_en?->toIso8601String(),
            'created_at' => $nota->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id_pedido' => $this->id_pedido,
            'numero_pedido' => $this->numero_pedido,
            'id_cliente' => $this->id_cliente,
            // spec tenant/048, D-02: con el negocio, si lo tiene.
            'cliente_nombre' => $this->cliente?->nombreConNegocio(),
            'nombre_solicitante' => $this->nombre_solicitante,
            'telefono_solicitante' => $this->telefono_solicitante,
            // spec tenant/046, RN-04: quien contrató sin ser cliente registrado.
            'nombre_contratante' => $this->nombre_contratante,
            'telefono_contratante' => $this->telefono_contratante,
            'version_ruta' => (int) $this->version_ruta,
            'modificacion_pendiente' => $this->whenLoaded(
                'modificacionPendiente',
                fn () => $this->modificacionPendiente !== null ? ModificacionRutaActualizada::datosDe($this->modificacionPendiente) : null,
            ),
            'descripcion_paquete' => $this->descripcion_paquete,
            'direccion_recogida' => $this->direccion_recogida,
            'latitud_recogida' => $this->latitud_recogida,
            'longitud_recogida' => $this->longitud_recogida,
            'direccion_entrega' => $this->direccion_entrega,
            'latitud_entrega' => $this->latitud_entrega,
            'longitud_entrega' => $this->longitud_entrega,
            // spec tenant/047 por la 031 v1.9: indicaciones de cada punto, quién entrega y notas.
            'referencias_recogida' => $this->referencias_recogida,
            'referencias_entrega' => $this->referencias_entrega,
            'contacto_recogida_nombre' => $this->contacto_recogida_nombre,
            'contacto_recogida_telefono' => $this->contacto_recogida_telefono,
            'notas' => $this->whenLoaded('notas', fn () => $this->notas->map(fn (PedidoNota $nota) => self::nota($nota))->values()),
            'notas_sin_ver' => $this->whenLoaded('notas', fn () => $this->notas
                ->whereIn('origen', self::ORIGENES_QUE_MARCAN)
                ->whereNull('visto_en')
                ->count()),
            'fecha_servicio' => $this->fecha_servicio?->toDateString(),
            'hora_desde' => $this->hora_desde,
            'hora_hasta' => $this->hora_hasta,
            'lo_antes_posible' => $this->lo_antes_posible,
            'modalidad_pago' => $this->modalidad_pago,
            'importe_envio' => $this->importe_envio,
            // spec tenant/045, RN-16: etiqueta "Nocturna" en la lista y el detalle.
            'tarifa_nocturna' => (bool) $this->tarifa_nocturna,
            'importe_cobro' => $this->importe_cobro,
            'tarifa_regreso' => $this->tarifa_regreso,
            // spec tenant/044, §6.3: etiqueta en la lista y desglose en el detalle.
            'promocion' => PromocionDePedido::para($this->resource),
            'id_despachador' => $this->id_despachador,
            'despachador_nombre' => $this->despachador?->usuario !== null
                ? trim("{$this->despachador->usuario->nombre} {$this->despachador->usuario->apellido_paterno}")
                : null,
            'id_conductor' => $this->id_conductor,
            'conductor_nombre' => $this->conductor?->usuario !== null
                ? trim("{$this->conductor->usuario->nombre} {$this->conductor->usuario->apellido_paterno}")
                : null,
            // spec tenant/047, D-34: el celular del repartidor en la ficha de Viajes tomados.
            'conductor_celular' => $this->conductor?->usuario?->telefono,
            'hitos' => $this->whenLoaded('estados', fn () => $this->hitos()),
            'id_vehiculo' => $this->id_vehiculo,
            'vehiculo_placa' => $this->vehiculo?->placa,
            'estado' => $this->estado,
            'fecha_publicacion' => $this->fecha_publicacion,
            'fecha_asignacion' => $this->fecha_asignacion,
            'fecha_entrega' => $this->fecha_entrega,
            'fecha_cancelacion' => $this->fecha_cancelacion,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * Hora de la primera vez que el viaje llegó a cada estado (spec tenant/047, RN-08). Solo cuenta
     * lo que pasó desde la última asignación: si un repartidor lo devolvió en la recogida, su
     * "Arribado" no es del repartidor que lo lleva ahora. La toma no pasa por la bitácora, así que
     * Tomado es `fecha_asignacion`; Completado cae a `fecha_entrega` si la bitácora no la tiene.
     *
     * @return array<string, string|null>
     */
    private function hitos(): array
    {
        $desde = $this->fecha_asignacion;
        $hitos = [
            'TOMADO' => $desde?->toIso8601String(),
            'ARRIBADO' => null,
            'EN_CAMINO' => null,
            'ARRIBADO_A_ENTREGA' => null,
            'EN_REGRESO' => null,
            'ENTREGADO' => null,
        ];

        foreach ($this->estados->sortBy('id_estado') as $fila) {
            $estado = $fila->estado_nuevo;

            if (! array_key_exists($estado, $hitos) || $hitos[$estado] !== null) {
                continue;
            }

            if ($desde !== null && $fila->created_at !== null && $fila->created_at->lt($desde)) {
                continue;
            }

            $hitos[$estado] = $fila->created_at?->toIso8601String();
        }

        if ($hitos['ENTREGADO'] === null && $this->estado === 'ENTREGADO') {
            $hitos['ENTREGADO'] = $this->fecha_entrega?->toIso8601String();
        }

        return $hitos;
    }
}
