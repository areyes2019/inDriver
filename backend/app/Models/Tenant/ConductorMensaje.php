<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un mensaje de la conversación general entre despacho y un repartidor, sin envío (spec tenant/047
 * v1.10, D-59 y RN-MD-24; spec 020, versión 2026-12-23). No se edita ni se borra.
 *
 * @property int $id_mensaje
 * @property int $id_conductor
 * @property string $texto
 * @property string $origen
 * @property int|null $id_usuario
 * @property Carbon|null $visto_repartidor_en
 * @property Carbon|null $leido_panel_en
 * @property Carbon|null $created_at
 */
#[Fillable(['id_conductor', 'texto', 'origen', 'id_usuario', 'visto_repartidor_en', 'leido_panel_en'])]
class ConductorMensaje extends Model
{
    public const DESPACHADOR = 'DESPACHADOR';

    public const REPARTIDOR = 'REPARTIDOR';

    /** RN-MD-23: lo que escribe despacho. */
    public const MAX_TEXTO = 500;

    /** spec 020, RN-MD-33: el texto libre del repartidor. */
    public const MAX_TEXTO_REPARTIDOR = 300;

    /** spec 020, RN-MD-33: las respuestas de un toque, pensadas para cuando no lleva viaje. */
    public const RESPUESTAS_RAPIDAS = [
        'Todo bien 👍',
        'Estoy en descanso',
        'Problema con la moto',
        'Sin señal / GPS',
        'Ya me conecto',
        'Llámame',
    ];

    protected $table = 'conductor_mensajes';

    protected $primaryKey = 'id_mensaje';

    protected function casts(): array
    {
        return [
            'visto_repartidor_en' => 'datetime',
            'leido_panel_en' => 'datetime',
        ];
    }

    public function conductor(): BelongsTo
    {
        return $this->belongsTo(Conductor::class, 'id_conductor', 'id_conductor');
    }

    /** Quien lo escribió en el Panel; nulo si es del repartidor. */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario', 'id_usuario');
    }

    /**
     * spec 047 v1.10, D-60: solo los de hoy, desde las 00:00 en la hora de la flotilla.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDeHoy(Builder $query): void
    {
        $query->where('created_at', '>=', self::inicioDeHoy());
    }

    /**
     * spec 047 v1.10, RN-MD-25: las respuestas del repartidor que nadie del Panel ha abierto (📝).
     *
     * @param  Builder<self>  $query
     */
    public function scopeSinLeerEnPanel(Builder $query): void
    {
        $query->where('origen', self::REPARTIDOR)->whereNull('leido_panel_en');
    }

    public static function inicioDeHoy(): Carbon
    {
        return Carbon::now((string) config('app.timezone_operacion', 'America/Mexico_City'))->startOfDay()->utc();
    }

    /** "Laura Torres" para el Panel (RN-MD-20). */
    public function nombreDeQuienEscribio(): ?string
    {
        return $this->usuario !== null
            ? trim($this->usuario->nombre.' '.$this->usuario->apellido_paterno)
            : null;
    }

    /**
     * Tal como lo pinta la tarjeta del Panel.
     *
     * @return array<string, mixed>
     */
    public function paraPanel(): array
    {
        return [
            'id_mensaje' => $this->id_mensaje,
            'id_conductor' => $this->id_conductor,
            'texto' => $this->texto,
            'origen' => $this->origen,
            'nombre_usuario' => $this->nombreDeQuienEscribio(),
            'visto_en' => $this->visto_repartidor_en?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Tal como lo pinta la app: sin el nombre de quién escribió en despacho. También es el último
     * mensaje de cada renglón del botón 💬 del Panel (spec 047 v1.11, RN-MD-41).
     *
     * @return array<string, mixed>
     */
    public function paraApp(): array
    {
        return [
            'id_mensaje' => $this->id_mensaje,
            'texto' => $this->texto,
            'origen' => $this->origen,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
