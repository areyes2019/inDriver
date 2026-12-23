<?php

declare(strict_types=1);

namespace App\Http\Controllers\Prueba;

use App\Http\Controllers\Admin\TenantController;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\VerificacionPrueba;
use App\Services\Prueba\CodigoPrueba;
use App\Services\Prueba\CreacionFlotillaPrueba;
use App\Services\Prueba\FrenoRobots;
use App\Services\Prueba\OrigenProspecto;
use App\Support\CodigoRegistro;
use App\Support\PreguntasPrueba;
use App\Support\SoporteWhatsapp;
use App\Support\TelefonoMexicano;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * "Quiero una prueba" (spec 051, §10). Público: lo protegen el freno contra robots, los límites
 * por IP y el tope de códigos por celular.
 */
class PruebaController extends Controller
{
    private const SIN_CODIGO = 'No pudimos mandarte el código por WhatsApp. Revisa tu número e intenta de nuevo.';

    public function __construct(
        private readonly CodigoPrueba $codigos,
        private readonly FrenoRobots $freno,
        private readonly CreacionFlotillaPrueba $creacion,
    ) {}

    /**
     * Lo que el formulario necesita antes de empezar: ciudades, clave pública del freno y soporte.
     */
    public function opciones(): JsonResponse
    {
        return response()->json([
            'ciudades' => collect(config('prueba.ciudades'))
                ->map(fn (array $ciudad, string $clave) => ['clave' => $clave, 'nombre' => $ciudad['nombre']])
                ->values(),
            'turnstile_site_key' => config('prueba.turnstile.site_key'),
            'soporte' => SoporteWhatsapp::enlace('Hola, tengo una duda sobre mi prueba de Vlyyt'),
        ]);
    }

    /** `POST /prueba/codigo`: pasos 1-3 y el primer código (RN-01 a RN-09). */
    public function codigo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:80'],
            'apellidos' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160'],
            'telefono' => ['required', 'string', 'max:30'],
            'negocio' => ['required', 'string', 'min:2', 'max:120'],
            'ciudad' => ['required', 'string', Rule::in(array_keys(config('prueba.ciudades')))],
            'repartidores_hoy' => ['required', Rule::in(array_keys(PreguntasPrueba::REPARTIDORES_HOY))],
            'numero_exclusivo' => ['required', Rule::in(array_keys(PreguntasPrueba::NUMERO_EXCLUSIVO))],
            'quien_despacha' => ['required', Rule::in(array_keys(PreguntasPrueba::QUIEN_DESPACHA))],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'acepta' => ['accepted'],
            'turnstile' => ['nullable', 'string', 'max:2048'],
            'utm_source' => ['nullable', 'string', 'max:120'],
            'utm_campaign' => ['nullable', 'string', 'max:120'],
            'referente' => ['nullable', 'string', 'max:500'],
        ], [
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'acepta.accepted' => 'Para seguir, acepta el aviso de privacidad y los términos de la prueba.',
        ]);

        $telefono = TelefonoMexicano::nacional($data['telefono']);
        if ($telefono === null) {
            throw ValidationException::withMessages(['telefono' => 'Escribe un celular de 10 dígitos.']);
        }
        $email = mb_strtolower(trim($data['email']));

        // RN-09: sin el visto bueno del freno no se manda nada.
        if (! $this->freno->pasa($data['turnstile'] ?? null, $request->ip())) {
            throw ValidationException::withMessages(['turnstile' => 'No pudimos comprobar que eres una persona. Recarga la página e intenta de nuevo.']);
        }

        $this->rechazarSiYaTieneCuenta($email, $telefono);

        if (! $this->codigos->puedeMandarHoy($telefono)) {
            return $this->topeDelDia();
        }

        $verificacion = new VerificacionPrueba([
            'uuid' => (string) Str::uuid(),
            'telefono' => $telefono,
            'email' => $email,
            'envios' => 1,
            'ip' => $request->ip(),
            'datos' => [
                'nombre' => trim($data['nombre']),
                'apellidos' => trim($data['apellidos']),
                'email' => $email,
                'telefono' => $telefono,
                'negocio' => trim($data['negocio']),
                'ciudad' => $data['ciudad'],
                'repartidores_hoy' => $data['repartidores_hoy'],
                'numero_exclusivo' => $data['numero_exclusivo'],
                'quien_despacha' => $data['quien_despacha'],
                'password_hash' => Hash::make($data['password']),
                'origen' => OrigenProspecto::decidir($data['utm_source'] ?? null, $data['referente'] ?? null),
                'utm_campaign' => filled($data['utm_campaign'] ?? null) ? mb_substr(trim($data['utm_campaign']), 0, 120) : null,
            ],
        ]);

        // RN-06: si Meta no lo acepta, no se guarda nada ni cuenta para el tope.
        if (! $this->codigos->mandar($verificacion)) {
            throw ValidationException::withMessages(['telefono' => self::SIN_CODIGO]);
        }

        $verificacion->save();

        return response()->json([
            'id' => $verificacion->uuid,
            'reenviar_en' => (int) config('prueba.codigo.reenviar_segundos'),
        ], 201);
    }

    /** `POST /prueba/codigo/{uuid}/reenviar` (RN-08). */
    public function reenviar(string $uuid): JsonResponse
    {
        $verificacion = $this->pendiente($uuid);

        $espera = (int) config('prueba.codigo.reenviar_segundos') - (int) $verificacion->enviado_en->diffInSeconds(now());
        if ($espera > 0) {
            return response()->json([
                'message' => "Espera {$espera} segundos para pedir otro código.",
                'reenviar_en' => $espera,
            ], 429);
        }

        if (! $this->codigos->puedeMandarHoy($verificacion->telefono)) {
            return $this->topeDelDia();
        }

        if (! $this->codigos->mandar($verificacion)) {
            throw ValidationException::withMessages(['codigo' => self::SIN_CODIGO]);
        }

        $verificacion->envios++;
        $verificacion->save();

        return response()->json(['reenviar_en' => (int) config('prueba.codigo.reenviar_segundos')]);
    }

    /** `POST /prueba/codigo/{uuid}/confirmar` (RN-07, RN-04 y RN-05). */
    public function confirmar(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['codigo' => ['required', 'string', 'max:10']]);

        $verificacion = VerificacionPrueba::where('uuid', $uuid)->firstOrFail();

        if ($verificacion->verificado_en === null) {
            $this->revisarCodigo($verificacion, preg_replace('/\D/', '', $data['codigo']));

            $negocio = (string) $verificacion->datos['negocio'];
            $verificacion->update([
                'verificado_en' => now(),
                'slug_reservado' => TenantController::generarSlugUnico($negocio),
                'codigo_flotilla_reservado' => CodigoRegistro::generarUnico($negocio),
            ]);
        }

        return response()->json($this->paraLaEspera($verificacion));
    }

    /**
     * `POST /prueba/{uuid}/crear` (RN-10 a RN-14). Se puede repetir si falló (RN-11) o si el
     * navegador no alcanzó a usar la entrada.
     */
    public function crear(string $uuid): JsonResponse
    {
        $verificacion = VerificacionPrueba::where('uuid', $uuid)->whereNotNull('verificado_en')->firstOrFail();

        if ($verificacion->id_tenant !== null) {
            if ($verificacion->entrada_usada_en !== null) {
                return response()->json(['message' => 'Tu flotilla ya está creada. Entra con tu correo y contraseña.', 'slug' => $verificacion->slug_reservado], 409);
            }

            return response()->json([
                'slug' => $verificacion->slug_reservado,
                'entrada' => $this->creacion->nuevaEntrada($verificacion),
            ]);
        }

        // RN-11: el celular confirmado sirve 30 minutos para reintentar sin otro código.
        if ($verificacion->verificado_en->lt(now()->subMinutes(30))) {
            return response()->json(['message' => 'Pasó demasiado tiempo. Vuelve a llenar el formulario.'], 410);
        }

        // RN-03 otra vez: alguien pudo registrar ese correo mientras tanto.
        $this->rechazarSiYaTieneCuenta($verificacion->email, $verificacion->telefono);

        try {
            $entrada = $this->creacion->crear($verificacion);
        } catch (\Throwable) {
            return response()->json(['message' => 'No pudimos crear tu flotilla. Intenta de nuevo.'], 500);
        }

        return response()->json([
            'slug' => $verificacion->fresh()?->slug_reservado,
            'entrada' => $entrada,
        ], 201);
    }

    /**
     * RN-03: una prueba por celular y una por correo, también contra flotillas reales (AE-03).
     *
     * @throws ValidationException
     */
    private function rechazarSiYaTieneCuenta(string $email, string $telefono): void
    {
        $porCorreo = Tenant::where('email', $email)->first();
        $porTelefono = $porCorreo === null
            ? Tenant::whereIn('telefono', [$telefono, "+52{$telefono}", "52{$telefono}"])->first()
            : null;
        $existente = $porCorreo ?? $porTelefono;

        if ($existente === null) {
            return;
        }

        $campo = $porCorreo !== null ? 'email' : 'telefono';
        $que = $porCorreo !== null ? 'este correo' : 'este celular';

        throw ValidationException::withMessages([
            $campo => "Ya tienes una cuenta con {$que}. Inicia sesión en vlyyt.mx/{$existente->slug}.",
        ]);
    }

    /**
     * @throws ValidationException
     */
    private function revisarCodigo(VerificacionPrueba $verificacion, string $codigo): void
    {
        $maximo = (int) config('prueba.codigo.intentos');

        if ($verificacion->intentos >= $maximo) {
            throw ValidationException::withMessages(['codigo' => 'Ya no se puede usar este código. Pide otro.']);
        }

        if ($verificacion->expira_en->isPast()) {
            throw ValidationException::withMessages(['codigo' => 'El código venció. Pide otro.']);
        }

        if (! $this->codigos->correcto($verificacion, $codigo)) {
            $verificacion->increment('intentos');
            $quedan = $maximo - $verificacion->intentos;

            throw ValidationException::withMessages(['codigo' => $quedan > 0
                ? "El código no es correcto. Te quedan {$quedan} intentos."
                : 'El código no es correcto. Pide otro.']);
        }
    }

    private function pendiente(string $uuid): VerificacionPrueba
    {
        return VerificacionPrueba::where('uuid', $uuid)->whereNull('verificado_en')->firstOrFail();
    }

    private function topeDelDia(): JsonResponse
    {
        return response()->json([
            'message' => 'Ya pediste '.config('prueba.codigo.por_dia').' códigos hoy. Inténtalo mañana.',
            'tope' => true,
        ], 429);
    }

    /**
     * T-03: lo que muestra la pantalla de espera mientras se crea la flotilla.
     *
     * @return array<string, mixed>
     */
    private function paraLaEspera(VerificacionPrueba $verificacion): array
    {
        $negocio = (string) $verificacion->datos['negocio'];
        $codigo = (string) $verificacion->codigo_flotilla_reservado;
        $enlaceApp = (string) config('prueba.enlace_app');

        return [
            'slug' => $verificacion->slug_reservado,
            'codigo_flotilla' => $codigo,
            'nombre_comercial' => $negocio,
            'enlace_app' => $enlaceApp,
            // D-01: un solo mensaje con la app y el código.
            'compartir' => "Únete a {$negocio} en Vlyyt: descarga la app {$enlaceApp} y usa el código {$codigo}",
        ];
    }
}
