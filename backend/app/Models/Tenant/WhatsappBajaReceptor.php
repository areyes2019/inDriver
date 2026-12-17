<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Un teléfono (10 dígitos) que no quiere el aviso a quien recibe (spec tenant/031, RN-85).
 */
#[Fillable(['telefono'])]
class WhatsappBajaReceptor extends Model
{
    protected $table = 'whatsapp_bajas_receptor';

    protected $primaryKey = 'id_baja';

    public static function dadoDeBaja(string $diezDigitos): bool
    {
        return static::where('telefono', $diezDigitos)->exists();
    }

    /** BAJA agrega el teléfono; ALTA lo quita. */
    public static function cambiar(string $diezDigitos, bool $acepta): void
    {
        $acepta
            ? static::where('telefono', $diezDigitos)->delete()
            : static::firstOrCreate(['telefono' => $diezDigitos]);
    }
}
