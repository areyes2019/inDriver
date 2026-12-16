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
        'bienvenida' => [
            "Claro que sí, con gusto te mando una moto 🏍️\n\nPásame estos datos:\n• ¿Qué vamos a enviar?\n• ¿Quién recibe? (nombre y teléfono)\n• ¿A dónde se lo llevamos?\n• ¿Dónde lo recogemos?\n• ¿Quién paga el envío, tú o quien recibe?",
            "¡Con mucho gusto te ayudo con tu envío! 🏍️\n\nNomás dime:\n• Qué vamos a enviar\n• Nombre y teléfono de quien recibe\n• Dirección de entrega\n• Dirección donde recogemos\n• Quién paga el envío",
        ],
        // RN-35: a un saludo solo se le contesta el saludo y se pregunta en qué se ayuda.
        'en_que_ayudo' => [
            '¿Qué vamos a enviar hoy? 🏍️',
            '¿En qué te ayudo? ¿Mandamos algo hoy?',
            'Cuéntame, ¿qué te llevamos hoy?',
        ],
        // RN-77: cuando el cliente se despide y la IA no dio reacción.
        'despedida' => [
            '¡Con gusto! Aquí estamos cuando lo necesites 🏍️',
            '¡Va! Cuando quieras mandar algo, aquí estamos 🙂',
            '¡Gracias por escribir! Aquí andamos cuando lo ocupes 🏍️',
        ],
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

        'destinatario_nombre' => [
            '¿Cómo se llama la persona que recibe el paquete?',
            '¿A nombre de quién va el paquete?',
            '¿Quién lo va a recibir?',
        ],
        'entrega' => [
            '¿En qué calle y número vive {nombre}, y en qué colonia?',
            '¿A qué dirección se lo llevamos a {nombre}? Calle, número y colonia, porfa.',
            '¿Y la dirección de {nombre}? Con calle, número y colonia.',
        ],
        'entrega_sin_nombre' => [
            '¿A qué dirección lo llevamos? Calle, número y colonia, porfa.',
            '¿En qué calle, número y colonia lo entregamos?',
        ],
        'destinatario_telefono' => [
            '¿A qué número le marcamos a {nombre} si hace falta?',
            '¿Me pasas el teléfono de {nombre}, por si el repartidor necesita llamarle?',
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
            'No encontré bien «{texto}» en el mapa. ¿Me la pasas con calle, número y colonia?',
            'Mmm, «{texto}» no me sale exacta. ¿Me das calle, número y colonia, porfa?',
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
            'Ya casi. ¿Cómo te llamas, para anotarte?',
            'Una última cosa: ¿a nombre de quién anoto el pedido?',
        ],
        'cliente_telefono' => [
            '¿Me pasas tu teléfono a 10 dígitos, para anotarte?',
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
            'Para programarlo necesito al menos media hora. ¿A qué hora lo quieres? Si es para ya, dime "lo antes posible".',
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
        'persona' => [
            'Claro, ya le aviso a alguien de la flotilla para que te conteste por aquí.',
            'Va, en un momento te escribe una persona de la flotilla por aquí.',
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
            'Listo, ya no te mandaremos avisos de tus envíos. Si los quieres de nuevo, escribe ALTA.',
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

        'contacto_con_telefono' => [
            'Puedes hablar con una persona de la flotilla al {telefono}.',
        ],
        'contacto_sin_telefono' => [
            'Por ahora no hay una persona disponible por este medio; comunícate directamente con la flotilla.',
        ],
    ];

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

    /** RN-36: el saludo según la hora de la flotilla. */
    public function saludo(): string
    {
        $hora = (int) now()->setTimezone(HoraOperacion::zona())->format('G');

        return match (true) {
            $hora >= 5 && $hora < 12 => '¡Hola! Buenos días.',
            $hora >= 12 && $hora < 19 => '¡Hola! Buenas tardes.',
            default => '¡Hola! Buenas noches.',
        };
    }

    public function contacto(?string $telefonoFlotilla): string
    {
        return $telefonoFlotilla !== null && $telefonoFlotilla !== ''
            ? $this->decir('contacto_con_telefono', ['telefono' => $telefonoFlotilla])
            : $this->decir('contacto_sin_telefono');
    }
}
