<?php

declare(strict_types=1);

namespace App\Services\ModificacionRuta;

use App\Models\Tenant\ConductorEstado;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\ZonaServicio;
use App\Services\RutaService;
use App\Services\TarifaService;

/**
 * Distancia y precio de un cambio de ruta (spec tenant/046, §6.3 y §6.4). Todo por calle con Google,
 * el GPS solo da la posición del repartidor, y el precio nunca baja. No guarda nada: quien llama
 * decide qué hacer con el resultado.
 */
class CalculadoraModificacion
{
    /** Estados en que se puede cambiar la recogida (§5). */
    public const ESTADOS_RECOGIDA = ['PENDIENTE', 'PUBLICADO', 'TOMADO', 'ARRIBADO'];

    /** Estados en que se puede cambiar la entrega (§5). */
    public const ESTADOS_ENTREGA = ['PENDIENTE', 'PUBLICADO', 'TOMADO', 'ARRIBADO', 'EN_CAMINO', 'ARRIBADO_A_ENTREGA'];

    /** Con el paquete encima (RN-13). */
    public const ESTADOS_CON_PAQUETE = ['EN_CAMINO', 'ARRIBADO_A_ENTREGA'];

    /** RN-11: una posición más vieja mide mal el tramo ya recorrido. */
    public const MINUTOS_POSICION_RECIENTE = 3;

    public function __construct(
        private readonly RutaService $rutas,
        private readonly TarifaService $tarifas,
    ) {}

    /**
     * @param  array{direccion: string, lat: float, lng: float}|null  $recogidaNueva
     * @param  array{direccion: string, lat: float, lng: float}|null  $entregaNueva
     * @return array<string, mixed>
     *
     * @throws ModificacionRechazada
     */
    public function calcular(Pedido $pedido, ?array $recogidaNueva, ?array $entregaNueva): array
    {
        $recogidaActual = $this->punto($pedido->direccion_recogida, $pedido->latitud_recogida, $pedido->longitud_recogida);
        $entregaActual = $this->punto($pedido->direccion_entrega, $pedido->latitud_entrega, $pedido->longitud_entrega);

        $cambiaRecogida = $recogidaNueva !== null && ! $this->mismoPunto($recogidaNueva, $recogidaActual);
        $cambiaEntrega = $entregaNueva !== null && ! $this->mismoPunto($entregaNueva, $entregaActual);

        $this->validarEstado($pedido, $cambiaRecogida, $cambiaEntrega);

        if ($recogidaActual === null || $entregaActual === null) {
            throw new ModificacionRechazada('SIN_COORDENADAS', 'El envío no tiene coordenadas de recogida o de entrega.');
        }

        foreach (array_filter([$cambiaRecogida ? $recogidaNueva : null, $cambiaEntrega ? $entregaNueva : null]) as $nuevo) {
            if (! ZonaServicio::cubrePunto($nuevo['lat'], $nuevo['lng'])) {
                throw new ModificacionRechazada('FUERA_DE_ZONA', 'La dirección nueva queda fuera de la zona de servicio.');
            }
        }

        $tarifas = $this->tarifas->delHorario((bool) $pedido->tarifa_nocturna);

        if ($tarifas === null) {
            throw new ModificacionRechazada('SIN_TARIFAS', 'La flotilla no tiene sus tarifas configuradas.');
        }

        $recogida = $cambiaRecogida ? $recogidaNueva : $recogidaActual;
        $entrega = $cambiaEntrega ? $entregaNueva : $entregaActual;

        $distanciaVigente = $pedido->distancia_ruta_km !== null
            ? (float) $pedido->distancia_ruta_km
            : $this->medir($recogidaActual, $entregaActual)['km'];

        $posicion = null;
        $consolidadosNuevos = (float) $pedido->km_consolidados;

        if (in_array($pedido->estado, self::ESTADOS_CON_PAQUETE, true)) {
            // RN-13: lo ya recorrido se reconoce por calle, desde el último punto consolidado.
            $posicion = $this->posicionReciente($pedido);
            $ultimoPunto = $pedido->punto_consolidado ?? $recogidaActual;
            $consolidadosNuevos += $this->medir($ultimoPunto, $posicion)['km'];
            $pendiente = $this->medir($posicion, $entrega);
        } else {
            // RN-12: antes de recoger, de la recogida a la entrega; la llegada a la recogida no se cobra.
            $consolidadosNuevos = 0.0;
            $pendiente = $this->medir($recogida, $entrega);
        }

        $distanciaNueva = $consolidadosNuevos + $pendiente['km'];

        // RN-17 y RN-18: en centavos, y el adicional nunca es negativo.
        $centavosVigente = $this->centavos($this->tarifas->importe($distanciaVigente, $tarifas));
        $centavosNueva = $this->centavos($this->tarifas->importe($distanciaNueva, $tarifas));
        $adicional = max(0, $centavosNueva - $centavosVigente);
        $importeAnterior = $this->centavos((float) $pedido->importe_envio);

        return [
            'cambia_recogida' => $cambiaRecogida,
            'cambia_entrega' => $cambiaEntrega,
            'recogida_anterior' => $cambiaRecogida ? $recogidaActual : null,
            'recogida_nueva' => $cambiaRecogida ? $recogidaNueva : null,
            'entrega_anterior' => $cambiaEntrega ? $entregaActual : null,
            'entrega_nueva' => $cambiaEntrega ? $entregaNueva : null,
            'recogida' => $recogida,
            'entrega' => $entrega,
            'posicion_conductor' => $posicion,
            'trazo_propuesto' => $pendiente['puntos'],
            'distancia_vigente_km' => round($distanciaVigente, 2),
            'km_consolidados_nuevos' => round($consolidadosNuevos, 2),
            'distancia_pendiente_km' => round($pendiente['km'], 2),
            'distancia_nueva_km' => round($distanciaNueva, 2),
            'importe_anterior' => $importeAnterior / 100,
            'adicional' => $adicional / 100,
            'importe_nuevo' => ($importeAnterior + $adicional) / 100,
            'sin_cambio_tarifa' => $adicional === 0,
            'tarifas' => $tarifas,
            'minutos_estimados' => $pendiente['minutos'],
        ];
    }

    /**
     * @throws ModificacionRechazada
     */
    private function validarEstado(Pedido $pedido, bool $cambiaRecogida, bool $cambiaEntrega): void
    {
        if (! in_array($pedido->estado, self::ESTADOS_ENTREGA, true)) {
            throw new ModificacionRechazada('ESTADO_NO_MODIFICABLE', "Un envío en estado {$pedido->estado} ya no se puede modificar.");
        }

        if (! $cambiaRecogida && ! $cambiaEntrega) {
            throw new ModificacionRechazada('SIN_CAMBIOS', 'Indica una dirección de recogida o de entrega distinta a la actual.');
        }

        if ($cambiaRecogida && ! in_array($pedido->estado, self::ESTADOS_RECOGIDA, true)) {
            throw new ModificacionRechazada('PUNTO_COMPLETADO', 'El paquete ya se recogió: la recogida ya no se puede cambiar.');
        }
    }

    /**
     * @return array{lat: float, lng: float, registrada_en: string}
     *
     * @throws ModificacionRechazada
     */
    private function posicionReciente(Pedido $pedido): array
    {
        $estado = $pedido->id_conductor !== null
            ? ConductorEstado::where('id_conductor', $pedido->id_conductor)->first()
            : null;
        $momento = $estado?->ultima_posicion_en ?? $estado?->ultima_actualizacion;

        if ($estado?->ultima_latitud === null || $estado->ultima_longitud === null || $momento === null
            || $momento->lt(now()->subMinutes(self::MINUTOS_POSICION_RECIENTE))) {
            throw new ModificacionRechazada('UBICACION_NO_RECIENTE', 'La ubicación del repartidor no es reciente. Intenta de nuevo en un momento.');
        }

        return [
            'lat' => (float) $estado->ultima_latitud,
            'lng' => (float) $estado->ultima_longitud,
            'registrada_en' => $momento->toIso8601String(),
        ];
    }

    /**
     * @param  array{lat: float, lng: float}  $origen
     * @param  array{lat: float, lng: float}  $destino
     * @return array{km: float, minutos: int|null, puntos: array<int, array{lat: float, lng: float}>}
     *
     * @throws ModificacionRechazada
     */
    private function medir(array $origen, array $destino): array
    {
        $ruta = $this->rutas->medirConTrazo(
            ['lat' => (float) $origen['lat'], 'lng' => (float) $origen['lng']],
            ['lat' => (float) $destino['lat'], 'lng' => (float) $destino['lng']],
        );

        if ($ruta === null) {
            throw new ModificacionRechazada('SIN_RUTA', 'No se pudo calcular la ruta, intenta de nuevo en un momento.');
        }

        return $ruta;
    }

    /**
     * @return array{direccion: string, lat: float, lng: float}|null
     */
    private function punto(?string $direccion, mixed $lat, mixed $lng): ?array
    {
        if ($lat === null || $lng === null) {
            return null;
        }

        return ['direccion' => (string) $direccion, 'lat' => (float) $lat, 'lng' => (float) $lng];
    }

    /**
     * @param  array{direccion: string, lat: float, lng: float}  $nuevo
     * @param  array{direccion: string, lat: float, lng: float}|null  $actual
     */
    private function mismoPunto(array $nuevo, ?array $actual): bool
    {
        return $actual !== null
            && round((float) $nuevo['lat'], 6) === round($actual['lat'], 6)
            && round((float) $nuevo['lng'], 6) === round($actual['lng'], 6);
    }

    private function centavos(float $importe): int
    {
        return (int) round($importe * 100);
    }
}
