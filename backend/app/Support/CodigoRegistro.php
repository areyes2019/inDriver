<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Código con el que un repartidor encuentra su flotilla en la app (spec tenant/037, D1, D2, RN-01
 * y RN-04): 3 letras del nombre comercial y 3 dígitos al azar, por ejemplo `MOT482`.
 *
 * El código solo sirve para encontrar la flotilla; las rutas siguen usando el slug (D12).
 */
final class CodigoRegistro
{
    private const INTENTOS_CON_PREFIJO = 20;

    /**
     * Un código que no está en `tenants.codigo_registro`. Consulta con `DB` y no con el modelo
     * para poder usarse desde la migración, siempre en la conexión central: al regenerar, la
     * tenencia está inicializada y la conexión por defecto es la de la flotilla. El índice único es
     * la última garantía ante dos altas simultáneas (RN-01).
     */
    public static function generarUnico(string $nombreComercial): string
    {
        $prefijo = self::prefijo($nombreComercial);

        for ($i = 0; $i < self::INTENTOS_CON_PREFIJO * 2; $i++) {
            // Tras 20 choques con el prefijo del nombre, se prueban letras al azar (RN-01).
            $letras = $i < self::INTENTOS_CON_PREFIJO ? $prefijo : self::letrasAlAzar();
            $codigo = $letras.random_int(100, 999);

            if (! DB::connection(config('tenancy.database.central_connection'))->table('tenants')->where('codigo_registro', $codigo)->exists()) {
                return $codigo;
            }
        }

        throw new \RuntimeException('No se pudo generar un código de registro único.');
    }

    /**
     * Las 3 primeras letras A–Z del nombre, sin acentos, completadas con X.
     */
    public static function prefijo(string $nombreComercial): string
    {
        $letras = preg_replace('/[^A-Z]/', '', Str::upper(Str::ascii($nombreComercial))) ?? '';

        return str_pad(substr($letras, 0, 3), 3, 'X');
    }

    /**
     * Sin espacios ni guiones y en mayúsculas: `cel-482` y `CEL 482` son `CEL482` (RN-04).
     */
    public static function normalizar(string $codigo): string
    {
        return Str::upper(preg_replace('/[\s\-]+/', '', $codigo) ?? '');
    }

    /**
     * La flotilla activa a la que corresponde un código. Durante la transición (D6) también acepta
     * el slug. `null` si no hay ninguna, sin distinguir por qué (RN-04).
     */
    public static function buscarFlotilla(string $codigo): ?Tenant
    {
        $normalizado = self::normalizar($codigo);
        $slug = Str::lower(trim($codigo));

        if ($normalizado === '' && $slug === '') {
            return null;
        }

        $tenant = Tenant::where('codigo_registro', $normalizado)->first();

        if (! $tenant && preg_match('/^[a-z0-9-]+$/', $slug) === 1) {
            $tenant = Tenant::where('slug', $slug)->first();
        }

        return $tenant && $tenant->estado === 'Activo' ? $tenant : null;
    }

    private static function letrasAlAzar(): string
    {
        $letras = '';
        for ($i = 0; $i < 3; $i++) {
            $letras .= chr(random_int(65, 90));
        }

        return $letras;
    }
}
