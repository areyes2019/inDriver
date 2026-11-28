<?php

use App\Models\Tenant;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\Despachador;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\VentaViajeConductor;
use App\Notifications\CredencialesConductor;
use App\Notifications\CredencialesUsuarioTenant;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Referer', 'http://localhost:5173')
        ->withoutMiddleware(ValidateCsrfToken::class);

    // Defensivo: si un archivo sqlite de un tenant de prueba de OTRO archivo de test quedó sin
    // borrar (Windows a veces tarda en soltar el handle de SQLite tras el purge/GC del test
    // anterior), no debe tumbar el primer test de este archivo con un "la base ya existe".
    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        if (! File::delete($file)) {
            usleep(50000);
            File::delete($file);
        }
    }
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

function usuarioTenant(array $overrides = []): Tenant
{
    return Tenant::create(array_merge([
        'nombre_comercial' => 'Café Luna',
        'razon_social' => 'Café Luna SA de CV',
        'slug' => 'cafe-luna',
    ], $overrides));
}

function usuarioEnTenant(Tenant $tenant, array $overrides = []): Usuario
{
    tenancy()->initialize($tenant);

    $usuario = Usuario::create(array_merge([
        'nombre' => 'Laura',
        'apellido_paterno' => 'Torres',
        'email' => 'laura@cafeluna.com',
        'password' => bcrypt('Password123!'),
        'rol' => 'AdminCliente',
        'estado' => 'Activo',
    ], $overrides));

    tenancy()->end();

    return $usuario;
}

it('rejects listing usuarios without a session', function () {
    usuarioTenant();

    $this->getJson('/api/v1/t/cafe-luna/usuarios')->assertUnauthorized();
});

it('rejects usuarios management for non-AdminCliente roles', function () {
    $tenant = usuarioTenant();
    $conductor = usuarioEnTenant($tenant, ['email' => 'conductor@cafeluna.com', 'rol' => 'Conductor']);

    $this->actingAs($conductor, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/usuarios')
        ->assertForbidden();
});

it('lists usuarios and filters by search', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);
    usuarioEnTenant($tenant, ['nombre' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'email' => 'pedro@cafeluna.com', 'rol' => 'Despachador']);

    $this->actingAs($admin, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/usuarios?search=Pedro')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.email', 'pedro@cafeluna.com');
});

it('creates a usuario with a generated password and sends the credentials email', function () {
    Notification::fake();
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);

    $response = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/usuarios', [
            'nombre' => 'Pedro',
            'apellido_paterno' => 'Ruiz',
            'email' => 'pedro@cafeluna.com',
            'rol' => 'Despachador',
        ])
        ->assertCreated()
        ->assertJsonMissingPath('password');

    expect($response->json('rol'))->toBe('Despachador');
    expect($response->json('estado'))->toBe('Activo');

    Notification::assertSentOnDemand(
        CredencialesUsuarioTenant::class,
        fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'pedro@cafeluna.com',
    );
});

// El correo de credenciales renderiza sus líneas como Markdown. Si la contraseña generada trae un
// carácter que el parser interpreta, el usuario recibe una contraseña distinta de la guardada y no
// puede entrar, aunque el alta haya funcionado.
it('emails a password that still matches the stored hash after the markdown rendering', function () {
    Notification::fake();
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/usuarios', [
            'nombre' => 'Pedro',
            'apellido_paterno' => 'Ruiz',
            'email' => 'pedro@cafeluna.com',
            'rol' => 'Despachador',
        ])
        ->assertCreated();

    tenancy()->initialize($tenant);
    $creado = Usuario::where('email', 'pedro@cafeluna.com')->firstOrFail();
    tenancy()->end();

    Notification::assertSentOnDemand(
        CredencialesUsuarioTenant::class,
        function ($notification, $channels, $notifiable) use ($creado) {
            $linea = collect($notification->toMail($notifiable)->introLines)
                ->first(fn ($l) => str_contains($l, 'Contrase'));

            // La contraseña tal como la lee el usuario en su bandeja, no la variable interna.
            preg_match('#<code>(.*)</code>#', Markdown::parse($linea)->toHtml(), $coincidencias);

            return Hash::check($coincidencias[1] ?? '', $creado->password);
        },
    );
});

// spec tenant/036, RN-11: el conductor no entra al Panel sino a la app, que es una sola para todas
// las flotillas, así que su correo le dice el código de flotilla y dónde descargarla. Desde la
// spec tenant/037 (RN-23), el código es el de registro y no el slug.
it('emails a conductor the fleet code and the Google Play link instead of the panel link', function () {
    Notification::fake();
    config(['services.panda_express.play_store_url' => 'https://play.google.com/store/apps/details?id=com.pandaconnect.delivery']);
    $tenant = usuarioTenant(['codigo_registro' => 'CAF482']);
    $admin = usuarioEnTenant($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/usuarios', [
            'nombre' => 'Pedro',
            'apellido_paterno' => 'Ruiz',
            'email' => 'pedro@cafeluna.com',
            'rol' => 'Conductor',
        ])
        ->assertCreated();

    Notification::assertSentOnDemandTimes(CredencialesUsuarioTenant::class, 0);
    Notification::assertSentOnDemand(
        CredencialesConductor::class,
        function (CredencialesConductor $notification, $channels, $notifiable) {
            $html = (string) $notification->toMail($notifiable)->render();

            return $notifiable->routes['mail'] === 'pedro@cafeluna.com'
                && preg_match('/data-campo="codigo"[^>]*>CAF482</', $html) === 1
                && str_contains($html, '¡Bienvenido, Pedro!')
                && str_contains($html, 'https://play.google.com/store/apps/details?id=com.pandaconnect.delivery')
                && ! str_contains($html, 'Ir al panel');
        },
    );
});

it('emails a conductor without the Google Play button while the listing is not configured', function () {
    Notification::fake();
    config(['services.panda_express.play_store_url' => null]);
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/usuarios', [
            'nombre' => 'Pedro',
            'apellido_paterno' => 'Ruiz',
            'email' => 'pedro@cafeluna.com',
            'rol' => 'Conductor',
        ])
        ->assertCreated();

    Notification::assertSentOnDemand(
        CredencialesConductor::class,
        function (CredencialesConductor $notification, $channels, $notifiable) {
            $html = (string) $notification->toMail($notifiable)->render();

            return ! str_contains($html, 'Descargar en Google Play')
                && str_contains($html, 'Busca la app <strong>Panda Express</strong> en Google Play');
        },
    );
});

/**
 * @return array{html: string, texto: string, correo: MailMessage}
 */
function correoConductor(string $password = 'Abc123!', ?string $logoUrl = null): array
{
    $correo = (new CredencialesConductor('Moto Celaya', 'MOT482', 'pedro@motocelaya.mx', $password, 'Pedro', $logoUrl))
        ->toMail(Notification::route('mail', 'pedro@motocelaya.mx'));

    return [
        'html' => (string) $correo->render(),
        'texto' => view('mail.credenciales-conductor-texto', $correo->viewData)->render(),
        'correo' => $correo,
    ];
}

it('brands the conductor welcome email as Moto Panda and signs it with the flotilla', function () {
    ['html' => $html, 'texto' => $texto, 'correo' => $correo] = correoConductor();

    foreach ([$html, $texto] as $contenido) {
        expect($contenido)
            ->not->toContain('inDriver')
            ->not->toContain('Regards')
            ->toContain('Saludos,')
            ->toContain('El equipo de')
            ->toContain('Moto Panda');
    }

    expect($correo->from)->toBe([config('mail.from.address'), 'Moto Celaya'])
        ->and($correo->subject)->toBe('Tu acceso como repartidor de Moto Celaya');
});

it('shows the flotilla logo in the conductor email, or its initial when there is none', function () {
    $conLogo = correoConductor(logoUrl: 'https://motopanda.mx/logo-abc.png')['html'];
    $sinLogo = correoConductor()['html'];

    expect($conLogo)->toContain('<img src="https://motopanda.mx/logo-abc.png" alt="Moto Celaya"')
        ->and($sinLogo)->not->toContain('<img')
        ->and(preg_match('/line-height:96px;">M</', $sinLogo))->toBe(1);
});

it('escapes the password in the HTML email and keeps it whole in the plain text', function () {
    ['html' => $html, 'texto' => $texto] = correoConductor('a<b&c)9');

    expect($html)->toContain('a&lt;b&amp;c)9')->not->toContain('a<b&c)9')
        ->and($texto)->toContain('Contraseña: a<b&c)9');
});

it('rejects creating a usuario with a duplicate email', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/usuarios', [
            'nombre' => 'Otra',
            'apellido_paterno' => 'Persona',
            'email' => 'laura@cafeluna.com',
            'rol' => 'Conductor',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

it('updates a usuario', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);
    $otro = usuarioEnTenant($tenant, ['nombre' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'email' => 'pedro@cafeluna.com', 'rol' => 'Despachador']);

    $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/usuarios/{$otro->id_usuario}", [
            'nombre' => 'Pedro',
            'apellido_paterno' => 'Ruiz Nuevo',
            'email' => 'pedro@cafeluna.com',
            'rol' => 'Despachador',
            'estado' => 'Suspendido',
        ])
        ->assertOk()
        ->assertJsonPath('apellido_paterno', 'Ruiz Nuevo')
        ->assertJsonPath('estado', 'Suspendido');
});

it('rejects changing your own rol', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);

    $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/usuarios/{$admin->id_usuario}", [
            'nombre' => $admin->nombre,
            'apellido_paterno' => $admin->apellido_paterno,
            'email' => $admin->email,
            'rol' => 'Despachador',
            'estado' => 'Activo',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['rol']);
});

it('rejects deleting your own usuario', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);

    $this->actingAs($admin, 'usuario')
        ->deleteJson("/api/v1/t/cafe-luna/usuarios/{$admin->id_usuario}", ['password' => 'Password123!'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);
});

it('rejects deleting a usuario with the wrong password, without deleting it', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);
    $otro = usuarioEnTenant($tenant, ['nombre' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'email' => 'pedro@cafeluna.com', 'rol' => 'Despachador']);

    $this->actingAs($admin, 'usuario')
        ->deleteJson("/api/v1/t/cafe-luna/usuarios/{$otro->id_usuario}", ['password' => 'incorrecta'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);

    tenancy()->initialize($tenant);
    expect(Usuario::find($otro->id_usuario))->not->toBeNull();
    tenancy()->end();
});

it('deletes a usuario when the password is correct', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);
    $otro = usuarioEnTenant($tenant, ['nombre' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'email' => 'pedro@cafeluna.com', 'rol' => 'Despachador']);

    $this->actingAs($admin, 'usuario')
        ->deleteJson("/api/v1/t/cafe-luna/usuarios/{$otro->id_usuario}", ['password' => 'Password123!'])
        ->assertOk();

    tenancy()->initialize($tenant);
    expect(Usuario::find($otro->id_usuario))->toBeNull();
    tenancy()->end();
});

it('creates a despachador profile when a usuario is created with rol Despachador', function () {
    Notification::fake();
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);

    $response = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/usuarios', [
            'nombre' => 'Pedro',
            'apellido_paterno' => 'Ruiz',
            'email' => 'pedro@cafeluna.com',
            'rol' => 'Despachador',
        ])
        ->assertCreated();

    tenancy()->initialize($tenant);
    $despachador = Despachador::where('id_usuario', $response->json('id_usuario'))->first();
    expect($despachador)->not->toBeNull();
    expect($despachador->estado)->toBe('Activo');
    tenancy()->end();
});

it('does not create a despachador profile for other roles', function () {
    Notification::fake();
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);

    $response = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/usuarios', [
            'nombre' => 'Pedro',
            'apellido_paterno' => 'Ruiz',
            'email' => 'pedro@cafeluna.com',
            'rol' => 'Conductor',
        ])
        ->assertCreated();

    tenancy()->initialize($tenant);
    expect(Despachador::where('id_usuario', $response->json('id_usuario'))->exists())->toBeFalse();
    tenancy()->end();
});

it('creates a despachador profile when a usuario rol changes to Despachador', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);
    $otro = usuarioEnTenant($tenant, ['nombre' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'email' => 'pedro@cafeluna.com', 'rol' => 'Conductor']);

    $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/usuarios/{$otro->id_usuario}", [
            'nombre' => 'Pedro',
            'apellido_paterno' => 'Ruiz',
            'email' => 'pedro@cafeluna.com',
            'rol' => 'Despachador',
            'estado' => 'Activo',
        ])
        ->assertOk();

    tenancy()->initialize($tenant);
    expect(Despachador::where('id_usuario', $otro->id_usuario)->exists())->toBeTrue();
    tenancy()->end();
});

it('removes the despachador profile when a usuario rol changes away from Despachador', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);
    $otro = usuarioEnTenant($tenant, ['nombre' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'email' => 'pedro@cafeluna.com', 'rol' => 'Despachador']);

    tenancy()->initialize($tenant);
    Despachador::create(['id_usuario' => $otro->id_usuario, 'estado' => 'Activo']);
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/usuarios/{$otro->id_usuario}", [
            'nombre' => 'Pedro',
            'apellido_paterno' => 'Ruiz',
            'email' => 'pedro@cafeluna.com',
            'rol' => 'Conductor',
            'estado' => 'Activo',
        ])
        ->assertOk();

    tenancy()->initialize($tenant);
    expect(Despachador::where('id_usuario', $otro->id_usuario)->exists())->toBeFalse();
    tenancy()->end();
});

it('does not create a conductor profile when a usuario rol changes to Conductor', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);
    $otro = usuarioEnTenant($tenant, ['nombre' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'email' => 'pedro@cafeluna.com', 'rol' => 'Despachador']);

    $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/usuarios/{$otro->id_usuario}", [
            'nombre' => 'Pedro',
            'apellido_paterno' => 'Ruiz',
            'email' => 'pedro@cafeluna.com',
            'rol' => 'Conductor',
            'estado' => 'Activo',
        ])
        ->assertOk();

    tenancy()->initialize($tenant);
    expect(Conductor::where('id_usuario', $otro->id_usuario)->exists())->toBeFalse();
    tenancy()->end();
});

it('removes the conductor profile when a usuario rol changes away from Conductor', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);
    $otro = usuarioEnTenant($tenant, ['nombre' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'email' => 'pedro@cafeluna.com', 'rol' => 'Conductor']);

    tenancy()->initialize($tenant);
    Conductor::create(['id_usuario' => $otro->id_usuario, 'numero_licencia' => 'ABC123', 'estado' => 'ACTIVO', 'disponibilidad' => 'FUERA_DE_SERVICIO']);
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/usuarios/{$otro->id_usuario}", [
            'nombre' => 'Pedro',
            'apellido_paterno' => 'Ruiz',
            'email' => 'pedro@cafeluna.com',
            'rol' => 'Despachador',
            'estado' => 'Activo',
        ])
        ->assertOk();

    tenancy()->initialize($tenant);
    expect(Conductor::where('id_usuario', $otro->id_usuario)->exists())->toBeFalse();
    tenancy()->end();
});

// Misma regla que Conductores → Eliminar: borrar la cuenta de un conductor con historial borraría en
// cascada sus compras, saldo y comisiones.
it('does not delete the account of a conductor with history from Usuarios', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);
    $usuario = usuarioEnTenant($tenant, ['email' => 'pedro@cafeluna.com', 'rol' => 'Conductor']);

    tenancy()->initialize($tenant);
    $conductor = Conductor::create(['id_usuario' => $usuario->id_usuario, 'estado' => 'ACTIVO', 'disponibilidad' => 'FUERA_DE_SERVICIO']);
    VentaViajeConductor::create([
        'id_conductor' => $conductor->id_conductor, 'cantidad_viajes' => 3, 'monto_pagado' => 300,
        'id_usuario' => $admin->id_usuario, 'fecha_venta' => now(),
    ]);
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->deleteJson("/api/v1/t/cafe-luna/usuarios/{$usuario->id_usuario}", ['password' => 'Password123!'])
        ->assertStatus(409)
        ->assertJsonPath('historial.compras', 1);

    tenancy()->initialize($tenant);
    expect(Usuario::find($usuario->id_usuario))->not->toBeNull()
        ->and(VentaViajeConductor::count())->toBe(1);
    tenancy()->end();
});

it('deletes the account of a conductor without history from Usuarios', function () {
    $tenant = usuarioTenant();
    $admin = usuarioEnTenant($tenant);
    $usuario = usuarioEnTenant($tenant, ['email' => 'pedro@cafeluna.com', 'rol' => 'Conductor']);

    tenancy()->initialize($tenant);
    Conductor::create(['id_usuario' => $usuario->id_usuario, 'estado' => 'ACTIVO', 'disponibilidad' => 'FUERA_DE_SERVICIO']);
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->deleteJson("/api/v1/t/cafe-luna/usuarios/{$usuario->id_usuario}", ['password' => 'Password123!'])
        ->assertOk();

    tenancy()->initialize($tenant);
    expect(Usuario::find($usuario->id_usuario))->toBeNull()->and(Conductor::count())->toBe(0);
    tenancy()->end();
});
