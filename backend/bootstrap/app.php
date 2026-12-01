<?php

use App\Http\Middleware\AsegurarClienteApp;
use App\Http\Middleware\AsegurarConductorActivo;
use App\Http\Middleware\AsegurarRolTenant;
use App\Http\Middleware\IdentificarTenantPorSlug;
use App\Http\Middleware\SoloLecturaEspectador;
use App\Http\Middleware\VersionMinimaConductor;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            EnsureFrontendRequestsAreStateful::class,
        ]);

        // App de clientes (spec tenant/035): vive en el mismo dominio que el Panel, así que Sanctum
        // trata sus peticiones como "del sitio" y exigiría el token CSRF. No aplica: la app se
        // autentica con un token Bearer, no con la cookie de sesión.
        $middleware->validateCsrfTokens(except: [
            'api/v1/t/*/cliente/*',
        ]);

        $middleware->alias([
            'tenant.slug' => IdentificarTenantPorSlug::class,
            'rol.tenant' => AsegurarRolTenant::class,
            'cliente.app' => AsegurarClienteApp::class,
            'conductor.activo' => AsegurarConductorActivo::class,
            'espectador' => SoloLecturaEspectador::class,
            'conductor.version' => VersionMinimaConductor::class,
        ]);

        // Laravel siempre corre los middleware de tipo "auth" muy temprano (lista de prioridad
        // interna), sin importar en qué grupo de rutas se declaren. Sin este ajuste, "auth:usuario"
        // podría ejecutarse antes que "tenant.slug" y cargaría al usuario contra la base de datos
        // equivocada (la que estuviera activa antes de resolver el tenant).
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: IdentificarTenantPorSlug::class,
        );

        // API pura: no hay ruta 'login' (sin Blade/Inertia), así que las peticiones sin sesión
        // deben recibir un 401 JSON, nunca un redirect.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
