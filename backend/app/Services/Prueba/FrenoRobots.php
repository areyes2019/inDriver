<?php

declare(strict_types=1);

namespace App\Services\Prueba;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Freno contra robots invisible: Cloudflare Turnstile (spec 051, T-01 y RN-09).
 *
 * Sin clave secreta (desarrollo local y pruebas automáticas) todo pasa. Si Cloudflare no contesta,
 * tampoco se detiene a nadie: quedan el límite por IP y el tope de códigos por celular.
 */
class FrenoRobots
{
    private const URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function pasa(?string $token, ?string $ip): bool
    {
        $secreto = (string) config('prueba.turnstile.secret');

        if ($secreto === '') {
            return true;
        }

        if ($token === null || $token === '') {
            return false;
        }

        try {
            return (bool) Http::asForm()->timeout(8)->post(self::URL, [
                'secret' => $secreto,
                'response' => $token,
                'remoteip' => $ip,
            ])->json('success');
        } catch (\Throwable $e) {
            Log::warning('Turnstile no respondió; se deja pasar.', ['error' => $e->getMessage()]);

            return true;
        }
    }
}
