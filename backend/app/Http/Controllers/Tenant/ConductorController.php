<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\Tenant\ConductorActivoResource;
use App\Http\Resources\Tenant\ConductorResource;
use App\Models\Tenant\Auditoria;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\Usuario;
use App\Notifications\CredencialesConductor;
use App\Services\AltaPerfilConductor;
use App\Support\DespachadorDeConductor;
use App\Support\MarcaFlotilla;
use App\Support\PasswordGenerada;
use App\Support\Placa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ConductorController extends Controller
{
    public function usuariosDisponibles(): JsonResponse
    {
        $usuarios = Usuario::query()
            ->where('rol', 'Conductor')
            ->where('estado', 'Activo')
            ->whereNotIn('id_usuario', Conductor::query()->pluck('id_usuario'))
            ->orderBy('nombre')
            ->get(['id_usuario', 'nombre', 'apellido_paterno', 'email']);

        return response()->json(['data' => $usuarios]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Conductor::query()
            ->deUsuariosAutorizados()
            ->with(['usuario', 'despachador.usuario', 'vehiculo'])
            ->withSum('ventasViajes as viajes_vendidos', 'cantidad_viajes')
            ->withCount(['pedidosParaSaldo as viajes_consumidos' => fn ($q) => $q->where('prepago_descontado', true)])
            // Comisión pendiente por fila, con la misma técnica que `saldo_viajes` (spec tenant/030,
            // adición 8): dos sumas por página, ninguna consulta por conductor.
            ->withSum('comisiones as comision_generada', 'importe_comision')
            ->withSum('liquidacionesComision as comision_pagada', 'monto')
            ->orderBy('id_conductor');

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('numero_licencia', 'like', "%{$search}%")
                    ->orWhereHas('usuario', function ($q) use ($search) {
                        $q->where('nombre', 'like', "%{$search}%")
                            ->orWhere('apellido_paterno', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        return ConductorResource::collection($query->paginate(15));
    }

    /**
     * Para el mapa y la lista lateral del Panel (spec tenant/009, tenant/014).
     */
    public function activos(): AnonymousResourceCollection
    {
        // Las relaciones, el pedido activo y las dos subconsultas del saldo viven en
        // `Conductor::scopeConDatosDePanel` desde la spec tenant/027: el evento
        // `conductor.disponibilidad-cambiada` arma la misma fila para insertarla en el Panel sin
        // recargar, y las dos tienen que salir idénticas. Va al final de la cadena porque su
        // `select('conductores.*')` borraría los agregados si se encadenara antes.
        $conductores = Conductor::query()
            ->deUsuariosAutorizados()
            ->whereHas('estadoActual', fn ($q) => $q->where('estado', 'ONLINE'))
            ->join('usuarios', 'usuarios.id_usuario', '=', 'conductores.id_usuario')
            ->orderBy('usuarios.nombre')
            ->conDatosDePanel()
            ->get();

        return ConductorActivoResource::collection($conductores);
    }

    public function show(Conductor $conductor): JsonResponse
    {
        $conductor->load(['usuario', 'despachador.usuario', 'vehiculo']);

        return response()->json(new ConductorResource($conductor));
    }

    public function saldoViajes(Conductor $conductor): JsonResponse
    {
        return response()->json([
            'id_conductor' => $conductor->id_conductor,
            'saldo_viajes' => VentaViajeConductorController::saldoConductor($conductor),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id_usuario' => ['required', 'integer'],
            ...AltaPerfilConductor::reglas(),
        ]);

        $usuario = Usuario::find($data['id_usuario']);

        if (! $usuario || $usuario->rol !== 'Conductor') {
            throw ValidationException::withMessages([
                'id_usuario' => 'El usuario seleccionado no existe o no tiene rol Conductor.',
            ]);
        }

        if (Conductor::where('id_usuario', $usuario->id_usuario)->exists()) {
            throw ValidationException::withMessages([
                'id_usuario' => 'Este usuario ya tiene un perfil de conductor.',
            ]);
        }

        $conductor = DB::transaction(fn () => AltaPerfilConductor::crear($usuario, $data));
        $conductor->load(['usuario', 'despachador.usuario', 'vehiculo']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'conductores',
            'accion' => 'ALTA',
            'descripcion' => "Alta del perfil de conductor de {$conductor->usuario->nombre} {$conductor->usuario->apellido_paterno}",
        ]);

        return response()->json(new ConductorResource($conductor), 201);
    }

    /**
     * `disponibilidad` no forma parte de este `PUT` (spec tenant/003): el AdminCliente no decide la
     * disponibilidad operativa de un conductor, la sincroniza el propio conductor al conectarse/
     * desconectarse desde `panda_express` (`Conductor\EstadoController@actualizar`, spec
     * tenant/013). Si el payload la incluye, `validate()` la descarta sin error.
     */
    public function update(Request $request, Conductor $conductor): JsonResponse
    {
        $data = $request->validate([
            ...AltaPerfilConductor::reglasLicencia(),
            'estado' => ['required', Rule::in(['ACTIVO', 'INACTIVO', 'BLOQUEADO'])],
            'id_despachador' => ['nullable', 'integer', 'exists:despachadores,id_despachador'],
            ...$this->reglasVehiculo($conductor->vehiculo?->id_vehiculo),
        ]);

        $data['id_despachador'] = DespachadorDeConductor::resolver(DespachadorDeConductor::normalizar($data), $data['estado']);
        $datosVehiculo = $this->extraerDatosVehiculo($data);
        unset($data['placa'], $data['marca'], $data['numero_licencia'], $data['fecha_vencimiento_licencia']);
        // spec tenant/037 v1.1, RN-32: con la licencia suspendida no se sobrescribe la guardada.
        $data = [...$data, ...AltaPerfilConductor::datosLicencia($request->all())];

        DB::transaction(function () use ($conductor, $data, $datosVehiculo) {
            $conductor->update($data);
            $conductor->vehiculo()->updateOrCreate([], $datosVehiculo);
        });
        $conductor->load(['usuario', 'despachador.usuario', 'vehiculo']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'conductores',
            'accion' => 'EDICION',
            'descripcion' => "Edición del perfil de conductor de {$conductor->usuario->nombre} {$conductor->usuario->apellido_paterno}",
        ]);

        return response()->json(new ConductorResource($conductor));
    }

    /**
     * Elimina al conductor por completo: su cuenta, su perfil y su moto. Solo si no tiene historial
     * (viajes, compras de viajes, movimientos de saldo, comisiones ni liquidaciones): borrar la
     * cuenta borra en cascada ese historial y cambiaría los reportes de pagos. Con historial se
     * responde 409 y el Panel le pide darlo de baja (Inactivo). Pide la contraseña de quien lo
     * borra, igual que Usuarios → Eliminar.
     */
    public function destroy(Request $request, Conductor $conductor): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string'],
        ]);

        if (! Hash::check($data['password'], $request->user('usuario')->password)) {
            throw ValidationException::withMessages([
                'password' => 'La contraseña no es correcta.',
            ]);
        }

        $historial = $conductor->historial();

        if (array_sum($historial) > 0) {
            return response()->json([
                'message' => Conductor::SIN_BORRAR_CON_HISTORIAL,
                'historial' => $historial,
            ], 409);
        }

        $usuario = $conductor->usuario;
        $nombre = "{$usuario->nombre} {$usuario->apellido_paterno}";

        DB::transaction(function () use ($usuario) {
            $usuario->tokens()->delete();
            // El perfil, la moto, el estado y el registro de push se van en cascada con la cuenta.
            $usuario->delete();
        });

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'conductores',
            'accion' => 'BAJA',
            'descripcion' => "Eliminó al conductor {$nombre}",
        ]);

        return response()->json(['message' => "Se eliminó a {$nombre}."]);
    }

    /**
     * Vuelve a mandar el correo de bienvenida con una contraseña nueva. La original solo existe
     * hasheada, así que no hay forma de reenviarla: se genera otra con `PasswordGenerada` (la misma
     * del alta) y la anterior deja de servir.
     */
    public function reenviarCredenciales(Request $request, Conductor $conductor): JsonResponse
    {
        $usuario = $conductor->usuario;
        $password = PasswordGenerada::generar();

        $usuario->update(['password' => $password]);

        Notification::route('mail', $usuario->email)->notify(new CredencialesConductor(
            tenant('nombre_comercial'),
            (string) tenant('codigo_registro'),
            $usuario->email,
            $password,
            $usuario->nombre,
            MarcaFlotilla::logoUrl(),
        ));

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'usuarios',
            'accion' => 'EDICION',
            'descripcion' => "Reenvío de credenciales al conductor {$usuario->nombre} {$usuario->apellido_paterno}",
        ]);

        return response()->json([
            'message' => "Se enviaron nuevas credenciales a {$usuario->email}.",
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasVehiculo(?int $ignorarVehiculoId = null): array
    {
        return AltaPerfilConductor::reglasVehiculo($ignorarVehiculoId);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function extraerDatosVehiculo(array $data): array
    {
        return [
            'placa' => Placa::normalizar($data['placa']),
            'marca' => trim($data['marca']),
        ];
    }
}
