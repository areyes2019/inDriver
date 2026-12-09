<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Conductor;

use App\Http\Controllers\Controller;
use App\Http\Resources\Tenant\UsuarioResource;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorDispositivo;
use App\Models\Tenant\ConductorEstado;
use App\Models\Tenant\Usuario;
use App\Services\DisponibilidadService;
use App\Services\NavegacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** @var list<string> */
    public const ESTADOS_CON_SESION = ['Activo', 'Pendiente', 'Rechazado'];

    public function __construct(private readonly DisponibilidadService $disponibilidad) {}

    /**
     * Login de la app de conductor (panda_express), por token de Sanctum en vez de sesión (spec
     * tenant/013) — solo emite token a un `Usuario` con `rol = 'Conductor'`.
     *
     * Un autorregistrado `Pendiente` o `Rechazado` también entra (spec tenant/037, D5), para ver
     * el estado de su solicitud; lo que no puede es operar (`conductor.activo`, RN-20).
     */
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $usuario = Usuario::where('email', $credentials['email'])
            ->where('rol', 'Conductor')
            ->first();

        if (! $usuario || ! Hash::check($credentials['password'], $usuario->password) || ! in_array($usuario->estado, self::ESTADOS_CON_SESION, true)) {
            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        $usuario->forceFill(['ultimo_acceso' => now()])->save();

        return response()->json([
            'token' => $usuario->createToken('panda-express')->plainTextToken,
            'usuario' => self::usuarioConConductor($usuario, NavegacionController::versionApp($request)),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $conductor = $request->user('conductor-token')->conductor;

        // Un autorregistrado pendiente todavía no tiene perfil (spec tenant/037, D7): no hay nada
        // que desconectar ni token de push que borrar.
        if ($conductor) {
            // Al cerrar sesión se desconecta siempre (spec tenant/019, RN-05), aunque tenga un
            // pedido en curso: a diferencia de `PUT /estado`, aquí no hay a quién devolverle un error.
            $this->disponibilidad->desconectar($conductor, forzar: true, motivo: ConductorEstado::MOTIVO_CIERRE_SESION);

            // spec tenant/036, RN-09: con una sola app para todas las flotillas, el mismo teléfono
            // puede entrar después a otra flotilla. Si su token de push se quedara aquí, esta
            // flotilla le seguiría mandando avisos. Al volver a entrar, la app lo registra otra vez.
            ConductorDispositivo::where('id_conductor', $conductor->id_conductor)->delete();
        }

        $request->user('conductor-token')->currentAccessToken()->delete();

        return response()->json(status: 204);
    }

    public function me(Request $request): JsonResponse
    {
        $usuario = $request->user('conductor-token');

        return response()->json(self::usuarioConConductor($usuario, NavegacionController::versionApp($request)) + [
            'conexion' => self::conexion($usuario->conductor),
        ]);
    }

    /**
     * Estado real de conexión según el servidor (spec tenant/013; spec tenant/019, RN-10): la App
     * 1.6 lo pide al abrir y al volver para no mostrar un "en línea" que aquí ya no existe, y para
     * avisar "Te desconectamos por falta de señal" cuando el motivo fue la inactividad (RN-04).
     *
     * @return array{estado: string, motivo_desconexion: ?string, desde: ?string}
     */
    private static function conexion(?Conductor $conductor): array
    {
        $estado = $conductor ? ConductorEstado::where('id_conductor', $conductor->id_conductor)->first() : null;
        $enLinea = $estado?->estado === 'ONLINE';

        return [
            'estado' => $enLinea ? 'ONLINE' : 'OFFLINE',
            'motivo_desconexion' => $enLinea ? null : $estado?->motivo_desconexion,
            'desde' => ($enLinea ? $estado?->ultima_conexion : $estado?->ultima_desconexion)?->toIso8601String(),
        ];
    }

    /**
     * `UsuarioResource` más el `id_conductor`. El canal de tiempo real es uno por tenant (spec
     * tenant/018), así que la App recibe también los eventos de sus compañeros y necesita este id
     * para quedarse solo con los suyos — por ejemplo, para no anunciar como propia la acreditación
     * de saldo de otro conductor. No se agrega a `UsuarioResource` porque ese recurso también
     * sirve listados del Panel, donde cargar la relación por fila sería una consulta por usuario.
     *
     * `navegacion_integrada` es el mapa integrado de la 1.6 (spec tenant/041, RN-40); la 1.5.1 lo
     * ignora.
     *
     * @return array<string, mixed>
     */
    public static function usuarioConConductor(Usuario $usuario, int $versionApp = 0): array
    {
        return (new UsuarioResource($usuario))->resolve() + [
            'id_conductor' => $usuario->conductor?->id_conductor,
            'navegacion_integrada' => app(NavegacionService::class)->paraLaApp($usuario->conductor, $versionApp),
        ];
    }
}
