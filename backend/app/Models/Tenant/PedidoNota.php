<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lo que se agrega a un envío después de crearlo: lo que escribe el cliente por WhatsApp con el envío
 * activo, o lo que anota el despachador (spec tenant/006, RN-IN-03; spec 031 v1.9, RN-126). No se
 * edita ni se borra.
 */
#[Fillable(['id_pedido', 'texto', 'origen', 'id_usuario', 'visto_en'])]
class PedidoNota extends Model
{
    public const CLIENTE = 'CLIENTE';

    public const DESPACHADOR = 'DESPACHADOR';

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
}
