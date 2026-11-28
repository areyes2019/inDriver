<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Tenant\Conductor;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\Vehiculo;
use App\Support\DespachadorDeConductor;
use App\Support\Placa;

/**
 * El perfil de conductor (licencia, despachador y moto) de un usuario con rol `Conductor`. Lo usan
 * "Crear perfil de conductor" (spec tenant/003 y tenant/004), el registro desde la app y
 * "Autorizar" una solicitud (spec tenant/037), para que todos sigan las mismas reglas.
 *
 * La licencia está suspendida mientras `services.conductores.pedir_licencia` esté apagado (spec
 * tenant/037 v1.1, D16): no se exige y no se sobrescribe la que ya estaba guardada.
 */
final class AltaPerfilConductor
{
    public static function pideLicencia(): bool
    {
        return (bool) config('services.conductores.pedir_licencia');
    }

    /**
     * Reglas de la licencia: obligatoria solo con el interruptor encendido.
     *
     * @return array<string, mixed>
     */
    public static function reglasLicencia(): array
    {
        return [
            'numero_licencia' => [self::pideLicencia() ? 'required' : 'nullable', 'string', 'max:255'],
            'fecha_vencimiento_licencia' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function reglas(): array
    {
        return [
            ...self::reglasLicencia(),
            'id_despachador' => ['nullable', 'integer', 'exists:despachadores,id_despachador'],
            ...self::reglasVehiculo(),
        ];
    }

    /**
     * Reglas del vehículo propio del conductor (spec tenant/004): siempre 1 a 1 y obligatorio. La
     * placa se compara normalizada (spec tenant/037 v1.1, D17).
     *
     * @return array<string, mixed>
     */
    public static function reglasVehiculo(?int $ignorarVehiculoId = null): array
    {
        return [
            'placa' => ['required', 'string', 'max:255', Placa::unica($ignorarVehiculoId)],
            'marca' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * Los datos de licencia a guardar. Con la licencia suspendida no se toca lo que ya había.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function datosLicencia(array $data): array
    {
        if (! self::pideLicencia()) {
            return [];
        }

        return [
            'numero_licencia' => $data['numero_licencia'] ?? null,
            'fecha_vencimiento_licencia' => $data['fecha_vencimiento_licencia'] ?? null,
        ];
    }

    /**
     * Crea el `Conductor` activo y su `Vehiculo`. No abre transacción: quien llama ya está dentro
     * de una.
     *
     * @param  array<string, mixed>  $data  Datos ya validados con `reglas()`.
     */
    public static function crear(Usuario $usuario, array $data): Conductor
    {
        $conductor = Conductor::create([
            'id_usuario' => $usuario->id_usuario,
            ...self::datosLicencia($data),
            'id_despachador' => DespachadorDeConductor::resolver(DespachadorDeConductor::normalizar($data), 'ACTIVO'),
            'estado' => 'ACTIVO',
            'disponibilidad' => 'FUERA_DE_SERVICIO',
        ]);

        self::crearVehiculo($conductor, $data['placa'], $data['marca']);

        return $conductor;
    }

    /**
     * El perfil de un repartidor que se registró desde la app: apagado, sin licencia ni
     * despachador, con su moto (spec tenant/037 v1.1, D14). Autorizar lo enciende (`activar`).
     */
    public static function crearPendiente(Usuario $usuario, string $placa, string $marca): Conductor
    {
        $conductor = Conductor::create([
            'id_usuario' => $usuario->id_usuario,
            'estado' => 'INACTIVO',
            'disponibilidad' => 'FUERA_DE_SERVICIO',
        ]);

        self::crearVehiculo($conductor, $placa, $marca);

        return $conductor;
    }

    /**
     * Enciende el perfil al autorizar la solicitud (spec tenant/037 v1.1, RN-15.2). El despachador
     * sigue la regla de siempre (spec tenant/011): obligatorio solo con 2 o más activos.
     */
    public static function activar(Conductor $conductor, ?int $idDespachador): void
    {
        $conductor->update([
            'estado' => 'ACTIVO',
            'id_despachador' => DespachadorDeConductor::resolver($idDespachador, 'ACTIVO'),
        ]);
    }

    private static function crearVehiculo(Conductor $conductor, string $placa, string $marca): void
    {
        Vehiculo::create([
            'placa' => Placa::normalizar($placa),
            'marca' => trim($marca),
            'id_conductor' => $conductor->id_conductor,
        ]);
    }
}
