<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoSeguimiento;
use App\Services\ModoAutomaticoService;
use App\Services\PedidoEstadoService;
use App\Services\Seguimiento\SeguimientoEnlaceService;
use App\Support\ColorConductor;
use App\Support\MarcaFlotilla;
use App\Support\PromocionDePedido;
use App\Support\TelefonoMexicano;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * La página pública del enlace de seguimiento de un pedido de WhatsApp (spec tenant/043, §9). Sin
 * sesión: la clave larga al azar es lo que la protege (RN-02).
 */
class SeguimientoPublicoController extends Controller
{
    public function __construct(private readonly SeguimientoEnlaceService $seguimientos) {}

    public function show(string $clave): JsonResponse
    {
        [$seguimiento, $pedido] = $this->vigente($clave);

        if ($pedido === null) {
            return $this->noDisponible();
        }

        $terminado = in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true);
        $conRepartidor = ! $terminado
            && $pedido->conductor !== null
            && in_array($pedido->estado, SeguimientoEnlaceService::ESTADOS_CON_REPARTIDOR, true);
        $usuario = $pedido->conductor?->usuario;
        $tramo = $conRepartidor ? $this->seguimientos->tramoDe((string) $pedido->estado) : null;
        $rutaVigente = $tramo !== null && $seguimiento->tramo === $tramo;

        return response()->json([
            'numero' => $pedido->numero_pedido,
            'estado' => $pedido->estado,
            // spec tenant/044, §6.4 y spec 043, RN-09a: solo el código, nunca precios.
            'promocion_codigo' => PromocionDePedido::para($pedido)['codigo'] ?? null,
            'terminado' => $terminado,
            'sin_repartidor' => $pedido->estado === 'CANCELADO'
                && $pedido->cancelado_por === 'SISTEMA'
                && $pedido->motivo_cancelacion === ModoAutomaticoService::MOTIVO_SIN_CONDUCTOR,
            'flotilla' => $this->flotilla(),
            // RN-09: de lo que pidió el cliente, solo la recogida y la entrega de este envío.
            'recogida' => $terminado ? null : $this->punto($pedido->direccion_recogida, $pedido->latitud_recogida, $pedido->longitud_recogida),
            'entrega' => $terminado ? null : $this->punto($pedido->direccion_entrega, $pedido->latitud_entrega, $pedido->longitud_entrega),
            // RN-06 y RN-07.
            'repartidor' => $conRepartidor ? [
                'nombre' => trim(($usuario?->nombre ?? '').' '.($usuario?->apellido_paterno ?? '')) ?: 'Tu repartidor',
                'telefono' => $usuario?->telefono !== null ? (TelefonoMexicano::diezDigitos((string) $usuario->telefono) ?? (string) $usuario->telefono) : '',
                'color' => ColorConductor::para((int) $pedido->id_conductor),
            ] : null,
            'posicion' => $conRepartidor ? $this->seguimientos->posicionDelRepartidor($pedido) : null,
            'tramo' => $tramo,
            'ruta' => $rutaVigente && $seguimiento->ruta_puntos !== null ? [
                'puntos' => $seguimiento->ruta_puntos,
                // RN-08: en el regreso no se muestra el tiempo.
                'segundos' => $tramo === PedidoSeguimiento::TRAMO_REGRESO ? null : $seguimiento->ruta_segundos,
            ] : null,
        ]);
    }

    /** RN-13: la página avisa del desvío; el servidor decide con su propia posición. */
    public function recalcular(string $clave): JsonResponse
    {
        [$seguimiento, $pedido] = $this->vigente($clave);

        if ($pedido === null) {
            return $this->noDisponible();
        }

        $recalculo = $this->seguimientos->recalcular($seguimiento, $pedido);

        if ($recalculo) {
            $this->seguimientos->avisarPagina($pedido, $seguimiento);
        }

        return response()->json(['recalculada' => $recalculo]);
    }

    /**
     * §7 y D-07: abre, desde el WhatsApp de quien pidió, el chat con quien recibe y el mensaje ya
     * escrito. Sin teléfono de quien recibe, lleva a la página.
     */
    public function avisar(string $clave): RedirectResponse
    {
        [, $pedido] = $this->vigente($clave);
        // El middleware `tenant.slug` ya quitó el slug de los parámetros de la ruta.
        $pagina = $this->seguimientos->url((string) tenant()?->slug, $clave);
        $telefono = $pedido !== null ? $this->seguimientos->telefonoDeQuienRecibe($pedido) : null;

        if ($pedido === null || $telefono === null) {
            return redirect()->away($pagina);
        }

        $texto = sprintf(
            'Hola, te mandé un envío con %s, folio %s. Lo lleva %s. Puedes seguirlo aquí: %s',
            (string) tenant()?->nombre_comercial,
            $pedido->numero_pedido,
            (string) ($pedido->conductor?->usuario?->nombre ?? 'un repartidor'),
            $pagina,
        );

        return redirect()->away('https://wa.me/'.TelefonoMexicano::paraWhatsapp($telefono).'?text='.rawurlencode($texto));
    }

    /**
     * RN-03: una clave vencida o que no existe dan lo mismo, para no confirmar que existió.
     *
     * @return array{0: PedidoSeguimiento|null, 1: Pedido|null}
     */
    private function vigente(string $clave): array
    {
        $seguimiento = strlen($clave) === 24 ? PedidoSeguimiento::where('clave', $clave)->first() : null;

        if ($seguimiento === null || $seguimiento->vencido()) {
            return [null, null];
        }

        $pedido = Pedido::with(['cliente', 'conductor.usuario', 'conductor.estadoActual'])->find($seguimiento->id_pedido);

        return [$seguimiento, $pedido];
    }

    private function noDisponible(): JsonResponse
    {
        return response()->json([
            'message' => 'Este seguimiento ya no está disponible.',
            'flotilla' => $this->flotilla(),
        ], 404);
    }

    /**
     * @return array{nombre: string, logo_url: string|null}
     */
    private function flotilla(): array
    {
        return [
            'nombre' => (string) tenant()?->nombre_comercial,
            'logo_url' => MarcaFlotilla::logoUrl(),
        ];
    }

    /**
     * @return array{direccion: string, lat: float, lng: float}
     */
    private function punto(?string $direccion, mixed $latitud, mixed $longitud): array
    {
        return ['direccion' => (string) $direccion, 'lat' => (float) $latitud, 'lng' => (float) $longitud];
    }
}
