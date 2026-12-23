<?php

declare(strict_types=1);

namespace App\Services\Prueba;

use App\Http\Controllers\Admin\TenantController;
use App\Mail\BienvenidaPruebaMail;
use App\Mail\PruebaNuevaMail;
use App\Models\AdminCentral;
use App\Models\LogCentral;
use App\Models\PaqueteViaje;
use App\Models\Tenant;
use App\Models\Tenant\Ciudad;
use App\Models\Tenant\CompraPaquete;
use App\Models\Tenant\Usuario;
use App\Models\VerificacionPrueba;
use App\Support\CodigoRegistro;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Crea la flotilla de prueba de una verificación ya confirmada (spec 051, RN-10 a RN-14, RN-23 y
 * RN-24): el mismo proceso del alta central (spec 008), con el AdminCliente que eligió su
 * contraseña (spec 011), su ciudad (spec 012) y los 100 envíos (spec 010).
 */
class CreacionFlotillaPrueba
{
    /**
     * Devuelve la entrada de un solo uso para el Panel (RN-13).
     *
     * @throws \Throwable Si algo falla; la flotilla a medias ya se borró (RN-11).
     */
    public function crear(VerificacionPrueba $verificacion): string
    {
        $datos = $verificacion->datos;

        $tenant = new Tenant([
            'nombre_comercial' => $datos['negocio'],
            'razon_social' => $datos['negocio'],
            'telefono' => '+52'.$datos['telefono'],
            'email' => $datos['email'],
            'tipo' => 'Prueba',
            'origen_registro' => $datos['origen'],
            'utm_campaign' => $datos['utm_campaign'] ?? null,
            'prueba_repartidores_hoy' => $datos['repartidores_hoy'],
            'prueba_numero_exclusivo' => $datos['numero_exclusivo'],
            'prueba_quien_despacha' => $datos['quien_despacha'],
        ]);
        $tenant->slug = $this->slugLibre((string) $verificacion->slug_reservado, $datos['negocio']);
        $tenant->codigo_registro = $this->codigoLibre((string) $verificacion->codigo_flotilla_reservado, $datos['negocio']);

        try {
            // Sin DB::transaction, igual que el alta central: el aprovisionamiento de la base
            // reconecta la conexión central. El rollback es a mano.
            $tenant->save();

            $this->llenarFlotilla($tenant, $datos);

            LogCentral::create([
                'id_tenant' => $tenant->id_tenant,
                'id_admin' => null,
                'tipo' => 'TENANT',
                'accion' => 'ALTA_PRUEBA',
                'descripcion' => "Alta de la flotilla de prueba {$tenant->nombre_comercial} (llegó por {$datos['origen']})",
            ]);
        } catch (\Throwable $e) {
            Log::error('No se pudo crear la flotilla de prueba', ['error' => $e->getMessage()]);
            $this->revertir($tenant);

            throw $e;
        }

        $entrada = Str::random(48);
        $verificacion->update([
            'id_tenant' => $tenant->id_tenant,
            'slug_reservado' => $tenant->slug,
            'codigo_flotilla_reservado' => $tenant->codigo_registro,
            'entrada_hash' => hash('sha256', $entrada),
        ]);

        $this->avisar($tenant, $datos);

        return $entrada;
    }

    /**
     * Otra entrada para la misma flotilla, si el navegador no alcanzó a usar la primera.
     */
    public function nuevaEntrada(VerificacionPrueba $verificacion): string
    {
        $entrada = Str::random(48);
        $verificacion->update(['entrada_hash' => hash('sha256', $entrada)]);

        return $entrada;
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function llenarFlotilla(Tenant $tenant, array $datos): void
    {
        $ciudad = config("prueba.ciudades.{$datos['ciudad']}");
        $paquete = PaqueteViaje::where('codigo_paquete', config('prueba.paquete'))->firstOrFail();

        tenancy()->initialize($tenant);

        try {
            DB::transaction(function () use ($datos, $ciudad, $paquete) {
                $usuario = Usuario::create([
                    'nombre' => $datos['nombre'],
                    'apellido_paterno' => $datos['apellidos'],
                    'email' => $datos['email'],
                    'telefono' => $datos['telefono'],
                    // Ya viene con hash; el cast `hashed` no lo vuelve a cifrar.
                    'password' => $datos['password_hash'],
                    'rol' => 'AdminCliente',
                    'estado' => 'Activo',
                ]);

                if (is_array($ciudad)) {
                    $registro = Ciudad::firstOrCreate(['place_id' => $ciudad['place_id']], [
                        'nombre' => $ciudad['nombre'],
                        'lat' => $ciudad['lat'],
                        'lng' => $ciudad['lng'],
                        'bounds' => $ciudad['bounds'] ?? null,
                    ]);
                    $usuario->ciudades()->sync([$registro->id_ciudad]);
                }

                // RN-16: los 100 envíos, sin costo.
                CompraPaquete::create([
                    'codigo_paquete' => $paquete->codigo_paquete,
                    'cantidad_paquetes' => 1,
                    'cantidad_viajes' => $paquete->cantidad_viajes,
                    'precio_unitario' => 0,
                    'importe_total' => 0,
                    'forma_pago' => null,
                    'estado' => 'Activo',
                    'fecha_compra' => now(),
                ]);
            });
        } finally {
            tenancy()->end();
        }
    }

    /**
     * RN-23 y RN-24. Si un correo falla, la flotilla ya quedó creada: solo se anota.
     *
     * @param  array<string, mixed>  $datos
     */
    private function avisar(Tenant $tenant, array $datos): void
    {
        try {
            Mail::to($datos['email'])->send(new BienvenidaPruebaMail($tenant, $datos['nombre']));
        } catch (\Throwable $e) {
            Log::warning('No se pudo mandar la bienvenida de la prueba.', ['id_tenant' => $tenant->id_tenant, 'error' => $e->getMessage()]);
        }

        $correos = AdminCentral::where('estado', 'Activo')->pluck('email')->filter()->all();

        if ($correos === []) {
            return;
        }

        try {
            Mail::to($correos)->send(new PruebaNuevaMail($tenant, $datos));
        } catch (\Throwable $e) {
            Log::warning('No se pudo avisar de la prueba nueva.', ['id_tenant' => $tenant->id_tenant, 'error' => $e->getMessage()]);
        }
    }

    private function revertir(Tenant $tenant): void
    {
        if (! $tenant->exists) {
            return;
        }

        try {
            $tenant->delete();
        } catch (\Throwable $e) {
            Log::error('No se pudo revertir la flotilla de prueba', ['id_tenant' => $tenant->id_tenant, 'error' => $e->getMessage()]);
        }
    }

    /** El slug que vio el prospecto, salvo que alguien lo haya tomado mientras tanto. */
    private function slugLibre(string $reservado, string $negocio): string
    {
        return $reservado !== '' && ! Tenant::where('slug', $reservado)->exists()
            ? $reservado
            : TenantController::generarSlugUnico($negocio);
    }

    /** Lo mismo con el código que se mostró en la pantalla de espera (RN-05). */
    private function codigoLibre(string $reservado, string $negocio): string
    {
        return $reservado !== '' && ! Tenant::where('codigo_registro', $reservado)->exists()
            ? $reservado
            : CodigoRegistro::generarUnico($negocio);
    }
}
