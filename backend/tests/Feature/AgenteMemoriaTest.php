<?php

use App\Models\Tenant\AgenteObjetivo;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\DireccionCliente;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ObjetivosAgente;
use App\Services\Agente\PoliticaAutonomia;
use App\Services\Agente\RegistroHerramientas;
use App\Services\Whatsapp\ExtraccionPedido;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/AgenteAyudantes.php';

uses(RefreshDatabase::class);

// spec tenant/050, §5.7 (etapa 04, memoria): envíos anteriores con sus puntos y la costumbre de quién
// paga (E4-02), el envío a medias que se retoma hasta 7 días (E4-03), las pláticas anteriores sin IA
// (E4-04) y quitar una dirección guardada solo con el sí del cliente (E4-05). Claude se simula (T-13).

beforeEach(function () {
    $this->tenant = iniciarFlotillaDelAgente();
    config(['services.anthropic.api_key' => 'llave-de-prueba']);
    $this->conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID1', 'telefono' => '5214613581090']);
    $this->cliente = clienteDelAgente();
});

afterEach(function () {
    cerrarFlotillaDelAgente();
});

function contextoDeMemoria(): ContextoAgente
{
    return ContextoAgente::paraTelefono('4613581090');
}

function usarEnPlatica(string $nombre, array $entrada, ContextoAgente $contexto)
{
    return usarHerramienta($nombre, $entrada, $contexto, PoliticaAutonomia::conversacion());
}

/** Lo que el servidor le mandó a Claude en `<etiqueta>` en la primera vuelta. */
function bloqueDeMemoria(ArrayObject $recibidos, string $etiqueta): string
{
    preg_match("/<{$etiqueta}>(.*?)<\\/{$etiqueta}>/s", (string) $recibidos[0][0]['content'], $m);

    return $m[1] ?? '';
}

/** Un envío a medias: hoja con recogida, entrega y qué se envía, ligada a su objetivo. */
function envioAMedias(WhatsappConversacion $conversacion, int $horasSinMovimiento, array $cambios = []): AgenteObjetivo
{
    $hoja = WhatsappSolicitud::create(array_merge([
        'id_conversacion' => $conversacion->id_conversacion, 'estado' => WhatsappSolicitud::ABIERTA, 'sentido' => WhatsappSolicitud::ENVIAR,
        'descripcion_paquete' => 'Unos papeles', 'destinatario_nombre' => 'Alan',
        'recogida_direccion' => 'Hidalgo 10, Centro', 'recogida_lat' => 20.52, 'recogida_lng' => -100.81,
        'entrega_direccion' => 'Morelos 20, Alameda', 'entrega_lat' => 20.53, 'entrega_lng' => -100.82,
        'importe_envio' => 45, 'cotizado_en' => now()->subHours($horasSinMovimiento),
    ], $cambios));
    WhatsappSolicitud::whereKey($hoja->id_solicitud)->update(['updated_at' => now()->subHours($horasSinMovimiento)]);

    return AgenteObjetivo::create(['id_conversacion' => $conversacion->id_conversacion, 'id_cliente' => null, 'id_solicitud' => $hoja->id_solicitud,
        'tipo' => 'pedir_envio', 'descripcion' => 'Pedir un envío', 'prioridad' => 'normal', 'estado' => 'esperando_informacion']);
}

it('los últimos envíos traen sus puntos para repetirlos y quién pagó; dos iguales seguidos son la costumbre (E4-02)', function () {
    envioDelAgente($this->cliente, 'PED-000001', ['estado' => 'ENTREGADO', 'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO']);
    envioDelAgente($this->cliente, 'PED-000002', ['estado' => 'ENTREGADO']);
    envioDelAgente($this->cliente, 'PED-000003', ['estado' => 'ENTREGADO']);
    $contexto = contextoDeMemoria();

    $datos = usarEnPlatica('ver_envios', [], $contexto)->resultado->datos;
    $ultimo = $datos['ultimos'][0];

    expect($ultimo['folio'])->toBe('PED-000003')
        ->and($ultimo['paga_el_envio'])->toBe('el lado de la recogida')
        ->and($contexto->punto($ultimo['id_recogida']))->toMatchArray(['direccion' => 'Hidalgo 10, Centro', 'lat' => 20.52, 'lng' => -100.81])
        ->and($contexto->punto($ultimo['id_entrega'])['direccion'])->toBe('Morelos 20, Alameda')
        ->and($datos['costumbre'])->toBe(['paga_el_envio' => 'el lado de la recogida', 'en_sus_ultimos' => 2]);
});

it('si sus últimos envíos no coinciden en quién paga no hay costumbre; los cancelados no cuentan (E4-02)', function () {
    envioDelAgente($this->cliente, 'PED-000001', ['estado' => 'ENTREGADO', 'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO']);
    envioDelAgente($this->cliente, 'PED-000002', ['estado' => 'ENTREGADO']);
    envioDelAgente($this->cliente, 'PED-000003', ['estado' => 'CANCELADO']);

    $datos = usarEnPlatica('ver_envios', [], contextoDeMemoria())->resultado->datos;

    expect($datos)->not->toHaveKey('costumbre');
});

it('una hoja que venció queda en pausa y se le ofrece al cliente cuando vuelve a escribir (E4-03)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, 'Si');
    $objetivo = envioAMedias($this->conversacion, 50);
    $recibidos = claudeGuionado(claudeResponde('end_turn', [dice('Hola, Ana. ¿Seguimos con tus papeles del Centro a la Alameda?')]));

    clienteEscribe($this->conversacion, ['texto' => 'Hola de nuevo']);
    $pendiente = json_decode(bloqueDeMemoria($recibidos, 'pendiente_anterior'), true);

    expect($objetivo->fresh()->estado)->toBe(AgenteObjetivo::EN_PAUSA)
        ->and($objetivo->hoja->fresh()->estado)->toBe(WhatsappSolicitud::DESCARTADA)
        // Descartarla por vencida no cambia su último movimiento.
        ->and($objetivo->hoja->fresh()->updated_at->lt(now()->subHours(49)))->toBeTrue()
        ->and($pendiente['id_objetivo'])->toBe($objetivo->id_objetivo)
        ->and($pendiente['anotado'])->toMatchArray(['que_se_envia' => 'Unos papeles', 'recogida' => 'Hidalgo 10, Centro', 'entrega' => 'Morelos 20, Alameda'])
        ->and(bloqueDeMemoria($recibidos, 'objetivos'))->toBe('ninguno abierto');
});

it('pasados 7 días, o si el cliente la canceló, el envío a medias ya no se ofrece (E4-03)', function () {
    $viejo = envioAMedias($this->conversacion, 24 * 8);
    $contexto = contextoDeMemoria();
    $contexto->hojaAbierta();

    expect(app(ObjetivosAgente::class)->abiertos($contexto))->toBeEmpty()
        ->and($viejo->fresh()->estado)->toBe('descartado')
        ->and(app(ObjetivosAgente::class)->pausado($contexto))->toBeNull();

    $cancelado = envioAMedias($this->conversacion, 3);
    $cancelado->hoja->update(['estado' => WhatsappSolicitud::CANCELADA]);

    expect(app(ObjetivosAgente::class)->abiertos(contextoDeMemoria()))->toBeEmpty()
        ->and($cancelado->fresh()->estado)->toBe('descartado');
});

it('si el cliente sigue, se abre una hoja nueva con lo que tenía, sin el precio de antes y con sus puntos (E4-03)', function () {
    $objetivo = envioAMedias($this->conversacion, 30, ['quien_paga' => ExtraccionPedido::PAGA_REMITENTE]);
    $contexto = contextoDeMemoria();
    $contexto->hojaAbierta();
    app(ObjetivosAgente::class)->abiertos($contexto);
    $vieja = $objetivo->hoja;

    $resultado = usarEnPlatica('retomar_pendiente', ['id_objetivo' => $objetivo->id_objetivo, 'seguir' => true], $contexto)->resultado;
    $nueva = $objetivo->fresh()->hoja;

    expect($resultado->estado)->toBe('ok')
        ->and($nueva->id_solicitud)->not->toBe($vieja->id_solicitud)
        ->and($nueva->estado)->toBe(WhatsappSolicitud::ABIERTA)
        ->and($nueva->descripcion_paquete)->toBe('Unos papeles')
        ->and($nueva->quien_paga)->toBe(ExtraccionPedido::PAGA_REMITENTE)
        ->and($nueva->importe_envio)->toBeNull()
        ->and($nueva->cotizado_en)->toBeNull()
        ->and($objetivo->fresh()->estado)->toBe('esperando_informacion')
        ->and($contexto->punto($resultado->datos['id_recogida'])['direccion'])->toBe('Hidalgo 10, Centro')
        ->and($contexto->hojaAbierta()?->id_solicitud)->toBe($nueva->id_solicitud);
});

it('si el cliente no quiere seguir, el envío a medias se cierra y no se vuelve a ofrecer (E4-03)', function () {
    $objetivo = envioAMedias($this->conversacion, 30);
    $contexto = contextoDeMemoria();
    $contexto->hojaAbierta();
    app(ObjetivosAgente::class)->abiertos($contexto);

    usarEnPlatica('retomar_pendiente', ['id_objetivo' => $objetivo->id_objetivo, 'seguir' => false], $contexto);
    $otraVez = usarEnPlatica('retomar_pendiente', ['id_objetivo' => $objetivo->id_objetivo, 'seguir' => true], contextoDeMemoria())->resultado;

    expect($objetivo->fresh()->estado)->toBe('descartado')
        ->and($otraVez->errores[0]['codigo'])->toBe('SIN_PENDIENTE')
        ->and(WhatsappSolicitud::count())->toBe(1);
});

it('el agente ve cómo terminaron sus últimas 3 pláticas de 30 días, sin el texto de los mensajes (E4-04)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, 'Si');
    $cerrar = function (string $descripcion, string $resultado, int $dias) {
        $o = AgenteObjetivo::create(['id_conversacion' => $this->conversacion->id_conversacion, 'tipo' => 'cotizar', 'descripcion' => $descripcion, 'estado' => 'resuelto', 'resultado' => $resultado]);
        AgenteObjetivo::whereKey($o->id_objetivo)->update(['updated_at' => now()->subDays($dias)]);
    };
    $cerrar('Cotizar al Centro', 'Cotizado, no pidió', 40);
    $cerrar('Cotizar a la Alameda', 'Cotizado, no pidió', 9);
    $cerrar('Saber el horario', 'Se le dio el horario', 6);
    $cerrar('Pedir un envío', 'Confirmó PED-000051', 3);
    $cerrar('Cotizar a Trojes', 'Cotizado', 2);
    $recibidos = claudeGuionado(claudeResponde('end_turn', [dice('Hola, Ana.')]));

    clienteEscribe($this->conversacion, ['texto' => 'Hola']);
    $platicas = explode("\n", trim(bloqueDeMemoria($recibidos, 'platicas_anteriores')));

    expect($platicas)->toHaveCount(3)
        ->and($platicas[0])->toContain('Cotizar a Trojes → Cotizado')
        ->and($platicas[2])->toContain('Saber el horario')
        ->and(implode("\n", $platicas))->not->toContain('Centro');
});

it('una dirección guardada se quita solo si el cliente dice que sí en un mensaje posterior (E4-05)', function () {
    $mala = DireccionCliente::create(['id_cliente' => $this->cliente->id_cliente, 'alias' => 'WhatsApp', 'calle' => 'Hidalgo', 'numero' => '10',
        'colonia' => 'Centro', 'ciudad' => 'Celaya', 'latitud' => 20.52, 'longitud' => -100.81]);
    $contexto = contextoDeMemoria();
    $idPunto = usarEnPlatica('ver_cliente', [], $contexto)->resultado->datos['direcciones'][0]['id_punto'];

    // Primer mensaje: solo queda la pregunta; pedirlo otra vez en el mismo mensaje no la borra.
    $primera = usarEnPlatica('quitar_direccion_guardada', ['id_punto' => $idPunto], $contexto)->resultado;
    usarEnPlatica('quitar_direccion_guardada', ['id_punto' => $idPunto], $contexto);

    expect($primera->datos['pendiente_de_confirmar'])->toBeTrue()
        ->and(DireccionCliente::whereKey($mala->id_direccion)->exists())->toBeTrue();

    // Siguiente mensaje: el cliente dijo que sí.
    $siguiente = contextoDeMemoria();
    $idPunto = usarEnPlatica('ver_cliente', [], $siguiente)->resultado->datos['direcciones'][0]['id_punto'];
    $quitada = usarEnPlatica('quitar_direccion_guardada', ['id_punto' => $idPunto], $siguiente)->resultado;

    expect($quitada->datos['quitada'])->toBeTrue()
        ->and(DireccionCliente::whereKey($mala->id_direccion)->exists())->toBeFalse();
});

it('solo se quitan direcciones guardadas del cliente, no puntos ubicados ni de envíos (E4-05)', function () {
    envioDelAgente($this->cliente, 'PED-000001', ['estado' => 'ENTREGADO']);
    $contexto = contextoDeMemoria();
    $idPunto = usarEnPlatica('ver_envios', [], $contexto)->resultado->datos['ultimos'][0]['id_recogida'];

    $resultado = usarEnPlatica('quitar_direccion_guardada', ['id_punto' => $idPunto], $contexto)->resultado;

    expect($resultado->errores[0]['codigo'])->toBe('NO_ES_GUARDADA');
});

it('las dos herramientas de memoria y la de botones viajan sin modo estricto para no pasar el límite de la gramática; las demás, estrictas', function () {
    $definiciones = collect(app(RegistroHerramientas::class)->definiciones(PoliticaAutonomia::conversacion()));

    expect($definiciones->where('strict', false)->pluck('name')->sort()->values()->all())->toBe(['ofrecer_botones', 'quitar_direccion_guardada', 'retomar_pendiente'])
        ->and($definiciones->where('strict', true)->count())->toBe($definiciones->count() - 3);
});
