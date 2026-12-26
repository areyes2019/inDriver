<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un mensaje del chat único entre despacho y un repartidor (spec tenant/047 v1.10, D-59 y RN-MD-24;
 * desde la v1.12, D-67: el único chat con el repartidor). Si el repartidor llevaba un viaje al
 * guardarse, queda ligado a ese envío (RN-MD-50). No se edita ni se borra.
 *
 * @property int $id_mensaje
 * @property int $id_conductor
 * @property string $texto
 * @property string $origen
 * @property int|null $id_usuario
 * @property int|null $id_pedido
 * @property Carbon|null $visto_repartidor_en
 * @property Carbon|null $leido_panel_en
 * @property Carbon|null $created_at
 */
#[Fillable(['id_conductor', 'texto', 'origen', 'id_usuario', 'id_pedido', 'visto_repartidor_en', 'leido_panel_en'])]
class ConductorMensaje extends Model
{
    public const DESPACHADOR = 'DESPACHADOR';

    public const REPARTIDOR = 'REPARTIDOR';

    /** RN-MD-23: lo que escribe despacho. */
    public const MAX_TEXTO = 500;

    /** spec 020, RN-MD-33: el texto libre del repartidor. */
    public const MAX_TEXTO_REPARTIDOR = 300;

    /** spec 020, RN-MD-33 y RN-MD-61: las respuestas de un toque cuando no lleva viaje. */
    public const RESPUESTAS_RAPIDAS = [
        'Todo bien 👍',
        'Estoy en descanso',
        'Problema con la moto',
        'Sin señal / GPS',
        'Ya me conecto',
        'Llámame',
    ];

    /** spec 020, RN-MD-61: las respuestas de un toque con viaje activo (las de RN-MD-11). */
    public const RESPUESTAS_RAPIDAS_CON_VIAJE = PedidoNota::RESPUESTAS_RAPIDAS;

    /** spec 047 v1.12, RN-MD-57: lo más que el repartidor puede mandar en un minuto. */
    public const MAX_POR_MINUTO_REPARTIDOR = 10;

    public const MENSAJE_FRENO = 'Espera un momento antes de escribir otra vez';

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

    /** spec 047 v1.12, RN-MD-50: el viaje que llevaba el repartidor al guardarse; nulo sin viaje. */
    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'id_pedido', 'id_pedido');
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
            'numero_pedido' => $this->numeroPedido(),
        ];
    }

    /**
     * Tal como lo pinta la app: sin el nombre de quién escribió en despacho. También es el último
     * mensaje de cada renglón del botón 💬 del Panel (spec 047 v1.11, RN-MD-41). `numero_pedido` es
     * el contrato con la app 1.8.2 (spec 047 v1.12, RN-MD-50).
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
            'numero_pedido' => $this->numeroPedido(),
        ];
    }

    /**
     * La etiqueta del viaje del mensaje, o nulo (RN-MD-50): el folio con "ENV-" en lugar de "PED-"
     * ("PED-000123" → "ENV-000123"). Decisión del dueño del 2026-12-26: solo en el chat; el folio del
     * envío sigue siendo "PED-…" en el resto del sistema y en WhatsApp.
     */
    public function numeroPedido(): ?string
    {
        if ($this->id_pedido === null) {
            return null;
        }

        $numero = $this->pedido?->numero_pedido;

        return $numero !== null ? (string) preg_replace('/^PED-/', 'ENV-', (string) $numero) : null;
    }
}
