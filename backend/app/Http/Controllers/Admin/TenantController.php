<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\TenantResource;
use App\Jobs\CrearAdminClienteInicial;
use App\Models\LogCentral;
use App\Models\Tenant;
use App\Models\Tenant\ConfiguracionTenant;
use App\Support\SaldoViajesTenant;
use App\Support\SlugsReservados;
use App\Support\UrlAppClientesTenant;
use App\Support\UrlPanelTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TenantController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Tenant::query()->orderByDesc('id_tenant');

        if ($search = $request->query('search')) {
            $query->where('nombre_comercial', 'like', "%{$search}%");
        }

        // spec 051, §8.6: "Solo pruebas".
        if ($request->query('tipo') === 'Prueba') {
            $query->where('tipo', 'Prueba');
        }

        return TenantResource::collection($query->paginate(15));
    }

    public function show(Tenant $tenant): JsonResponse
    {
        $appClientesPrendida = null;
        $promocionesHabilitadas = null;

        tenancy()->initialize($tenant);

        try {
            $saldoViajes = SaldoViajesTenant::actualONull();

            try {
                $appClientesPrendida = ConfiguracionTenant::appClientesPrendida();
                $promocionesHabilitadas = ConfiguracionTenant::promocionesHabilitadas();
            } catch (\Throwable $e) {
                Log::warning('No se pudo leer si el tenant tiene prendida la app de clientes.', [
                    'id_tenant' => $tenant->id_tenant,
                    'error' => $e->getMessage(),
                ]);
            }
        } finally {
            tenancy()->end();
        }

        return response()->json((new TenantResource($tenant))->resolve() + [
            'saldo_viajes' => $saldoViajes,
            'url_panel' => UrlPanelTenant::login($tenant->slug),
            'url_app_clientes' => UrlAppClientesTenant::inicio($tenant->slug),
            'app_clientes_prendida' => $appClientesPrendida,
            // spec tenant/044, D-07.
            'promociones_habilitadas' => $promocionesHabilitadas,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nombre_comercial' => ['required', 'string', 'max:255'],
            'razon_social' => ['required', 'string', 'max:255'],
            'rfc' => ['nullable', 'string', 'max:255', Rule::unique('tenants', 'rfc')],
            'telefono' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('tenants', 'email')],
            'nombre' => ['required', 'string', 'max:255'],
            'apellido_paterno' => ['required', 'string', 'max:255'],
            'apellido_materno' => ['nullable', 'string', 'max:255'],
        ]);

        // nombre/apellido_paterno/apellido_materno son del AdminCliente inicial, no del tenant:
        // no se guardan en `tenants` (ver 010-alta-admin-cliente-tenant.md), solo se usan abajo.
        $tenant = new Tenant(collect($data)->only([
            'nombre_comercial', 'razon_social', 'rfc', 'telefono', 'email',
        ])->all());
        $tenant->slug = self::generarSlugUnico($data['nombre_comercial']);

        try {
            // Sin DB::transaction: el aprovisionamiento de la base del tenant (stancl/tenancy)
            // reconecta la conexión central por debajo y la invalida ("no active transaction").
            // El rollback se hace a mano: si algo falla después de insertar el tenant, se borra.
            $tenant->save();

            LogCentral::create([
                'id_tenant' => $tenant->id_tenant,
                'id_admin' => $request->user('admin')->id_admin,
                'tipo' => 'TENANT',
                'accion' => 'ALTA',
                'descripcion' => "Alta del tenant {$tenant->nombre_comercial}",
            ]);

            // Si esto falla, no revierte el tenant (ya quedó creado y migrado): el job registra
            // el error a mano y no relanza la excepción.
            CrearAdminClienteInicial::dispatchSync(
                $tenant,
                $data['nombre'],
                $data['apellido_paterno'],
                $data['apellido_materno'] ?? null,
            );
        } catch (\Throwable $e) {
            Log::error('No se pudo crear el tenant', ['error' => $e->getMessage()]);

            if ($tenant->exists) {
                try {
                    $tenant->delete();
                } catch (\Throwable $cleanupError) {
                    // No relanzar: si la reversión falla (p. ej. el usuario de MySQL no tiene
                    // permiso DROP DATABASE sobre bases fuera del panel del hosting), no debe
                    // enmascarar el error original ni tumbar la respuesta con un 500 sin JSON.
                    Log::error('No se pudo revertir el tenant tras un fallo de aprovisionamiento', [
                        'id_tenant' => $tenant->id_tenant,
                        'error' => $cleanupError->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'message' => 'No se pudo crear el tenant, intenta de nuevo.',
            ], 500);
        }

        return response()->json(new TenantResource($tenant), 201);
    }

    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $data = $request->validate([
            'nombre_comercial' => ['required', 'string', 'max:255'],
            'razon_social' => ['required', 'string', 'max:255'],
            'rfc' => ['nullable', 'string', 'max:255', Rule::unique('tenants', 'rfc')->ignore($tenant->id_tenant, 'id_tenant')],
            'telefono' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('tenants', 'email')->ignore($tenant->id_tenant, 'id_tenant')],
        ]);

        $tenant->update($data);

        LogCentral::create([
            'id_tenant' => $tenant->id_tenant,
            'id_admin' => $request->user('admin')->id_admin,
            'tipo' => 'TENANT',
            'accion' => 'EDICION',
            'descripcion' => "Edición del tenant {$tenant->nombre_comercial}",
        ]);

        return response()->json(new TenantResource($tenant));
    }

    public function cambiarEstado(Request $request, Tenant $tenant): JsonResponse
    {
        if (! in_array($tenant->estado, ['Activo', 'Suspendido'], true)) {
            return response()->json([
                'message' => 'Solo se puede alternar entre Activo y Suspendido.',
            ], 422);
        }

        $tenant->estado = $tenant->estado === 'Activo' ? 'Suspendido' : 'Activo';
        $tenant->modo_estado = 'MANUAL';
        $tenant->save();

        LogCentral::create([
            'id_tenant' => $tenant->id_tenant,
            'id_admin' => $request->user('admin')->id_admin,
            'tipo' => 'TENANT',
            'accion' => 'CAMBIO_ESTADO',
            'descripcion' => "Cambio de estado del tenant {$tenant->nombre_comercial} a {$tenant->estado}",
        ]);

        return response()->json(new TenantResource($tenant));
    }

    public function destroy(Request $request, Tenant $tenant): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string'],
        ]);

        if (! Hash::check($data['password'], $request->user('admin')->password)) {
            throw ValidationException::withMessages([
                'password' => 'La contraseña no es correcta.',
            ]);
        }

        // Se registra antes de borrar: logs_centrales.id_tenant es nullOnDelete, así que después
        // del borrado ya no se podría asociar el log al tenant.
        LogCentral::create([
            'id_tenant' => $tenant->id_tenant,
            'id_admin' => $request->user('admin')->id_admin,
            'tipo' => 'TENANT',
            'accion' => 'BAJA',
            'descripcion' => "Baja del tenant {$tenant->nombre_comercial}",
        ]);

        // Dispara la eliminación física de la base de datos del tenant (stancl/tenancy), mismo
        // mecanismo que ya usa el rollback de store() cuando falla el aprovisionamiento.
        $tenant->delete();

        return response()->json([
            'message' => 'Tenant eliminado correctamente.',
        ]);
    }

    /**
     * También lo usa la prueba gratis (spec 051, RN-04).
     */
    public static function generarSlugUnico(string $nombreComercial): string
    {
        $base = Str::slug($nombreComercial) ?: 'tenant';
        $slug = $base;
        $suffix = 2;

        // Un slug reservado se trata como uno ocupado (spec tenant/001, enmienda "el slug va
        // inmediatamente después del dominio", RN-S5): "Admin" produce `admin-2`.
        while (SlugsReservados::esReservado($slug) || Tenant::where('slug', $slug)->exists()) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }
}
