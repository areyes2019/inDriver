<?php

declare(strict_types=1);

namespace App\Http\Resources\Tenant\Conductor;

use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;
use App\Services\ModificacionRuta\ModificacionRutaService;
use App\Support\PromocionDePedido;
use App\Support\SeguimientoEnvio;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Forma del pedido tal como la consume panda_express: mismos nombres de columna y mismo `estado`
 * en mayúsculas que la tabla `pedidos` (spec tenant/013, "los nombres de campo y el estado en
 * mayúsculas del backend son la fuente de verdad; es panda_express quien se adapta a ellos").
 *
 * @mixin Pedido
 */
class PedidoResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $versionApp = (int) $request->header('X-App-Version', '0');

        return [
            'id_pedido' => $this->id_pedido,
            'numero_pedido' => $this->numero_pedido,
            'nombre_solicitante' => $this->nombre_solicitante,
            'telefono_solicitante' => $this->telefono_solicitante,
            // spec tenant/013: qué va a cargar el repartidor. Nulo en los pedidos de antes del 2026-12-14.
            'descripcion_paquete' => $this->descripcion_paquete,
            'direccion_recogida' => $this->direccion_recogida,
            'latitud_recogida' => $this->latitud_recogida,
            'longitud_recogida' => $this->longitud_recogida,
            'direccion_entrega' => $this->direccion_entrega,
            'latitud_entrega' => $this->latitud_entrega,
            'longitud_entrega' => $this->longitud_entrega,
            // spec tenant/020 por la 031 v1.9: ya aceptado, el repartidor ve las indicaciones de cada
            // punto, quién le entrega en la recogida y las notas que llegaron después de confirmar.
            'referencias_recogida' => $this->referencias_recogida,
            'referencias_entrega' => $this->referencias_entrega,
            'contacto_recogida_nombre' => $this->contacto_recogida_nombre,
            'contacto_recogida_telefono' => $this->contacto_recogida_telefono,
            'notas' => $this->notas->map(fn (PedidoNota $nota) => [
                'id_nota' => $nota->id_nota,
                // spec 020, versión 2026-12-18 (b), RN-MD-13: la 1.7.1 y anteriores ponen todo bajo
                // "Notas del cliente"; ahí lo de despacho va con prefijo para que no se confunda.
                'texto' => $nota->origen === PedidoNota::DESPACHADOR && $versionApp < PedidoNota::VERSION_APP_CON_DESPACHO
                    ? 'Despacho: '.$nota->texto
                    : $nota->texto,
                'origen' => $nota->origen,
                'created_at' => $nota->created_at?->toIso8601String(),
            ])->values(),
            // RN-MD-11: las respuestas de un toque las decide el servidor.
            'respuestas_rapidas' => PedidoNota::RESPUESTAS_RAPIDAS,
            'modalidad_pago' => $this->modalidad_pago,
            // spec tenant/044, RN-31: lo que el repartidor cobra; $0 con envío gratis. Así la app ya
            // instalada muestra "Cobrar: $0" y, en un regreso, no le cobra el envío al vendedor.
            'importe_envio' => PromocionDePedido::importeACobrar($this->resource),
            'importe_cobro' => $this->importe_cobro,
            'tarifa_regreso' => $this->tarifa_regreso,
            // RN-32: para el letrero de la siguiente versión de la app.
            'promocion' => PromocionDePedido::para($this->resource),
            // spec tenant/031: el repartidor solo necesita al vendedor para avisar que va de vuelta.
            'telefono_vendedor' => $this->estado === 'EN_REGRESO' ? $this->cliente?->telefono : null,
            'id_vehiculo' => $this->id_vehiculo,
            'vehiculo_placa' => $this->vehiculo?->placa,
            'estado' => $this->estado,
            'fecha_asignacion' => $this->fecha_asignacion,
            'fecha_entrega' => $this->fecha_entrega,
            // Qué línea dibujar y cómo (spec tenant/026): lo decide el servidor, para que la app y
            // el Panel no lo deduzcan cada uno por su cuenta del estado y terminen desfasados.
            'seguimiento' => SeguimientoEnvio::para($this->resource),
            // spec tenant/046: lo que cobra al recoger y al entregar (RN-30), la versión de la ruta y
            // el cambio pendiente o por confirmar, para la revisión al volver (§10).
            'cobro_conductor' => app(ModificacionRutaService::class)->cobroConductor($this->resource),
            'version_ruta' => (int) $this->version_ruta,
            'modificacion_ruta' => app(ModificacionRutaService::class)->paraConductor($this->resource),
        ];
    }
}
