<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use App\Observers\WhatsappBandejaObserver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'usuario_whatsapp', 'telefono', 'nombre_perfil', 'id_cliente', 'ultimo_mensaje_en', 'pide_persona_en', 'motivo_persona', 'bot_pausado_hasta', 'visitas', 'aviso_numero_en', 'pide_llamada_en',
    'estado_comercial', 'paso_comercial', 'nombre_contacto', 'nombre_negocio', 'tipo_cliente', 'recogida_direccion', 'recogida_lat', 'recogida_lng',
    'pruebas_completadas', 'cotizaciones', 'acepta_comerciales',
])]
#[ObservedBy([WhatsappBandejaObserver::class])]
class WhatsappConversacion extends Model
{
    /** spec 051, RN-21: pasó a una persona porque la flotilla no tiene envíos disponibles. */
    public const MOTIVO_SIN_SALDO = 'sin_saldo';

    protected $table = 'whatsapp_conversaciones';

    protected $primaryKey = 'id_conversacion';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ultimo_mensaje_en' => 'datetime',
            'pide_persona_en' => 'datetime',
            'bot_pausado_hasta' => 'datetime',
            'aviso_numero_en' => 'datetime',
            'pide_llamada_en' => 'datetime',
            'visitas' => 'integer',
            'id_ultimo_mensaje_leido' => 'integer',
            'recogida_lat' => 'float',
            'recogida_lng' => 'float',
            'pruebas_completadas' => 'integer',
            'cotizaciones' => 'integer',
            'acepta_comerciales' => 'boolean',
        ];
    }

    /** spec tenant/049, RN-48: los estados comerciales que se guardan, en el orden en que avanzan. */
    public const ESTADO_NUEVO = 'nuevo_contacto';

    public const ESTADO_INFORMADO = 'informado';

    public const ESTADO_EN_PRUEBA = 'demo_en_curso';

    public const ESTADO_PRUEBA_COMPLETADA = 'demo_completada';

    public const ESTADO_INTERESADO = 'interesado';

    public const ESTADOS_COMERCIALES = [
        self::ESTADO_NUEVO, self::ESTADO_INFORMADO, self::ESTADO_EN_PRUEBA, self::ESTADO_PRUEBA_COMPLETADA, self::ESTADO_INTERESADO,
    ];

    /** spec tenant/049, RN-36 y RN-37: lo que espera el registro corto. */
    public const PASO_REGISTRO_NOMBRE = 'registro_nombre';

    public const PASO_REGISTRO_CORREGIR = 'registro_corregir';

    /** spec tenant/049, RN-50 y RN-54. */
    public const TIPO_RESTAURANTE = 'restaurante';

    public const TIPO_VENDEDOR = 'vendedor';

    public const TIPO_PARTICULAR = 'particular';

    /** spec tenant/049, RN-50: la ficha recuerda dónde recoger. */
    public function tieneRecogidaRecordada(): bool
    {
        return $this->recogida_lat !== null && $this->recogida_lng !== null && trim((string) $this->recogida_direccion) !== '';
    }

    public function eventosComerciales(): HasMany
    {
        return $this->hasMany(WhatsappEventoComercial::class, 'id_conversacion', 'id_conversacion');
    }

    /** RN-58: lo que dura la pausa del bot cuando una persona toma la conversación. */
    public const PAUSA_BOT_HORAS = 2;

    /** Fuera de esta ventana, Meta solo admite plantillas (RN-27, RN-57). */
    public const VENTANA_HORAS = 24;

    public function botPausado(): bool
    {
        return $this->bot_pausado_hasta !== null && $this->bot_pausado_hasta->isFuture();
    }

    /** RN-58 y RN-59: el bot se calla dos horas para que una persona atienda. */
    public function pausarBot(): void
    {
        $this->bot_pausado_hasta = now()->addHours(self::PAUSA_BOT_HORAS);
    }

    /**
     * RN-57: hasta cuándo se le puede escribir texto libre, contado desde el último mensaje del
     * cliente. Nulo si el cliente nunca escribió.
     */
    public function ventanaCierraEn(): ?Carbon
    {
        $ultimo = $this->mensajes()->where('direccion', WhatsappMensaje::ENTRANTE)->max('enviado_en');

        return $ultimo !== null ? Carbon::parse($ultimo)->addHours(self::VENTANA_HORAS) : null;
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'id_cliente', 'id_cliente');
    }

    /** La fila más reciente, para la vista previa y el orden de la bandeja (RN-55). */
    public function ultimoMensaje(): HasOne
    {
        return $this->hasOne(WhatsappMensaje::class, 'id_conversacion', 'id_conversacion')->latestOfMany('id_mensaje');
    }

    public function mensajes(): HasMany
    {
        return $this->hasMany(WhatsappMensaje::class, 'id_conversacion', 'id_conversacion');
    }
}
