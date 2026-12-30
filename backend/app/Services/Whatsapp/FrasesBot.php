<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Support\HoraOperacion;
use Illuminate\Support\Arr;

/**
 * Todo lo que dice el bot de WhatsApp (spec tenant/031, D16 y D17).
 *
 * Cada frase tiene 2 o 3 versiones y se elige una al azar, para que un cliente frecuente no lea
 * siempre lo mismo, y nunca la misma que el bot acaba de mandar (RN-62). Fuera de estas frases, la
 * IA solo aporta la reacción corta de D23. Las variables van entre llaves, por ejemplo `{nombre}`.
 */
class FrasesBot
{
    /** @var array<string, list<string>> */
    private const FRASES = [
        // spec tenant/031 v1.9, RN-102: después del saludo, con los botones Enviar algo / Recibir algo.
        'que_necesitas' => [
            '¿Qué necesitas hoy?',
            'Cuéntame, ¿qué necesitas hoy?',
        ],
        'sentido_otra_vez' => [
            'Para seguir, dime si quieres enviar algo o que te traigan algo 🙂',
            '¿Quieres mandar algo o que te traigan algo? Toca una opción, porfa.',
        ],
        // RN-139.
        'sin_motos' => [
            'Ahorita no tengo motos disponibles 😕. Puedo dejar tu envío programado para más tarde, o tomarlo y salir en cuanto se libere una.',
            'En este momento no tengo motos libres 😕. Si quieres, te lo programo para más tarde, o lo tomo y sale en cuanto se desocupe una.',
        ],
        'sin_motos_resumen' => [
            'Ojo: ahorita no hay motos libres; si lo confirmas, sale en cuanto se desocupe una.',
        ],
        // RN-140: el texto por omisión del aviso del número nuevo.
        'aviso_numero_nuevo' => [
            '¿Buscabas a Moto Panda? Ahora estamos en el 461 299 7765 👉 vlyyt.mx/whatsapp',
        ],
        // RN-77: cuando el cliente se despide y la IA no dio reacción.
        'despedida' => [
            '¡Con gusto! Aquí estamos cuando lo necesites 🏍️',
            '¡Va! Cuando quieras mandar algo, aquí estamos 🙂',
            '¡Gracias por escribir! Aquí andamos cuando lo ocupes 🏍️',
        ],
        // v1.21, RN-186: a la respuesta automática de un negocio, sin preguntas.
        'despedida_automatica' => ['¡Gracias! Aquí estamos cuando lo necesites 🏍️'],
        // RN-62: para no mandar dos veces seguidas el mismo texto.
        'retomar' => ['Sin prisa 🙂', 'Aquí sigo.', 'Cuando puedas.'],

        // spec tenant/042, RN-06 y RN-07.
        'precio_real' => [
            'Con lo que me diste, tu envío sale en {precio} ({km} km).',
            'Tu envío queda en {precio}, son {km} km.',
        ],
        'sin_informacion' => [
            'Esa información no la tengo por aquí. {contacto}',
            'Eso no lo sé decirte por este chat. {contacto}',
        ],

        // RN-64.
        'que_envia' => [
            '¿Qué vamos a enviar?',
            '¿Qué es lo que vamos a mandar?',
            'Cuéntame, ¿qué vamos a llevar?',
        ],
        'anotado' => ['Muy bien.', 'Perfecto.', '¡Listo!', 'Va.'],

        // RN-105, sentido "Recibir".
        'que_te_traemos' => [
            '¿Qué te traemos?',
            'Cuéntame, ¿qué te vamos a traer?',
        ],
        // spec tenant/031 v1.11, RN-155.
        'remitente_nombre' => [
            '¿Quién te lo manda? Puede ser una persona o un negocio.',
            '¿Con quién pasamos por él? Dime el nombre de la persona o del negocio.',
        ],
        'remitente_telefono' => [
            '¿Tienes el número de {nombre}? Si no, no pasa nada.',
            '¿Me pasas el teléfono de {nombre}, por si el repartidor necesita llamarle? Si no lo tienes, no pasa nada.',
        ],
        'recogida_recibir' => [
            '¿Dónde lo recogemos? La dirección de {nombre}, o el nombre del negocio.',
            '¿Y dónde pasamos por él? Dime la dirección o el nombre del lugar.',
        ],
        'entrega_recibir' => [
            '¿A dónde te lo llevamos? Calle, número y colonia, o compárteme tu ubicación (📎 → Ubicación).',
            '¿Y a dónde te lo llevamos? Dime calle, número y colonia, o mándame tu ubicación.',
        ],
        'entrega_ofrecida' => [
            '¿Te lo llevamos a {direccion}, como la vez pasada?',
            '¿Lo entregamos en {direccion}, como la última vez?',
        ],
        // RN-124.
        'indicaciones_recogida' => [
            '¿Algo que deba saber el repartidor al recoger? Por ejemplo, a nombre de quién está o si ya está pagado.',
            '¿Hay algo que deba saber el repartidor al pasar por él? Por ejemplo, a nombre de quién está o si ya se pagó.',
        ],
        'quien_paga_recibir' => [
            '¿El envío lo pagas tú al recibir o lo paga {nombre}?',
            '¿Quién paga el envío, tú o {nombre}?',
        ],
        'cobro_producto_recibir' => [
            '¿El repartidor te cobra algo más aparte del envío? Por ejemplo, el producto si todavía no está pagado.',
            '¿Hay que cobrarte algo además del envío? Por ejemplo, el producto si no está pagado.',
        ],
        'importe_producto_recibir' => [
            '¿Cuánto te cobra el repartidor por el producto?',
            '¿De cuánto es el producto que te cobramos?',
        ],
        'remitente_con_cobro_recibir' => [
            'Si {nombre} paga el envío no podemos cobrarte el producto por aquí. ¿Mejor pagas tú el envío junto con el producto?',
        ],

        // spec tenant/031 v1.11, RN-151 y RN-155: primero quien recibe; sin "a nombre de quién".
        'destinatario_nombre' => [
            '¿Quién va a recibir tu paquete?',
            '¿Para quién es el paquete?',
            '¿Cómo se llama la persona que lo recibe?',
        ],
        'entrega' => [
            '¿Y a dónde se lo llevamos a {nombre}? Calle, número y colonia.',
            '¿Dónde vive {nombre}? Dime calle, número y colonia.',
            '¿Y la dirección de {nombre}? Con calle, número y colonia.',
        ],
        'entrega_sin_nombre' => [
            '¿A qué dirección lo llevamos? Calle, número y colonia, porfa.',
            '¿En qué calle, número y colonia lo entregamos?',
        ],
        'destinatario_telefono' => [
            '¿Me pasas el número de {nombre}? Así el repartidor le avisa cuando llegue.',
            '¿A qué número le marcamos a {nombre} si hace falta?',
        ],
        // RN-153: al enviar, quién le da el paquete al repartidor.
        'quien_entrega' => [
            '¿Tú le das el paquete al repartidor o alguien más?',
            '¿El paquete lo entregas tú o alguien más?',
        ],
        'entregador_nombre' => [
            '¿Cómo se llama quien lo va a entregar?',
            '¿Quién le da el paquete al repartidor?',
        ],
        'entregador_telefono' => [
            '¿Tienes el número de {nombre}? Si no lo sabes, dime "no sé".',
        ],
        'recogida_otra' => [
            '¿Dónde pasamos con {nombre}? Calle, número y colonia.',
        ],
        // RN-154: una vez por hoja, antes de la primera pregunta sobre el cliente.
        'paso_al_cliente' => [
            'Ahora vamos contigo 🙂',
            'Ya casi, solo me faltan tus datos.',
            'Listo con {nombre}; ahora tú.',
        ],
        // RN-156: el teléfono del cliente sale de su WhatsApp y no se pregunta.
        'telefono_del_cliente' => [
            '📞 El repartidor te marca a este número de WhatsApp.',
        ],
        'telefono_invalido' => [
            'Ese teléfono no me sale completo. ¿Me lo pasas a 10 dígitos?',
            'Creo que al teléfono le faltan números. ¿Me lo das a 10 dígitos, porfa?',
        ],
        'recogida' => [
            '¿Y dónde pasamos por el paquete? Calle, número y colonia.',
            '¿De dónde lo recogemos? Calle, número y colonia, porfa.',
        ],
        'recogida_ofrecida' => [
            '¿Lo recogemos en {direccion}, como la vez pasada?',
            '¿Pasamos por él a {direccion}, como la última vez?',
        ],
        'direccion_imprecisa' => [
            'No encontré bien «{texto}» en el mapa. ¿Me la pasas con calle, número y colonia, o me compartes la ubicación (📎 → Ubicación)?',
            'Mmm, «{texto}» no me sale exacta. ¿Me das calle, número y colonia, o un enlace de Google Maps?',
        ],
        // RN-113 a RN-116.
        'enlace_ubicado' => [
            '¡Listo! Ubiqué {nombre} 📍',
            'Va, ya ubiqué {nombre} 📍',
        ],
        'enlace_no_abre' => [
            'No pude abrir ese enlace 😕. Compárteme la ubicación con el clip (📎 → Ubicación) o escríbeme la dirección.',
            'Ese enlace no me abrió 😕. ¿Me mandas la ubicación desde WhatsApp (📎 → Ubicación) o me escribes la dirección?',
        ],
        // RN-120, RN-130 a RN-132.
        'elige_opcion' => [
            "Encontré estas opciones para {punto}:\n{lista}\n¿Cuál es?",
            "Para {punto} me salen estas opciones:\n{lista}\n¿Cuál es la buena?",
        ],
        'confirma_opcion' => [
            "Para {punto} encontré esto:\n{lista}\n¿Es ahí?",
        ],
        'opcion_ninguna' => [
            'Va. ¿Me pasas la dirección con calle, número y colonia, o me compartes la ubicación (📎 → Ubicación)?',
        ],
        'lugar_no_encontrado' => [
            'No encontré «{texto}» en el mapa. ¿Me pasas la dirección o un enlace de Google Maps?',
            '«{texto}» no me aparece en el mapa. ¿Me das la dirección o me mandas un enlace de Google Maps?',
        ],
        'lugar_cerrado_definitivo' => [
            'Según Google Maps, {nombre} ya cerró definitivamente. ¿Hay otro lugar?',
        ],
        'lugar_cerrado_ahora' => [
            'Ojo, {nombre} está cerrado ahorita{abre}.',
        ],
        'fuera_de_cobertura' => [
            'Uy, {direccion} queda fuera de la zona donde damos servicio. ¿Tienes otra dirección?',
            'Perdón, hasta {direccion} no llegamos todavía. ¿Hay otra dirección que nos sirva?',
        ],
        'quien_paga' => [
            '¿Quién paga el envío, tú o {nombre}?',
            '¿El envío lo pagas tú o lo paga {nombre} al recibir?',
        ],
        'cobro_producto' => [
            '¿Hay que cobrarle algo a {nombre} además del envío? Por ejemplo, el precio de un producto.',
            '¿El repartidor le cobra algo a {nombre}, aparte del envío? Por ejemplo, un producto.',
        ],
        'importe_producto' => [
            '¿Cuánto hay que cobrarle a {nombre} por el producto?',
            '¿De cuánto es el producto que le cobramos a {nombre}?',
        ],
        'remitente_con_cobro' => [
            'Cuando tú pagas el envío no podemos cobrarle un producto a quien recibe por aquí. ¿Mejor que {nombre} pague el envío junto con el producto?',
        ],
        'cliente_nombre' => [
            '¿Cómo te llamas?',
            '¿Y tú cómo te llamas, para anotarte?',
        ],
        'cliente_telefono' => [
            '¿Me pasas tu teléfono a 10 dígitos, para anotarte?',
        ],

        // spec tenant/048 §6: envío de comida para restaurantes. La primera versión es la del dueño.
        'comida_negocio' => [
            '¡Perfecto! 🍔🛵 ¿Cuál es el nombre de tu restaurante o negocio?',
            '¡Va! 🍔🛵 ¿Cómo se llama tu restaurante o negocio?',
        ],
        'comida_recogida' => [
            '¡Mucho gusto{nombre}! 😊 ¿En qué dirección se encuentra {negocio}? Puedes escribirme la dirección o compartirme la ubicación. 📍',
            '¡Mucho gusto{nombre}! 😊 ¿Dónde está {negocio}? Escríbeme la dirección o compárteme la ubicación. 📍',
        ],
        'comida_recogida_ofrecida' => [
            '¿Lo recogemos en {negocio}, {direccion}?',
            '¿Pasamos por el pedido a {negocio}, en {direccion}?',
        ],
        'comida_entrega' => [
            '¿En qué dirección vamos a entregar el pedido? Puedes escribirme la dirección o compartir la ubicación de tu cliente.',
            '¿A qué dirección llevamos el pedido? Escríbemela o comparte la ubicación de tu cliente.',
        ],
        'comida_destinatario' => [
            '¿Cuál es el nombre y número de teléfono del cliente que recibirá el pedido?',
            '¿Cómo se llama tu cliente y cuál es su teléfono?',
        ],
        'comida_destinatario_nombre' => [
            '¿Cómo se llama el cliente que recibirá el pedido?',
        ],
        'comida_destinatario_telefono' => [
            '¿Cuál es el teléfono de {nombre}, a 10 dígitos?',
            '¿Me pasas el teléfono de {nombre}? A 10 dígitos, porfa.',
        ],
        'comida_pagada' => [
            '¿El pedido ya está pagado o necesitamos cobrarle al cliente al momento de la entrega?',
            '¿La comida ya está pagada o se la cobramos al cliente al entregar?',
        ],
        'comida_importe' => [
            '¿Cuál es el importe total de la comida que debemos cobrarle al cliente, sin incluir el costo del envío? 💵',
            '¿Cuánto le cobramos al cliente por la comida, sin contar el envío? 💵',
        ],
        'comida_quien_paga' => [
            '¿Quién pagará el costo del envío? 🛵',
            '¿El envío lo paga el restaurante o el cliente? 🛵',
        ],
        // RN-30 (spec 048 v1.1): ningún repartidor de la flotilla tiene todavía la app que muestra
        // esta combinación, así que la conversación pasa a una persona.
        'comida_remitente_sin_app' => [
            'Para cobrar la comida cuando tú pagas el envío, te comunico con alguien de la flotilla. En un momento te escribe por aquí 🛵',
        ],
        'comida_preparacion' => [
            '¿En cuánto tiempo estará listo el pedido para recogerlo? 🍕',
            '¿Para cuándo estará listo el pedido? 🍕',
        ],
        'comida_minutos' => [
            '¿En cuántos minutos estará listo tu pedido? ⏱️',
        ],
        'comida_hora_pasada' => [
            'Esa hora ya pasó. ¿En cuántos minutos estará listo tu pedido? ⏱️',
        ],
        'comida_fuera_de_horario' => [
            'A esa hora no estamos dando servicio; atendemos {horario}. ¿Para qué hora estará listo tu pedido?',
        ],
        'comida_mas_de_tres_horas' => [
            'Para más de 3 horas, dime a qué hora quieres que lo recojamos. ⏱️',
        ],
        'comida_indicaciones' => [
            '¿Tienes alguna indicación especial para el repartidor?',
            '¿Algo que deba saber el repartidor?',
        ],
        'comida_indicaciones_texto' => [
            '📝 Escribe las indicaciones que debe tener en cuenta el repartidor al recoger o entregar el pedido.',
        ],
        'comida_resumen' => [
            'Así quedaría tu envío:',
            'Te dejo el resumen de tu envío:',
        ],
        'comida_resumen_pregunta' => [
            '¿Confirmamos tu envío?',
        ],
        'comida_que_cambiamos' => [
            '¿Qué dato deseas modificar?',
            'Claro, ¿qué dato cambiamos?',
        ],
        // RN-38 y RN-39: la confirmación promete el enlace, que llega con el aviso de repartidor asignado.
        'comida_confirmado' => [
            "✅ ¡Envío confirmado{nombre}! Tu folio es {folio}.\n\n🐼 Gracias por confiar en {flotilla}. Ya estamos buscando una moto 🛵. En cuanto un repartidor lo tome te mando el enlace para seguirlo en tiempo real.",
        ],
        'comida_confirmado_agendado' => [
            "✅ ¡Envío confirmado{nombre}! Tu folio es {folio}.\n\n🐼 Gracias por confiar en {flotilla}. Buscamos la moto a las {hora}, unos minutos antes de que esté lista. En cuanto un repartidor lo tome te mando el enlace para seguirlo en tiempo real.",
        ],

        // spec tenant/031, D26 y RN-66/RN-67: la hora de un programado.
        'hora_exacta' => [
            '¿A qué hora exacta lo quieres? Por ejemplo, hoy a las 11:00.',
            '¿A qué hora te lo programo? Dime la hora exacta, porfa.',
        ],
        'hora_pasada' => [
            'Esa hora ya pasó. ¿A qué hora te lo programo?',
            'Uy, esa hora ya pasó. ¿Para qué hora lo dejamos?',
        ],
        'hora_muy_pronto' => [
            'Para programarlo necesito al menos 15 minutos. ¿A qué hora lo quieres? Si es para ya, dime "lo antes posible".',
        ],
        'hora_muy_lejos' => [
            'Por aquí solo puedo programar envíos para hoy o mañana, dentro de las próximas 24 horas. ¿A qué hora lo quieres?',
        ],
        'hora_fuera_de_horario' => [
            'A esa hora no estamos dando servicio; atendemos {horario}. ¿A qué otra hora lo programo?',
        ],

        'resumen' => [
            'Así quedaría tu envío:',
            'Te dejo el resumen de tu envío:',
        ],
        'resumen_pregunta' => [
            '¿Lo confirmo?',
            '¿Todo bien? Si sí, lo confirmo.',
        ],
        'que_cambiamos' => [
            'Claro, ¿qué cambiamos?',
            'Va, dime qué cambio.',
        ],
        'pulsa_boton' => [
            'Para seguir, elige una opción en el resumen: Confirmar, Corregir o Cancelar.',
            'Cuando gustes, toca Confirmar, Corregir o Cancelar en el resumen.',
        ],
        'confirmado' => [
            "¡Listo! Tu envío quedó como {folio} ✅\nYa estamos buscando una moto.",
            "¡Confirmado! Tu folio es {folio} ✅\nEn un momento sale una moto.",
        ],
        'confirmado_programado' => [
            "¡Listo! Tu envío quedó como {folio} ✅\nQuedó programado para {cuando}; unos minutos antes buscamos la moto.",
            "¡Confirmado! Tu folio es {folio} ✅\nTe lo dejé programado para {cuando}.",
        ],
        'ya_confirmado' => [
            'Ese envío ya quedó confirmado como {folio} ✅',
        ],
        'cancelado' => [
            'Listo, lo cancelé. Si necesitas otro envío, aquí estoy 🙂',
            'Va, quedó cancelado. Cuando quieras mandar algo, escríbeme.',
        ],
        'sin_pendiente' => [
            'No tengo ningún envío pendiente tuyo. Si quieres mandar algo, cuéntame 🙂',
        ],
        'servicio_no_disponible' => [
            'Perdón, por ahora no estamos tomando envíos por aquí. {contacto}',
        ],
        'cliente_inactivo' => [
            'Por ahora no puedo tomarte envíos por aquí. {contacto}',
        ],
        // RN-108 a RN-111: con un envío activo.
        'nota_al_repartidor' => [
            'Listo, se lo paso al repartidor de tu envío {folio} 👍',
            'Va, ya le aviso al repartidor de tu envío {folio} 👍',
        ],
        'nota_anotada' => [
            'Listo, lo dejé anotado en tu envío {folio}; el repartidor lo verá en cuanto lo tome 👍',
        ],
        'nota_envio_entregado' => [
            'Tu envío {folio} ya se entregó. Ya le pasé tu mensaje a la flotilla 👍',
        ],
        'nuevo_o_sobre_envio' => [
            '¿Es un envío nuevo o es sobre tu envío {folio}?',
        ],
        'llamada' => [
            'Claro, en un momento te llamamos 📞',
            'Va, te marcamos en un momento 📞',
        ],
        'nota_llamada' => [
            'El cliente pide que le llamen.',
        ],
        'envio_en_curso' => [
            '¡Hola! Tu envío {folio} sigue en curso. Si necesitas algo de él, dime y se lo paso al repartidor.',
        ],
        // RN-133.
        'compra_encargo' => [
            'Por ahora no hacemos compras por encargo por aquí, pero ya le aviso a alguien de la flotilla para que te diga si se puede 🙂',
        ],
        'persona' => [
            'Claro, ya le aviso a alguien de la flotilla para que te conteste por aquí.',
            'Va, en un momento te escribe una persona de la flotilla por aquí.',
        ],
        // spec 051, RN-21 (031 RN-178): sin envíos disponibles, el pedido lo atiende una persona.
        'sin_saldo' => [
            'En un momento alguien de la flotilla te atiende por aquí para tu envío.',
        ],
        'persona_urgente' => [
            ' Si es urgente, llama al {telefono}.',
        ],
        // spec tenant/034, RN-12: con el modo automático nadie está viendo el chat.
        'persona_automatico' => [
            'Por ahora no hay una persona disponible en este chat. {contacto}',
            'En este momento no hay nadie de la flotilla atendiendo el chat. {contacto}',
            'Ahorita no hay una persona conectada por aquí. {contacto}',
        ],
        'persona_automatico_sin_telefono' => [
            'Por ahora no hay una persona disponible en este chat, pero puedes seguir pidiendo tu envío por aquí.',
            'En este momento no hay nadie de la flotilla atendiendo el chat; si quieres, sigue pidiendo tu envío por aquí.',
        ],
        'sin_precio' => [
            'Ahorita no puedo calcular el precio de ese envío. {contacto}',
        ],
        'ia_fallo' => [
            'Perdón, no te entendí bien. ¿Me lo dices de otra forma?',
            'Uy, no alcancé a entenderte. ¿Me lo repites, porfa?',
        ],
        'solo_texto' => [
            'Por ahora solo leo mensajes de texto y ubicaciones. ¿Me lo escribes, porfa?',
        ],
        // spec tenant/031 v1.10, RN-145: el audio no se pudo pasar a texto.
        'persona_audio' => [
            'No alcancé a escuchar bien tu audio. Va, en un momento te escribe una persona de la flotilla por aquí.',
            'Tu audio no se escuchó bien. Ya le aviso a alguien de la flotilla para que te conteste por aquí.',
        ],
        'audio_no_escuchado' => [
            'No alcancé a escuchar bien tu audio, ¿me lo escribes o me mandas uno más corto?',
            'Uy, tu audio no se escuchó bien. ¿Me lo escribes o me mandas uno más cortito?',
        ],
        // spec tenant/044, §7 (v1.1: tono de bienvenida, §20).
        'promo_activada' => [
            '¡Con gusto te atendemos! 😊 Tu código {codigo} ya quedó activado: tienes {gratis} 🎁',
            '¡Con mucho gusto! 😊 Activé tu código {codigo} y ya tienes {gratis} 🎁',
        ],
        'promo_ya_activada' => [
            '¡Con gusto te atendemos! 😊 Tu código {codigo} sigue activo. {quedan_largo} 🎁',
            '¡Qué gusto que nos escribas! 😊 Tu código {codigo} ya está activo. {quedan_largo} 🎁',
        ],
        'promo_agotada_cliente' => [
            'Ya usaste tus {gratis} de {codigo}, ¡gracias por aprovecharlos! 😊 Con gusto te seguimos atendiendo a precio normal.',
            'Tus {gratis} de {codigo} ya se usaron, ¡gracias por aprovecharlos! 😊 Con gusto te seguimos llevando tus envíos a precio normal.',
        ],
        'promo_terminada' => [
            'La promoción {codigo} ya terminó, pero con gusto te atendemos y te llevamos tu envío a su precio normal 😊',
            'Esa promoción ({codigo}) ya no está vigente, pero con gusto te llevamos tu envío a su precio normal 😊',
        ],
        'promo_no_encontrada' => [
            '¡Con gusto te ayudo! 😊 No encontré ese código. ¿Me lo escribes de nuevo?',
            '¡Con gusto! 😊 Ese código no me aparece. ¿Me lo vuelves a escribir?',
        ],
        // v1.1, RN-14a: el mensaje solo traía el código y no hay pedido a medias.
        'promo_invitar' => [
            '¿Deseas hacer un envío? Cuéntame qué te llevamos y a dónde 🏍️',
            '¿Te gustaría mandar algo hoy? Dime qué enviamos y a dónde 🏍️',
        ],
        'promo_se_acabo_al_confirmar' => [
            'La promoción {codigo} se acaba de terminar, así que tu envío va a su precio normal. Te dejo el resumen:',
            'Uy, la promoción {codigo} se acaba de terminar y tu envío va a su precio normal. Este es el resumen:',
        ],
        // spec tenant/045, RN-79 y RN-80.
        'incluye_tarifa_nocturna' => [
            'Incluye tarifa nocturna',
        ],
        'precio_cambio_horario' => [
            'Ya cambió el horario y el precio de tu envío es otro. Te dejo el resumen actualizado:',
            'Como ya cambió el horario, tu envío tiene otro precio. Este es el resumen actualizado:',
        ],
        'resumen_avisos' => [
            'Te aviso por aquí cómo va tu envío. Si no quieres avisos, escribe BAJA.',
        ],
        'baja' => [
            'Listo, ya no te escribiremos para avisos ni promociones. Si cambias de opinión, escribe ALTA.',
        ],
        'alta' => [
            '¡Listo! Te volveremos a avisar por aquí cómo van tus envíos.',
        ],

        // Avisos de estado (RN-47).
        // spec tenant/043, §7 y D-06: sin el teléfono del repartidor; se le contacta desde el mapa.
        'aviso_asignado' => [
            "🏍️ ¡Ya tenemos moto! {repartidor} va por el paquete de tu envío {folio}.\nSíguelo en el mapa; desde ahí puedes llamarle o escribirle.\n{enlace}",
            "🏍️ {repartidor} ya va por el paquete de tu envío {folio}.\nMíralo en el mapa y, si lo necesitas, llámale o escríbele desde ahí.\n{enlace}",
        ],
        'avisale_a' => [
            '📲 Avísale a {destinatario}: {enlace}',
            '📲 Mándale los datos a {destinatario}: {enlace}',
        ],
        // spec tenant/043, RN-20: "¿dónde va mi envío?".
        'donde_va_enlace' => [
            'Tu envío {folio} lo puedes seguir aquí, en el mapa: {enlace}',
            'Aquí ves dónde va tu envío {folio}: {enlace}',
        ],
        'donde_va_buscando' => [
            'Todavía estamos buscando repartidor para tu envío {folio}; te mando el enlace en cuanto lo tengamos.',
            'Tu envío {folio} aún espera repartidor. En cuanto alguien lo tome te mando el enlace para seguirlo.',
        ],
        // spec tenant/043 v1.1: un programado que todavía no se publica.
        'donde_va_programado' => [
            'Tu envío {folio} está programado para {cuando}. Te mando el enlace en cuanto un repartidor lo tome.',
        ],
        'donde_va_sin_envios' => [
            'Por ahora no tienes envíos en curso.',
            'No veo envíos tuyos en camino en este momento.',
        ],
        'aviso_en_camino' => [
            '📦 Tu envío {folio} ya va en camino con {destinatario}.',
            '📦 ¡Va en camino! Tu envío {folio} ya salió rumbo a {destinatario}.',
        ],
        'aviso_entregado' => [
            '✅ Tu envío {folio} ya fue entregado. ¡Gracias!',
            '✅ ¡Entregado! Tu envío {folio} ya llegó con {destinatario}.',
        ],
        'aviso_cancelado' => [
            'Tu envío {folio} se canceló. {contacto}',
        ],
        'aviso_incidencia' => [
            'Hubo un problema con tu envío {folio}. {contacto}',
        ],
        'aviso_en_regreso' => [
            '{destinatario} no pagó, así que el repartidor te regresa el paquete del envío {folio}. Al recibirlo le pagas {total}.',
        ],
        'aviso_devuelto' => [
            'El paquete de tu envío {folio} ya te fue devuelto.',
        ],

        // spec tenant/049, RN-06: la bienvenida comercial para quien todavía no es cliente.
        'venta_bienvenida' => [
            "¡{momento}! 😊 Bienvenido a {flotilla} 🐼🛵\n\nSomos un servicio de motomandados. Te ayudamos a enviar y recibir {cosas} directamente desde WhatsApp.\n\nPuedes conocer el precio antes de solicitar tu envío y seguir el recorrido de tu repartidor en tiempo real.\n\n¿En qué podemos ayudarte?",
            "¡{momento}! 😊 Qué gusto que escribas a {flotilla} 🐼🛵\n\nSomos un servicio de motomandados: enviamos y recibimos {cosas}, todo desde WhatsApp.\n\nTe digo el precio antes de que pidas y puedes seguir a tu repartidor en tiempo real.\n\n¿En qué te ayudo?",
        ],
        // RN-06: si el bot acaba de hablar con él, sin repetir toda la bienvenida.
        'venta_en_que_ayudo' => [
            '¿En qué te puedo ayudar? 😊',
            'Cuéntame, ¿en qué te ayudo? 😊',
        ],
        // RN-09.
        'venta_como_funciona' => [
            "¡Claro! 😊 Con {flotilla} puedes solicitar un motomandado sin salir de este chat.\n\n📍 Me dices dónde recogemos tu paquete.\n🏠 Me indicas dónde debemos entregarlo.\n💰 Te doy el precio antes de confirmar.\n🛵 Un repartidor recoge tu paquete y lo lleva a su destino.\n📲 Puedes seguir su recorrido en tiempo real.\n\nNo necesitas descargar ninguna aplicación.\n\n¿Te gustaría que hiciéramos una prueba juntos? Podemos simular un envío para que conozcas todo el proceso, sin gastar un solo peso y sin movilizar a ningún repartidor.",
        ],
        // RN-10.
        'venta_otra_pregunta' => [
            '¡Claro! ¿Qué te gustaría saber? 😊',
            'Con gusto, ¿qué te gustaría saber? 😊',
        ],
        'venta_algo_mas' => [
            '¿Te ayudo con algo más? 😊',
            '¿Hay algo más en lo que te pueda ayudar? 😊',
        ],
        // RN-12 a RN-15.
        'venta_precios' => [
            "¡Claro! 😊 En {flotilla} la tarifa va por distancia:\n\n{lineas}\n\nSiempre te digo el precio exacto antes de confirmar.",
        ],
        'venta_precios_cotizar' => [
            '¿Te gustaría cotizar un envío?',
        ],
        // RN-19.
        'cotizar_recogida' => [
            '¿Dónde recogemos? 📍 Puedes escribirme la dirección o compartir tu ubicación.',
            '¿De dónde sale el envío? 📍 Escríbeme la dirección o compárteme la ubicación.',
        ],
        'cotizar_recogida_ofrecida' => [
            "¿Recogemos en la misma dirección de la vez pasada?\n{negocio}📍 {direccion}",
        ],
        'cotizar_entrega' => [
            '¿A qué dirección deseas realizar el envío? 🏠',
            '¿A dónde lo llevamos? 🏠',
        ],
        // RN-22.
        'cotizar_otra_entrega' => [
            '¿A qué dirección la cotizamos ahora? 🏠',
        ],
        // RN-21.
        'cotizacion' => [
            "🐼 COTIZACIÓN\n\n📍 Recogida: {recogida}\n🏠 Entrega: {entrega}\n🛵 {distancia}\n💰 {precio}\n\n¿Te gustaría solicitar tu motomandado?",
        ],
        // RN-24.
        'cotizacion_solo' => [
            "¡Claro! 😊 Puedes cotizar todos los envíos que necesites, sin costo ni compromiso.\n\nCuando necesites otra cotización, solo escríbeme «Quiero cotizar».\n\n{despedida}",
        ],
        // RN-27.
        'prueba_inicio' => [
            "🧪 Modo de simulación\n\n¡Excelente! 🐼 Vamos a simular tu primer motomandado.\n\nTe voy a guiar paso a paso, como si estuvieras solicitando un envío real. No tendrás que pagar nada ni se movilizará ningún repartidor.\n\n¿Qué te gustaría hacer?",
        ],
        // RN-29, punto 2: la primera pregunta de la comida en una prueba.
        'prueba_comida_negocio' => [
            '¡Perfecto! 🍔🛵 Imaginemos que tienes un negocio de comida y acabas de recibir un pedido de uno de tus clientes. ¿Cuál es tu nombre y el nombre de tu negocio?',
        ],
        // RN-30.
        'prueba_cancelada' => [
            'Listo, cancelamos tu envío de prueba. Cuando quieras lo intentamos de nuevo 😊',
        ],
        // RN-33.
        'prueba_ya_completada' => [
            'Ese envío de prueba ya quedó completado 😊',
        ],
        // RN-34.
        'prueba_felicidades' => [
            "¡Felicidades{nombre}! 🎉🐼 Acabas de completar tu primer envío de prueba con {flotilla}.\n\nAsí podrías conocer el estado de tus envíos:\n\n✅ Solicitud recibida.\n🔎 Buscando repartidor.\n📦 Recogida del {cosa}.\n🛵 En camino.\n🏠 Entregado.\n\nEn un envío real, podrás seguir el recorrido del repartidor y compartir el seguimiento con {quien}.\n\n{beneficios}\n\n¿Qué te pareció? ¿Te gustaría comenzar a utilizar {flotilla}{en_negocio}?",
        ],
        // RN-55: un bloque por tipo de cliente.
        'beneficios_restaurante' => [
            "Lo mejor es que puedes dedicarte a preparar y vender sin preocuparte por las entregas:\n• No necesitas repartidores propios.\n• Conoces el precio antes de confirmar.\n• Pides tus envíos desde WhatsApp.\n• El repartidor puede cobrarle el pedido a tu cliente.",
        ],
        'beneficios_vendedor' => [
            "Ideal para tus ventas por redes:\n• Cotizas antes de cerrar la venta.\n• Entregas locales el mismo día.\n• El repartidor puede cobrarle el producto a tu cliente.\n• Todo desde WhatsApp.",
        ],
        'beneficios_particular' => [
            "Así de fácil:\n• Envías y recibes paquetes y documentos.\n• Conoces el precio antes de confirmar.\n• Todo desde WhatsApp, sin descargar nada.",
        ],
        'despedida_restaurante' => ['¡Mucho éxito con tu negocio! 🌮🛵'],
        'despedida_vendedor' => ['¡Que vendas mucho! 🛍️🛵'],
        'despedida_particular' => ['¡Aquí estamos cuando lo necesites! 🐼🛵'],
        // RN-40.
        'venta_dudas' => [
            '¡Claro! Pregúntame lo que quieras 😊',
        ],
        'venta_te_gustaria_comenzar' => [
            '¿Te gustaría comenzar?',
        ],
        // RN-41.
        'venta_solo_info' => [
            "¡Por supuesto{nombre}! 😊 Muchas gracias por conocer {flotilla}.\n\nCuando necesites {que}, solo tienes que regresar a este chat y escribir «Quiero un envío».\n\nGuarda nuestro número para tenernos a la mano.\n\n{despedida}",
        ],
        // RN-36 a RN-39.
        'registro_corto' => [
            "¡Qué gusto! 😊 ¿Te registro con estos datos?\n\n{lineas}",
        ],
        'registro_pide_nombre' => [
            '¡Qué gusto! 😊 Para registrarte, ¿cómo te llamas?',
        ],
        'registro_corregir' => [
            'Claro, ¿qué cambiamos? Dímelo con tus palabras.',
        ],
        'registro_no_entendi' => [
            'No alcancé a ver qué cambiamos 😅 Dime tu nombre, tu negocio o tu dirección como deban quedar.',
        ],
        'registro_listo' => [
            '¡Listo, ya quedaste registrado! 🎉 ¿Hacemos tu primer envío real?',
        ],
        'ya_registrado' => [
            '¡Ya estás registrado con nosotros! 😊 ¿Hacemos un envío?',
        ],
        'venta_mas_tarde' => [
            '¡Perfecto! Cuando lo necesites, escríbeme «Quiero un envío» 😊',
        ],
        // RN-43 y RN-44.
        'retomar_comercial' => [
            '¡Qué gusto verte de nuevo{nombre}! 😊 La última vez íbamos en tu {que}. ¿Lo terminamos?',
        ],
        'retomar_no' => [
            '¡Va! Aquí lo guardo por si quieres retomarlo después 😊',
        ],

        'contacto_con_telefono' => [
            'Puedes hablar con una persona de la flotilla al {telefono}.',
        ],
        'contacto_sin_telefono' => [
            'Por ahora no hay una persona disponible por este medio; comunícate directamente con la flotilla.',
        ],
    ];

    /** spec tenant/049, RN-29: si hay una versión propia de la frase (la de la prueba, por ejemplo). */
    public function existe(string $clave): bool
    {
        return isset(self::FRASES[$clave]);
    }

    /**
     * @param  array<string, string>  $variables
     * @param  string|null  $evitar  El último mensaje del bot: no se elige una versión que ya venga en él (RN-62).
     */
    public function decir(string $clave, array $variables = [], ?string $evitar = null): string
    {
        $versiones = array_map(fn (string $version) => strtr($version, array_combine(
            array_map(fn (string $nombre) => '{'.$nombre.'}', array_keys($variables)),
            array_values($variables),
        ) ?: []), self::FRASES[$clave]);

        if ($evitar !== null && $evitar !== '') {
            $distintas = array_values(array_filter($versiones, fn (string $version) => ! str_contains($evitar, $version)));
            $versiones = $distintas === [] ? $versiones : $distintas;
        }

        return config('services.whatsapp.frases_al_azar', true) ? Arr::random($versiones) : $versiones[0];
    }

    /**
     * spec tenant/031 v1.9, RN-101: los 3 saludos de entrada se usan en orden por visita, no al azar,
     * para que dos visitas seguidas nunca repitan saludo.
     */
    private const SALUDOS_DE_VISITA = [
        '¡Hola{nombre}! {momento} 😊 Qué gusto que nos escribas, aquí {flotilla} para lo que necesites mover.',
        '¡{momento}{nombre}! 👋 Qué bueno saludarte. Aquí estamos para echarte la mano con tus envíos 🏍️',
        '¡Hola, hola{nombre}! {momento} 🙌 Gracias por escribirle a {flotilla}, aquí andamos para ayudarte.',
    ];

    /** RN-36: el saludo según la hora de la flotilla. */
    public function saludo(): string
    {
        return '¡Hola! '.$this->momentoDelDia().'.';
    }

    /** "Buenos días", "Buenas tardes" o "Buenas noches", en la hora de la flotilla. */
    public function momentoDelDia(): string
    {
        $hora = (int) now()->setTimezone(HoraOperacion::zona())->format('G');

        return match (true) {
            $hora >= 5 && $hora < 12 => 'Buenos días',
            $hora >= 12 && $hora < 19 => 'Buenas tardes',
            default => 'Buenas noches',
        };
    }

    /**
     * RN-101: el saludo de la visita número `$visita` (1, 2, 3, 4…), con el nombre del cliente si
     * ya está registrado.
     */
    public function saludoDeVisita(int $visita, ?string $nombre, string $flotilla): string
    {
        $version = self::SALUDOS_DE_VISITA[(max(1, $visita) - 1) % count(self::SALUDOS_DE_VISITA)];

        return strtr($version, [
            '{nombre}' => $nombre !== null && $nombre !== '' ? ", {$nombre}" : '',
            '{momento}' => $this->momentoDelDia(),
            '{flotilla}' => $flotilla !== '' ? $flotilla : 'la flotilla',
        ]);
    }

    public function contacto(?string $telefonoFlotilla): string
    {
        return $telefonoFlotilla !== null && $telefonoFlotilla !== ''
            ? $this->decir('contacto_con_telefono', ['telefono' => $telefonoFlotilla])
            : $this->decir('contacto_sin_telefono');
    }
}
