<?php

declare(strict_types=1);

namespace App\Services\Prueba;

use App\Models\VerificacionPrueba;
use App\Models\WhatsappNumero;
use App\Services\Whatsapp\WhatsappClient;
use App\Support\HoraOperacion;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * El código de 6 dígitos por WhatsApp del formulario de prueba (spec 051, D-02, D-03 y RN-06 a
 * RN-08).
 */
class CodigoPrueba
{
    public function __construct(private readonly WhatsappClient $whatsapp) {}

    /**
     * RN-08: códigos mandados hoy (día natural de México) a ese celular.
     */
    public function mandadosHoy(string $telefono): int
    {
        $inicio = now(HoraOperacion::zona())->startOfDay()->utc();

        return (int) VerificacionPrueba::where('telefono', $telefono)
            ->where('created_at', '>=', $inicio)
            ->sum('envios');
    }

    public function puedeMandarHoy(string $telefono): bool
    {
        return $this->mandadosHoy($telefono) < (int) config('prueba.codigo.por_dia');
    }

    /**
     * Genera un código nuevo, lo guarda con hash en la verificación y lo manda. Devuelve falso si
     * Meta no lo aceptó (RN-06): en ese caso no se guarda nada.
     */
    public function mandar(VerificacionPrueba $verificacion): bool
    {
        $codigo = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        if (! $this->enviarPorWhatsapp($verificacion->telefono, $codigo)) {
            return false;
        }

        $verificacion->fill([
            'codigo_hash' => Hash::make($codigo),
            'intentos' => 0,
            'expira_en' => now()->addMinutes((int) config('prueba.codigo.vence_minutos')),
            'enviado_en' => now(),
        ]);

        return true;
    }

    public function correcto(VerificacionPrueba $verificacion, string $codigo): bool
    {
        return Hash::check($codigo, $verificacion->codigo_hash);
    }

    private function enviarPorWhatsapp(string $telefono, string $codigo): bool
    {
        $numero = WhatsappNumero::where('phone_number_id', (string) config('prueba.whatsapp_phone_number_id'))->first();

        if ($numero === null) {
            Log::error('Prueba gratis: no hay número de WhatsApp para mandar el código (PRUEBA_WHATSAPP_PHONE_NUMBER_ID).');

            return false;
        }

        try {
            $this->whatsapp->enviarCodigo($numero, '52'.$telefono, $codigo);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Prueba gratis: Meta no aceptó el código.', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
