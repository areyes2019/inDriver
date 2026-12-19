<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lo que se agrega a un envío después de crearlo: lo que escribe el cliente por WhatsApp con el envío
 * activo, lo que le escribe el despachador al repartidor y lo que este contesta (spec tenant/006,
 * RN-IN-03; spec 031 v1.9, RN-126; spec 047 v1.1, sección 14). No se edita ni se borra.
 */
#[Fillable(['id_pedido', 'texto', 'origen', 'id_usuario', 'visto_en'])]
class PedidoNota extends Model
{
    public const CLIENTE = 'CLIENTE';

    public const DESPACHADOR = 'DESPACHADOR';

    /** spec 020, versión 2026-12-18 (b), RN-MD-12: la respuesta del repartidor. */
    public const REPARTIDOR = 'REPARTIDOR';

    /** RN-MD-11: el largo del texto libre del repartidor. */
    public const MAX_TEXTO_REPARTIDOR = 300;

    /** RN-MD-13: desde esta versión de la app los mensajes de despacho van sin prefijo. */
    public const VERSION_APP_CON_DESPACHO = 13;

    /** RN-MD-11: las respuestas de un toque del repartidor. */
    public const RESPUESTAS_RAPIDAS = [
        'Enterado 👍',
        'Voy para allá',
        'Ya llegué',
        'No contesta el cliente',
        'No encuentro la dirección',
        'Voy tarde por tráfico',
    ];

    /** El largo de `texto`. */
    public const MAX_TEXTO = 500;

    protected $table = 'pedido_notas';

    protected $primaryKey = 'id_nota';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['visto_en' => 'datetime'];
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'id_pedido', 'id_pedido');
    }

    /** Quien la escribió en el Panel; nulo si es del cliente o del repartidor. */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'id_usuario', 'id_usuario');
    }

    /** "Laura Torres" para el Panel (spec 047 v1.1, RN-MD-04). */
    public function nombreDeQuienEscribio(): ?string
    {
        return $this->usuario !== null
            ? trim($this->usuario->nombre.' '.$this->usuario->apellido_paterno)
            : null;
    }
}
