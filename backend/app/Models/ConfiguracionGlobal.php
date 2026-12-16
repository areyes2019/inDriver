<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * Configuración de todo el sistema (clave-valor, base central). Se lee también desde una petición
 * de flotilla, por eso usa la conexión central.
 */
#[Fillable(['clave', 'valor'])]
class ConfiguracionGlobal extends Model
{
    use CentralConnection;

    protected $table = 'configuraciones_globales';

    protected $primaryKey = 'id_configuracion';

    /** Mapa integrado para todo el sistema (spec tenant/041, §11.3): `Si` o `No`. Sin fijar, `No`. */
    public const NAVEGACION_INTEGRADA = 'navegacion_integrada';

    /** RAM total mínima que reporta Android, en MB (RN-19, D-17). Sin fijar, 3300 (4 GB nominales). */
    public const NAVEGACION_RAM_MINIMA_MB = 'navegacion_ram_minima_mb';

    /** Rutas autorizadas por tramo (D-10, D-25). Sin fijar, 3. */
    public const NAVEGACION_TOPE_TRAMO = 'navegacion_tope_tramo';

    /** Rutas autorizadas por conductor al día, en hora de la flotilla (D-10, D-25). Sin fijar, 50. */
    public const NAVEGACION_TOPE_CONDUCTOR_DIA = 'navegacion_tope_conductor_dia';

    /** Minutos para responder un cambio de ruta desde que WhatsApp avisa "entregado" (spec tenant/046, RN-42). Sin fijar, 5. */
    public const MODIFICAR_RUTA_MINUTOS_RESPUESTA = 'modificar_ruta_minutos_respuesta';

    /** Tope absoluto de una solicitud de cambio de ruta desde que se crea (spec tenant/046, RN-42). Sin fijar, 10. */
    public const MODIFICAR_RUTA_MINUTOS_TOPE = 'modificar_ruta_minutos_tope';

    public static function obtener(string $clave, ?string $default = null): ?string
    {
        return static::query()->where('clave', $clave)->value('valor') ?? $default;
    }

    public static function establecer(string $clave, ?string $valor): void
    {
        static::query()->updateOrCreate(['clave' => $clave], ['valor' => $valor]);
    }
}
