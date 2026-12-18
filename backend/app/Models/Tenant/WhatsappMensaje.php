<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use App\Observers\WhatsappBandejaObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['id_conversacion', 'wamid', 'direccion', 'tipo', 'texto', 'latitud', 'longitud', 'boton', 'id_usuario', 'estado_envio', 'enviado_en', 'respondido_en', 'archivo_ruta', 'archivo_nombre', 'archivo_mime', 'archivo_bytes'])]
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
        ];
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
