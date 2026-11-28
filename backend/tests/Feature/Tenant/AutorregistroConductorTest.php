<?php

use App\Events\Tenant\SolicitudesRegistroCambiadas;
use App\Models\Tenant;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Despachador;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\Vehiculo;
use App\Notifications\BienvenidaConductor;
use App\Notifications\CredencialesConductor;
use App\Support\CodigoRegistro;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/*
| spec tenant/037: autorregistro de conductores desde la app, solicitudes en el Panel y código de
| registro de la flotilla.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Referer', 'http://localhost:5173')
        ->withoutMiddleware(ValidateCsrfToken::class);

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

function autorregistroTenant(string $slug = 'cafe-luna', string $codigo = 'CAF482', array $overrides = []): Tenant
{
    return Tenant::create(array_merge([
        'nombre_comercial' => 'Café Luna',
        'razon_social' => 'Café Luna SA de CV',
        'slug' => $slug,
        'codigo_registro' => $codigo,
    ], $overrides));
}

function autorregistroUsuarioPanel(Tenant $tenant, string $rol = 'AdminCliente', string $email = 'laura@cafeluna.com'): Usuario
{
    tenancy()->initialize($tenant);
    $usuario = Usuario::create([
        'nombre' => 'Laura',
        'apellido_paterno' => 'Gómez',
        'email' => $email,
        'password' => 'Password123!',
        'rol' => $rol,
        'estado' => 'Activo',
    ]);
    tenancy()->end();

    return $usuario;
}

/**
 * @return array<string, string>
 */
function autorregistroDatos(array $overrides = []): array
{
    // Cada registro trae otra placa, salvo que la prueba la fije: la placa es única (v1.1, D17).
    static $placa = 100;
    $placa++;

    return array_merge([
        'placa' => "abc-{$placa}",
        'marca' => 'Italika',
        'codigo' => 'CAF482',
        'nombre' => 'Beto',
        'apellido_paterno' => 'Salgado',
        'telefono' => '461 123 4567',
        'email' => 'beto@correo.com',
        'password' => 'MiClave123',
        'password_confirmation' => 'MiClave123',
    ], $overrides);
}

function autorregistroRegistrar(string $slug = 'cafe-luna', array $overrides = []): TestResponse
{
    return test()->postJson("/api/v1/t/{$slug}/conductor/registro", autorregistroDatos($overrides));
}

/**
 * @return array<string, string>
 */
function autorregistroPerfil(): array
{
    // v1.1, RN-15: autorizar es un clic; solo se manda despachador si hay 2 o más activos.
    return [];
}

function autorregistroUsuario(Tenant $tenant, string $email = 'beto@correo.com'): Usuario
{
    tenancy()->initialize($tenant);
    $usuario = Usuario::where('email', $email)->firstOrFail();
    tenancy()->end();

    return $usuario;
}

// --- Código de flotilla -------------------------------------------------------------------------

it('gives every new flotilla a short unique registration code', function () {
    $a = Tenant::create(['nombre_comercial' => 'Moto Celaya', 'razon_social' => 'X', 'slug' => 'moto-celaya']);
    $b = Tenant::create(['nombre_comercial' => 'Moto Celaya', 'razon_social' => 'Y', 'slug' => 'moto-celaya-2']);

    expect($a->codigo_registro)->toMatch('/^MOT\d{3}$/')
        ->and($b->codigo_registro)->toMatch('/^MOT\d{3}$/')
        ->and($a->codigo_registro)->not->toBe($b->codigo_registro);
});

it('builds the code prefix from the letters of the name', function () {
    expect(CodigoRegistro::prefijo('Éxito Envíos'))->toBe('EXI')
        ->and(CodigoRegistro::prefijo('7 a'))->toBe('AXX')
        ->and(CodigoRegistro::normalizar(' cel-482 '))->toBe('CEL482');
});

it('validates a code and shows the flotilla without listing the others', function () {
    autorregistroTenant();

    $this->postJson('/api/v1/flotillas/validar-codigo', ['codigo' => 'caf-482'])
        ->assertOk()
        ->assertExactJson(['slug' => 'cafe-luna', 'nombre_comercial' => 'Café Luna', 'logo_url' => null]);

    // D6: durante la transición también sirve el slug.
    $this->postJson('/api/v1/flotillas/validar-codigo', ['codigo' => 'Cafe-Luna'])
        ->assertOk()
        ->assertJsonPath('slug', 'cafe-luna');

    $this->postJson('/api/v1/flotillas/validar-codigo', ['codigo' => 'XYZ999'])->assertNotFound();
});

it('does not validate the code of a suspended flotilla', function () {
    autorregistroTenant(overrides: ['estado' => 'Suspendido']);

    $this->postJson('/api/v1/flotillas/validar-codigo', ['codigo' => 'CAF482'])->assertNotFound();
});

it('limits the attempts to guess a code', function () {
    autorregistroTenant();

    foreach (range(1, 10) as $intento) {
        $this->postJson('/api/v1/flotillas/validar-codigo', ['codigo' => "AAA{$intento}00"])->assertNotFound();
    }

    $this->postJson('/api/v1/flotillas/validar-codigo', ['codigo' => 'CAF482'])->assertStatus(429);
});

it('regenerates the code, invalidating the old one but not existing sessions', function () {
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);
    autorregistroRegistrar()->assertCreated();
    $token = $this->postJson('/api/v1/t/cafe-luna/conductor/login', ['email' => 'beto@correo.com', 'password' => 'MiClave123'])->json('token');

    $nuevo = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/codigo-registro/regenerar')
        ->assertOk()
        ->json('codigo');

    expect($nuevo)->not->toBe('CAF482')->toMatch('/^CAF\d{3}$/');
    $this->postJson('/api/v1/flotillas/validar-codigo', ['codigo' => 'CAF482'])->assertNotFound();
    $this->postJson('/api/v1/flotillas/validar-codigo', ['codigo' => $nuevo])->assertOk();

    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/t/cafe-luna/conductor/me')->assertOk();
});

it('only lets the AdminCliente see and regenerate the code', function () {
    $tenant = autorregistroTenant();
    $despachador = autorregistroUsuarioPanel($tenant, 'Despachador');

    $this->actingAs($despachador, 'usuario')->getJson('/api/v1/t/cafe-luna/codigo-registro')->assertForbidden();
    $this->actingAs($despachador, 'usuario')->postJson('/api/v1/t/cafe-luna/codigo-registro/regenerar')->assertForbidden();
});

// --- Registro -----------------------------------------------------------------------------------

it('registers a pending conductor without sending any email', function () {
    Notification::fake();
    Event::fake([SolicitudesRegistroCambiadas::class]);
    $tenant = autorregistroTenant();

    autorregistroRegistrar()
        ->assertCreated()
        ->assertJsonPath('usuario.estado', 'Pendiente')
        ->assertJsonStructure(['token']);

    $usuario = autorregistroUsuario($tenant);
    expect($usuario->rol)->toBe('Conductor')
        ->and($usuario->estado)->toBe('Pendiente')
        ->and($usuario->origen)->toBe('App')
        ->and($usuario->telefono)->toBe('4611234567')
        ->and($usuario->password)->not->toBe('MiClave123')
        ->and(Hash::check('MiClave123', $usuario->password))->toBeTrue();

    Notification::assertNothingSent();
    Event::assertDispatched(SolicitudesRegistroCambiadas::class);
});

it('rejects a wrong or regenerated code when registering', function () {
    autorregistroTenant();

    autorregistroRegistrar(overrides: ['codigo' => 'CAF999'])->assertNotFound();
});

it('does not let the code of one flotilla register in another', function () {
    autorregistroTenant('cafe-luna', 'CAF482');
    autorregistroTenant('moto-sol', 'MOT111', ['nombre_comercial' => 'Moto Sol']);

    autorregistroRegistrar('moto-sol', ['codigo' => 'CAF482'])->assertNotFound();
});

it('ignores a role, state or origin sent in the request', function () {
    $tenant = autorregistroTenant();

    autorregistroRegistrar(overrides: ['rol' => 'AdminCliente', 'estado' => 'Activo', 'origen' => 'Panel'])->assertCreated();

    $usuario = autorregistroUsuario($tenant);
    expect($usuario->rol)->toBe('Conductor')
        ->and($usuario->estado)->toBe('Pendiente')
        ->and($usuario->origen)->toBe('App');
});

it('rejects a repeated email in the same flotilla, also against a rejected request', function () {
    $tenant = autorregistroTenant();
    autorregistroRegistrar()->assertCreated();

    autorregistroRegistrar(overrides: ['email' => 'BETO@correo.com'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);

    tenancy()->initialize($tenant);
    Usuario::where('email', 'beto@correo.com')->update(['estado' => 'Rechazado']);
    tenancy()->end();

    autorregistroRegistrar()->assertUnprocessable()->assertJsonValidationErrors(['email']);
});

it('accepts the same email in two flotillas, each in its own database', function () {
    $a = autorregistroTenant('cafe-luna', 'CAF482');
    $b = autorregistroTenant('moto-sol', 'MOT111', ['nombre_comercial' => 'Moto Sol']);

    autorregistroRegistrar('cafe-luna')->assertCreated();
    autorregistroRegistrar('moto-sol', ['codigo' => 'MOT111'])->assertCreated();

    expect(autorregistroUsuario($a)->origen)->toBe('App')
        ->and(autorregistroUsuario($b)->origen)->toBe('App');
});

it('validates the phone and the password confirmation', function () {
    autorregistroTenant();

    autorregistroRegistrar(overrides: ['telefono' => '123'])->assertUnprocessable()->assertJsonValidationErrors(['telefono']);
    autorregistroRegistrar(overrides: ['password_confirmation' => 'Otra12345'])->assertUnprocessable()->assertJsonValidationErrors(['password']);
});

// --- Bloqueo de operación -----------------------------------------------------------------------

it('lets a pending conductor see the request but not operate', function () {
    autorregistroTenant();
    $token = autorregistroRegistrar()->json('token');

    $this->withToken($token)->getJson('/api/v1/t/cafe-luna/conductor/solicitud')
        ->assertOk()->assertJsonPath('estado', 'Pendiente');
    $this->withToken($token)->getJson('/api/v1/t/cafe-luna/conductor/me')->assertOk();

    foreach ([
        ['post', '/conductor/estado', ['estado' => 'ONLINE']],
        ['post', '/conductor/gps-token', []],
        ['post', '/conductor/ubicacion', ['lat' => 20.5, 'lng' => -100.8]],
        ['get', '/conductor/pedidos/disponibles', []],
        ['post', '/conductor/dispositivo', ['token' => 'fcm']],
        ['post', '/conductor/broadcasting/auth', []],
    ] as [$metodo, $ruta, $datos]) {
        $this->withToken($token)->json($metodo, "/api/v1/t/cafe-luna{$ruta}", $datos)
            ->assertForbidden()
            ->assertJsonPath('codigo', 'cuenta_no_activa');
    }

    $this->withToken($token)->postJson('/api/v1/t/cafe-luna/conductor/logout')->assertNoContent();
});

it('blocks a suspended conductor that still has an open session', function () {
    $tenant = autorregistroTenant();
    tenancy()->initialize($tenant);
    $usuario = Usuario::create([
        'nombre' => 'Ana', 'apellido_paterno' => 'Ruiz', 'email' => 'ana@cafeluna.com',
        'password' => 'Password123!', 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);
    Conductor::create(['id_usuario' => $usuario->id_usuario, 'numero_licencia' => 'L1', 'estado' => 'ACTIVO']);
    tenancy()->end();

    $token = $this->postJson('/api/v1/t/cafe-luna/conductor/login', ['email' => 'ana@cafeluna.com', 'password' => 'Password123!'])
        ->assertOk()->json('token');
    $this->withToken($token)->getJson('/api/v1/t/cafe-luna/conductor/pedidos/disponibles')->assertOk();

    tenancy()->initialize($tenant);
    Usuario::whereKey($usuario->id_usuario)->update(['estado' => 'Suspendido']);
    tenancy()->end();

    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/t/cafe-luna/conductor/pedidos/disponibles')
        ->assertForbidden()
        ->assertJsonPath('estado', 'Suspendido');

    // Y ya no puede volver a entrar.
    $this->postJson('/api/v1/t/cafe-luna/conductor/login', ['email' => 'ana@cafeluna.com', 'password' => 'Password123!'])
        ->assertUnprocessable();
});

// --- Solicitudes en el Panel --------------------------------------------------------------------

it('lists only the requests of its own flotilla and counts the pending ones', function () {
    $a = autorregistroTenant('cafe-luna', 'CAF482');
    autorregistroTenant('moto-sol', 'MOT111', ['nombre_comercial' => 'Moto Sol']);
    $admin = autorregistroUsuarioPanel($a);
    autorregistroRegistrar('cafe-luna')->assertCreated();
    autorregistroRegistrar('moto-sol', ['codigo' => 'MOT111', 'email' => 'otro@correo.com'])->assertCreated();

    $this->actingAs($admin, 'usuario')->getJson('/api/v1/t/cafe-luna/solicitudes-registro')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.email', 'beto@correo.com');

    $this->actingAs($admin, 'usuario')->getJson('/api/v1/t/cafe-luna/solicitudes-registro/pendientes')
        ->assertOk()->assertExactJson(['total' => 1]);

    // El id de una solicitud de otra flotilla no existe aquí.
    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/solicitudes-registro/9999/autorizar', autorregistroPerfil())
        ->assertNotFound();
});

it('authorizes a request: activates, creates the profile and sends one welcome without password', function () {
    Notification::fake();
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);
    $token = autorregistroRegistrar()->json('token');
    $usuario = autorregistroUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson("/api/v1/t/cafe-luna/solicitudes-registro/{$usuario->id_usuario}/autorizar", autorregistroPerfil())
        ->assertOk()
        ->assertExactJson(['bienvenida_enviada' => true]);

    tenancy()->initialize($tenant);
    $usuario = Usuario::find($usuario->id_usuario);
    expect($usuario->estado)->toBe('Activo')
        ->and($usuario->autorizado_en)->not->toBeNull()
        ->and($usuario->bienvenida_enviada_en)->not->toBeNull();

    $conductor = Conductor::with('vehiculo')->where('id_usuario', $usuario->id_usuario)->first();
    expect($conductor->estado)->toBe('ACTIVO')
        ->and($conductor->numero_licencia)->toBeNull()
        ->and($conductor->vehiculo->marca)->toBe('Italika');
    tenancy()->end();

    Notification::assertSentOnDemandTimes(BienvenidaConductor::class, 1);
    Notification::assertSentOnDemandTimes(CredencialesConductor::class, 0);
    Notification::assertSentOnDemand(BienvenidaConductor::class, function (BienvenidaConductor $n, $channels, $notifiable) {
        $correo = $n->toMail($notifiable);
        $html = (string) $correo->render();

        return $notifiable->routes['mail'] === 'beto@correo.com'
            && $correo->subject === 'Ya puedes trabajar con Café Luna'
            && str_contains($html, 'ya fue autorizada')
            && preg_match('/data-campo="codigo"[^>]*>CAF482</', $html) === 1
            && ! str_contains($html, 'data-campo="password"')
            && ! str_contains($html, 'Contraseña:');
    });

    // Ya puede operar con la misma sesión.
    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/t/cafe-luna/conductor/pedidos/disponibles')->assertOk();
});

it('sends the welcome only once when the request is authorized twice', function () {
    Notification::fake();
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);
    autorregistroRegistrar()->assertCreated();
    $usuario = autorregistroUsuario($tenant);

    $ruta = "/api/v1/t/cafe-luna/solicitudes-registro/{$usuario->id_usuario}/autorizar";
    $this->actingAs($admin, 'usuario')->postJson($ruta, autorregistroPerfil())->assertOk();
    $this->actingAs($admin, 'usuario')->postJson($ruta, autorregistroPerfil())->assertStatus(409);

    tenancy()->initialize($tenant);
    expect(Conductor::where('id_usuario', $usuario->id_usuario)->count())->toBe(1);
    tenancy()->end();
    Notification::assertSentOnDemandTimes(BienvenidaConductor::class, 1);
});

it('does not send a second welcome if one was already recorded', function () {
    Notification::fake();
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);
    autorregistroRegistrar()->assertCreated();

    tenancy()->initialize($tenant);
    Usuario::where('email', 'beto@correo.com')->update(['bienvenida_enviada_en' => now()]);
    tenancy()->end();
    $usuario = autorregistroUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson("/api/v1/t/cafe-luna/solicitudes-registro/{$usuario->id_usuario}/autorizar", autorregistroPerfil())
        ->assertOk()
        ->assertExactJson(['bienvenida_enviada' => false]);

    Notification::assertNothingSent();
});

it('asks for the dispatcher only when the flotilla has two or more active ones', function () {
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);
    $d1 = autorregistroUsuarioPanel($tenant, 'Despachador', 'd1@cafeluna.com');
    $d2 = autorregistroUsuarioPanel($tenant, 'Despachador', 'd2@cafeluna.com');

    tenancy()->initialize($tenant);
    ConfiguracionTenant::establecer(ConfiguracionTenant::USAR_DESPACHADORES, 'Sí');
    $idD1 = Despachador::create(['id_usuario' => $d1->id_usuario, 'estado' => 'Activo'])->id_despachador;
    Despachador::create(['id_usuario' => $d2->id_usuario, 'estado' => 'Activo']);
    tenancy()->end();

    autorregistroRegistrar()->assertCreated();
    $usuario = autorregistroUsuario($tenant);
    $ruta = "/api/v1/t/cafe-luna/solicitudes-registro/{$usuario->id_usuario}/autorizar";

    $this->actingAs($admin, 'usuario')->postJson($ruta, [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['id_despachador']);
    expect(autorregistroUsuario($tenant)->estado)->toBe('Pendiente');

    $this->actingAs($admin, 'usuario')->postJson($ruta, ['id_despachador' => $idD1])->assertOk();

    tenancy()->initialize($tenant);
    expect(Conductor::where('id_usuario', $usuario->id_usuario)->value('id_despachador'))->toBe($idD1);
    tenancy()->end();
});

// --- v1.1: la moto, el correo en el paso 1 y la licencia suspendida -----------------------------

it('creates an inactive profile with the bike when registering, without licence', function () {
    $tenant = autorregistroTenant();

    autorregistroRegistrar(overrides: ['placa' => ' abc-123 ', 'marca' => 'Honda'])->assertCreated();

    tenancy()->initialize($tenant);
    $conductor = Conductor::with('vehiculo')->first();
    expect($conductor->estado)->toBe('INACTIVO')
        ->and($conductor->disponibilidad)->toBe('FUERA_DE_SERVICIO')
        ->and($conductor->numero_licencia)->toBeNull()
        ->and($conductor->id_despachador)->toBeNull()
        ->and($conductor->vehiculo->placa)->toBe('ABC123')
        ->and($conductor->vehiculo->marca)->toBe('Honda');
    tenancy()->end();
});

it('rejects a plate already registered in another format and leaves nothing behind', function () {
    $tenant = autorregistroTenant();
    tenancy()->initialize($tenant);
    $otro = Usuario::create([
        'nombre' => 'Ana', 'apellido_paterno' => 'Ruiz', 'email' => 'ana@cafeluna.com',
        'password' => 'Password123!', 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);
    $perfil = Conductor::create(['id_usuario' => $otro->id_usuario, 'numero_licencia' => 'L1', 'estado' => 'ACTIVO']);
    // Placa vieja, guardada con guion antes de la v1.1: no se reescribe, pero cuenta igual.
    Vehiculo::create(['id_conductor' => $perfil->id_conductor, 'placa' => 'xyz-789', 'marca' => 'Vento']);
    tenancy()->end();

    autorregistroRegistrar(overrides: ['placa' => 'XYZ 789'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['placa']);

    tenancy()->initialize($tenant);
    expect(Usuario::where('email', 'beto@correo.com')->exists())->toBeFalse()
        ->and(Conductor::count())->toBe(1);
    tenancy()->end();
});

it('checks the email at the end of step one, only for its own flotilla', function () {
    autorregistroTenant('cafe-luna', 'CAF482');
    autorregistroTenant('moto-sol', 'MOT111', ['nombre_comercial' => 'Moto Sol']);
    autorregistroRegistrar()->assertCreated();

    $ruta = '/api/v1/t/cafe-luna/conductor/registro/revisar-correo';
    $this->postJson($ruta, ['codigo' => 'CAF482', 'email' => 'BETO@correo.com'])->assertExactJson(['disponible' => false]);
    $this->postJson($ruta, ['codigo' => 'CAF482', 'email' => 'nuevo@correo.com'])->assertExactJson(['disponible' => true]);
    $this->postJson($ruta, ['codigo' => 'MOT111', 'email' => 'nuevo@correo.com'])->assertNotFound();
});

it('frees the plate when a request is rejected', function () {
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);
    autorregistroRegistrar(overrides: ['placa' => 'MOTO-1'])->assertCreated();
    $usuario = autorregistroUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson("/api/v1/t/cafe-luna/solicitudes-registro/{$usuario->id_usuario}/rechazar")
        ->assertNoContent();

    tenancy()->initialize($tenant);
    expect(Conductor::count())->toBe(0)->and(Vehiculo::count())->toBe(0);
    tenancy()->end();

    autorregistroRegistrar(overrides: ['placa' => 'moto1', 'email' => 'otro@correo.com'])->assertCreated();
});

it('shows the bike in the requests and hides pending ones from the drivers lists', function () {
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);
    autorregistroRegistrar(overrides: ['placa' => 'abc 777', 'marca' => 'Yamaha'])->assertCreated();

    $this->actingAs($admin, 'usuario')->getJson('/api/v1/t/cafe-luna/solicitudes-registro')
        ->assertJsonPath('data.0.placa', 'ABC777')
        ->assertJsonPath('data.0.marca', 'Yamaha');

    $this->actingAs($admin, 'usuario')->getJson('/api/v1/t/cafe-luna/conductores')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $usuario = autorregistroUsuario($tenant);
    $this->actingAs($admin, 'usuario')
        ->postJson("/api/v1/t/cafe-luna/solicitudes-registro/{$usuario->id_usuario}/autorizar")
        ->assertOk();

    $this->actingAs($admin, 'usuario')->getJson('/api/v1/t/cafe-luna/conductores')
        ->assertJsonCount(1, 'data');
});

it('does not require nor overwrite the licence while it is suspended', function () {
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);
    $conductor = autorregistroUsuarioPanel($tenant, 'Conductor', 'pedro@cafeluna.com');

    $this->actingAs($admin, 'usuario')->getJson('/api/v1/t/cafe-luna/me')->assertJsonPath('pedir_licencia', false);

    $id = $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/conductores', ['id_usuario' => $conductor->id_usuario, 'placa' => 'p-1', 'marca' => 'Bajaj', 'numero_licencia' => 'IGNORADA'])
        ->assertCreated()
        ->assertJsonPath('numero_licencia', null)
        ->json('id_conductor');

    tenancy()->initialize($tenant);
    Conductor::whereKey($id)->update(['numero_licencia' => 'LIC-VIEJA']);
    tenancy()->end();

    $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/conductores/{$id}", ['estado' => 'ACTIVO', 'placa' => 'P1', 'marca' => 'Bajaj'])
        ->assertOk()
        ->assertJsonPath('numero_licencia', 'LIC-VIEJA');
});

it('requires the licence again when the switch is on', function () {
    config(['services.conductores.pedir_licencia' => true]);
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);
    $conductor = autorregistroUsuarioPanel($tenant, 'Conductor', 'pedro@cafeluna.com');

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/conductores', ['id_usuario' => $conductor->id_usuario, 'placa' => 'p-1', 'marca' => 'Bajaj'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['numero_licencia']);
});

it('rejects a request without email and closes its session', function () {
    Notification::fake();
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);
    $token = autorregistroRegistrar()->json('token');
    $usuario = autorregistroUsuario($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson("/api/v1/t/cafe-luna/solicitudes-registro/{$usuario->id_usuario}/rechazar")
        ->assertNoContent();

    expect(autorregistroUsuario($tenant)->estado)->toBe('Rechazado');
    Notification::assertNothingSent();

    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/t/cafe-luna/conductor/me')->assertUnauthorized();

    // Puede volver a entrar para ver el rechazo, pero no operar ni volver a autorizarse.
    $nuevo = $this->postJson('/api/v1/t/cafe-luna/conductor/login', ['email' => 'beto@correo.com', 'password' => 'MiClave123'])
        ->assertOk()->json('token');
    $this->withToken($nuevo)->getJson('/api/v1/t/cafe-luna/conductor/solicitud')->assertJsonPath('estado', 'Rechazado');
    $this->withToken($nuevo)->getJson('/api/v1/t/cafe-luna/conductor/pedidos/disponibles')->assertForbidden();

    $this->actingAs($admin, 'usuario')
        ->postJson("/api/v1/t/cafe-luna/solicitudes-registro/{$usuario->id_usuario}/autorizar", autorregistroPerfil())
        ->assertStatus(409);
});

it('lets a dispatcher see requests but not authorize or reject them', function () {
    $tenant = autorregistroTenant();
    $despachador = autorregistroUsuarioPanel($tenant, 'Despachador');
    autorregistroRegistrar()->assertCreated();
    $usuario = autorregistroUsuario($tenant);

    $this->actingAs($despachador, 'usuario')->getJson('/api/v1/t/cafe-luna/solicitudes-registro')->assertOk();
    $this->actingAs($despachador, 'usuario')
        ->postJson("/api/v1/t/cafe-luna/solicitudes-registro/{$usuario->id_usuario}/autorizar", autorregistroPerfil())
        ->assertForbidden();
    $this->actingAs($despachador, 'usuario')
        ->postJson("/api/v1/t/cafe-luna/solicitudes-registro/{$usuario->id_usuario}/rechazar")
        ->assertForbidden();
});

it('does not treat a user created in the Panel as a request', function () {
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);
    $conductor = autorregistroUsuarioPanel($tenant, 'Conductor', 'pedro@cafeluna.com');

    $this->actingAs($admin, 'usuario')
        ->postJson("/api/v1/t/cafe-luna/solicitudes-registro/{$conductor->id_usuario}/autorizar", autorregistroPerfil())
        ->assertNotFound();
});

it('does not let the Panel user edit skip the request flow', function () {
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);
    autorregistroRegistrar()->assertCreated();
    $usuario = autorregistroUsuario($tenant);

    $datos = [
        'nombre' => 'Beto', 'apellido_paterno' => 'Salgado', 'email' => 'beto@correo.com',
        'rol' => 'Conductor', 'estado' => 'Activo',
    ];

    $this->actingAs($admin, 'usuario')->putJson("/api/v1/t/cafe-luna/usuarios/{$usuario->id_usuario}", $datos)
        ->assertUnprocessable()->assertJsonValidationErrors(['estado']);

    // Sus datos sí se pueden corregir.
    $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/usuarios/{$usuario->id_usuario}", [...$datos, 'nombre' => 'Alberto', 'estado' => 'Pendiente'])
        ->assertOk();

    // Y a un usuario normal no se le puede poner "Pendiente".
    $otro = autorregistroUsuarioPanel($tenant, 'Despachador', 'des@cafeluna.com');
    $this->actingAs($admin, 'usuario')
        ->putJson("/api/v1/t/cafe-luna/usuarios/{$otro->id_usuario}", [...$datos, 'email' => 'des@cafeluna.com', 'rol' => 'Despachador', 'estado' => 'Pendiente'])
        ->assertUnprocessable();
});

// --- Alta manual --------------------------------------------------------------------------------

it('keeps the manual sign-up authorized at once and sending the credentials with the short code', function () {
    Notification::fake();
    $tenant = autorregistroTenant();
    $admin = autorregistroUsuarioPanel($tenant);

    $this->actingAs($admin, 'usuario')
        ->postJson('/api/v1/t/cafe-luna/usuarios', [
            'nombre' => 'Pedro', 'apellido_paterno' => 'Ruiz', 'email' => 'pedro@cafeluna.com', 'rol' => 'Conductor',
        ])
        ->assertCreated()
        ->assertJsonPath('estado', 'Activo')
        ->assertJsonPath('origen', 'Panel');

    Notification::assertSentOnDemandTimes(CredencialesConductor::class, 1);
    Notification::assertSentOnDemandTimes(BienvenidaConductor::class, 0);

    $this->actingAs($admin, 'usuario')->getJson('/api/v1/t/cafe-luna/solicitudes-registro/pendientes')
        ->assertExactJson(['total' => 0]);
});
