<?php

use App\Models\Tenant;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\EjecucionHerramienta;
use App\Services\Agente\PoliticaAutonomia;
use App\Services\Agente\RegistroHerramientas;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

// Ayudantes de las pruebas del agente de logística (spec tenant/050, §5.3). Google se simula con los
// ayudantes del bot (`fingirGoogle`); Claude, con respuestas guionadas (T-13).

require_once __DIR__.'/WhatsappBotAyudantes.php';

function iniciarFlotillaDelAgente(): Tenant
{
    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    config(['services.google_maps.key' => 'llave-de-maps', 'services.whatsapp.frases_al_azar' => false]);

    $tenant = Tenant::create([
        'nombre_comercial' => 'Moto Uno',
        'razon_social' => 'Moto Uno SA de CV',
        'slug' => 'moto-uno',
        'estado' => 'Activo',
    ]);
    tenancy()->initialize($tenant);

    ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, '10');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_INCLUIDOS, '5');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_ADICIONAL, '5');

    googleResponde(lugaresDeCelaya());
    placesResponde([]);
    enlacesResponden([]);
    fingirGoogle();
    hayMotos(true);

    return $tenant;
}

function cerrarFlotillaDelAgente(): void
{
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
}

function clienteDelAgente(string $telefono = '4613581090', string $nombre = 'Ana'): Cliente
{
    return Cliente::create(['nombre' => $nombre, 'telefono' => $telefono, 'estado' => 'Activo']);
}

/** @param  array<string, mixed>  $cambios */
function envioDelAgente(Cliente $cliente, string $folio, array $cambios = []): Pedido
{
    return Pedido::create(array_merge([
        'numero_pedido' => $folio, 'estado' => 'PUBLICADO', 'origen' => 'WHATSAPP', 'id_cliente' => $cliente->id_cliente,
        'nombre_solicitante' => 'María', 'telefono_solicitante' => '4611234567',
        'direccion_recogida' => 'Hidalgo 10, Centro', 'latitud_recogida' => 20.52, 'longitud_recogida' => -100.81,
        'direccion_entrega' => 'Morelos 20, Alameda', 'latitud_entrega' => 20.53, 'longitud_entrega' => -100.82,
        'fecha_servicio' => now()->toDateString(), 'lo_antes_posible' => true,
        'modalidad_pago' => 'REMITENTE_PAGA_ENVIO', 'importe_envio' => 15, 'importe_cobro' => 0, 'distancia_ruta_km' => 6,
    ], $cambios));
}

/** Ejecuta una herramienta como lo haría el ciclo; por omisión, con la política de la etapa 01. */
function usarHerramienta(string $nombre, array $entrada = [], ?ContextoAgente $contexto = null, ?PoliticaAutonomia $politica = null): EjecucionHerramienta
{
    static $llamada = 0;
    $llamada++;

    return app(RegistroHerramientas::class)->ejecutar(
        "toolu_{$llamada}",
        $nombre,
        $entrada,
        $contexto ?? ContextoAgente::paraTelefono('4613581090'),
        $politica ?? PoliticaAutonomia::soloConsulta(),
    );
}
