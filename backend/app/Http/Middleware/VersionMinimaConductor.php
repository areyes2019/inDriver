<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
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

        return $next($request);
    }
}
