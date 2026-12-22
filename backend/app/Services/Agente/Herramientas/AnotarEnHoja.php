<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ObjetivosAgente;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\Whatsapp\ExtraccionPedido;
use App\Services\Whatsapp\FrasesBot;
use App\Services\Whatsapp\HojaEnvioService;
use App\Support\Programacion;

/**
 * Anota o corrige los datos de un envío en la hoja de la conversación (spec tenant/050, §8 y §5.5).
 *
 * Usa las piezas del bot (HojaEnvioService): la cobertura de cada punto, el teléfono de 10 dígitos,
 * la hora programable y las indicaciones. Los puntos llegan como `id_punto` (de ubicar_direccion o de
 * las direcciones guardadas de ver_cliente), nunca como coordenadas. No crea el envío (E1-02).
 */
class AnotarEnHoja extends HerramientaDeHoja
{
    public function __construct(HojaEnvioService $hojas, private readonly FrasesBot $frases, private readonly ObjetivosAgente $objetivos)
    {
        parent::__construct($hojas);
    }

    public function nombre(): string
    {
        return 'anotar_en_hoja';
    }

    public function descripcion(): string
    {
        return 'Anota o corrige datos del envío que el cliente quiere pedir. Un campo vacío, en falso o en 0 no cambia nada. '
            .'Devuelve lo anotado, los avisos (por ejemplo, fuera de zona o teléfono inválido) y lo que falta para el resumen.';
    }

    public function esquema(): array
    {
        $texto = fn (int $largo, string $descripcion) => ['type' => 'string', 'maxLength' => $largo, 'description' => $descripcion];

        return [
            'type' => 'object',
            'properties' => [
                'sentido' => ['type' => 'string', 'enum' => ['', 'enviar', 'recibir'], 'description' => 'enviar: el cliente manda algo; recibir: le traen algo al cliente.'],
                'que_se_envia' => $texto(255, 'Qué se envía, con las palabras del cliente.'),
                'id_recogida' => $texto(10, 'id_punto donde se recoge.'),
                'id_entrega' => $texto(10, 'id_punto donde se entrega.'),
                'indicaciones_recogida' => $texto(500, 'Lo que debe saber el repartidor al recoger (calles de cruce, referencias).'),
                'indicaciones_entrega' => $texto(500, 'Lo que debe saber el repartidor al entregar.'),
                'sin_indicaciones_al_recoger' => ['type' => 'boolean', 'description' => 'true si el cliente dijo que no hay nada que saber al recoger.'],
                'quien_recibe_nombre' => $texto(255, 'Al enviar: nombre de quien recibe.'),
                'quien_recibe_telefono' => $texto(20, 'Al enviar: teléfono de quien recibe.'),
                'quien_entrega' => ['type' => 'string', 'enum' => ['', 'el_cliente', 'otra_persona'], 'description' => 'Al enviar: quién le da el paquete al repartidor.'],
                'quien_entrega_nombre' => $texto(255, 'Nombre de quien entrega el paquete en la recogida (al recibir, quien lo manda).'),
                'quien_entrega_telefono' => $texto(20, 'Teléfono de quien entrega el paquete en la recogida.'),
                'no_sabe_telefono_de_quien_entrega' => ['type' => 'boolean', 'description' => 'true si el cliente no sabe ese teléfono.'],
                'quien_paga' => ['type' => 'string', 'enum' => ['', 'lado_recogida', 'lado_entrega'], 'description' => 'lado_recogida: paga quien manda el paquete; lado_entrega: paga quien lo recibe.'],
                'cobro_producto' => ['type' => 'string', 'enum' => ['', 'si', 'no'], 'description' => 'Si al entregar se cobra un producto.'],
                'importe_producto' => ['type' => 'number', 'minimum' => 0, 'description' => 'Cuánto se cobra por el producto, en pesos; 0 si no cambia.'],
                'cuando' => ['type' => 'string', 'enum' => ['', 'lo_antes_posible', 'programado'], 'description' => 'Para cuándo es el envío.'],
                'fecha' => $texto(10, 'Si es programado: YYYY-MM-DD, hoy o mañana.'),
                'hora' => $texto(5, 'Si es programado: HH:MM.'),
            ],
            'required' => [
                'sentido', 'que_se_envia', 'id_recogida', 'id_entrega', 'indicaciones_recogida', 'indicaciones_entrega',
                'sin_indicaciones_al_recoger', 'quien_recibe_nombre', 'quien_recibe_telefono', 'quien_entrega',
                'quien_entrega_nombre', 'quien_entrega_telefono', 'no_sabe_telefono_de_quien_entrega', 'quien_paga',
                'cobro_producto', 'importe_producto', 'cuando', 'fecha', 'hora',
            ],
            'additionalProperties' => false,
        ];
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        if ($contexto->conversacion === null) {
            return ResultadoHerramienta::error('SIN_CONVERSACION', 'No hay una conversación de WhatsApp con esta persona.', false);
        }

        $hoja = $contexto->hojaAbierta()
            ?? new WhatsappSolicitud(['id_conversacion' => $contexto->conversacion->id_conversacion, 'estado' => WhatsappSolicitud::ABIERTA]);

        if (($rechazo = $this->delBot($hoja)) !== null) {
            return $rechazo;
        }

        $e = array_map(fn ($valor) => is_string($valor) ? trim($valor) : $valor, $entrada);
        /** @var array<string, string> $avisos */
        $avisos = [];

        if ($e['sentido'] !== '') {
            $hoja->sentido = $e['sentido'] === 'recibir' ? WhatsappSolicitud::RECIBIR : WhatsappSolicitud::ENVIAR;
        }

        if ($e['que_se_envia'] !== '') {
            $hoja->descripcion_paquete = mb_substr($e['que_se_envia'], 0, 255);
        }

        if ($e['quien_recibe_nombre'] !== '') {
            $hoja->destinatario_nombre = mb_substr($e['quien_recibe_nombre'], 0, 255);
        }

        $this->telefono($hoja, 'destinatario_telefono', $e['quien_recibe_telefono'], $avisos);

        if ($e['quien_entrega'] !== '') {
            $this->hojas->anotarQuienEntrega($hoja, $e['quien_entrega'] === 'el_cliente');
        }

        if ($e['quien_entrega_nombre'] !== '') {
            $hoja->contacto_recogida_nombre = mb_substr($e['quien_entrega_nombre'], 0, 255);

            // 031 RN-153: al enviar, nombrar a quien entrega ya contesta "¿tú lo entregas?".
            if (! $hoja->recibe()) {
                $hoja->quien_entrega = WhatsappSolicitud::ENTREGA_OTRA;
            }
        }

        if ($e['no_sabe_telefono_de_quien_entrega'] === true) {
            $hoja->contacto_recogida_telefono = '';
        } else {
            $this->telefono($hoja, 'contacto_recogida_telefono', $e['quien_entrega_telefono'], $avisos);
        }

        foreach (['recogida' => $e['id_recogida'], 'entrega' => $e['id_entrega']] as $punto => $id) {
            if ($id === '') {
                continue;
            }

            $ubicado = $contexto->punto($id);

            if ($ubicado === null) {
                $avisos[$punto] = "El id_punto {$id} no existe: usa uno de ubicar_direccion o de ver_cliente.";

                continue;
            }

            $this->hojas->limpiarPunto($hoja, $punto);
            $hoja->{"{$punto}_texto"} = mb_substr($ubicado['direccion'], 0, 255);
            $this->hojas->anotarPunto($hoja, $punto, $ubicado['lat'], $ubicado['lng'], $ubicado['direccion'], $avisos);
        }

        $this->hojas->anotarIndicaciones($hoja, 'recogida', '', $e['indicaciones_recogida']);
        $this->hojas->anotarIndicaciones($hoja, 'entrega', '', $e['indicaciones_entrega']);

        if ($e['sin_indicaciones_al_recoger'] === true) {
            $hoja->indicaciones_preguntadas = true;
        }

        if ($e['quien_paga'] !== '') {
            $hoja->quien_paga = $e['quien_paga'] === 'lado_recogida' ? ExtraccionPedido::PAGA_REMITENTE : ExtraccionPedido::PAGA_DESTINATARIO;
        }

        $importe = (float) $e['importe_producto'];

        if ($e['cobro_producto'] === 'no') {
            $hoja->cobro_producto = ExtraccionPedido::NO;
            $hoja->importe_producto = null;
        } elseif ($e['cobro_producto'] === 'si' || $importe > 0) {
            $hoja->cobro_producto = ExtraccionPedido::SI;
            $hoja->importe_producto = $importe > 0 ? $importe : $hoja->importe_producto;
        }

        $this->cuando($hoja, $e['cuando'], $e['fecha'], $e['hora'], $avisos);

        if ($hoja->isDirty() && $hoja->estado === WhatsappSolicitud::CONFIRMANDO) {
            // El resumen que vio el cliente ya no es el de la hoja: se vuelve a mostrar.
            $hoja->estado = WhatsappSolicitud::ABIERTA;
            $hoja->paso = null;
        }

        if ($hoja->isDirty() || ! $hoja->exists) {
            $hoja->save();
        }

        // Ajuste 2 de la parte 3c: el objetivo de pedir un envío lo crea el servidor.
        $this->objetivos->asegurarPedirEnvio($contexto, $hoja);

        $faltan = $this->faltan($hoja, $contexto);

        return ResultadoHerramienta::ok([
            'hoja' => self::vista($hoja),
            'avisos' => array_values($avisos),
            'faltan' => $faltan,
        ], [
            $faltan === []
                ? 'Ya no falta nada: usa mostrar_resumen para que el cliente confirme con el botón.'
                : 'Pregunta al cliente lo primero que falta, una sola cosa a la vez.',
            'Anotar no crea el envío: se crea solo cuando el cliente toca Confirmar (E1-02).',
        ]);
    }

    /**
     * @param  array<string, string>  $avisos
     */
    private function telefono(WhatsappSolicitud $hoja, string $campo, string $texto, array &$avisos): void
    {
        if ($texto === '') {
            return;
        }

        $telefono = $this->hojas->telefonoMexicano($texto);

        if ($telefono === null) {
            $avisos[$campo] = $this->frases->decir('telefono_invalido');

            return;
        }

        $hoja->{$campo} = $telefono;
    }

    /**
     * 031 D26 y RN-160: una hora suelta se lleva al siguiente cuarto de hora y tiene que poderse
     * programar (RN-67). Otra hora puede llevar otro precio: se vuelve a cotizar (045 RN-13).
     *
     * @param  array<string, string>  $avisos
     */
    private function cuando(WhatsappSolicitud $hoja, string $cuando, string $fecha, string $hora, array &$avisos): void
    {
        if ($cuando === 'lo_antes_posible') {
            $hoja->fill(['fecha_servicio' => null, 'hora_desde' => null, 'pide_hora' => false]);
            $this->hojas->olvidarPrecio($hoja);

            return;
        }

        if ($cuando !== 'programado') {
            return;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) !== 1 || preg_match('/^\d{1,2}:\d{2}$/', $hora) !== 1) {
            $avisos['hora'] = $this->frases->decir('hora_exacta');

            return;
        }

        $elegida = Programacion::redondearHaciaAdelante($fecha, $hora);
        $problema = $this->hojas->problemaConLaHora($elegida['fecha'], $elegida['hora']);

        if ($problema !== null) {
            $avisos['hora'] = $this->frases->decir($problema[0], $problema[1]);

            return;
        }

        $hoja->fill(['fecha_servicio' => $elegida['fecha'], 'hora_desde' => $elegida['hora'], 'pide_hora' => false]);
        $this->hojas->olvidarPrecio($hoja);
    }
}
