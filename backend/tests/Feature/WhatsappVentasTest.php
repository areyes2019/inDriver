<?php

use App\Models\Tenant;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappEventoComercial;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\CreacionPedidoService;
use App\Services\Whatsapp\ConversacionWhatsappService;
use App\Services\Whatsapp\VentasWhatsappService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/WhatsappBotAyudantes.php';

uses(RefreshDatabase::class);

// spec tenant/049: el agente de ventas. La IA se simula; aquí se prueba lo que Laravel hace con lo
// que ella diga.

beforeEach(function () {
    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    config([
        'services.google_maps.key' => 'llave-de-maps',
        'services.whatsapp.frases_al_azar' => false,
    ]);

    $tenant = Tenant::create([
        'nombre_comercial' => 'Moto Uno',
        'razon_social' => 'Moto Uno SA de CV',
        'slug' => 'moto-uno',
        'estado' => 'Activo',
    ]);
    tenancy()->initialize($tenant);

    // 10 de banderazo con 5 km incluidos y 5 por km adicional: los 6 km de la prueba cuestan 15.
    ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, '10');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_INCLUIDOS, '5');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_ADICIONAL, '5');
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_VENTAS_WHATSAPP, 'Si');

    $this->conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID1', 'telefono' => '5214613581090']);
    googleResponde(lugaresDeCelaya());
    placesResponde([]);
    enlacesResponden([]);
    fingirGoogle();
    hayMotos(true);
    config(['app.timezone_operacion' => 'America/Mexico_City']);
    $this->travelTo(Carbon::parse('2026-12-15 09:07', 'America/Mexico_City'));
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

/** Un mensaje que no trae datos de un envío. */
function soloDice(array $datos = []): array
{
    return array_merge(['intencion' => 'saludo_o_charla', 'sentido' => 'no_dicho', 'entrega_el_cliente' => 'no_dicho'], $datos);
}

/** Lleva una prueba de "Enviar un paquete" hasta el resumen. */
function pruebaHastaElResumen(WhatsappConversacion $conversacion): void
{
    iaDevuelve(pedidoCompleto(), soloDice(['intencion' => 'otra', 'nombre_cliente' => 'Laura']));
    pulsa($conversacion, VentasWhatsappService::BOTON_PRUEBA);
    pulsa($conversacion, ConversacionWhatsappService::BOTON_ENVIAR);
    clienteEscribe($conversacion, ['texto' => 'Mando un pastel...']);
    clienteEscribe($conversacion, ['texto' => 'Laura']);
}

function eventos(): array
{
    return WhatsappEventoComercial::orderBy('id_evento')->pluck('evento')->all();
}

it('apagado, un prospecto recibe el saludo y el precio de siempre (RN-01)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_VENTAS_WHATSAPP, 'No');
    iaDevuelve(soloDice(), soloDice(['intencion' => 'otra', 'pregunta_frecuente' => 'precio']));

    $saludo = clienteEscribe($this->conversacion, ['texto' => 'Hola']);
    $precio = clienteEscribe($this->conversacion, ['texto' => '¿Cuánto cobran?']);

    expect($saludo->botones)->not->toHaveKey(VentasWhatsappService::BOTON_PRUEBA)
        ->and($precio->texto)->not->toContain('Primeros 5 km')
        ->and(WhatsappEventoComercial::count())->toBe(0)
        ->and($this->conversacion->fresh()->estado_comercial)->toBeNull();
});

it('a un prospecto que saluda le da la bienvenida con los tres botones (RN-06)', function () {
    iaDevuelve(soloDice());

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Hola']);

    expect($respuesta->texto)->toContain('Bienvenido a Moto Uno')
        ->and($respuesta->botones)->toBe([
            VentasWhatsappService::BOTON_COMO_FUNCIONA => '¿Cómo funciona?',
            VentasWhatsappService::BOTON_PRECIOS => 'Conocer precios',
            VentasWhatsappService::BOTON_PRUEBA => 'Envío de prueba',
        ])
        ->and($this->conversacion->fresh()->estado_comercial)->toBe(WhatsappConversacion::ESTADO_NUEVO)
        ->and(eventos())->toBe([WhatsappEventoComercial::PROSPECTO_NUEVO]);
});

it('explica cómo funciona y ofrece la prueba (RN-09)', function () {
    $respuesta = pulsa($this->conversacion, VentasWhatsappService::BOTON_COMO_FUNCIONA);

    expect($respuesta->texto)->toContain('No necesitas descargar ninguna aplicación')
        ->and($respuesta->botones)->toHaveKey(VentasWhatsappService::BOTON_PRUEBA)
        ->and($this->conversacion->fresh()->estado_comercial)->toBe(WhatsappConversacion::ESTADO_INFORMADO);
});

it('muestra las tarifas de la configuración, y cambian sin tocar código (RN-12 y RN-13)', function () {
    $antes = pulsa($this->conversacion, VentasWhatsappService::BOTON_PRECIOS);

    ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, '35');
    $despues = pulsa($this->conversacion, VentasWhatsappService::BOTON_PRECIOS);

    expect($antes->texto)->toContain('Primeros 5 km: $10')->toContain('Cada km adicional: $5')
        ->and($antes->texto)->not->toContain('🌙')
        ->and($antes->botones)->toHaveKey(VentasWhatsappService::BOTON_COTIZAR)
        ->and($despues->texto)->toContain('Primeros 5 km: $35');
});

it('con la tarifa nocturna encendida suma la línea de la noche (RN-14)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_ACTIVA, '1');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_DESDE, '21:00');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_HASTA, '06:00');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_BANDERAZO, '20');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_KM_ADICIONAL, '8');

    $respuesta = pulsa($this->conversacion, VentasWhatsappService::BOTON_PRECIOS);

    expect($respuesta->texto)->toContain('🌙 De 9 pm a 6 am: primeros 5 km $20, cada km adicional $8');
});

it('una prueba completa no crea pedido, cliente ni dirección y termina en "Quiero comenzar" (RN-31 a RN-35)', function () {
    pruebaHastaElResumen($this->conversacion);
    $resumen = $this->conversacion->fresh();

    expect(solicitud()->modo)->toBe(WhatsappSolicitud::SIMULACION)
        ->and(solicitud()->estado)->toBe(WhatsappSolicitud::CONFIRMANDO);

    $respuesta = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_CONFIRMAR);

    expect($respuesta->texto)->toContain('¡Felicidades, Laura!')
        ->and($respuesta->botones)->toHaveKey(VentasWhatsappService::BOTON_COMENZAR)
        ->and(Pedido::count())->toBe(0)
        ->and(Cliente::count())->toBe(0)
        ->and(DB::table('direcciones_clientes')->count())->toBe(0)
        ->and(solicitud()->estado)->toBe(WhatsappSolicitud::CONFIRMADA)
        ->and(solicitud()->id_pedido)->toBeNull()
        // RN-35: no queda nada de quien recibe.
        ->and(solicitud()->destinatario_telefono)->toBeNull()
        ->and(solicitud()->destinatario_nombre)->toBeNull()
        ->and(solicitud()->entrega_direccion)->toBeNull();

    $ficha = $this->conversacion->fresh();
    expect($ficha->estado_comercial)->toBe(WhatsappConversacion::ESTADO_PRUEBA_COMPLETADA)
        ->and($ficha->pruebas_completadas)->toBe(1)
        ->and($ficha->nombre_contacto)->toBe('Laura')
        ->and($ficha->recogida_direccion)->toContain('Hidalgo 10')
        ->and(eventos())->toBe([
            WhatsappEventoComercial::PROSPECTO_NUEVO,
            WhatsappEventoComercial::PRUEBA_INICIADA,
            WhatsappEventoComercial::PRUEBA_COMPLETADA,
        ]);
});

it('el resumen de la prueba dice que es una simulación (RN-30)', function () {
    iaDevuelve(pedidoCompleto(), soloDice(['intencion' => 'otra', 'nombre_cliente' => 'Laura']));
    pulsa($this->conversacion, VentasWhatsappService::BOTON_PRUEBA);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_ENVIAR);
    $nombre = clienteEscribe($this->conversacion, ['texto' => 'Mando un pastel...']);
    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Laura']);

    expect($nombre->texto)->toStartWith('🧪')->toContain('¿Cómo te llamas?');

    expect($resumen->texto)->toContain('🧪 Simulación')
        ->and($resumen->botones)->toHaveKey(ConversacionWhatsappService::BOTON_CONFIRMAR);
});

it('el doble Confirmar de una prueba contesta una sola vez (RN-33)', function () {
    pruebaHastaElResumen($this->conversacion);

    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_CONFIRMAR);
    $segunda = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_CONFIRMAR);

    expect($segunda->texto)->not->toContain('¡Felicidades')
        ->and($this->conversacion->fresh()->pruebas_completadas)->toBe(1)
        ->and(Pedido::count())->toBe(0);
});

it('CreacionPedidoService no crea un pedido desde una hoja de prueba o de cotización (RN-32)', function (string $modo) {
    $hoja = WhatsappSolicitud::create([
        'id_conversacion' => $this->conversacion->id_conversacion,
        'estado' => WhatsappSolicitud::CONFIRMANDO,
        'modo' => $modo,
    ]);

    expect(fn () => app(CreacionPedidoService::class)->crearDesdeWhatsapp($hoja, []))
        ->toThrow(LogicException::class)
        ->and(Pedido::count())->toBe(0);
})->with([WhatsappSolicitud::SIMULACION, WhatsappSolicitud::COTIZACION]);

it('cancelar la prueba escribe el abandono con el paso donde se quedó (RN-30)', function () {
    pulsa($this->conversacion, VentasWhatsappService::BOTON_PRUEBA);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_ENVIAR);
    $paso = solicitud()->paso;

    $respuesta = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_CANCELAR);

    $abandono = WhatsappEventoComercial::where('evento', WhatsappEventoComercial::PRUEBA_ABANDONADA)->sole();
    expect($respuesta->texto)->toContain('cancelamos tu envío de prueba')
        ->and($abandono->paso)->toBe($paso)
        ->and($abandono->sentido)->toBe(WhatsappSolicitud::ENVIAR)
        ->and(solicitud()->estado)->toBe(WhatsappSolicitud::CANCELADA);
});

it('quien regresa días después puede retomar la prueba y a los 8 días se cierra sola (RN-43 y RN-46)', function () {
    pulsa($this->conversacion, VentasWhatsappService::BOTON_PRUEBA);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_ENVIAR);
    $pregunta = WhatsappSolicitud::latest('id_solicitud')->first()->paso;

    $this->travel(3)->days();
    iaDevuelve(soloDice());
    $oferta = clienteEscribe($this->conversacion, ['texto' => 'Hola']);

    expect($oferta->texto)->toContain('La última vez íbamos en tu')
        ->and($oferta->botones)->toHaveKey(VentasWhatsappService::BOTON_RETOMAR_SI);

    $sigue = pulsa($this->conversacion, VentasWhatsappService::BOTON_RETOMAR_SI);
    expect($sigue->texto)->toContain('🧪')
        ->and(solicitud()->paso)->toBe($pregunta)
        ->and(solicitud()->estado)->toBe(WhatsappSolicitud::ABIERTA);

    $this->travel(8)->days();
    $this->artisan('whatsapp:limpiar-ventas')->assertSuccessful();
    tenancy()->initialize(Tenant::where('slug', 'moto-uno')->first());

    expect(solicitud()->estado)->toBe(WhatsappSolicitud::DESCARTADA)
        ->and(WhatsappEventoComercial::where('evento', WhatsappEventoComercial::PRUEBA_ABANDONADA)->count())->toBe(1);
});

it('"Solo información" se despide sin botones (RN-41)', function () {
    pruebaHastaElResumen($this->conversacion);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_CONFIRMAR);

    $respuesta = pulsa($this->conversacion, VentasWhatsappService::BOTON_SOLO_INFO);

    expect($respuesta->texto)->toContain('Muchas gracias por conocer Moto Uno')
        ->and($respuesta->botones)->toBe([]);
});

it('cotiza sin registro: kilómetros, minutos y precio, sin crear cliente ni dirección (RN-18 a RN-21)', function () {
    iaDevuelve(soloDice(['recogida_direccion' => 'Hidalgo 10, Centro']), soloDice(['entrega_direccion' => 'Morelos 20, Alameda']));

    $pide = pulsa($this->conversacion, VentasWhatsappService::BOTON_COTIZAR);
    clienteEscribe($this->conversacion, ['texto' => 'Hidalgo 10, Centro']);
    $cotizacion = clienteEscribe($this->conversacion, ['texto' => 'Morelos 20, Alameda']);

    expect($pide->texto)->toContain('¿Dónde recogemos?')
        ->and($cotizacion->texto)->toContain('COTIZACIÓN')->toContain('6 km')->toContain('$15')
        ->and($cotizacion->botones)->toHaveKey(VentasWhatsappService::BOTON_PEDIR_COTIZADO)
        ->and(solicitud()->modo)->toBe(WhatsappSolicitud::COTIZACION)
        ->and(Cliente::count())->toBe(0)
        ->and($this->conversacion->fresh()->cotizaciones)->toBe(1)
        ->and(eventos())->toContain(WhatsappEventoComercial::COTIZO);
});

it('la cotización ofrece la recogida de la prueba anterior (RN-19)', function () {
    pruebaHastaElResumen($this->conversacion);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_CONFIRMAR);

    $oferta = pulsa($this->conversacion, VentasWhatsappService::BOTON_COTIZAR);
    expect($oferta->texto)->toContain('Hidalgo 10')
        ->and($oferta->botones)->toHaveKey(ConversacionWhatsappService::BOTON_GUARDADA_SI);

    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_GUARDADA_SI);
    iaDevuelve(soloDice(['entrega_direccion' => 'Morelos 20, Alameda']));
    $cotizacion = clienteEscribe($this->conversacion, ['texto' => 'Morelos 20, Alameda']);

    expect($cotizacion->texto)->toContain('COTIZACIÓN')->toContain('$15');
});

it('"Otra dirección" vuelve a cotizar con la misma recogida (RN-22)', function () {
    iaDevuelve(soloDice(['intencion' => 'cotizar', 'recogida_direccion' => 'Hidalgo 10, Centro', 'entrega_direccion' => 'Morelos 20, Alameda']));
    clienteEscribe($this->conversacion, ['texto' => '¿Cuánto de Hidalgo 10 a Morelos 20?']);

    $pregunta = pulsa($this->conversacion, VentasWhatsappService::BOTON_OTRA_DIRECCION);
    googleResponde(lugaresDeCelaya(), 9000);
    iaDevuelve(soloDice(['entrega_direccion' => 'Morelos 20, Alameda']));
    $otra = clienteEscribe($this->conversacion, ['texto' => 'Morelos 20, Alameda']);

    expect($pregunta->texto)->toContain('¿A qué dirección')
        ->and($otra->texto)->toContain('9 km')->toContain('$30')
        ->and($this->conversacion->fresh()->cotizaciones)->toBe(2);
});

it('"Pedir este envío" vuelve real la hoja con sus direcciones (RN-23)', function () {
    iaDevuelve(soloDice(['intencion' => 'cotizar', 'recogida_direccion' => 'Hidalgo 10, Centro', 'entrega_direccion' => 'Morelos 20, Alameda']));
    clienteEscribe($this->conversacion, ['texto' => '¿Cuánto de Hidalgo 10 a Morelos 20?']);

    $respuesta = pulsa($this->conversacion, VentasWhatsappService::BOTON_PEDIR_COTIZADO);

    expect(solicitud()->modo)->toBe(WhatsappSolicitud::REAL)
        ->and(solicitud()->recogida_direccion)->toContain('Hidalgo 10')
        ->and(solicitud()->entrega_direccion)->toContain('Morelos 20')
        ->and($respuesta->botones)->toHaveKey(ConversacionWhatsappService::BOTON_ENVIAR);
});

it('un prospecto que pide un envío directo sigue el flujo de siempre y crea el pedido (RN-07)', function () {
    iaDevuelve(pedidoCompleto(), soloDice(['intencion' => 'otra', 'nombre_cliente' => 'Laura']));

    clienteEscribe($this->conversacion, ['texto' => 'Quiero mandar un pastel...']);
    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Laura']);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_CONFIRMAR);

    expect($resumen->texto)->not->toContain('Bienvenido')->not->toContain('Simulación')
        ->and(solicitud()->modo)->toBe(WhatsappSolicitud::REAL)
        ->and(Pedido::count())->toBe(1)
        ->and(eventos())->toContain(WhatsappEventoComercial::PRIMER_ENVIO_REAL);
});

it('a un cliente registrado no le ofrece la bienvenida comercial (RN-08)', function () {
    $cliente = Cliente::create(['nombre' => 'Laura', 'telefono' => '4613581090', 'estado' => 'Activo']);
    $this->conversacion->update(['id_cliente' => $cliente->id_cliente]);
    iaDevuelve(soloDice());

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Hola']);

    expect($respuesta->botones)->not->toHaveKey(VentasWhatsappService::BOTON_PRUEBA)
        ->and($this->conversacion->fresh()->estado_comercial)->toBeNull();
});

it('a media prueba contesta el precio y sigue; si pide un envío real, la prueba se cierra (RN-42 y RN-45)', function () {
    pulsa($this->conversacion, VentasWhatsappService::BOTON_PRUEBA);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_ENVIAR);

    iaDevuelve(soloDice(['intencion' => 'otra', 'pregunta_frecuente' => 'precio']), soloDice(['intencion' => 'envio_real']));
    $precio = clienteEscribe($this->conversacion, ['texto' => '¿Y cuánto cobran?']);

    expect($precio->texto)->toContain('Primeros 5 km')
        ->and(solicitud()->modo)->toBe(WhatsappSolicitud::SIMULACION)
        ->and(solicitud()->estado)->toBe(WhatsappSolicitud::ABIERTA);

    clienteEscribe($this->conversacion, ['texto' => 'Mejor ya quiero uno de verdad']);

    expect(WhatsappSolicitud::where('modo', WhatsappSolicitud::SIMULACION)->value('estado'))->toBe(WhatsappSolicitud::DESCARTADA)
        ->and(eventos())->toContain(WhatsappEventoComercial::PRUEBA_ABANDONADA);
});

it('"Sí, regístrame" crea el cliente con su negocio y su dirección (RN-36 a RN-38)', function () {
    // Una prueba de comida, donde el bot pregunta el negocio; en otro sentido llega si lo dice (v1.2).
    ConfiguracionTenant::establecer(ConfiguracionTenant::ENVIO_COMIDA_WHATSAPP, 'Si');
    iaDevuelve([
        'sentido' => 'comida',
        'nombre_negocio' => 'Pastelería Lu',
        'nombre_cliente' => 'Laura',
        'recogida_direccion' => 'Hidalgo 10, Centro',
        'entrega_direccion' => 'Morelos 20, Alameda',
        'destinatario_nombre' => 'Juan',
        'destinatario_telefono' => '461 123 4567',
        'comida_pagada' => 'si',
        'quien_paga_envio' => 'remitente',
        'minutos_preparacion' => 0,
        'entrega_el_cliente' => 'no_dicho',
    ]);
    pulsa($this->conversacion, VentasWhatsappService::BOTON_PRUEBA);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_COMIDA);
    clienteEscribe($this->conversacion, ['texto' => 'Soy Laura de Pastelería Lu...']);
    $resumen = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_INDICACIONES_NO);
    $felicidades = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_CONFIRMAR);

    expect($resumen->texto)->toContain('🧪 Simulación')
        ->and($felicidades->texto)->toContain('No necesitas repartidores propios')
        ->and(Pedido::count())->toBe(0)
        ->and(Cliente::count())->toBe(0);

    $registro = pulsa($this->conversacion, VentasWhatsappService::BOTON_COMENZAR);
    expect($registro->texto)->toContain('Laura')
        ->and($registro->botones)->toHaveKey(VentasWhatsappService::BOTON_REGISTRO_SI);

    $listo = pulsa($this->conversacion, VentasWhatsappService::BOTON_REGISTRO_SI);

    $cliente = Cliente::sole();
    expect($listo->texto)->toContain('ya quedaste registrado')
        ->and($cliente->nombre)->toBe('Laura')
        ->and($cliente->nombre_negocio)->toBe('Pastelería Lu')
        ->and($cliente->direcciones()->sole()->calle)->toContain('Hidalgo 10')
        ->and(eventos())->toContain(WhatsappEventoComercial::REGISTRO_TRAS_PRUEBA);
});

it('varios datos en un mensaje dentro de la prueba se anotan juntos, el nombre también (v1.2, RN-29 bis)', function () {
    iaDevuelve(array_merge(pedidoCompleto(), ['nombre_cliente' => 'Laura']));
    pulsa($this->conversacion, VentasWhatsappService::BOTON_PRUEBA);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_ENVIAR);

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Soy Laura, mando un pastel...']);

    expect($resumen->texto)->not->toContain('¿Cómo te llamas?')
        ->toContain('🧪 Simulación')
        ->and($resumen->botones)->toHaveKey(ConversacionWhatsappService::BOTON_CONFIRMAR)
        ->and(solicitud()->nombre_contacto)->toBe('Laura')
        ->and(Cliente::count())->toBe(0);
});

it('un vendedor da su nombre y su negocio al pedir la prueba y llegan al registro sin preguntarlos (v1.2, RN-29 bis)', function () {
    iaDevuelve(
        soloDice(['intencion' => 'iniciar_prueba', 'nombre_cliente' => 'Lupita', 'nombre_negocio' => 'Boutique Lu', 'tipo_cliente' => 'vendedor']),
        pedidoCompleto(),
    );

    clienteEscribe($this->conversacion, ['texto' => 'Soy Lupita, vendo ropa por Face, Boutique Lu. Quiero probar']);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_ENVIAR);
    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Mando una blusa...']);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_CONFIRMAR);
    $registro = pulsa($this->conversacion, VentasWhatsappService::BOTON_COMENZAR);

    expect($resumen->texto)->not->toContain('¿Cómo te llamas?')
        ->and($registro->texto)->toContain('Lupita')->toContain('🏪 Boutique Lu');

    pulsa($this->conversacion, VentasWhatsappService::BOTON_REGISTRO_SI);

    $cliente = Cliente::sole();
    expect($cliente->nombre)->toBe('Lupita')
        ->and($cliente->nombre_negocio)->toBe('Boutique Lu');
});

it('en un envío real, un nombre que el bot no preguntó no registra al cliente (v1.2, RN-29 bis)', function () {
    iaDevuelve(array_merge(pedidoCompleto(), ['nombre_cliente' => 'Laura']));

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Soy Laura, quiero mandar un pastel...']);

    expect(solicitud()->modo)->toBe(WhatsappSolicitud::REAL)
        ->and($respuesta->texto)->toContain('¿Cómo te llamas?')
        ->and(Cliente::count())->toBe(0);
});

it('"Corregir" cambia el dato y vuelve a mostrar el registro (RN-37)', function () {
    $this->conversacion->update(['nombre_contacto' => 'Lau']);
    pulsa($this->conversacion, VentasWhatsappService::BOTON_COMENZAR);
    pulsa($this->conversacion, VentasWhatsappService::BOTON_REGISTRO_CORREGIR);

    iaDevuelve(soloDice(['intencion' => 'otra', 'nombre_cliente' => 'Laura Pérez']));
    $otra = clienteEscribe($this->conversacion, ['texto' => 'Mi nombre es Laura Pérez']);

    expect($otra->texto)->toContain('Laura Pérez')
        ->and($otra->botones)->toHaveKey(VentasWhatsappService::BOTON_REGISTRO_SI)
        ->and(Cliente::count())->toBe(0);
});

it('elige los beneficios según el tipo de cliente (RN-54 y RN-55)', function (string $tipo, string $frase) {
    iaDevuelve(pedidoCompleto(['tipo_cliente' => $tipo]), soloDice(['intencion' => 'otra', 'nombre_cliente' => 'Laura']));
    pulsa($this->conversacion, VentasWhatsappService::BOTON_PRUEBA);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_ENVIAR);
    clienteEscribe($this->conversacion, ['texto' => 'Mando un pastel...']);
    clienteEscribe($this->conversacion, ['texto' => 'Laura']);

    $respuesta = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_CONFIRMAR);

    expect($this->conversacion->fresh()->tipo_cliente)->toBe($tipo)
        ->and($respuesta->texto)->toContain($frase);
})->with([
    ['restaurante', 'No necesitas repartidores propios'],
    ['vendedor', 'Ideal para tus ventas por redes'],
    ['particular', 'Envías y recibes paquetes y documentos'],
]);

it('vacía la ficha de un prospecto sin mensajes en 12 meses; la de un cliente no (RN-52)', function () {
    $cliente = Cliente::create(['nombre' => 'Ana', 'telefono' => '4610000000', 'estado' => 'Activo']);
    $prospecto = $this->conversacion;
    $prospecto->update(['estado_comercial' => 'informado', 'nombre_contacto' => 'Laura', 'cotizaciones' => 2, 'ultimo_mensaje_en' => now()->subMonths(13)]);
    $deCliente = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID2', 'telefono' => '5214610000000', 'id_cliente' => $cliente->id_cliente, 'nombre_negocio' => 'Tienda Ana', 'ultimo_mensaje_en' => now()->subMonths(13)]);

    $this->artisan('whatsapp:limpiar-ventas')->assertSuccessful();
    tenancy()->initialize(Tenant::where('slug', 'moto-uno')->first());

    expect($prospecto->fresh()->estado_comercial)->toBeNull()
        ->and($prospecto->fresh()->nombre_contacto)->toBeNull()
        ->and($prospecto->fresh()->cotizaciones)->toBe(0)
        ->and($deCliente->fresh()->nombre_negocio)->toBe('Tienda Ana');
});

it('la ficha y los eventos de una flotilla no se ven desde otra (RN-53)', function () {
    iaDevuelve(soloDice());
    clienteEscribe($this->conversacion, ['texto' => 'Hola']);

    $otra = Tenant::create(['nombre_comercial' => 'Moto Dos', 'razon_social' => 'Moto Dos SA', 'slug' => 'moto-dos', 'estado' => 'Activo']);
    tenancy()->initialize($otra);

    expect(WhatsappEventoComercial::count())->toBe(0)
        ->and(WhatsappConversacion::count())->toBe(0);
});
