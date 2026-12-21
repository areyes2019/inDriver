<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una línea de la bitácora del embudo de ventas por WhatsApp (spec tenant/049, §14). Sin datos
 * personales: qué pasó, cuándo y en qué conversación. Separada de los pedidos (RN-56).
 */
#[Fillable(['id_conversacion', 'evento', 'paso', 'sentido'])]
class WhatsappEventoComercial extends Model
{
    public const PROSPECTO_NUEVO = 'prospecto_nuevo';

    public const PIDIO_INFORMACION = 'pidio_informacion';

    public const PIDIO_PRECIOS = 'pidio_precios';

    public const COTIZO = 'cotizo';

    public const PRUEBA_INICIADA = 'prueba_iniciada';

    public const PRUEBA_COMPLETADA = 'prueba_completada';

    public const PRUEBA_ABANDONADA = 'prueba_abandonada';

    public const REGISTRO_TRAS_PRUEBA = 'registro_tras_prueba';

    public const PRIMER_ENVIO_REAL = 'primer_envio_real';

    public const UPDATED_AT = null;

    protected $table = 'whatsapp_eventos_comerciales';

    protected $primaryKey = 'id_evento';

    public function conversacion(): BelongsTo
    {
        return $this->belongsTo(WhatsappConversacion::class, 'id_conversacion', 'id_conversacion');
    }
}
