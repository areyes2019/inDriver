<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use App\Models\Scopes\OcultarEnviosDePrueba;
use App\Services\PedidoEstadoService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['id_usuario', 'id_despachador', 'numero_licencia', 'fecha_vencimiento_licencia', 'estado', 'disponibilidad', 'saldo'])]
class Conductor extends Model
{
    protected $table = 'conductores';

    protected $primaryKey = 'id_conductor';

    protected function casts(): array
    {
        return [
            'fecha_vencimiento_licencia' => 'date',
            'saldo' => 'decimal:2',
            // spec tenant/041, D-09: nulo = igual que su flotilla. Fuera de Fillable: hasta la
            // Etapa 8 solo se cambia en la base, a pedido del dueño (D-12).
            'navegacion_integrada' => 'boolean',
        ];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario', 'id_usuario');
    }

    public function despachador(): BelongsTo
    {
        return $this->belongsTo(Despachador::class, 'id_despachador', 'id_despachador');
    }

    /**
     * Lo que se perdería al borrar al conductor: borrar su cuenta borra en cascada compras de
     * viajes, saldo, comisiones y liquidaciones, y deja sus viajes sin conductor. Con cualquiera
     * de estos no se elimina; se da de baja (Inactivo).
     *
     * @return array{viajes: int, compras: int, movimientos: int, comisiones: int, liquidaciones: int}
     */
    public function historial(): array
    {
        return [
            'viajes' => $this->pedidos()->count(),
            'compras' => $this->ventasViajes()->count(),
            'movimientos' => $this->movimientosSaldo()->count(),
            'comisiones' => $this->comisiones()->count(),
            'liquidaciones' => $this->liquidacionesComision()->count(),
        ];
    }

    public function tieneHistorial(): bool
    {
        return array_sum($this->historial()) > 0;
    }

    public const SIN_BORRAR_CON_HISTORIAL = 'Este conductor ya tiene historial. Para no perder tus reportes, dalo de baja (Inactivo) en lugar de eliminarlo.';

    public function pedidos(): HasMany
    {
        return $this->hasMany(Pedido::class, 'id_conductor', 'id_conductor');
    }

    /**
     * Sus pedidos, incluidos los envíos de prueba antiguos que `OcultarEnviosDePrueba` esconde. Solo
     * para contar viajes prepagados consumidos: esos envíos sí le descontaron saldo de verdad, y
     * dejarlos fuera le devolvería viajes que ya gastó.
     */
    public function pedidosParaSaldo(): HasMany
    {
        return $this->pedidos()->withoutGlobalScope(OcultarEnviosDePrueba::class);
    }

    public function ventasViajes(): HasMany
    {
        return $this->hasMany(VentaViajeConductor::class, 'id_conductor', 'id_conductor');
    }

    public function movimientosSaldo(): HasMany
    {
        return $this->hasMany(MovimientoSaldo::class, 'id_conductor', 'id_conductor');
    }

    /** Comisiones generadas a su favor por envíos entregados en modalidad Comisión (spec tenant/030). */
    public function comisiones(): HasMany
    {
        return $this->hasMany(ComisionConductor::class, 'id_conductor', 'id_conductor');
    }

    /** Pagos de comisión que el tenant le registró (spec tenant/030). */
    public function liquidacionesComision(): HasMany
    {
        return $this->hasMany(LiquidacionComision::class, 'id_conductor', 'id_conductor');
    }

    public function vehiculo(): HasOne
    {
        return $this->hasOne(Vehiculo::class, 'id_conductor', 'id_conductor');
    }

    public function estadoActual(): HasOne
    {
        return $this->hasOne(ConductorEstado::class, 'id_conductor', 'id_conductor');
    }

    /** La conversación general con despacho, sin envío (spec tenant/047 v1.10, D-59). */
    public function mensajes(): HasMany
    {
        return $this->hasMany(ConductorMensaje::class, 'id_conductor', 'id_conductor');
    }

    /**
     * Tiene un pedido propio que no llegó a un estado final (spec tenant/013). Es la única fuente
     * de verdad de "está ocupado": no se duplica como un estado de `disponibilidad` (spec
     * tenant/019, RN-01).
     */
    public function tienePedidoActivo(): bool
    {
        return $this->pedidos()->whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES)->exists();
    }

    /**
     * Dispositivo (token FCM) para mandarle push cuando el socket de Reverb está caído
     * (spec tenant/018). Un solo registro por conductor.
     */
    public function dispositivo(): HasOne
    {
        return $this->hasOne(ConductorDispositivo::class, 'id_conductor', 'id_conductor');
    }

    /**
     * Todo lo que `ConductorActivoResource` necesita para pintar una fila de la flotilla: relaciones,
     * el pedido activo y las dos subconsultas del saldo.
     *
     * Es un scope y no código repetido porque desde la spec tenant/027 hay dos consumidores que
     * tienen que devolver **exactamente** la misma fila: el listado `GET /conductores/activos` y el
     * evento `conductor.disponibilidad-cambiada`, que ahora lleva el conductor completo para que el
     * Panel lo inserte sin recargar la lista. Si las dos consultas se escribieran por separado, un
     * conductor que se conecta se vería distinto al mismo conductor tras recargar.
     *
     * Aplícalo **al final** de la cadena: el `select('conductores.*')` de aquí borraría las columnas
     * que agregan `withSum`/`withCount` si estas se hubieran encadenado antes.
     */
    /**
     * Sin los perfiles de solicitudes de registro pendientes o rechazadas (spec tenant/037 v1.1,
     * RN-34): esos solo se ven en "Solicitudes de registro".
     */
    public function scopeDeUsuariosAutorizados(Builder $query): void
    {
        $query->whereHas('usuario', fn (Builder $q) => $q->whereNotIn('estado', ['Pendiente', 'Rechazado']));
    }

    public function scopeConDatosDePanel(Builder $query): void
    {
        $query
            ->with([
                'usuario', 'vehiculo', 'estadoActual',
                'pedidos' => fn ($q) => $q->whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES),
            ])
            ->select('conductores.*')
            ->withSum('ventasViajes as viajes_vendidos', 'cantidad_viajes')
            ->withCount([
                'pedidosParaSaldo as viajes_consumidos' => fn ($q) => $q->where('prepago_descontado', true),
                // spec tenant/047 v1.10, RN-MD-25: el 📝 del globo; desde la v1.11 (RN-MD-46) solo
                // cuenta los de hoy, los mismos que la tarjeta puede enseñar (D-60).
                'mensajes as mensajes_sin_leer' => fn ($q) => $q->deHoy()->sinLeerEnPanel(),
            ]);
    }
}
