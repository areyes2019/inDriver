<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use App\Observers\WhatsappBandejaObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['id_conversacion', 'wamid', 'direccion', 'tipo', 'texto', 'latitud', 'longitud', 'boton', 'id_usuario', 'estado_envio', 'enviado_en', 'respondido_en', 'archivo_ruta', 'archivo_nombre', 'archivo_mime', 'archivo_bytes', 'archivo_id_meta', 'audio_estado', 'audio_segundos', 'automatico'])]
#[ObservedBy([WhatsappBandejaObserver::class])]
class WhatsappMensaje extends Model
{
    public const ENTRANTE = 'ENTRANTE';

    public const SALIENTE = 'SALIENTE';

    /** Un aviso de estado del pedido: lo manda el sistema, no contesta al cliente (spec tenant/031, 7a). */
    public const TIPO_AVISO = 'aviso';

    /** spec tenant/047, D-46: los tipos de archivo que se mandan y se reciben en el chat. */
    public const TIPO_IMAGEN = 'image';

    public const TIPO_DOCUMENTO = 'document';

    /** spec tenant/031 v1.10, D33: una nota de voz o un archivo de audio del cliente. */
    public const TIPO_AUDIO = 'audio';

    /** RN-143 a RN-146: qué pasó al pasar el audio a texto. Nulo mientras no se intenta. */
    public const AUDIO_TRANSCRITO = 'TRANSCRITO';

    public const AUDIO_LARGO = 'LARGO';

    public const AUDIO_VACIO = 'VACIO';

    public const AUDIO_FALLO = 'FALLO';

    /** Dónde se guardan, dentro del almacenamiento privado de la flotilla (RN-97). */
    public const CARPETA_ARCHIVOS = 'whatsapp';

    protected $table = 'whatsapp_mensajes';

    protected $primaryKey = 'id_mensaje';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enviado_en' => 'datetime',
            'respondido_en' => 'datetime',
            'latitud' => 'float',
            'longitud' => 'float',
            'archivo_bytes' => 'integer',
            'audio_segundos' => 'integer',
            'automatico' => 'boolean',
        ];
    }

    /** RN-145: el audio no se pudo pasar a texto y lo tiene que atender una persona. */
    public function audioSinTexto(): bool
    {
        return in_array($this->audio_estado, [self::AUDIO_LARGO, self::AUDIO_VACIO, self::AUDIO_FALLO], true);
    }

    /**
     * spec tenant/031 v1.21, D44: sin las respuestas automáticas de un negocio ni la despedida que
     * reciben, que no son parte de la plática (RN-191).
     */
    public function scopeSinAutomaticos(Builder $consulta): void
    {
        $consulta->where(fn (Builder $q) => $q->whereNull('automatico')->orWhere('automatico', false));
    }

    public function conversacion(): BelongsTo
    {
        return $this->belongsTo(WhatsappConversacion::class, 'id_conversacion', 'id_conversacion');
    }

    /** Quién del Panel lo escribió (etapa 7b); nulo para el bot y el cliente. */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario', 'id_usuario');
    }
}
