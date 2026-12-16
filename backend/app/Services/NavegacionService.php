<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ConfiguracionGlobal;
use App\Models\NavegacionSolicitud;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoModificacion;
use App\Support\HoraOperacion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mapa integrado de la app del conductor (spec tenant/041): interruptores (§11.3) y autorización de
 * cada ruta (§11.4). Una ruta del Navigation SDK se cobra; la app no la pide sin un "sí" de aquí.
 */
class NavegacionService
{
    /** `versionCode` de la 1.6; la 1.5.1 es la 7 (RN-40). */
    public const VERSION_MINIMA_APP = 8;

    public const RAM_MINIMA_MB = 3300;

    public const TOPE_TRAMO = 3;

    public const TOPE_CONDUCTOR_DIA = 50;

    /**
     * Estados del pedido en que se navega a cada tramo (§11.4). Los de llegada cuentan porque el
     * GPS la anota en silencio antes de que el conductor deslice (RN-10b, D-53).
     *
     * @var array<string, list<string>>
     */
    public const ESTADO_POR_TRAMO = [
        'RECOGIDA' => ['TOMADO', 'ARRIBADO'],
        'ENTREGA' => ['EN_CAMINO', 'ARRIBADO_A_ENTREGA'],
        'REGRESO' => ['EN_REGRESO'],
    ];

    public const MOTIVOS = ['INICIO', 'REANUDAR_TRAS_CIERRE', 'REINTENTO'];

    /** Resultados del SDK que Google cobra (§10.1). */
    public const ESTADOS_FACTURABLES = ['OK', 'NO_ROUTE_FOUND', 'ROUTE_CANCELED'];

    /**
     * RN-40: global ∧ (conductor ?? flotilla) ∧ versión. El global apagado gana siempre. Que el
     * teléfono sea apto lo decide la app con `ram_minima_mb`.
     */
    public function activaPara(Conductor $conductor, int $versionApp): bool
    {
        if (ConfiguracionGlobal::obtener(ConfiguracionGlobal::NAVEGACION_INTEGRADA, 'No') !== 'Si') {
            return false;
        }

        if ($versionApp < self::VERSION_MINIMA_APP) {
            return false;
        }

        return $conductor->navegacion_integrada
            ?? ConfiguracionTenant::obtener(ConfiguracionTenant::NAVEGACION_INTEGRADA, 'No') === 'Si';
    }

    /**
     * Lo que viaja en el login y en `GET /conductor/me`. La 1.5.1 lo ignora.
     *
     * @return array{activa: bool, ram_minima_mb: int, modo_viaje: string}
     */
    public function paraLaApp(?Conductor $conductor, int $versionApp): array
    {
        return [
            'activa' => $conductor !== null && $this->activaPara($conductor, $versionApp),
            'ram_minima_mb' => (int) ConfiguracionGlobal::obtener(ConfiguracionGlobal::NAVEGACION_RAM_MINIMA_MB, (string) self::RAM_MINIMA_MB),
            'modo_viaje' => $this->modoViaje(),
        ];
    }

    /**
     * Responde si la app puede pedir la ruta de este tramo y a dónde (§11.4). Idempotente por `id`:
     * la misma pregunta repetida (sin señal, doble toque) devuelve lo mismo y no cuenta otra vez.
     * El conductor se bloquea para que dos preguntas simultáneas no se salten un tope.
     *
     * @param  array{id: string, tramo: string, motivo: string}  $datos
     * @return array{id: string, autorizada: bool, motivo_rechazo: ?string, destino: ?array{lat: float, lng: float, direccion: ?string}, modo_viaje: string}
     */
    public function autorizar(Conductor $conductor, Pedido $pedido, array $datos, int $versionApp): array
    {
        return DB::transaction(function () use ($conductor, $pedido, $datos, $versionApp) {
            $conductor = Conductor::query()->lockForUpdate()->findOrFail($conductor->id_conductor);

            $previa = NavegacionSolicitud::find($datos['id']);
            if ($previa !== null) {
                if ($previa->id_tenant !== tenant()->getTenantKey() || $previa->id_conductor !== $conductor->id_conductor) {
                    abort(409, 'Esta solicitud no es tuya.');
                }

                return $this->respuesta($previa, $pedido);
            }

            $pedido = Pedido::query()->findOrFail($pedido->id_pedido);
            if (! in_array($pedido->estado, self::ESTADO_POR_TRAMO[$datos['tramo']], true)) {
                throw ValidationException::withMessages([
                    'tramo' => 'Ese tramo no corresponde al estado del pedido.',
                ]);
            }

            $motivoRechazo = $this->motivoRechazo($conductor, $pedido, $datos['tramo'], $versionApp);

            $solicitud = NavegacionSolicitud::create([
                'id' => $datos['id'],
                'id_tenant' => tenant()->getTenantKey(),
                'id_conductor' => $conductor->id_conductor,
                'id_pedido' => $pedido->id_pedido,
                'tramo' => $datos['tramo'],
                'motivo' => $datos['motivo'],
                'autorizada' => $motivoRechazo === null,
                'motivo_rechazo' => $motivoRechazo,
                'version_app' => $versionApp,
            ]);

            return $this->respuesta($solicitud, $pedido);
        });
    }

    /** Guarda lo que contestó Google a una ruta autorizada (`RouteStatus`). */
    public function registrarResultado(Conductor $conductor, string $id, string $estadoRuta, ?string $error): NavegacionSolicitud
    {
        $solicitud = NavegacionSolicitud::query()
            ->where('id', $id)
            ->where('id_tenant', tenant()->getTenantKey())
            ->where('id_conductor', $conductor->id_conductor)
            ->firstOrFail();

        if (! $solicitud->autorizada) {
            throw ValidationException::withMessages([
                'estado_ruta' => 'Esa solicitud no se autorizó.',
            ]);
        }

        $solicitud->update([
            'estado_ruta' => $estadoRuta,
            'facturable_estimado' => in_array($estadoRuta, self::ESTADOS_FACTURABLES, true),
            'error' => $error,
            'resuelta_en' => $solicitud->resuelta_en ?? now(),
        ]);

        return $solicitud;
    }

    private function motivoRechazo(Conductor $conductor, Pedido $pedido, string $tramo, int $versionApp): ?string
    {
        if (! $this->activaPara($conductor, $versionApp)) {
            return 'APAGADA';
        }

        if ($this->destino($pedido, $tramo) === null) {
            return 'SIN_DESTINO';
        }

        // RN-45 (D-41): cuentan las que Google cobró y las que aún no tienen resultado; un "sí" que
        // terminó sin cobro (NO_PEDIDA, sin red, GPS apagado…) no gasta tope.
        $autorizadas = NavegacionSolicitud::query()
            ->where('id_tenant', tenant()->getTenantKey())
            ->where('id_conductor', $conductor->id_conductor)
            ->where('autorizada', true)
            ->where(fn ($q) => $q->whereNull('estado_ruta')->orWhere('facturable_estimado', true));

        $topeTramo = (int) ConfiguracionGlobal::obtener(ConfiguracionGlobal::NAVEGACION_TOPE_TRAMO, (string) self::TOPE_TRAMO);
        $delTramo = (clone $autorizadas)->where('id_pedido', $pedido->id_pedido)->where('tramo', $tramo);

        // spec tenant/046, D-09: un tramo con la ruta modificada vuelve a tener su tope completo.
        $ultimoCambio = PedidoModificacion::where('id_pedido', $pedido->id_pedido)
            ->where('estado', PedidoModificacion::APLICADA)
            ->where($tramo === 'ENTREGA' ? 'cambia_entrega' : 'cambia_recogida', true)
            ->max('aplicada_en');

        if ($ultimoCambio !== null) {
            $delTramo->where('creada_en', '>', $ultimoCambio);
        }

        if ($delTramo->count() >= $topeTramo) {
            return 'TOPE_TRAMO';
        }

        $topeDia = (int) ConfiguracionGlobal::obtener(ConfiguracionGlobal::NAVEGACION_TOPE_CONDUCTOR_DIA, (string) self::TOPE_CONDUCTOR_DIA);
        $inicioDelDia = Carbon::parse(HoraOperacion::hoy(), HoraOperacion::zona())->utc();
        if ((clone $autorizadas)->where('creada_en', '>=', $inicioDelDia)->count() >= $topeDia) {
            return 'TOPE_DIA';
        }

        return null;
    }

    /**
     * Las coordenadas salen del servidor, no del WebView (§11.4). El regreso va a la recogida: el
     * paquete vuelve al vendedor.
     *
     * @return array{lat: float, lng: float, direccion: ?string}|null
     */
    private function destino(Pedido $pedido, string $tramo): ?array
    {
        [$lat, $lng, $direccion] = $tramo === 'ENTREGA'
            ? [$pedido->latitud_entrega, $pedido->longitud_entrega, $pedido->direccion_entrega]
            : [$pedido->latitud_recogida, $pedido->longitud_recogida, $pedido->direccion_recogida];

        if ($lat === null || $lng === null) {
            return null;
        }

        return ['lat' => (float) $lat, 'lng' => (float) $lng, 'direccion' => $direccion];
    }

    private function modoViaje(): string
    {
        return ConfiguracionTenant::obtener(ConfiguracionTenant::NAVEGACION_MODO_VIAJE, 'DOS_RUEDAS') === 'AUTO'
            ? 'AUTO'
            : 'DOS_RUEDAS';
    }

    /**
     * @return array{id: string, autorizada: bool, motivo_rechazo: ?string, destino: ?array{lat: float, lng: float, direccion: ?string}, modo_viaje: string}
     */
    private function respuesta(NavegacionSolicitud $solicitud, Pedido $pedido): array
    {
        return [
            'id' => $solicitud->id,
            'autorizada' => $solicitud->autorizada,
            'motivo_rechazo' => $solicitud->motivo_rechazo,
            'destino' => $solicitud->autorizada ? $this->destino($pedido, $solicitud->tramo) : null,
            'modo_viaje' => $this->modoViaje(),
        ];
    }
}
