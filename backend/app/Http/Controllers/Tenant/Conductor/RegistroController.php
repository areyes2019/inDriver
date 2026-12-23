<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Conductor;

use App\Events\Tenant\SolicitudesRegistroCambiadas;
use App\Http\Controllers\Controller;
use App\Models\Tenant\Usuario;
use App\Services\AltaPerfilConductor;
use App\Support\CodigoRegistro;
use App\Support\TelefonoMexicano;
use App\Support\TopeRepartidoresPrueba;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Autorregistro de un repartidor desde la app (spec tenant/037, RN-09 a RN-12).
 */
class RegistroController extends Controller
{
    private const CORREO_REPETIDO = 'Ya hay una cuenta con este correo en esta flotilla. Si no recuerdas tu contraseña, usa «¿Olvidaste tu contraseña?».';

    /**
     * Crea al usuario `Conductor` `Pendiente`. El rol, el estado y el origen los pone el servidor:
     * cualquier otro campo de la petición se ignora (RN-10.2).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'codigo' => ['required', 'string', 'max:64'],
            'nombre' => ['required', 'string', 'max:255'],
            'apellido_paterno' => ['required', 'string', 'max:255'],
            'apellido_materno' => ['nullable', 'string', 'max:255'],
            'telefono' => ['required', 'string', 'max:30'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
            // spec tenant/037 v1.1, RN-28: la moto. La placa se compara normalizada (D17).
            ...AltaPerfilConductor::reglasVehiculo(),
        ], [
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'password.confirmed' => 'Las contraseñas no coinciden.',
        ]);

        $this->asegurarCodigoDeEstaFlotilla($data['codigo']);
        // spec 051, RN-15 (tenant/037 v1.2): la flotilla de prueba ya tiene sus 10 repartidores. Va en
        // `email` porque la app publicada solo pinta los errores de los campos del paso 1.
        TopeRepartidoresPrueba::exigir('email');

        $telefono = TelefonoMexicano::nacional($data['telefono']);
        if ($telefono === null) {
            throw ValidationException::withMessages(['telefono' => 'Escribe un celular de 10 dígitos.']);
        }

        $email = mb_strtolower(trim($data['email']));

        // RN-10.3: la misma regla que el alta manual; también choca con un `Rechazado`.
        $request->merge(['email' => $email])->validate([
            'email' => [Rule::unique('usuarios', 'email')],
        ], ['email.unique' => self::CORREO_REPETIDO]);

        try {
            $usuario = DB::transaction(function () use ($data, $telefono, $email) {
                $usuario = Usuario::create([
                    'nombre' => trim($data['nombre']),
                    'apellido_paterno' => trim($data['apellido_paterno']),
                    'apellido_materno' => filled($data['apellido_materno'] ?? null) ? trim($data['apellido_materno']) : null,
                    'telefono' => $telefono,
                    'email' => $email,
                    'password' => $data['password'],
                    'rol' => 'Conductor',
                    'estado' => 'Pendiente',
                    'origen' => 'App',
                ]);

                // spec tenant/037 v1.1, D14: perfil apagado y moto desde ya; autorizar los enciende.
                AltaPerfilConductor::crearPendiente($usuario, $data['placa'], $data['marca']);

                return $usuario;
            });
        } catch (UniqueConstraintViolationException $e) {
            // RN-10.5: dos registros al mismo tiempo; el índice decide. Puede chocar el correo o
            // la placa (D17), y la transacción ya revirtió los dos.
            throw str_contains($e->getMessage(), 'placa')
                ? ValidationException::withMessages(['placa' => 'Esa placa ya está registrada en esta flotilla.'])
                : ValidationException::withMessages(['email' => self::CORREO_REPETIDO]);
        }

        SolicitudesRegistroCambiadas::avisar((string) tenant('slug'));

        return response()->json([
            'token' => $usuario->createToken('panda-express')->plainTextToken,
            'usuario' => AuthController::usuarioConConductor($usuario),
        ], 201);
    }

    /**
     * Si el correo se puede usar en esta flotilla, para avisarlo al terminar el paso 1 y no hasta el
     * final (spec tenant/037 v1.1, RN-30). Lleva el límite de intentos del código, para que no sirva
     * para averiguar qué correos existen.
     */
    public function revisarCorreo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'codigo' => ['required', 'string', 'max:64'],
            'email' => ['required', 'email', 'max:255'],
        ]);

        $this->asegurarCodigoDeEstaFlotilla($data['codigo']);
        // spec 051, RN-15: se avisa al terminar el paso 1, no hasta el final.
        TopeRepartidoresPrueba::exigir('email');

        return response()->json([
            'disponible' => ! Usuario::where('email', mb_strtolower(trim($data['email'])))->exists(),
        ]);
    }

    /**
     * RN-10.1: el código tiene que ser de la flotilla de la ruta, no de otra.
     */
    private function asegurarCodigoDeEstaFlotilla(string $codigo): void
    {
        $flotilla = CodigoRegistro::buscarFlotilla($codigo);
        if (! $flotilla || $flotilla->getTenantKey() !== tenant()->getTenantKey()) {
            throw new NotFoundHttpException('No encontramos esa flotilla.');
        }
    }

    /**
     * El estado de la solicitud, para la pantalla de espera de la app (RN-12).
     */
    public function show(Request $request): JsonResponse
    {
        $usuario = $request->user('conductor-token');

        return response()->json([
            'estado' => $usuario->estado,
            'creado_en' => $usuario->created_at,
        ]);
    }
}
