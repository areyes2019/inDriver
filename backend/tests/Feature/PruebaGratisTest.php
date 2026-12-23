<?php

use App\Mail\BienvenidaPruebaMail;
use App\Mail\PruebaNuevaMail;
use App\Models\AdminCentral;
use App\Models\LogCentral;
use App\Models\PaqueteViaje;
use App\Models\Tenant;
use App\Models\Tenant\Usuario;
use App\Models\VerificacionPrueba;
use App\Models\WhatsappNumero;
use App\Services\Prueba\OrigenProspecto;
use App\Support\SaldoViajesTenant;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
| spec 051: "Quiero una prueba". Formulario, código por WhatsApp, creación de la flotilla y entrada
| directa al Panel.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Referer', 'http://localhost:5173')
        ->withoutMiddleware(ValidateCsrfToken::class);

    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    Mail::fake();
    config(['prueba.whatsapp_phone_number_id' => 'PNID-CELAYA']);

    // La migración ya lo inserta; por si acaso.
    PaqueteViaje::firstOrCreate(['codigo_paquete' => 'PRUEBA-100'], [
        'nombre' => 'Prueba gratis', 'cantidad_viajes' => 100, 'precio' => 0, 'estado' => 'Inactivo',
    ]);

    // El número de moto-celaya que manda los códigos (D-03).
    $celaya = Tenant::create(['nombre_comercial' => 'Moto Celaya', 'razon_social' => 'Moto Celaya', 'slug' => 'moto-celaya', 'email' => 'celaya@example.com']);
    WhatsappNumero::create(['phone_number_id' => 'PNID-CELAYA', 'id_tenant' => $celaya->id_tenant, 'access_token' => 'token', 'estado' => 'Activo']);

    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

/**
 * @return array<string, mixed>
 */
function pruebaDatos(array $overrides = []): array
{
    return array_merge([
        'nombre' => 'Luis',
        'apellidos' => 'Pérez García',
        'email' => 'Luis@Correo.com',
        'telefono' => '461 123 4567',
        'negocio' => 'Mandados Luis',
        'ciudad' => 'celaya',
        'repartidores_hoy' => '1-5',
        'numero_exclusivo' => 'puedo-conseguirlo',
        'quien_despacha' => 'yo-en-la-calle',
        'password' => 'MiClave123',
        'acepta' => true,
        'utm_source' => 'facebook',
        'utm_campaign' => 'diciembre',
    ], $overrides);
}

/** El último código que salió por WhatsApp. */
function pruebaUltimoCodigo(): string
{
    $codigo = null;

    Http::recorded(function (PeticionHttp $peticion) use (&$codigo) {
        $texto = $peticion->data()['template']['components'][0]['parameters'][0]['text'] ?? null;
        if ($texto !== null) {
            $codigo = $texto;
        }

        return true;
    });

    return (string) $codigo;
}

function pruebaPedirCodigo(array $overrides = []): string
{
    return (string) test()->postJson('/api/v1/prueba/codigo', pruebaDatos($overrides))
        ->assertCreated()
        ->json('id');
}

// --- Código -------------------------------------------------------------------------------------

it('sends the code by WhatsApp with the authentication template from the configured number', function () {
    $id = pruebaPedirCodigo();

    Http::assertSent(fn (PeticionHttp $p) => str_contains($p->url(), 'PNID-CELAYA/messages')
        && $p['to'] === '524611234567'
        && $p['template']['name'] === 'vlyyt_codigo_prueba'
        && $p['template']['components'][1]['sub_type'] === 'url');

    $verificacion = VerificacionPrueba::where('uuid', $id)->sole();

    expect($verificacion->telefono)->toBe('4611234567')
        ->and($verificacion->email)->toBe('luis@correo.com')
        ->and($verificacion->datos['origen'])->toBe('Facebook')
        ->and($verificacion->datos)->not->toHaveKey('password')
        ->and(pruebaUltimoCodigo())->toMatch('/^\d{6}$/');
});

it('rejects an email or phone that already has a fleet, without sending a code', function () {
    $this->postJson('/api/v1/prueba/codigo', pruebaDatos(['email' => 'celaya@example.com']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);

    Tenant::create(['nombre_comercial' => 'Otra', 'razon_social' => 'Otra', 'slug' => 'otra', 'telefono' => '+524611234567']);

    $this->postJson('/api/v1/prueba/codigo', pruebaDatos())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['telefono']);

    Http::assertNothingSent();
});

it('saves nothing when Meta rejects the code', function () {
    // El primer Http::fake del beforeEach ganaría; se empieza con una fábrica limpia.
    Http::swap(new HttpFactory(app('events')));
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'bad']], 400)]);

    $this->postJson('/api/v1/prueba/codigo', pruebaDatos())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['telefono']);

    expect(VerificacionPrueba::count())->toBe(0);
});

it('requires accepting the terms', function () {
    $this->postJson('/api/v1/prueba/codigo', pruebaDatos(['acepta' => false]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['acepta']);
});

it('waits a minute to resend and allows only 3 codes a day per phone', function () {
    $id = pruebaPedirCodigo();

    $this->postJson("/api/v1/prueba/codigo/{$id}/reenviar")->assertStatus(429);

    $this->travel(61)->seconds();
    $this->postJson("/api/v1/prueba/codigo/{$id}/reenviar")->assertOk();

    $this->travel(61)->seconds();
    $this->postJson("/api/v1/prueba/codigo/{$id}/reenviar")->assertOk();

    $this->travel(61)->seconds();
    $this->postJson("/api/v1/prueba/codigo/{$id}/reenviar")->assertStatus(429)->assertJson(['tope' => true]);
    $this->postJson('/api/v1/prueba/codigo', pruebaDatos())->assertStatus(429);
});

it('counts failed attempts, expires codes and reserves the slug and fleet code on success', function () {
    $id = pruebaPedirCodigo();
    $codigo = pruebaUltimoCodigo();
    $malo = $codigo === '000000' ? '111111' : '000000';

    $this->postJson("/api/v1/prueba/codigo/{$id}/confirmar", ['codigo' => $malo])
        ->assertUnprocessable()
        ->assertJsonPath('errors.codigo.0', 'El código no es correcto. Te quedan 4 intentos.');

    $this->postJson("/api/v1/prueba/codigo/{$id}/confirmar", ['codigo' => $codigo])
        ->assertOk()
        ->assertJsonPath('slug', 'mandados-luis')
        ->assertJsonPath('nombre_comercial', 'Mandados Luis')
        ->assertJson(fn ($json) => $json->whereType('codigo_flotilla', 'string')->etc());

    expect(VerificacionPrueba::where('uuid', $id)->sole()->codigo_flotilla_reservado)->toMatch('/^MAN\d{3}$/');
});

it('rejects an expired code', function () {
    $id = pruebaPedirCodigo();
    $codigo = pruebaUltimoCodigo();

    $this->travel(11)->minutes();

    $this->postJson("/api/v1/prueba/codigo/{$id}/confirmar", ['codigo' => $codigo])
        ->assertUnprocessable()
        ->assertJsonPath('errors.codigo.0', 'El código venció. Pide otro.');
});

// --- Creación y entrada -------------------------------------------------------------------------

it('creates the trial fleet with its admin, city and 100 deliveries, notifies and lets the prospect in', function () {
    AdminCentral::create(['nombre' => 'Ana', 'apellido_paterno' => 'P', 'email' => 'ana@vlyyt.mx', 'password' => 'x', 'estado' => 'Activo']);

    $id = pruebaPedirCodigo();
    $espera = $this->postJson("/api/v1/prueba/codigo/{$id}/confirmar", ['codigo' => pruebaUltimoCodigo()])->json();

    $creada = $this->postJson("/api/v1/prueba/{$id}/crear")->assertCreated()->json();

    $tenant = Tenant::where('slug', 'mandados-luis')->sole();

    expect($creada['slug'])->toBe('mandados-luis')
        ->and($tenant->tipo)->toBe('Prueba')
        ->and($tenant->codigo_registro)->toBe($espera['codigo_flotilla'])
        ->and($tenant->origen_registro)->toBe('Facebook')
        ->and($tenant->utm_campaign)->toBe('diciembre')
        ->and($tenant->prueba_quien_despacha)->toBe('yo-en-la-calle')
        ->and(LogCentral::where('accion', 'ALTA_PRUEBA')->count())->toBe(1);

    tenancy()->initialize($tenant);
    $admin = Usuario::where('rol', 'AdminCliente')->sole();
    expect($admin->email)->toBe('luis@correo.com')
        ->and(Hash::check('MiClave123', $admin->password))->toBeTrue()
        ->and($admin->ciudades()->count())->toBe(1)
        ->and(SaldoViajesTenant::actual())->toBe(100);
    tenancy()->end();

    Mail::assertSent(BienvenidaPruebaMail::class, fn ($mail) => $mail->hasTo('luis@correo.com'));
    Mail::assertSent(PruebaNuevaMail::class, fn ($mail) => $mail->hasTo('ana@vlyyt.mx'));

    // RN-13: entrada única.
    $this->postJson('/api/v1/t/mandados-luis/prueba/entrar', ['id' => $id, 'entrada' => 'otra'])->assertForbidden();
    $this->postJson('/api/v1/t/mandados-luis/prueba/entrar', ['id' => $id, 'entrada' => $creada['entrada']])
        ->assertOk()
        ->assertJsonPath('prueba', true)
        ->assertJson(fn ($json) => $json->whereType('soporte.comprar', 'string')->etc());
    $this->postJson('/api/v1/t/mandados-luis/prueba/entrar', ['id' => $id, 'entrada' => $creada['entrada']])->assertForbidden();
});

it('does not create a fleet before the phone is confirmed', function () {
    $id = pruebaPedirCodigo();

    $this->postJson("/api/v1/prueba/{$id}/crear")->assertNotFound();
    expect(Tenant::where('slug', 'mandados-luis')->exists())->toBeFalse();
});

// --- Origen -------------------------------------------------------------------------------------

it('decides where the prospect came from', function () {
    expect(OrigenProspecto::decidir('fb', null))->toBe('Facebook')
        ->and(OrigenProspecto::decidir('volante', null))->toBe('volante')
        ->and(OrigenProspecto::decidir(null, 'https://www.google.com/search?q=x'))->toBe('Google')
        ->and(OrigenProspecto::decidir(null, 'https://l.instagram.com/'))->toBe('Instagram')
        ->and(OrigenProspecto::decidir(null, null))->toBe('Directo');
});
