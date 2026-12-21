<?php

use App\Models\Tenant;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoOferta;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\ModificacionRuta\ModificacionRutaService;
use App\Services\OfertaPedidoService;
use App\Services\PedidoEstadoService;
use App\Services\Whatsapp\ConversacionWhatsappService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/WhatsappBotAyudantes.php';

uses(RefreshDatabase::class);

// spec tenant/048: un restaurante pide por WhatsApp un repartidor para llevarle la comida a su
// cliente. La IA se simula; aquí se prueba lo que Laravel hace con lo que ella diga.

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
    ConfiguracionTenant::establecer(ConfiguracionTenant::ENVIO_COMIDA_WHATSAPP, 'Si');

    $this->conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID1', 'telefono' => '5214613581090']);
    googleResponde(lugaresDeCelaya());
    placesResponde([]);
    enlacesResponden([]);
    fingirGoogle();
    hayMotos(true);
    alasNueveEnCelaya();
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

/** Lunes 15 de diciembre de 2026, 9:07 en Celaya. */
function alasNueveEnCelaya(string $hora = '09:07'): void
{
    config(['app.timezone_operacion' => 'America/Mexico_City']);
    test()->travelTo(Carbon::parse("2026-12-15 {$hora}", 'America/Mexico_City'));
}

/** Todo el pedido de comida en un mensaje: $250 por cobrar, el envío lo paga el restaurante, ya está listo. */
function pedidoDeComida(array $cambios = []): array
{
    return array_merge([
        'sentido' => 'comida',
        'nombre_negocio' => 'Pizza Dely',
        'nombre_cliente' => 'Ariana',
        'recogida_direccion' => 'Hidalgo 10, Centro',
        'entrega_direccion' => 'Morelos 20, Alameda',
        'destinatario_nombre' => 'Juan',
        'destinatario_telefono' => '461 123 4567',
        'comida_pagada' => 'no',
        'importe_producto' => 250,
        'quien_paga_envio' => 'remitente',
        'minutos_preparacion' => 0,
        'entrega_indicaciones' => 'Tocar el timbre del 2',
        'entrega_el_cliente' => 'no_dicho',
    ], $cambios);
}

/** RN-30 y RN-44: un repartidor activo con la app de esta versión. */
function repartidorConApp(int $version, string $correo = 'beto@motouno.com'): Conductor
{
    $usuario = Usuario::create([
        'nombre' => 'Beto', 'apellido_paterno' => 'Ruiz', 'email' => $correo,
        'password' => bcrypt('Password123!'), 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);
    $conductor = Conductor::create([
        'id_usuario' => $usuario->id_usuario, 'numero_licencia' => 'LIC-'.$version.'-'.$correo, 'estado' => 'ACTIVO', 'disponibilidad' => 'DISPONIBLE',
    ]);
    $conductor->forceFill(['version_app' => $version])->save();

    return $conductor;
}

function pedidoCreado(): Pedido
{
    return Pedido::withoutGlobalScopes()->sole();
}

it('con el envío de comida apagado el menú sigue con dos botones y un restaurante va como Enviar (RN-01 y RN-03)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::ENVIO_COMIDA_WHATSAPP, 'No');
    iaDevuelve(['intencion' => 'otra', 'sentido' => 'no_dicho'], ['sentido' => 'comida', 'descripcion_paquete' => 'Una pizza']);

    $menu = clienteEscribe($this->conversacion, ['texto' => 'Hola']);
    clienteEscribe($this->conversacion, ['texto' => 'Soy de un restaurante, mando una pizza']);

    expect($menu->botones)->toBe([
        ConversacionWhatsappService::BOTON_ENVIAR => '📦 Enviar algo',
        ConversacionWhatsappService::BOTON_RECIBIR => '🛵 Recibir algo',
    ])->and(solicitud()->sentido)->toBe(WhatsappSolicitud::ENVIAR);
});

it('encendido, el menú trae el tercer botón y al tocarlo pregunta el negocio (RN-01 y RN-03)', function () {
    iaDevuelve(['intencion' => 'otra', 'sentido' => 'no_dicho']);

    $menu = clienteEscribe($this->conversacion, ['texto' => 'Hola']);
    $negocio = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_COMIDA);

    expect($menu->botones)->toHaveKey(ConversacionWhatsappService::BOTON_COMIDA)
        ->and($menu->botones[ConversacionWhatsappService::BOTON_COMIDA])->toBe('🍔 Enviar comida')
        ->and(mb_strlen($menu->botones[ConversacionWhatsappService::BOTON_COMIDA]))->toBeLessThanOrEqual(20)
        ->and($negocio->texto)->toBe('¡Perfecto! 🍔🛵 ¿Cuál es el nombre de tu restaurante o negocio?')
        ->and(solicitud()->sentido)->toBe(WhatsappSolicitud::COMIDA)
        ->and(solicitud()->paso)->toBe('comida_negocio');
});

it('separa la persona del negocio y la saluda por su nombre (RN-06)', function () {
    iaDevuelve(['sentido' => 'comida', 'nombre_cliente' => 'Ariana', 'nombre_negocio' => 'Pizza Dely', 'entrega_el_cliente' => 'no_dicho']);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_COMIDA);

    $recogida = clienteEscribe($this->conversacion, ['texto' => 'Ariana de Pizza Dely']);

    expect($recogida->texto)->toContain('¡Mucho gusto, Ariana! 😊 ¿En qué dirección se encuentra Pizza Dely?')
        ->and(Cliente::sole()->nombre)->toBe('Ariana')
        ->and(solicitud()->nombre_negocio)->toBe('Pizza Dely');
});

it('con solo el negocio no pide la persona y registra al cliente con el negocio (RN-06)', function () {
    // La IA no separó nada: la respuesta corta a "¿cómo se llama tu negocio?" es el negocio.
    iaDevuelve(['sentido' => 'no_dicho', 'intencion' => 'otra', 'entrega_el_cliente' => 'no_dicho']);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_COMIDA);

    $recogida = clienteEscribe($this->conversacion, ['texto' => 'Tacos El Güero']);

    expect($recogida->texto)->toContain('¡Mucho gusto! 😊 ¿En qué dirección se encuentra Tacos El Güero?')
        ->and(Cliente::sole()->nombre)->toBe('Tacos El Güero');
});

it('al restaurante que vuelve no le pregunta el negocio y le ofrece su dirección (RN-07 y RN-08)', function () {
    $cliente = Cliente::create(['nombre' => 'Ariana', 'nombre_negocio' => 'Pizza Dely', 'telefono' => '4613581090', 'estado' => 'Activo']);
    $cliente->direcciones()->create(['alias' => 'Pizza Dely', 'calle' => 'Hidalgo 10, Centro', 'latitud' => 20.52, 'longitud' => -100.81]);
    iaDevuelve(['intencion' => 'otra', 'sentido' => 'no_dicho']);

    $oferta = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_COMIDA);
    $entrega = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_GUARDADA_SI);

    expect($oferta->texto)->toBe('¿Lo recogemos en Pizza Dely, Hidalgo 10, Centro?')
        ->and($oferta->botones)->toBe([
            ConversacionWhatsappService::BOTON_GUARDADA_SI => 'Sí, ahí',
            ConversacionWhatsappService::BOTON_GUARDADA_NO => 'Otra dirección',
        ])
        ->and($entrega->texto)->toContain('¿En qué dirección vamos a entregar el pedido?')
        ->and(solicitud()->recogida_direccion)->toBe('Hidalgo 10, Centro');
});

it('anota todo lo de un mensaje y llega directo al resumen (§6 y RN-31)', function () {
    repartidorConApp(15);
    iaDevuelve(pedidoDeComida());

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Soy Ariana de Pizza Dely, todo el pedido']);

    expect($resumen->texto)->toContain('🍕 Pedido de comida · Pizza Dely')
        ->toContain('⏱️ Listo ya')
        ->toContain('📦 Recoger en: Hidalgo 10, Centro')
        ->toContain('📍 Entregar en: Morelos 20, Alameda')
        ->toContain('📝 Al entregar: Tocar el timbre del 2')
        ->toContain('👤 Recibe: Juan, 4611234567')
        ->toContain('💵 Comida: por cobrar $250.00')
        ->toContain('🛵 Envío: $15.00 (6 km), lo paga Pizza Dely')
        ->toContain('💰 Juan paga al recibir: $250.00')
        ->toContain('¿Confirmamos tu envío?')
        ->and($resumen->botones)->toBe([
            ConversacionWhatsappService::BOTON_CONFIRMAR => 'Confirmar envío',
            ConversacionWhatsappService::BOTON_CORREGIR => 'Modificar datos',
            ConversacionWhatsappService::BOTON_CANCELAR => 'Cancelar',
        ]);
});

it('si da solo el nombre de quien recibe pregunta solo el teléfono, y al revés (RN-11)', function () {
    iaDevuelve(
        pedidoDeComida(['destinatario_telefono' => '', 'comida_pagada' => 'no_dicho', 'importe_producto' => 0]),
        pedidoDeComida(['destinatario_nombre' => '', 'comida_pagada' => 'no_dicho', 'importe_producto' => 0]),
    );

    $soloNombre = clienteEscribe($this->conversacion, ['texto' => 'Para Juan']);
    solicitud()->update(['destinatario_nombre' => null, 'destinatario_telefono' => '4611234567']);
    $soloTelefono = clienteEscribe($this->conversacion, ['texto' => '461 123 4567']);

    expect($soloNombre->texto)->toContain('¿Cuál es el teléfono de Juan, a 10 dígitos?')
        ->and($soloTelefono->texto)->toContain('¿Cómo se llama el cliente que recibirá el pedido?');
});

it('entiende el importe escrito de varias formas y no acepta un importe sin número (RN-13)', function (string $escrito, ?float $importe) {
    iaDevuelve(pedidoDeComida(['comida_pagada' => 'no', 'importe_producto' => 0]), ['intencion' => 'otra', 'sentido' => 'no_dicho', 'entrega_el_cliente' => 'no_dicho']);
    $pregunta = clienteEscribe($this->conversacion, ['texto' => 'Hay que cobrarle']);

    $siguiente = clienteEscribe($this->conversacion, ['texto' => $escrito]);

    expect($pregunta->texto)->toContain('¿Cuál es el importe total de la comida')
        ->and(solicitud()->importe_producto)->toBe($importe);

    if ($importe === null) {
        expect(solicitud()->paso)->toBe('importe_producto');
    } else {
        expect($siguiente->texto)->not->toContain('¿Cuál es el importe total de la comida');
    }
})->with([
    ['250', 250.0],
    ['$250', 250.0],
    ['250 pesos', 250.0],
    ['$250.00', 250.0],
    ['no sé', null],
    ['0', null],
]);

it('crea el pedido con el dinero de cada combinación (§7)', function (string $pagada, string $paga, string $modalidad, float $cobro, string $total, ?string $dinero) {
    repartidorConApp(15);
    iaDevuelve(pedidoDeComida(['comida_pagada' => $pagada, 'importe_producto' => $pagada === 'no' ? 250 : 0, 'quien_paga_envio' => $paga]));

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    pulsa($this->conversacion, 'confirmar');
    $pedido = pedidoCreado();

    expect($pedido->modalidad_pago)->toBe($modalidad)
        ->and((float) $pedido->importe_cobro)->toBe($cobro)
        ->and((float) $pedido->importe_envio)->toBe(15.0)
        ->and($resumen->texto)->toContain($total);

    if ($dinero !== null) {
        expect($resumen->texto)->toContain($dinero);
    } else {
        expect($resumen->texto)->not->toContain('Al recoger');
    }
})->with([
    'comida pagada, paga el restaurante' => ['si', 'remitente', Pedido::REMITENTE_PAGA_ENVIO, 0.0, '💰 Juan no paga nada al recibir', null],
    'comida pagada, paga el cliente' => ['si', 'destinatario', Pedido::RECEPTOR_PAGA_ENVIO, 0.0, '💰 Juan paga al recibir: $15.00', null],
    'por cobrar, paga el restaurante' => ['no', 'remitente', Pedido::REMITENTE_PAGA_ENVIO_PRODUCTOS, 250.0, '💰 Juan paga al recibir: $250.00',
        'Al recoger, el repartidor te entrega $235.00 ($250.00 de la comida menos $15.00 del envío).'."\n".'Si Juan no paga, te regresa la comida y tú le pagas $254.50, con $4.50 por el regreso.'],
    'por cobrar, paga el cliente' => ['no', 'destinatario', Pedido::RECEPTOR_PAGA_ENVIO_PRODUCTOS, 250.0, '💰 Juan paga al recibir: $265.00',
        'Al recoger, el repartidor te adelanta $250.00 por la comida. Si Juan no paga, te regresa la comida y tú le devuelves $269.50: el adelanto, el envío y $4.50 por el regreso.'],
]);

it('si la comida vale menos que el envío el restaurante paga la diferencia al recoger (RN-25)', function () {
    repartidorConApp(15);
    iaDevuelve(pedidoDeComida(['importe_producto' => 10]));

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    expect($resumen->texto)->toContain('Al recoger, tú le pagas $5.00 al repartidor (el envío menos la comida).')
        ->toContain('💰 Juan paga al recibir: $10.00');
});

it('sin ningún repartidor con la app nueva, la combinación 3 pasa a una persona y el bot se calla (RN-30, v1.1)', function () {
    repartidorConApp(14);
    iaDevuelve(pedidoDeComida());

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    $conversacion = $this->conversacion->fresh();
    expect($respuesta->texto)->toStartWith('Para cobrar la comida cuando tú pagas el envío, te comunico con alguien de la flotilla.')
        ->and($respuesta->botones)->toBe([])
        ->and($conversacion->pide_persona_en)->not->toBeNull()
        ->and($conversacion->botPausado())->toBeTrue()
        ->and(solicitud()->estado)->toBe(WhatsappSolicitud::ABIERTA)
        ->and(solicitud()->quien_paga)->toBeNull()
        ->and((float) solicitud()->importe_producto)->toBe(250.0)
        ->and(Pedido::count())->toBe(0);
});

it('en modo automático, la combinación 3 sin app nueva deja el teléfono y no calla al bot (RN-30, v1.1)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::MODO_AUTOMATICO, 'Si');
    repartidorConApp(14);
    iaDevuelve(pedidoDeComida());

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    $conversacion = $this->conversacion->fresh();
    expect($respuesta->texto)->toContain('no hay una persona disponible')
        ->and($conversacion->pide_persona_en)->not->toBeNull()
        ->and($conversacion->botPausado())->toBeFalse()
        ->and(Pedido::count())->toBe(0);
});

it('lista ya o en 15 minutos se publica al confirmar y dice que ya busca moto (RN-20 y RN-38)', function (string $boton) {
    iaDevuelve(pedidoDeComida(['comida_pagada' => 'si', 'importe_producto' => 0, 'quien_paga_envio' => 'destinatario', 'minutos_preparacion' => -1]));

    $preparacion = clienteEscribe($this->conversacion, ['texto' => 'Todo menos el tiempo']);
    pulsa($this->conversacion, $boton);
    $confirmado = pulsa($this->conversacion, 'confirmar');
    $pedido = pedidoCreado();

    expect($preparacion->botones)->toBe([
        ConversacionWhatsappService::BOTON_LISTO_YA => 'Ya está listo',
        ConversacionWhatsappService::BOTON_LISTO_15 => 'En 15 minutos',
        ConversacionWhatsappService::BOTON_LISTO_OTRO => 'Otro tiempo',
    ])
        ->and((bool) $pedido->lo_antes_posible)->toBeTrue()
        ->and($pedido->estado)->toBe('PUBLICADO')
        ->and($confirmado->texto)->toStartWith("✅ ¡Envío confirmado, Ariana! Tu folio es {$pedido->numero_pedido}.")
        ->toContain('Gracias por confiar en Moto Uno. Ya estamos buscando una moto 🛵')
        ->toContain('te mando el enlace para seguirlo en tiempo real')
        ->toContain('🍕 Pedido de comida · Pizza Dely')
        ->not->toContain('¿Confirmamos tu envío?');
})->with([ConversacionWhatsappService::BOTON_LISTO_YA, ConversacionWhatsappService::BOTON_LISTO_15]);

it('con 40 minutos agenda a la hora lista redondeada hacia atrás y no promete moto todavía (RN-20 y RN-38)', function () {
    iaDevuelve(pedidoDeComida(['comida_pagada' => 'si', 'importe_producto' => 0, 'quien_paga_envio' => 'destinatario', 'minutos_preparacion' => 40]));

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Está en 40 minutos']);
    $confirmado = pulsa($this->conversacion, 'confirmar');
    $pedido = pedidoCreado();

    expect($resumen->texto)->toContain('⏱️ Listo a las 09:47 · buscamos la moto a las 09:30')
        ->and((bool) $pedido->lo_antes_posible)->toBeFalse()
        ->and($pedido->fecha_servicio->toDateString())->toBe('2026-12-15')
        ->and(substr((string) $pedido->hora_desde, 0, 5))->toBe('09:45')
        ->and($pedido->estado)->toBe('PENDIENTE')
        ->and($pedido->referencias_recogida)->toBe('🍕 Listo a las 09:47')
        ->and($confirmado->texto)->toContain('Buscamos la moto a las 09:30, unos minutos antes de que esté lista.')
        ->not->toContain('Ya estamos buscando');
});

it('con 20 minutos la hora redondeada queda muy cerca y se publica al confirmar (RN-20)', function () {
    iaDevuelve(pedidoDeComida(['comida_pagada' => 'si', 'importe_producto' => 0, 'quien_paga_envio' => 'destinatario', 'minutos_preparacion' => 20]));

    $resumen = clienteEscribe($this->conversacion, ['texto' => 'En 20']);
    pulsa($this->conversacion, 'confirmar');

    expect($resumen->texto)->toContain('⏱️ Listo a las 09:27')
        ->not->toContain('buscamos la moto a las')
        ->and((bool) pedidoCreado()->lo_antes_posible)->toBeTrue();
});

it('entiende "Otro tiempo" con minutos escritos, una hora exacta y el tope de 3 horas (RN-16 a RN-18)', function () {
    iaDevuelve(
        pedidoDeComida(['comida_pagada' => 'si', 'importe_producto' => 0, 'quien_paga_envio' => 'destinatario', 'minutos_preparacion' => -1]),
        ['intencion' => 'otra', 'sentido' => 'no_dicho', 'entrega_el_cliente' => 'no_dicho'],
        ['sentido' => 'no_dicho', 'minutos_preparacion' => 240, 'entrega_el_cliente' => 'no_dicho'],
        ['sentido' => 'no_dicho', 'hora_lista' => '14:00', 'entrega_el_cliente' => 'no_dicho'],
    );
    clienteEscribe($this->conversacion, ['texto' => 'Todo menos el tiempo']);

    $otro = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_LISTO_OTRO);
    clienteEscribe($this->conversacion, ['texto' => '25 min']);
    $minutos = solicitud()->minutos_preparacion;
    solicitud()->update(['minutos_preparacion' => null, 'lista_en' => null, 'estado' => WhatsappSolicitud::ABIERTA, 'paso' => 'comida_preparacion']);
    $tope = clienteEscribe($this->conversacion, ['texto' => 'Como en 4 horas']);
    clienteEscribe($this->conversacion, ['texto' => 'A las 2']);

    expect($otro->texto)->toBe('¿En cuántos minutos estará listo tu pedido? ⏱️')
        ->and($minutos)->toBe(25)
        ->and($tope->texto)->toContain('Para más de 3 horas, dime a qué hora quieres que lo recojamos.')
        ->and(solicitud()->hora_desde)->toBe('14:00');
});

it('si la comida estaría lista cuando ya no hay servicio, lo explica (RN-19)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::HORARIO_ATENCION, json_encode(array_fill_keys(range(1, 7), ['08:00', '10:00'])));
    iaDevuelve(pedidoDeComida(['comida_pagada' => 'si', 'importe_producto' => 0, 'quien_paga_envio' => 'destinatario', 'minutos_preparacion' => 90]));

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'En hora y media']);

    expect($respuesta->texto)->toContain('A esa hora no estamos dando servicio')
        ->and(solicitud()->lista_en)->toBeNull();
});

it('al modificar la dirección vuelve a cotizar y al cambiar el importe rehace el total, sin perder lo demás (RN-34)', function () {
    repartidorConApp(15);
    iaDevuelve(
        pedidoDeComida(['quien_paga_envio' => 'destinatario']),
        ['sentido' => 'no_dicho', 'entrega_direccion' => 'Juárez 5, Centro', 'entrega_el_cliente' => 'no_dicho'],
        ['sentido' => 'no_dicho', 'importe_producto' => 300, 'entrega_el_cliente' => 'no_dicho'],
    );
    googleResponde([...lugaresDeCelaya(), 'Juárez 5, Centro' => [20.54, -100.83]]);

    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    $pregunta = pulsa($this->conversacion, 'corregir');
    googleResponde([...lugaresDeCelaya(), 'Juárez 5, Centro' => [20.54, -100.83]], 8000);
    $nuevaDireccion = clienteEscribe($this->conversacion, ['texto' => 'Mejor a Juárez 5']);
    pulsa($this->conversacion, 'corregir');
    $nuevoImporte = clienteEscribe($this->conversacion, ['texto' => 'Son 300']);

    expect($pregunta->texto)->toBe('¿Qué dato deseas modificar?')
        ->and($nuevaDireccion->texto)->toContain('📍 Entregar en: Juárez 5, Centro')
        ->toContain('🛵 Envío: $25.00 (8 km)')
        ->toContain('💰 Juan paga al recibir: $275.00')
        ->and($nuevoImporte->texto)->toContain('💰 Juan paga al recibir: $325.00')
        ->toContain('👤 Recibe: Juan, 4611234567');
});

it('cancelar antes de confirmar descarta la hoja y vuelve al menú de tres botones (RN-40)', function () {
    repartidorConApp(15);
    iaDevuelve(pedidoDeComida());
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    $respuesta = pulsa($this->conversacion, 'cancelar');

    expect($respuesta->texto)->toContain('¿Qué necesitas hoy?')
        ->and($respuesta->botones)->toHaveKey(ConversacionWhatsappService::BOTON_COMIDA)
        ->and(WhatsappSolicitud::sole()->estado)->toBe(WhatsappSolicitud::CANCELADA)
        ->and(Pedido::withoutGlobalScopes()->count())->toBe(0);
});

it('dos confirmaciones del mismo resumen crean un solo pedido (RN-36)', function () {
    repartidorConApp(15);
    iaDevuelve(pedidoDeComida());
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    pulsa($this->conversacion, 'confirmar');
    $otra = pulsa($this->conversacion, 'confirmar');

    expect(Pedido::withoutGlobalScopes()->count())->toBe(1)
        ->and($otra->texto)->toContain('ya quedó confirmado');
});

it('guarda el negocio y la dirección del restaurante para el siguiente pedido (RN-41)', function () {
    repartidorConApp(15);
    iaDevuelve(pedidoDeComida());
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    pulsa($this->conversacion, 'confirmar');
    $cliente = Cliente::sole();

    expect($cliente->nombre_negocio)->toBe('Pizza Dely')
        ->and($cliente->nombreConNegocio())->toBe('Ariana · Pizza Dely')
        ->and($cliente->direcciones()->sole()->alias)->toBe('Pizza Dely')
        ->and(pedidoCreado()->id_cliente)->toBe($cliente->id_cliente);
});

it('el repartidor ve el negocio, su teléfono y las indicaciones de cada punto (RN-21 y RN-42)', function () {
    iaDevuelve(
        pedidoDeComida(['comida_pagada' => 'si', 'importe_producto' => 0, 'quien_paga_envio' => 'destinatario', 'entrega_indicaciones' => '']),
        ['sentido' => 'no_dicho', 'recogida_indicaciones' => 'Pregunta por Luis en caja', 'entrega_indicaciones' => 'Toca el timbre del 2', 'entrega_el_cliente' => 'no_dicho'],
    );

    $pregunta = clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    clienteEscribe($this->conversacion, ['texto' => 'Pregunta por Luis en caja; toca el timbre del 2']);
    pulsa($this->conversacion, 'confirmar');
    $pedido = pedidoCreado();

    expect($pregunta->botones)->toBe([
        ConversacionWhatsappService::BOTON_INDICACIONES_SI => 'Agregar indicaciones',
        ConversacionWhatsappService::BOTON_INDICACIONES_NO => 'Sin indicaciones',
    ])
        ->and($pedido->descripcion_paquete)->toBe('🍕 Pedido de comida · Pizza Dely')
        ->and($pedido->contacto_recogida_nombre)->toBe('Pizza Dely')
        ->and($pedido->contacto_recogida_telefono)->toBe('4613581090')
        ->and($pedido->referencias_recogida)->toBe('🍕 Ya está listo; Pregunta por Luis en caja')
        ->and($pedido->referencias_entrega)->toBe('Toca el timbre del 2')
        ->and($pedido->nombre_solicitante)->toBe('Juan');
});

it('con "Agregar indicaciones" la respuesta sin separar va a la entrega (RN-21)', function () {
    iaDevuelve(
        pedidoDeComida(['comida_pagada' => 'si', 'importe_producto' => 0, 'quien_paga_envio' => 'destinatario', 'entrega_indicaciones' => '']),
        ['intencion' => 'otra', 'sentido' => 'no_dicho', 'entrega_el_cliente' => 'no_dicho'],
    );
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    $texto = pulsa($this->conversacion, ConversacionWhatsappService::BOTON_INDICACIONES_SI);
    $resumen = clienteEscribe($this->conversacion, ['texto' => 'Dejarlo en la caseta']);

    expect($texto->texto)->toStartWith('📝 Escribe las indicaciones')
        ->and($resumen->texto)->toContain('📝 Al entregar: Dejarlo en la caseta');
});

it('ofrece la comida por cobrar con el envío del restaurante solo a la app nueva (RN-44)', function () {
    $nuevo = repartidorConApp(15);
    $viejo = repartidorConApp(14, 'toño@motouno.com');
    iaDevuelve(pedidoDeComida());
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);

    pulsa($this->conversacion, 'confirmar');
    $pedido = pedidoCreado();

    if (PedidoOferta::where('id_pedido', $pedido->id_pedido)->doesntExist()) {
        app(OfertaPedidoService::class)->ofertar($pedido);
    }

    expect(PedidoOferta::where('id_pedido', $pedido->id_pedido)->pluck('id_conductor')->all())->toBe([$nuevo->id_conductor])
        ->and($viejo->id_conductor)->not->toBe($nuevo->id_conductor);
});

it('a la app le dice cuánto del envío paga el restaurante al recoger, y admite el regreso (RN-24, RN-26 y RN-45)', function () {
    repartidorConApp(15);
    iaDevuelve(pedidoDeComida());
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    pulsa($this->conversacion, 'confirmar');
    $pedido = pedidoCreado();

    $cobro = app(ModificacionRutaService::class)->cobroConductor($pedido);
    $pedido->forceFill(['estado' => 'ARRIBADO_A_ENTREGA'])->save();
    app(PedidoEstadoService::class)->transicionar($pedido, 'EN_REGRESO');
    $pedido->save();

    expect($cobro)->toBe(['en_recogida' => 15.0, 'en_entrega' => 0.0])
        ->and($pedido->fresh()->estado)->toBe('EN_REGRESO')
        ->and((float) $pedido->fresh()->tarifa_regreso)->toBe(4.5);
});

it('lo de una flotilla no se ve desde otra (§13, 19)', function () {
    repartidorConApp(15);
    iaDevuelve(pedidoDeComida());
    clienteEscribe($this->conversacion, ['texto' => 'Todo el pedido']);
    pulsa($this->conversacion, 'confirmar');

    tenancy()->end();
    tenancy()->initialize(Tenant::create([
        'nombre_comercial' => 'Moto Dos', 'razon_social' => 'Moto Dos SA de CV', 'slug' => 'moto-dos', 'estado' => 'Activo',
    ]));

    expect(WhatsappSolicitud::count())->toBe(0)
        ->and(Cliente::count())->toBe(0)
        ->and(Pedido::withoutGlobalScopes()->count())->toBe(0);
});
