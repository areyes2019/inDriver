<?php

declare(strict_types=1);

namespace App\Services\Seguimiento;

use App\Events\Tenant\EnvioActualizado;
use App\Jobs\CalcularRutaSeguimiento;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoSeguimiento;
use App\Services\PedidoEstadoService;
use App\Services\RutaService;
use App\Support\TelefonoMexicano;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * El enlace de seguimiento de los pedidos de WhatsApp (spec tenant/043): la clave, su vencimiento y
 * la ruta que el servidor pide una vez y comparte con todos los que lo abren (D-10).
 */
class SeguimientoEnlaceService
{
    public const ORIGEN_WHATSAPP = 'WHATSAPP';

    /** D-04. */
    public const MINUTOS_TRAS_TERMINAR = 30;

    /** RN-13 (1.2, D-14): la línea sigue pronto al repartidor cuando toma otro camino. */
    public const METROS_DE_DESVIO = 80;

    public const SEGUNDOS_ENTRE_RECALCULOS = 30;

    public const MAX_RECALCULOS = 20;

    /** RN-06: estados en los que se comparten el teléfono y la posición del repartidor. */
    public const ESTADOS_CON_REPARTIDOR = ['TOMADO', 'ARRIBADO', 'EN_CAMINO', 'ARRIBADO_A_ENTREGA', 'EN_REGRESO'];

    private const TRAMO_POR_ESTADO = [
        'TOMADO' => PedidoSeguimiento::TRAMO_RECOGIDA,
        'ARRIBADO' => PedidoSeguimiento::TRAMO_RECOGIDA,
        'EN_CAMINO' => PedidoSeguimiento::TRAMO_ENTREGA,
        'ARRIBADO_A_ENTREGA' => PedidoSeguimiento::TRAMO_ENTREGA,
        'EN_REGRESO' => PedidoSeguimiento::TRAMO_REGRESO,
    ];

    public function __construct(
        private readonly RutaService $rutas,
        private readonly PosicionSeguimiento $posiciones,
    ) {}

    /** RN-01: el enlace es de los pedidos de WhatsApp, desde que tienen repartidor. */
    public function aplica(Pedido $pedido): bool
    {
        return $pedido->origen === self::ORIGEN_WHATSAPP;
    }

    /** RN-01 y RN-02: uno por pedido; si el repartidor cambia, sigue siendo el mismo. */
    public function asegurar(Pedido $pedido): PedidoSeguimiento
    {
        return PedidoSeguimiento::firstOrCreate(
            ['id_pedido' => $pedido->id_pedido],
            ['clave' => Str::random(24)],
        );
    }

    /**
     * Lo que pasa con el enlace en cada cambio de estado de un pedido ya guardado: se crea al tomarlo,
     * se pide la ruta del tramo nuevo (fuera de la petición, en un job) y vence al terminar.
     */
    public function alCambiarEstado(Pedido $pedido): void
    {
        if (! $this->aplica($pedido)) {
            return;
        }

        if ($pedido->id_conductor !== null) {
            $this->posiciones->olvidarConductor((int) $pedido->id_conductor);
        }

        // Corre después del commit: el valor de antes ya solo está en `getPrevious()`.
        $conductorAnterior = $pedido->getPrevious()['id_conductor'] ?? null;

        if ($conductorAnterior !== null && $conductorAnterior !== $pedido->id_conductor) {
            $this->posiciones->olvidarConductor((int) $conductorAnterior);
        }

        $seguimiento = $pedido->estado === 'TOMADO'
            ? $this->asegurar($pedido)
            : PedidoSeguimiento::where('id_pedido', $pedido->id_pedido)->first();

        if ($seguimiento === null) {
            return;
        }

        if (in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true)) {
            $seguimiento->update(['vence_en' => now()->addMinutes(self::MINUTOS_TRAS_TERMINAR)]);
        }

        $this->avisarPagina($pedido, $seguimiento);

        $tramo = self::TRAMO_POR_ESTADO[$pedido->estado] ?? null;

        if ($tramo !== null && $tramo !== $seguimiento->tramo && ($tenant = tenant()) !== null) {
            CalcularRutaSeguimiento::dispatch($tenant, $pedido->id_pedido);
        }
    }

    /**
     * Se aplicó un cambio de ruta (spec tenant/046, RN-56): la ruta dibujada ya no sirve. Se olvida el
     * tramo para que el job pida la nueva, y la página vuelve a pedir el envío.
     */
    public function alCambiarRuta(Pedido $pedido): void
    {
        $seguimiento = PedidoSeguimiento::where('id_pedido', $pedido->id_pedido)->first();

        if ($seguimiento === null) {
            return;
        }

        $seguimiento->update(['tramo' => null, 'ruta_puntos' => null, 'ruta_segundos' => null]);
        $this->avisarPagina($pedido, $seguimiento);

        if ($this->tramoDe((string) $pedido->estado) !== null && ($tenant = tenant()) !== null) {
            CalcularRutaSeguimiento::dispatch($tenant, $pedido->id_pedido);
        }
    }

    /** La página abierta vuelve a pedir el envío: cambió el estado o hay ruta nueva. */
    public function avisarPagina(Pedido $pedido, ?PedidoSeguimiento $seguimiento = null): void
    {
        $seguimiento ??= PedidoSeguimiento::where('id_pedido', $pedido->id_pedido)->first();
        $slug = tenant()?->slug;

        if ($seguimiento === null || $slug === null) {
            return;
        }

        try {
            EnvioActualizado::dispatch($slug, $seguimiento->clave);
        } catch (\Throwable $e) {
            // Sin socket, la página consulta cada 15 segundos (RN-11).
            Log::warning('No se pudo avisar a la página de seguimiento.', ['id_pedido' => $pedido->id_pedido, 'error' => $e->getMessage()]);
        }
    }

    /** La dirección de la página (spec tenant/043, §6). */
    public function url(string $slug, string $clave): string
    {
        return rtrim((string) config('app.frontend_url'), '/')."/envio/{$slug}/{$clave}";
    }

    /** El enlace corto de "Avísale a quien recibe" (§7): redirige al chat con su teléfono. */
    public function urlAvisar(string $slug, string $clave): string
    {
        return $this->url($slug, $clave).'/avisar';
    }

    /**
     * RN-18: el teléfono de quien recibe en diez dígitos, o nulo si no hay o es el mismo cliente
     * que pidió (avisarse a sí mismo no tiene sentido).
     */
    public function telefonoDeQuienRecibe(Pedido $pedido): ?string
    {
        $recibe = $pedido->telefono_solicitante !== null ? TelefonoMexicano::diezDigitos((string) $pedido->telefono_solicitante) : null;
        $pidio = $pedido->cliente?->telefono !== null ? TelefonoMexicano::diezDigitos((string) $pedido->cliente->telefono) : null;

        return $recibe !== null && $recibe !== $pidio ? $recibe : null;
    }

    /** El tramo que toca dibujar según el estado del pedido, o nulo si no hay moto que seguir. */
    public function tramoDe(string $estado): ?string
    {
        return self::TRAMO_POR_ESTADO[$estado] ?? null;
    }

    /**
     * RN-12: la ruta del tramo actual, una vez por tramo. Lo llama el job, fuera de la petición del
     * repartidor que cambió el estado.
     */
    public function rutaDelTramo(Pedido $pedido): void
    {
        $seguimiento = PedidoSeguimiento::where('id_pedido', $pedido->id_pedido)->first();
        $tramo = $this->tramoDe((string) $pedido->estado);

        if ($seguimiento === null || $tramo === null || $tramo === $seguimiento->tramo) {
            return;
        }

        $this->calcular($seguimiento, $pedido, $tramo, $this->posicionDelRepartidor($pedido), false);
    }

    /**
     * RN-13: la página avisa que la moto se salió de la ruta; el servidor decide con su última
     * posición. Devuelve si pidió una ruta nueva.
     */
    public function recalcular(PedidoSeguimiento $seguimiento, Pedido $pedido): bool
    {
        $tramo = $this->tramoDe((string) $pedido->estado);
        $posicion = $this->posicionDelRepartidor($pedido);

        if ($tramo === null || $posicion === null || $seguimiento->recalculos >= self::MAX_RECALCULOS) {
            return false;
        }

        if ($seguimiento->ruta_calculada_en !== null && $seguimiento->ruta_calculada_en->gt(now()->subSeconds(self::SEGUNDOS_ENTRE_RECALCULOS))) {
            return false;
        }

        // Sin ruta del tramo actual (Google falló o no había posición) se intenta de nuevo; con ruta,
        // solo si la moto de verdad se alejó de ella.
        $mismoTramo = $seguimiento->tramo === $tramo && $seguimiento->ruta_puntos !== null;

        if ($mismoTramo && $this->distanciaALaRutaM($posicion, $seguimiento->ruta_puntos) <= self::METROS_DE_DESVIO) {
            return false;
        }

        $this->calcular($seguimiento, $pedido, $tramo, $posicion, true);

        return true;
    }

    /**
     * @param  array{lat: float, lng: float}|null  $posicion
     */
    private function calcular(PedidoSeguimiento $seguimiento, Pedido $pedido, string $tramo, ?array $posicion, bool $esRecalculo): void
    {
        $recogida = ['lat' => (float) $pedido->latitud_recogida, 'lng' => (float) $pedido->longitud_recogida];
        $entrega = ['lat' => (float) $pedido->latitud_entrega, 'lng' => (float) $pedido->longitud_entrega];

        [$desde, $hasta] = match ($tramo) {
            PedidoSeguimiento::TRAMO_RECOGIDA => [$posicion, $recogida],
            PedidoSeguimiento::TRAMO_ENTREGA => [$esRecalculo ? $posicion : $recogida, $entrega],
            default => [$posicion ?? $entrega, $recogida],
        };

        $cambios = ['tramo' => $tramo, 'ruta_calculada_en' => now()];

        if ($esRecalculo) {
            $cambios['recalculos'] = $seguimiento->recalculos + 1;
        }

        // Hacia la recogida sin saber dónde está la moto no hay ruta que pedir todavía: la página
        // dibuja la recta y el primer aviso de desvío la pide (RN-14).
        $ruta = $desde !== null ? $this->rutas->trazoPorCalle($desde, $hasta) : null;

        if ($ruta === null && $desde !== null) {
            Log::info('Seguimiento sin ruta de Google, se dibuja recta.', ['id_pedido' => $pedido->id_pedido, 'tramo' => $tramo]);
        }

        $seguimiento->update($cambios + [
            'ruta_puntos' => $ruta['puntos'] ?? null,
            'ruta_segundos' => $ruta['segundos'] ?? null,
        ]);
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    public function posicionDelRepartidor(Pedido $pedido): ?array
    {
        $estado = $pedido->conductor?->estadoActual;

        if ($estado?->ultima_latitud === null || $estado->ultima_longitud === null) {
            return null;
        }

        return ['lat' => (float) $estado->ultima_latitud, 'lng' => (float) $estado->ultima_longitud];
    }

    /**
     * Distancia en metros del punto al tramo más cercano de la ruta, con una proyección plana: en
     * unos cuantos kilómetros el error es de centímetros.
     *
     * @param  array{lat: float, lng: float}  $punto
     * @param  array<int, array{lat: float, lng: float}>  $ruta
     */
    public function distanciaALaRutaM(array $punto, array $ruta): float
    {
        if (count($ruta) < 2) {
            return count($ruta) === 1 ? $this->rutas->haversineM($punto, $ruta[0]) : INF;
        }

        $metrosPorGradoLat = 111_320.0;
        $metrosPorGradoLng = 111_320.0 * cos(deg2rad($punto['lat']));
        $plano = fn (array $p) => [($p['lng'] - $punto['lng']) * $metrosPorGradoLng, ($p['lat'] - $punto['lat']) * $metrosPorGradoLat];
        $minima = INF;

        for ($i = 1, $n = count($ruta); $i < $n; $i++) {
            [$ax, $ay] = $plano($ruta[$i - 1]);
            [$bx, $by] = $plano($ruta[$i]);
            $dx = $bx - $ax;
            $dy = $by - $ay;
            $largo = $dx * $dx + $dy * $dy;
            $t = $largo > 0 ? max(0.0, min(1.0, -($ax * $dx + $ay * $dy) / $largo)) : 0.0;
            $minima = min($minima, hypot($ax + $t * $dx, $ay + $t * $dy));
        }

        return $minima;
    }
}
