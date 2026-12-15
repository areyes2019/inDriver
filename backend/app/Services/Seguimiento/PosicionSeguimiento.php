<?php

declare(strict_types=1);

namespace App\Services\Seguimiento;

use App\Events\Tenant\PosicionEnvioActualizada;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoSeguimiento;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Reenvía la posición del repartidor a la página del enlace de seguimiento (spec tenant/043, RN-10
 * y RN-11; spec tenant/035, RN-42 v1.6).
 *
 * Corre con cada posición de cada repartidor, así que no consulta la base cada vez: la relación
 * conductor → clave se guarda 60 segundos, incluido el "no tiene enlace", y se borra en cada cambio
 * de estado del pedido. Como máximo una consulta por minuto por conductor.
 */
class PosicionSeguimiento
{
    public const SEGUNDOS_EN_CACHE = 60;

    /** RN-11: mínimo entre dos posiciones reenviadas del mismo conductor. */
    public const SEGUNDOS_ENTRE_ENVIOS = 3;

    /** El valor guardado cuando el conductor no lleva un pedido con enlace. */
    private const SIN_ENLACE = '-';

    public function reenviar(string $slug, int $idConductor, float $latitud, float $longitud): void
    {
        try {
            $clave = $this->claveDe($slug, $idConductor);

            if ($clave === null || ! $this->tocaEnviar($slug, $idConductor, $latitud, $longitud)) {
                return;
            }

            PosicionEnvioActualizada::dispatch($slug, $clave, $latitud, $longitud);
        } catch (\Throwable $e) {
            // Si Reverb o la caché fallan se pierde este refresco y nada más (spec tenant/018, RN-05).
            Log::warning('No se pudo reenviar la posición al enlace de seguimiento.', [
                'tenant' => $slug,
                'id_conductor' => $idConductor,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function olvidarConductor(int $idConductor): void
    {
        $slug = tenant()?->slug;

        if ($slug !== null) {
            $this->cache()->forget($this->llave($slug, $idConductor));
        }
    }

    private function claveDe(string $slug, int $idConductor): ?string
    {
        $clave = $this->cache()->remember(
            $this->llave($slug, $idConductor),
            self::SEGUNDOS_EN_CACHE,
            fn () => $this->buscarClave($idConductor) ?? self::SIN_ENLACE,
        );

        return $clave === self::SIN_ENLACE ? null : $clave;
    }

    private function buscarClave(int $idConductor): ?string
    {
        $pedido = Pedido::where('id_conductor', $idConductor)
            ->where('origen', SeguimientoEnlaceService::ORIGEN_WHATSAPP)
            ->whereIn('estado', SeguimientoEnlaceService::ESTADOS_CON_REPARTIDOR)
            ->latest('id_pedido')
            ->value('id_pedido');

        return $pedido !== null ? PedidoSeguimiento::where('id_pedido', $pedido)->value('clave') : null;
    }

    /** RN-11: ni la misma posición dos veces ni más de una cada 3 segundos. */
    private function tocaEnviar(string $slug, int $idConductor, float $latitud, float $longitud): bool
    {
        $llave = "seguimiento:ultima:{$slug}:{$idConductor}";
        $ultima = $this->cache()->get($llave);

        if (is_array($ultima)) {
            $misma = $ultima['lat'] === $latitud && $ultima['lng'] === $longitud;

            if ($misma || microtime(true) - $ultima['t'] < self::SEGUNDOS_ENTRE_ENVIOS) {
                return false;
            }
        }

        $this->cache()->put($llave, ['lat' => $latitud, 'lng' => $longitud, 't' => microtime(true)], self::SEGUNDOS_EN_CACHE);

        return true;
    }

    private function llave(string $slug, int $idConductor): string
    {
        return "seguimiento:conductor:{$slug}:{$idConductor}";
    }

    /**
     * La caché por defecto y no la fachada a secas: con la tenencia iniciada, esa pide etiquetas que
     * la caché de base de datos no tiene (ver `FcmSender`). Las llaves ya llevan el slug.
     */
    private function cache(): Repository
    {
        return Cache::store(config('cache.default'));
    }
}
