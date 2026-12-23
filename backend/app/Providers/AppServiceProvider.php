<?php

namespace App\Providers;

use Anthropic\Client as AnthropicClient;
use App\Models\Tenant\Usuario;
use App\Services\Agente\InstruccionesAgente;
use App\Services\Agente\RegistroHerramientas;
use App\Services\Agente\ValidadorEsquema;
use App\Services\Cliente\CanalCodigo;
use App\Services\Cliente\CanalCodigoCorreo;
use App\Services\Cliente\CanalCodigoLog;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // spec tenant/031, etapa 5. Un timeout corto y un solo reintento caben en el job de
        // WhatsApp; si la IA no contesta, el cliente recibe una pregunta en lugar de silencio (RN-24).
        $this->app->singleton(AnthropicClient::class, fn () => new AnthropicClient(
            apiKey: (string) config('services.anthropic.api_key'),
            requestOptions: ['timeout' => 15.0, 'maxRetries' => 1],
        ));

        // spec tenant/050, §5.9: la versión de las instrucciones es una por proceso; la evaluación la
        // cambia una vez para toda la corrida (E6-08).
        $this->app->singleton(InstruccionesAgente::class);

        // spec tenant/050, §5.3: el registro del agente con sus herramientas. Sin singleton: cada
        // tarea se arma dentro de la flotilla que la pide.
        $this->app->bind(RegistroHerramientas::class, function ($app) {
            $registro = new RegistroHerramientas($app->make(ValidadorEsquema::class));

            foreach (RegistroHerramientas::DEL_AGENTE as $clase) {
                $registro->registrar($app->make($clase));
            }

            return $registro;
        });

        // spec tenant/035, D6: el código de acceso sale por correo. `log` es solo para desarrollo.
        $this->app->bind(CanalCodigo::class, fn () => config('pide.codigo.canal') === 'log'
            ? new CanalCodigoLog
            : new CanalCodigoCorreo);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // spec tenant/035, RN-13: un código escrito en el log de producción es una puerta abierta.
        if (config('pide.codigo.canal') === 'log' && ! $this->app->environment(['local', 'testing'])) {
            throw new RuntimeException('OTP_CANAL=log solo se permite en desarrollo local.');
        }

        RateLimiter::for('admin-login', function (Request $request) {
            return Limit::perMinute(5)->by($request->string('email').'|'.$request->ip());
        });

        RateLimiter::for('admin-tenants', function (Request $request) {
            return Limit::perMinute(20)->by($request->user('admin')?->id_admin ?? $request->ip());
        });

        RateLimiter::for('tenant-login', function (Request $request) {
            return Limit::perMinute(5)->by($request->string('email').'|'.$request->ip());
        });

        RateLimiter::for('tenant-usuarios', function (Request $request) {
            return Limit::perMinute(20)->by($request->user('usuario')?->id_usuario ?? $request->ip());
        });

        // Lecturas del `/panel` (spec tenant/027). Separado de `tenant-usuarios` porque no es lo
        // mismo una persona tecleando un alta que una pantalla que se reconcilia sola: con el
        // bucket de 20/min compartido, un envío que se tomaba y se entregaba agotaba el cupo y los
        // dos paneles laterales quedaban en "No se pudo cargar".
        //
        // Con la 027 el Panel gasta dos peticiones al abrir y prácticamente ninguna después —el
        // resto llega por el canal—, así que 120 es techo de seguridad, no presupuesto de uso.
        RateLimiter::for('tenant-panel-lectura', function (Request $request) {
            return Limit::perMinute(120)->by($request->user('usuario')?->id_usuario ?? $request->ip());
        });

        // App de clientes (spec tenant/035). Las rutas públicas (marca, código, verificar) van por IP;
        // los límites finos del código (por correo, flotilla y global) los aplica
        // `CodigoAccesoService`. Las rutas con sesión, por cliente.
        // Formulario de contacto de la página pública: suficiente para quien escribe de verdad, poco
        // para quien quiera llenar el buzón.
        // spec tenant/037, RN-05: adivinar un código o llenar una flotilla de solicitudes falsas
        // tiene que costar tiempo.
        RateLimiter::for('codigo-flotilla', function (Request $request) {
            return [
                Limit::perMinute(10)->by('codigo-flotilla:'.$request->ip()),
                Limit::perHour(50)->by('codigo-flotilla-hora:'.$request->ip()),
            ];
        });

        RateLimiter::for('registro-conductor', function (Request $request) {
            return [
                Limit::perMinute(5)->by('registro-conductor:'.$request->ip()),
                Limit::perDay(20)->by('registro-conductor-dia:'.$request->ip()),
            ];
        });

        // spec 051: el formulario de prueba en general y, más estricto, pedir códigos (RN-09).
        RateLimiter::for('prueba', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        RateLimiter::for('prueba-codigo', function (Request $request) {
            return Limit::perHour(10)->by($request->ip());
        });

        RateLimiter::for('contacto', function (Request $request) {
            return [Limit::perMinute(3)->by($request->ip()), Limit::perDay(20)->by($request->ip())];
        });

        RateLimiter::for('cliente-publico', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        // Logo, banner e íconos de la app de clientes: se piden en cada apertura de la app y varios
        // clientes pueden compartir IP (datos móviles). El navegador los cachea un año.
        RateLimiter::for('cliente-marca', function (Request $request) {
            return Limit::perMinute(300)->by($request->ip());
        });

        // Dirección de un punto y cotización: cada una es una consulta pagada a Google (RN-48).
        RateLimiter::for('cliente-google', function (Request $request) {
            return Limit::perMinute(20)->by('cliente-google:'.($request->user('cliente-token')?->id_cliente ?? $request->ip()));
        });

        // Enlace de seguimiento (spec tenant/043, §9): la página consulta cada 15 s si se cae el
        // socket, y varias personas pueden abrir el mismo enlace desde la misma red.
        RateLimiter::for('envio-publico', function (Request $request) {
            return Limit::perMinute(60)->by('envio:'.$request->ip());
        });

        // Cada recálculo puede costar una ruta de Google; el servidor ya limita a una por minuto y
        // diez por pedido (RN-13), esto solo frena el abuso.
        RateLimiter::for('envio-recalcular', function (Request $request) {
            return Limit::perMinute(6)->by('envio-recalcular:'.$request->ip());
        });

        RateLimiter::for('cliente-app', function (Request $request) {
            return Limit::perMinute(120)->by('cliente:'.($request->user('cliente-token')?->id_cliente ?? $request->ip()));
        });

        ResetPassword::createUrlUsing(function (CanResetPassword $notifiable, string $token) {
            $email = urlencode($notifiable->getEmailForPasswordReset());
            $frontendUrl = rtrim(config('app.frontend_url'), '/');

            // La tenencia sigue activa aquí: el envío del correo (forgotPassword) ocurre de forma
            // síncrona dentro de la misma petición que la inicializó. La ruta va sin `/t/` desde
            // la enmienda "el slug va inmediatamente después del dominio" (spec tenant/001, RN-S6).
            if ($notifiable instanceof Usuario) {
                return "{$frontendUrl}/".tenant('slug')."/reset-password/{$token}?email={$email}";
            }

            return "{$frontendUrl}/admin/reset-password/{$token}?email={$email}";
        });
    }
}
