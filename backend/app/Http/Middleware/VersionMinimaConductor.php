<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pide actualizar la app del conductor cuando es más vieja que `CONDUCTOR_VERSION_MINIMA`
 * (spec tenant/039, D8 y RN-17). La App manda su `versionCode` en `X-App-Version` desde la 1.4;
 * sin el encabezado cuenta como versión 0.
 *
 * Con el mínimo en 0 (el valor por defecto) deja pasar todo. Subirlo es una decisión aparte
 * (RN-18): una App anterior a la 1.4 no sabe mostrar la pantalla de actualización, solo el error.
 */
class VersionMinimaConductor
{
    public function handle(Request $request, Closure $next): Response
    {
        $minima = (int) config('app.conductor_version_minima');

        if ($minima > 0 && (int) $request->header('X-App-Version', '0') < $minima) {
            return response()->json([
                'message' => 'Hay una versión nueva de Moto Panda. Actualízala desde Google Play para seguir.',
                'actualizar' => true,
            ], 426);
        }

        $respuesta = $next($request);
        $this->recordarVersion($request);

        return $respuesta;
    }

    /**
     * spec tenant/046, RN-66: el Panel y las ofertas necesitan saber qué app trae cada repartidor. Se
     * guarda después de la petición, cuando el guard ya resolvió quién es, y solo si cambió.
     */
    private function recordarVersion(Request $request): void
    {
        $version = (int) $request->header('X-App-Version', '0');

        try {
            $conductor = $request->user('conductor-token')?->conductor;

            if ($version > 0 && $conductor !== null && (int) $conductor->version_app !== $version) {
                $conductor->forceFill(['version_app' => $version, 'version_app_en' => now()])->saveQuietly();
            }
        } catch (\Throwable $e) {
            Log::warning('No se pudo guardar la versión de la app del conductor.', ['error' => $e->getMessage()]);
        }
    }
}
