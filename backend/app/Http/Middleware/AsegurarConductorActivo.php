<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Va después de `auth:conductor-token` en las rutas operativas de la app (spec tenant/037, D4 y
 * RN-20): solo opera un usuario `Activo` con perfil de conductor `ACTIVO`.
 *
 * Antes el estado se revisaba únicamente al iniciar sesión, así que un conductor suspendido con la
 * sesión abierta seguía recibiendo pedidos. Ahora se revisa en cada petición, y eso cubre también
 * a los autorregistrados pendientes o rechazados, que sí tienen sesión (D5).
 */
class AsegurarConductorActivo
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user('conductor-token');

        if (! $usuario || $usuario->estado !== 'Activo' || $usuario->conductor?->estado !== 'ACTIVO') {
            return response()->json([
                'codigo' => 'cuenta_no_activa',
                'estado' => $usuario?->estado,
                'message' => 'Tu cuenta no está activa.',
            ], 403);
        }

        return $next($request);
    }
}
