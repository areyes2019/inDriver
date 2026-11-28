<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Events\Tenant\SolicitudesRegistroCambiadas;
use App\Http\Controllers\Controller;
use App\Models\Tenant\Auditoria;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\Usuario;
use App\Notifications\BienvenidaConductor;
use App\Services\AltaPerfilConductor;
use App\Support\DespachadorDeConductor;
use App\Support\MarcaFlotilla;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Solicitudes de registro de repartidores que se registraron desde la app (spec tenant/037, RN-13
 * a RN-18). Una solicitud es un `Usuario` con `origen = App`; su estado dice si está pendiente,
 * autorizada (`Activo`) o rechazada (D3).
 */
class SolicitudRegistroController extends Controller
{
    private const YA_ATENDIDA = 'Esta solicitud ya fue atendida.';

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'estado' => ['nullable', Rule::in(['Pendiente', 'Activo', 'Rechazado'])],
        ]);
        $estado = $data['estado'] ?? 'Pendiente';

        $solicitudes = Usuario::query()
            ->with('conductor.vehiculo')
            ->where('origen', 'App')
            // "Autorizadas" son las que se autorizaron, aunque después se suspendan.
            ->when(
                $estado === 'Activo',
                fn ($q) => $q->whereNotNull('autorizado_en'),
                fn ($q) => $q->where('estado', $estado),
            )
            ->orderByDesc('created_at')
            ->paginate(15);

        // spec tenant/037 v1.1, RN-14: el dueño revisa también la moto.
        $solicitudes->through(fn (Usuario $u) => [
            'id_usuario' => $u->id_usuario,
            'nombre' => $u->nombre,
            'apellido_paterno' => $u->apellido_paterno,
            'apellido_materno' => $u->apellido_materno,
            'telefono' => $u->telefono,
            'email' => $u->email,
            'estado' => $u->estado,
            'created_at' => $u->created_at,
            'autorizado_en' => $u->autorizado_en,
            'placa' => $u->conductor?->vehiculo?->placa,
            'marca' => $u->conductor?->vehiculo?->marca,
        ]);

        return response()->json($solicitudes);
    }

    public function pendientes(): JsonResponse
    {
        return response()->json(['total' => Usuario::solicitudesPendientes()]);
    }

    /**
     * RN-15 y RN-16 (v1.1): activa la cuenta, enciende el perfil que se creó al registrarse y manda
     * la bienvenida una sola vez. Solo recibe el despachador, que se pide únicamente con 2 o más
     * activos. El `UPDATE ... WHERE estado = 'Pendiente'` es el candado (D10): de dos
     * autorizaciones simultáneas solo una cambia la fila; la otra recibe 409.
     */
    public function autorizar(Request $request, int $id): JsonResponse
    {
        $usuario = $this->buscarSolicitud($id);
        $data = $request->validate([
            'id_despachador' => ['nullable', 'integer'],
        ]);

        DB::transaction(function () use ($usuario, $data) {
            $cambiadas = Usuario::whereKey($usuario->id_usuario)
                ->where('estado', 'Pendiente')
                ->update(['estado' => 'Activo', 'autorizado_en' => now()]);

            if ($cambiadas !== 1) {
                throw new HttpException(409, self::YA_ATENDIDA);
            }

            $conductor = $usuario->conductor;
            if (! $conductor) {
                throw new HttpException(409, 'Esta solicitud no tiene moto registrada. Recházala y pide que se registre de nuevo.');
            }

            AltaPerfilConductor::activar($conductor, DespachadorDeConductor::normalizar($data));
        });

        $usuario->refresh();

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'usuarios',
            'accion' => 'CAMBIO_ESTADO',
            'descripcion' => "Autorizó la solicitud de registro de {$usuario->nombre} {$usuario->apellido_paterno}",
        ]);

        $enviada = $this->mandarBienvenida($usuario);

        SolicitudesRegistroCambiadas::avisar((string) tenant('slug'));

        return response()->json(['bienvenida_enviada' => $enviada]);
    }

    /**
     * RN-17: sin correo. Se borran sus tokens para que la app pase a la pantalla de rechazo en su
     * siguiente consulta.
     */
    public function rechazar(Request $request, int $id): JsonResponse
    {
        $usuario = $this->buscarSolicitud($id);

        DB::transaction(function () use ($usuario) {
            $cambiadas = Usuario::whereKey($usuario->id_usuario)
                ->where('estado', 'Pendiente')
                ->update(['estado' => 'Rechazado']);

            if ($cambiadas !== 1) {
                throw new HttpException(409, self::YA_ATENDIDA);
            }

            // v1.1: sin perfil ni moto, la placa queda libre para otro registro. El vehículo se
            // borra en cascada con el perfil.
            Conductor::where('id_usuario', $usuario->id_usuario)->delete();
        });

        $usuario->tokens()->delete();

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'usuarios',
            'accion' => 'CAMBIO_ESTADO',
            'descripcion' => "Rechazó la solicitud de registro de {$usuario->nombre} {$usuario->apellido_paterno}",
        ]);

        SolicitudesRegistroCambiadas::avisar((string) tenant('slug'));

        return response()->json(status: 204);
    }

    /**
     * RN-16: `bienvenida_enviada_en` se llena con un `UPDATE` condicional antes de mandar, así un
     * reintento nunca manda dos. Si el envío falla se vuelve a dejar en `null`: la autorización se
     * queda y el Panel ofrece "Reenviar acceso".
     */
    private function mandarBienvenida(Usuario $usuario): bool
    {
        $marcada = Usuario::whereKey($usuario->id_usuario)
            ->whereNull('bienvenida_enviada_en')
            ->update(['bienvenida_enviada_en' => now()]);

        if ($marcada !== 1) {
            return false;
        }

        try {
            Notification::route('mail', $usuario->email)->notify(new BienvenidaConductor(
                (string) tenant('nombre_comercial'),
                (string) tenant('codigo_registro'),
                $usuario->email,
                $usuario->nombre,
                MarcaFlotilla::logoUrl(),
            ));
        } catch (Throwable $e) {
            report($e);
            Usuario::whereKey($usuario->id_usuario)->update(['bienvenida_enviada_en' => null]);

            return false;
        }

        return true;
    }

    /**
     * Solo usuarios que vinieron de la app: un usuario dado de alta en el Panel no es una
     * solicitud (RN-15.1), aunque su id exista.
     */
    private function buscarSolicitud(int $id): Usuario
    {
        $usuario = Usuario::where('origen', 'App')->find($id);

        if (! $usuario) {
            abort(404, 'No encontramos esa solicitud.');
        }

        if ($usuario->estado !== 'Pendiente') {
            throw new HttpException(409, self::YA_ATENDIDA);
        }

        return $usuario;
    }
}
