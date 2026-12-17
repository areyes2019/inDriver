<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

/**
 * El precio que calculó "Calcular envío" en la ventana "Nuevo envío" del Panel (spec tenant/006,
 * versión 2026-12-17, NE-06), sellado por el servidor.
 *
 * Mismo mecanismo que el sello de la app de clientes (`Cliente\SelloCotizacion`, spec 035 RN-23):
 * va cifrado y firmado con la `APP_KEY`, así que el navegador lo guarda y lo devuelve al agendar
 * pero no puede leerlo ni cambiarlo. Se liga a la flotilla y no al usuario: cualquier persona del
 * rol operativo de la misma flotilla puede agendar con él.
 */
class SelloCalculoPanel
{
    public const VIGENCIA_MINUTOS = 10;

    private const VERSION = 1;

    /**
     * @param  array<string, mixed>  $condiciones  Lo que define el precio (ver `condiciones()`).
     */
    public function sellar(string $slug, array $condiciones, float $km, ?int $minutos, float $importeEnvio, bool $nocturna): string
    {
        return Crypt::encryptString((string) json_encode([
            'v' => self::VERSION,
            'flotilla' => $slug,
            'condiciones' => $condiciones,
            'km' => $km,
            'minutos' => $minutos,
            'importe_envio' => $importeEnvio,
            'nocturna' => $nocturna,
            'calculado' => now()->getTimestamp(),
            'vence' => now()->addMinutes(self::VIGENCIA_MINUTOS)->getTimestamp(),
        ]));
    }

    /**
     * El contenido del sello si es auténtico, de esta flotilla y sigue vigente. `null` si no;
     * `$motivo` dice por qué: `ALTERADO`, `AJENO` o `VENCIDO`.
     *
     * @return array{km: float, minutos: int|null, importe_envio: float, condiciones: array<string, mixed>, nocturna: bool, calculado_en: Carbon}|null
     */
    public function abrir(string $sello, string $slug, ?string &$motivo = null): ?array
    {
        try {
            $datos = json_decode(Crypt::decryptString($sello), true);
        } catch (DecryptException) {
            $motivo = 'ALTERADO';

            return null;
        }

        if (! is_array($datos) || ($datos['v'] ?? null) !== self::VERSION) {
            $motivo = 'ALTERADO';

            return null;
        }

        if ($datos['flotilla'] !== $slug) {
            $motivo = 'AJENO';

            return null;
        }

        if ($datos['vence'] < now()->getTimestamp()) {
            $motivo = 'VENCIDO';

            return null;
        }

        return [
            'km' => (float) $datos['km'],
            'minutos' => is_numeric($datos['minutos'] ?? null) ? (int) $datos['minutos'] : null,
            'importe_envio' => (float) $datos['importe_envio'],
            'condiciones' => $datos['condiciones'],
            'nocturna' => (bool) $datos['nocturna'],
            'calculado_en' => Carbon::createFromTimestamp((int) $datos['calculado']),
        ];
    }

    /**
     * Lo que define el precio, normalizado para compararlo igual al sellar y al agendar: las dos
     * ubicaciones como texto con 6 decimales (unos 10 cm) y el horario. La modalidad, los nombres o
     * qué se envía no cambian el precio y por eso no van.
     *
     * Una ubicación que falta queda como `null` y nunca coincide con una sellada.
     *
     * @param  array<string, mixed>  $datos  `latitud_recogida`, `longitud_recogida`, `latitud_entrega`,
     *                                       `longitud_entrega`, `lo_antes_posible`, `fecha_servicio` y `hora_desde`.
     * @return array<string, mixed>
     */
    public function condiciones(array $datos): array
    {
        $asap = (bool) ($datos['lo_antes_posible'] ?? true);
        $coordenada = fn ($valor) => is_numeric($valor) ? number_format((float) $valor, 6, '.', '') : null;

        return [
            'recogida' => [$coordenada($datos['latitud_recogida'] ?? null), $coordenada($datos['longitud_recogida'] ?? null)],
            'entrega' => [$coordenada($datos['latitud_entrega'] ?? null), $coordenada($datos['longitud_entrega'] ?? null)],
            'lo_antes_posible' => $asap,
            'fecha' => $asap || empty($datos['fecha_servicio']) ? null : Carbon::parse((string) $datos['fecha_servicio'])->toDateString(),
            'hora' => $asap || empty($datos['hora_desde']) ? null : substr((string) $datos['hora_desde'], 0, 5),
        ];
    }
}
