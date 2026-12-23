<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SoloLecturaEspectador;
use App\Http\Resources\Tenant\CiudadResource;
use App\Http\Resources\Tenant\UsuarioResource;
use App\Models\Tenant\Ciudad;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\ZonaServicio;
use App\Models\VerificacionPrueba;
use App\Services\AltaPerfilConductor;
use App\Support\SoporteWhatsapp;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $usuario = Usuario::where('email', $credentials['email'])->first();

        if (! $usuario || ! Hash::check($credentials['password'], $usuario->password) || $usuario->estado !== 'Activo') {
            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        Auth::guard('usuario')->login($usuario);
        // Un login real termina cualquier sesión de espectador de ADMIN_CENTRAL en este navegador.
        $request->session()->forget(SoloLecturaEspectador::SESION);
        $request->session()->regenerate();

        $usuario->forceFill(['ultimo_acceso' => now()])->save();

        return response()->json($this->respuestaUsuario($usuario));
    }

    /**
     * spec 051, RN-13: el prospecto entra a su Panel recién creado sin volver a escribir su
     * contraseña. La entrada es de un solo uso y vale 15 minutos.
     */
    public function entrarPrueba(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'max:64'],
            'entrada' => ['required', 'string', 'max:128'],
        ]);

        $verificacion = VerificacionPrueba::where('uuid', $data['id'])
            ->where('id_tenant', tenant()->getTenantKey())
            ->whereNull('entrada_usada_en')
            ->where('updated_at', '>=', now()->subMinutes(15))
            ->first();

        if ($verificacion === null || ! hash_equals((string) $verificacion->entrada_hash, hash('sha256', $data['entrada']))) {
            return response()->json(['message' => 'Entra con tu correo y contraseña.'], 403);
        }

        $usuario = Usuario::where('email', $verificacion->email)->where('rol', 'AdminCliente')->where('estado', 'Activo')->first();

        if ($usuario === null) {
            return response()->json(['message' => 'Entra con tu correo y contraseña.'], 403);
        }

        $verificacion->update(['entrada_usada_en' => now()]);

        Auth::guard('usuario')->login($usuario);
        $request->session()->forget(SoloLecturaEspectador::SESION);
        $request->session()->regenerate();
        $usuario->forceFill(['ultimo_acceso' => now()])->save();

        return response()->json($this->respuestaUsuario($usuario));
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('usuario')->logout();

        // El espectador comparte la sesión con su login de ADMIN_CENTRAL: invalidarla lo sacaría
        // también del admin. Solo se cierra el lado del Panel.
        if ($request->session()->pull(SoloLecturaEspectador::SESION)) {
            return response()->json(status: 204);
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(status: 204);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            ...$this->respuestaUsuario($request->user('usuario')),
            'espectador' => $request->session()->has(SoloLecturaEspectador::SESION),
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        Password::broker('usuarios')->sendResetLink($request->only('email'));

        return response()->json([
            'message' => 'Si el correo existe, se envió un enlace de recuperación.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $status = Password::broker('usuarios')->reset(
            $data,
            function (Usuario $usuario, string $password) {
                $usuario->forceFill(['password' => Hash::make($password)])->save();

                event(new PasswordReset($usuario));
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => [__($status)],
            ]);
        }

        return response()->json(['message' => __($status)]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'password_actual' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $usuario = $request->user('usuario');

        if (! Hash::check($data['password_actual'], $usuario->password)) {
            throw ValidationException::withMessages([
                'password_actual' => 'La contraseña actual no es correcta.',
            ]);
        }

        $usuario->forceFill(['password' => Hash::make($data['password'])])->save();

        return response()->json(['message' => 'Contraseña actualizada correctamente.']);
    }

    /**
     * Además de los datos propios del usuario (incluida `ciudades`, lo que este usuario tiene
     * asignado si es AdminCliente), agrega `ciudades_tenant`: la unión de las ciudades asignadas a
     * cualquier AdminCliente del tenant. El mapa del Panel (visible para AdminCliente y
     * Despachador) se centra con `ciudades_tenant`, no con `ciudades`, porque el Despachador nunca
     * tiene ciudades propias pero debe ver el mismo encuadre que su AdminCliente configuró.
     *
     * También agrega `cobertura_bounds`: el rectángulo que envuelve las zonas de cobertura
     * (`zonas_servicio`) activas del tenant, usado para acotar el autocompletado de direcciones de
     * pedidos al área de servicio configurada (spec `tenant/016-geocerca-area-servicio.md`).
     *
     * @return array<string, mixed>
     */
    private function respuestaUsuario(Usuario $usuario): array
    {
        $usuario->load('ciudades');
        $data = (new UsuarioResource($usuario))->resolve();

        $ciudadesTenant = Ciudad::whereHas('usuarios', fn ($query) => $query->where('rol', 'AdminCliente'))
            ->get();
        $data['ciudades_tenant'] = CiudadResource::collection($ciudadesTenant)->resolve();
        $data['cobertura_bounds'] = ZonaServicio::boundsDeZonasActivas();
        $data['usar_despachadores'] = ConfiguracionTenant::obtener(ConfiguracionTenant::USAR_DESPACHADORES, 'No');
        // spec tenant/037 v1.1, D16: los formularios del Panel muestran la licencia deshabilitada.
        $data['pedir_licencia'] = AltaPerfilConductor::pideLicencia();
        // spec tenant/044, D-07: el menú muestra Promociones solo si Moto Panda la habilitó.
        $data['promociones'] = ConfiguracionTenant::promocionesHabilitadas();
        // spec tenant/046, RN-65: el botón "Modificar ruta" y la sección de pendientes.
        $data['modificar_ruta'] = ConfiguracionTenant::modificarRutaActiva();
        // spec tenant/050 §5.8, E5-05: la sección "Avisos del agente" del menú.
        $data['agente_eventos'] = ConfiguracionTenant::agenteEventos();
        // spec tenant/047, D-03 y D-08: la barra superior muestra el nombre y la ciudad de la flotilla.
        $data['flotilla'] = [
            'nombre' => tenant('nombre_comercial'),
            'ciudad' => filled(tenant('ciudad')) ? tenant('ciudad') : null,
        ];
        // spec 051: primeros pasos solo en pruebas (T-05) y los enlaces al WhatsApp de soporte
        // (D-07): "Comprar envíos" (RN-29) y la ayuda de los primeros pasos (RN-28).
        $negocio = (string) tenant('nombre_comercial');
        $data['prueba'] = tenant('tipo') === 'Prueba';
        $data['soporte'] = [
            'visible' => SoporteWhatsapp::visible(),
            'ayuda' => SoporteWhatsapp::enlace("Hola, tengo una duda sobre mi prueba de Vlyyt ({$negocio})"),
            'comprar' => SoporteWhatsapp::enlace("Hola, quiero comprar más envíos para {$negocio}"),
        ];
        $data['enlace_app'] = (string) config('prueba.enlace_app');

        return $data;
    }
}
