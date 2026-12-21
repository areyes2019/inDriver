<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

/**
 * Lo que aporta o cambia el mensaje nuevo del cliente, según la IA (spec tenant/031, RN-22 y D18).
 *
 * Es dato no confiable: quien lo use lo vuelve a validar (RN-23). Un campo vacío o `no_dicho`
 * significa "el mensaje no lo menciona", no "bórralo".
 */
final readonly class ExtraccionPedido
{
    public const INTENCION_PEDIDO = 'pedido_envio';

    public const INTENCION_CONFIRMAR = 'confirmar';

    public const INTENCION_CANCELAR = 'cancelar';

    public const INTENCION_PERSONA = 'hablar_con_persona';

    public const INTENCION_OTRA = 'otra';

    /** RN-63: un saludo o plática sin datos no es "no te entendí". */
    public const INTENCION_SALUDO = 'saludo_o_charla';

    /** RN-77: el cliente se despide o deja el envío para después; el bot no insiste. */
    public const INTENCION_DESPEDIDA = 'despedida';

    /** spec tenant/042, RN-07: una duda sobre el servicio que no está en las preguntas frecuentes. */
    public const INTENCION_SIN_RESPUESTA = 'pregunta_no_frecuente';

    /** spec tenant/031 v1.9, RN-108: algo sobre el envío que ya está en curso ("es el portón negro"). */
    public const INTENCION_SOBRE_ENVIO = 'sobre_envio_activo';

    /** RN-111: "márcame", "que me llame el repartidor". */
    public const INTENCION_LLAMADA = 'pide_llamada';

    /** RN-133: que el repartidor compre algo; fuera de esta versión, pasa a una persona. */
    public const INTENCION_COMPRA = 'compra_por_encargo';

    /** spec tenant/049, §15: quiere probar el servicio con un envío de prueba. */
    public const INTENCION_PRUEBA = 'iniciar_prueba';

    /** spec tenant/049, RN-18: quiere saber cuánto costaría un envío, sin pedirlo. */
    public const INTENCION_COTIZAR = 'cotizar';

    /** spec tenant/049, RN-36: quiere registrarse o empezar a usar el servicio. */
    public const INTENCION_REGISTRARSE = 'registrarse';

    /** spec tenant/049, RN-45: dentro de una prueba o cotización, ya quiere un envío de verdad. */
    public const INTENCION_ENVIO_REAL = 'envio_real';

    /** spec tenant/049, RN-54. */
    public const TIPOS_CLIENTE = ['restaurante', 'vendedor', 'particular'];

    /** RN-104: el cliente manda algo desde su lugar. */
    public const SENTIDO_ENVIAR = 'enviar';

    /** RN-104: el cliente quiere que le traigan algo. */
    public const SENTIDO_RECIBIR = 'recibir';

    /** spec tenant/048, RN-02: un restaurante manda un pedido de comida a su cliente. */
    public const SENTIDO_COMIDA = 'comida';

    /** spec tenant/048, RN-18: el tiempo de preparación más largo que se acepta, en minutos. */
    public const MAX_MINUTOS_PREPARACION = 180;

    /** RN-61: la reacción más larga que se acepta. */
    public const MAX_REACCION = 120;

    /** RN-64: el largo de `pedidos.descripcion_paquete`. */
    public const MAX_DESCRIPCION = 150;

    public const PAGA_REMITENTE = 'remitente';

    public const PAGA_DESTINATARIO = 'destinatario';

    public const NO_DICHO = 'no_dicho';

    public const SI = 'si';

    /** spec tenant/031, D26: "ya", "lo antes posible". */
    public const CUANDO_YA = 'ya';

    /** D26: una fecha y hora concretas en `fecha` y `hora`. */
    public const CUANDO_PROGRAMADO = 'programado';

    /** RN-66: "en la tarde", "al rato": el bot pregunta la hora exacta. */
    public const CUANDO_VAGO = 'vago';

    public const NO = 'no';

    private const INTENCIONES = [
        self::INTENCION_PEDIDO, self::INTENCION_CONFIRMAR, self::INTENCION_CANCELAR, self::INTENCION_PERSONA,
        self::INTENCION_SALUDO, self::INTENCION_DESPEDIDA, self::INTENCION_SIN_RESPUESTA, self::INTENCION_SOBRE_ENVIO,
        self::INTENCION_LLAMADA, self::INTENCION_COMPRA, self::INTENCION_OTRA,
    ];

    /** spec tenant/049, §15: solo con el agente de ventas encendido. */
    private const INTENCIONES_VENTAS = [
        self::INTENCION_PRUEBA, self::INTENCION_COTIZAR, self::INTENCION_REGISTRARSE, self::INTENCION_ENVIO_REAL,
    ];

    /** RN-123: el largo de las indicaciones de un punto. */
    public const MAX_INDICACIONES = 500;

    /**
     * RN-61: una reacción con alguna de estas palabras puede estar prometiendo tiempos, precios o
     * disponibilidad, así que no sale.
     */
    private const PALABRAS_DE_PROMESA = [
        'minuto', 'hora', 'precio', 'cuesta', 'cobra', 'pago', 'pesos', 'gratis', 'descuento', 'promo',
        'llega', 'llegar', 'camino', 'garantiz', 'prometo', 'seguro que', 'ahorita sale', 'ya sale', 'disponible',
    ];

    /**
     * spec tenant/031 v1.9, RN-134 y RN-135: el bot tutea siempre y la reacción nunca dice que un dato
     * ya quedó anotado, porque la escribe la IA antes de que el servidor lo revise.
     */
    private const PALABRAS_PROHIBIDAS = [
        'usted', 'le ayud', 'le atend', 'lo atend', 'la atend', 'su envío', 'su envio', 'su pedido', 'su paquete',
        'dígame', 'digame', 'cuénteme', 'cuenteme', 'permítame', 'permitame', 'disculpe', 'gracias a usted',
        'ya la tengo', 'ya lo tengo', 'ya los tengo', 'ya las tengo', 'ya lo anot', 'ya la anot', 'lo anotamos', 'la anotamos',
        'ya quedó', 'ya quedo', 'listo, quedó', 'quedó anotad', 'quedo anotad', 'ya está anotad', 'ya esta anotad', 'anotado',
    ];

    public function __construct(
        public string $intencion,
        public string $recogidaDireccion,
        public string $entregaDireccion,
        public string $destinatarioNombre,
        public string $destinatarioTelefono,
        public string $quienPagaEnvio,
        public string $hayCobroProducto,
        public float $importeProducto,
        public string $nombreCliente = '',
        public string $aceptaDireccionOfrecida = self::NO_DICHO,
        public string $descripcionPaquete = '',
        public string $reaccion = '',
        public string $preguntaFrecuente = '',
        public string $cuando = self::NO_DICHO,
        public string $fecha = '',
        public string $hora = '',
        public string $sentido = self::NO_DICHO,
        public string $remitenteNombre = '',
        public string $remitenteTelefono = '',
        public string $recogidaEntreCalles = '',
        public string $recogidaIndicaciones = '',
        public string $recogidaLugar = '',
        public string $recogidaZona = '',
        public string $entregaEntreCalles = '',
        public string $entregaIndicaciones = '',
        public string $entregaLugar = '',
        public string $entregaZona = '',
        public int $opcionElegida = 0,
        public string $entregaElCliente = self::NO_DICHO,
        public string $nombreNegocio = '',
        public string $comidaPagada = self::NO_DICHO,
        public ?int $minutosPreparacion = null,
        public string $horaLista = '',
        public string $tipoCliente = self::NO_DICHO,
    ) {}

    /**
     * Esquema de la salida estructurada. Sin campos nulos: "no lo menciona" es cadena vacía o
     * `no_dicho`, para que el modelo nunca tenga que inventar un valor.
     *
     * @param  bool  $conComida  spec tenant/048, RN-03: con el envío de comida apagado, la IA no puede
     *                           marcar el sentido `comida`.
     * @param  bool  $conVentas  spec tenant/049, §15: con el agente de ventas, las intenciones comerciales
     *                           y el tipo de cliente.
     * @return array<string, mixed>
     */
    public static function esquema(bool $conComida = false, bool $conVentas = false): array
    {
        $texto = fn (string $descripcion) => ['type' => 'string', 'description' => $descripcion];
        $siNo = fn (string $descripcion) => ['type' => 'string', 'enum' => [self::SI, self::NO, self::NO_DICHO], 'description' => $descripcion];

        $esquema = [
            'type' => 'object',
            'properties' => [
                'intencion' => [
                    'type' => 'string',
                    'enum' => self::INTENCIONES,
                    'description' => 'pedido_envio si da o corrige datos de un envío, o pide uno (con <envio_activo>, solo si pide claramente OTRO envío nuevo); sobre_envio_activo si hay <envio_activo> y el mensaje es sobre ese envío: una indicación, una aclaración o una petición para el repartidor ("es el portón negro", "que me marque si tiene duda", "¿ya viene?"); pide_llamada si pide que le llamen o le marquen ("llámenme", "márcame", "que me llame el repartidor"); compra_por_encargo si pide que el repartidor COMPRE algo por él ("tráeme un pollo rostizado del Costco", "cómprame una refacción"), no si es recoger algo ya pagado o apartado; confirmar si acepta el resumen ("sí", "va", "confírmalo"); cancelar si ya no quiere el envío; hablar_con_persona si pide hablar con alguien; saludo_o_charla si solo saluda, agradece o platica sin datos ("hola", "¿cómo estás?", "espérame", "ok", "gracias"); despedida si se despide o deja el envío para después ("cuando lo ocupe lo pido", "luego te escribo", "suerte", "bye", "gracias, es todo"), aunque traiga algún dato o una pregunta; pregunta_no_frecuente si pregunta algo sobre el servicio que no está en <preguntas_frecuentes>; otra en cualquier otro caso.',
                ],
                'descripcion_paquete' => $texto('Qué se va a enviar, breve y con las palabras del cliente ("un pastel", "documentos", "caja con ropa"). Vacío si el mensaje no lo dice.'),
                'pregunta_frecuente' => $texto('El id de la pregunta de <preguntas_frecuentes> que hace el cliente, copiado tal cual. Vacío si no hace ninguna de esas preguntas.'),
                'reaccion' => $texto('Acuse corto y cálido a lo que dijo el cliente, tuteándolo siempre ("te", nunca "usted" ni "le"): una frase, máximo 100 caracteres, sin preguntas, sin cifras, sin precios, sin tiempos ni promesas, sin nombres de personas y sin decir que un dato ya quedó anotado ("ya la tengo", "ya lo anoté"): eso lo dice el sistema. No comentes sobre otras personas. Vacío si el mensaje solo da datos o no hay nada que comentar.'),
                'recogida_direccion' => $texto('Solo la calle, el número, la colonia y la ciudad de donde se recoge, como las escribió el cliente, SIN calles de cruce ni referencias. Vacío si el mensaje no la menciona.'),
                'recogida_entre_calles' => $texto('Las calles de cruce de la recogida ("entre Clavel y Margarita"), sin "entre". Vacío si no las dice.'),
                'recogida_lugar' => $texto('El nombre del negocio o lugar donde se recoge, si lo nombra ("Soriana", "Farmacias Guadalajara", "Refaccionaria El Chino", "pintura Sayer"). Vacío si no nombra uno.'),
                'recogida_zona' => $texto('La pista de zona del negocio de la recogida ("por Tecnológico", "el del centro"). Vacío si no la da.'),
                'recogida_indicaciones' => $texto('Indicaciones para el repartidor en la recogida, con las palabras del cliente: referencias de dónde es ("al lado de carnitas Uruapan", "portón negro") y qué hacer ahí ("preguntar por el pedido a nombre de Francisco", "ya está pagado"). Sin las calles de cruce. Vacío si no las dice.'),
                'entrega_direccion' => $texto('Solo la calle, el número, la colonia y la ciudad donde se entrega, como las escribió el cliente, SIN calles de cruce ni referencias. Vacío si el mensaje no la menciona.'),
                'entrega_entre_calles' => $texto('Las calles de cruce de la entrega, sin "entre". Vacío si no las dice.'),
                'entrega_lugar' => $texto('El nombre del negocio o lugar donde se entrega, si lo nombra. Vacío si no nombra uno.'),
                'entrega_zona' => $texto('La pista de zona del negocio de la entrega. Vacío si no la da.'),
                'entrega_indicaciones' => $texto('Indicaciones para el repartidor en la entrega: referencias de dónde es y qué hacer ahí ("tocar fuerte", "dejar con el vigilante"). Sin las calles de cruce. Vacío si no las dice.'),
                'sentido' => [
                    'type' => 'string',
                    'enum' => $conComida
                        ? [self::SENTIDO_ENVIAR, self::SENTIDO_RECIBIR, self::SENTIDO_COMIDA, self::NO_DICHO]
                        : [self::SENTIDO_ENVIAR, self::SENTIDO_RECIBIR, self::NO_DICHO],
                    'description' => 'enviar si el cliente quiere mandar algo desde su lugar a otra persona; recibir si quiere que le traigan algo a él ("que me traigan", "recoger una pintura y traérmela"); '
                        .($conComida ? 'comida si es un restaurante o negocio de alimentos que manda un pedido de comida a su cliente ("envío comida", "soy de un restaurante", "tengo un pedido de mi negocio"); ' : '')
                        .'no_dicho si no queda claro.',
                ],
                'nombre_negocio' => $texto('Solo con <sentido> comida: el nombre del restaurante o negocio que escribe ("Pizza Dely" en "Ariana de Pizza Dely"). Vacío si no lo dice o en otro sentido.'),
                'comida_pagada' => $siNo('Solo con <sentido> comida: si si la comida ya está pagada ("ya está pagado", "ya pagó", "pagó por transferencia"); no si hay que cobrársela al cliente al entregar ("cóbrale", "es contra entrega", "hay que cobrar"); no_dicho en otro caso.'),
                'minutos_preparacion' => [
                    'type' => 'integer',
                    'description' => 'Solo con <sentido> comida: en cuántos minutos estará lista la comida para recogerla. "ya está listo" es 0, "en 15" es 15, "20 min" es 20, "media hora" es 30, "una hora" es 60, "hora y media" es 90. -1 si no lo dice o si da una hora exacta.',
                ],
                'hora_lista' => $texto('Solo con <sentido> comida: si dice una hora exacta en que estará lista la comida ("a las 3"), esa hora en formato de 24 horas HH:MM, calculada con <ahora>. Vacío en otro caso.'),
                'remitente_nombre' => $texto('Nombre de quien entrega el paquete en la recogida (persona o negocio). Vacío si el mensaje no lo menciona.'),
                'remitente_telefono' => $texto('Teléfono de quien entrega el paquete en la recogida, solo dígitos. Vacío si el mensaje no lo menciona.'),
                'entrega_el_cliente' => $siNo('Solo con <sentido> enviar: si si el cliente dice que él mismo le da el paquete al repartidor ("yo", "yo lo entrego", "yo mismo", "aquí estoy yo"); no si dice que lo entrega otra persona ("mi hermana", "lo tiene Rosa"); no_dicho en otro caso o con <sentido> recibir.'),
                'opcion_elegida' => [
                    'type' => 'integer',
                    'description' => 'Si en <pregunta> el negocio ofreció opciones numeradas y el cliente elige una ("la 2", "la primera", "la de Tecnológico"), su número. 0 en otro caso.',
                ],
                'destinatario_nombre' => $texto('Nombre de quien recibe el paquete en la entrega. Con <sentido> recibir quien recibe es el cliente: vacío salvo que diga que lo recibe otra persona. Vacío si el mensaje no lo menciona.'),
                'destinatario_telefono' => $texto('Teléfono de quien recibe, solo dígitos. Vacío si el mensaje no lo menciona.'),
                'quien_paga_envio' => [
                    'type' => 'string',
                    'enum' => [self::PAGA_REMITENTE, self::PAGA_DESTINATARIO, self::NO_DICHO],
                    'description' => 'remitente si paga quien entrega el paquete en la recogida; destinatario si paga quien lo recibe en la entrega; no_dicho si el mensaje no lo dice. Con <sentido> enviar, el cliente es el remitente ("yo pago" = remitente); con recibir, el cliente es el destinatario ("yo pago" = destinatario).',
                ],
                'hay_cobro_producto' => $siNo('si cuando el repartidor debe cobrarle a quien recibe el precio de un producto además del envío; no si dice que no hay nada más que cobrar ("solo el envío", "ya está pagado"); no_dicho si el mensaje no lo dice.'),
                'importe_producto' => [
                    'type' => 'number',
                    'description' => 'Precio del producto a cobrar a quien recibe, en pesos. 0 si el mensaje no lo dice.',
                ],
                'nombre_cliente' => $texto('El nombre del propio cliente, solo si el negocio se lo preguntó y lo contesta. Vacío en otro caso.'),
                'acepta_direccion_ofrecida' => $siNo('Si el negocio ofreció una dirección guardada para recoger: si si la acepta, no si la rechaza. no_dicho en otro caso.'),
                'cuando' => [
                    'type' => 'string',
                    'enum' => [self::CUANDO_YA, self::CUANDO_PROGRAMADO, self::CUANDO_VAGO, self::NO_DICHO],
                    'description' => 'Para cuándo quiere el envío. ya si lo quiere lo antes posible ("ya", "ahorita", "en cuanto se pueda"); programado si da un día y una hora concretos o que se calculan ("hoy a las 11", "mañana a las 4", "en dos horas"); vago si da un momento sin hora exacta ("en la tarde", "al rato", "mañana temprano"); no_dicho si el mensaje no habla de cuándo.',
                ],
                'fecha' => $texto('Con cuando = programado, el día en formato AAAA-MM-DD, calculado con <ahora>. Vacío en otro caso.'),
                'hora' => $texto('Con cuando = programado, la hora en formato de 24 horas HH:MM, calculada con <ahora>. Vacío en otro caso.'),
            ],
            'required' => [
                'intencion', 'recogida_direccion', 'entrega_direccion', 'destinatario_nombre', 'destinatario_telefono',
                'quien_paga_envio', 'hay_cobro_producto', 'importe_producto', 'nombre_cliente', 'acepta_direccion_ofrecida',
                'descripcion_paquete', 'reaccion', 'pregunta_frecuente', 'cuando', 'fecha', 'hora', 'sentido',
                'remitente_nombre', 'remitente_telefono', 'recogida_entre_calles', 'recogida_lugar', 'recogida_zona',
                'recogida_indicaciones', 'entrega_entre_calles', 'entrega_lugar', 'entrega_zona', 'entrega_indicaciones',
                'opcion_elegida', 'entrega_el_cliente', 'nombre_negocio', 'comida_pagada', 'minutos_preparacion', 'hora_lista',
            ],
            'additionalProperties' => false,
        ];

        if (! $conVentas) {
            return $esquema;
        }

        $esquema['properties']['intencion']['enum'] = [...self::INTENCIONES, ...self::INTENCIONES_VENTAS];
        $esquema['properties']['intencion']['description'] .= ' iniciar_prueba si quiere probar el servicio o hacer un envío de prueba o una demostración; cotizar si quiere saber cuánto costaría un envío entre dos lugares sin pedirlo todavía; registrarse si quiere registrarse, darse de alta o empezar a usar el servicio; envio_real si <modo> es prueba o cotizacion y dice que ya quiere un envío de verdad.';
        $esquema['properties']['tipo_cliente'] = [
            'type' => 'string',
            'enum' => [...self::TIPOS_CLIENTE, self::NO_DICHO],
            'description' => 'restaurante si tiene un negocio de comida; vendedor si vende productos (tienda, redes sociales, catálogo); particular si el envío es personal; no_dicho si no queda claro.',
        ];
        $esquema['required'][] = 'tipo_cliente';

        // spec tenant/049 v1.2, RN-29 bis: el nombre y el negocio de quien escribe, aunque nadie los
        // haya preguntado; el servidor solo los usa en una prueba, una cotización o con un prospecto.
        $esquema['properties']['nombre_cliente']['description'] = 'El nombre de la persona que escribe, si lo dice en cualquier momento, aunque no se le haya preguntado ("soy Ana", "Ana de Tacos El Güero", "me llamo Luis"). Nunca el de quien recibe ni el de otra persona que entrega el paquete. Vacío si no lo dice.';
        $esquema['properties']['nombre_negocio']['description'] = 'El nombre del negocio de la persona que escribe, en cualquier sentido y aunque no se le haya preguntado ("Tacos El Güero" en "Ana de Tacos El Güero", "Boutique Lu" en "vendo ropa por Face, Boutique Lu"). Nunca un negocio donde se recoge o se entrega que no sea suyo. Vacío si no lo dice.';

        return $esquema;
    }

    /**
     * Valores fuera de la lista se tratan como "no lo menciona": el esquema los impide, pero el
     * resultado sigue siendo dato no confiable (RN-23).
     *
     * @param  array<string, mixed>  $datos
     */
    public static function desdeArreglo(array $datos): self
    {
        $texto = fn (string $clave): string => is_string($datos[$clave] ?? null) ? mb_substr(trim($datos[$clave]), 0, 200) : '';
        $largo = fn (string $clave): string => is_string($datos[$clave] ?? null) ? mb_substr(trim($datos[$clave]), 0, self::MAX_INDICACIONES) : '';
        $opcion = fn (string $clave, array $validas): string => in_array($datos[$clave] ?? null, $validas, true)
            ? $datos[$clave]
            : self::NO_DICHO;

        $intencion = $datos['intencion'] ?? null;
        $importe = $datos['importe_producto'] ?? 0;
        $cuando = in_array($datos['cuando'] ?? null, [self::CUANDO_YA, self::CUANDO_PROGRAMADO, self::CUANDO_VAGO], true)
            ? $datos['cuando']
            : self::NO_DICHO;
        $fecha = $texto('fecha');
        $hora = $texto('hora');

        // RN-23: una fecha u hora mal formada no se adivina; se pregunta como una hora vaga.
        if ($cuando === self::CUANDO_PROGRAMADO && ! self::fechaYHoraValidas($fecha, $hora)) {
            $cuando = self::CUANDO_VAGO;
        }

        if ($cuando !== self::CUANDO_PROGRAMADO) {
            $fecha = $hora = '';
        }

        return new self(
            intencion: in_array($intencion, [...self::INTENCIONES, ...self::INTENCIONES_VENTAS], true) ? $intencion : self::INTENCION_OTRA,
            recogidaDireccion: $texto('recogida_direccion'),
            entregaDireccion: $texto('entrega_direccion'),
            destinatarioNombre: $texto('destinatario_nombre'),
            destinatarioTelefono: preg_replace('/\D+/', '', $texto('destinatario_telefono')) ?? '',
            quienPagaEnvio: $opcion('quien_paga_envio', [self::PAGA_REMITENTE, self::PAGA_DESTINATARIO]),
            hayCobroProducto: $opcion('hay_cobro_producto', [self::SI, self::NO]),
            importeProducto: is_numeric($importe) && $importe > 0 && $importe < 1_000_000 ? round((float) $importe, 2) : 0.0,
            nombreCliente: $texto('nombre_cliente'),
            aceptaDireccionOfrecida: $opcion('acepta_direccion_ofrecida', [self::SI, self::NO]),
            descripcionPaquete: mb_substr($texto('descripcion_paquete'), 0, self::MAX_DESCRIPCION),
            reaccion: self::reaccionSegura(is_string($datos['reaccion'] ?? null) ? $datos['reaccion'] : ''),
            preguntaFrecuente: mb_substr($texto('pregunta_frecuente'), 0, 60),
            cuando: $cuando,
            fecha: $fecha,
            hora: $hora,
            sentido: $opcion('sentido', [self::SENTIDO_ENVIAR, self::SENTIDO_RECIBIR, self::SENTIDO_COMIDA]),
            remitenteNombre: $texto('remitente_nombre'),
            remitenteTelefono: preg_replace('/\D+/', '', $texto('remitente_telefono')) ?? '',
            recogidaEntreCalles: $texto('recogida_entre_calles'),
            recogidaIndicaciones: $largo('recogida_indicaciones'),
            recogidaLugar: $texto('recogida_lugar'),
            recogidaZona: $texto('recogida_zona'),
            entregaEntreCalles: $texto('entrega_entre_calles'),
            entregaIndicaciones: $largo('entrega_indicaciones'),
            entregaLugar: $texto('entrega_lugar'),
            entregaZona: $texto('entrega_zona'),
            opcionElegida: is_int($datos['opcion_elegida'] ?? null) && $datos['opcion_elegida'] > 0 && $datos['opcion_elegida'] <= 10 ? $datos['opcion_elegida'] : 0,
            entregaElCliente: $opcion('entrega_el_cliente', [self::SI, self::NO]),
            nombreNegocio: mb_substr($texto('nombre_negocio'), 0, 120),
            comidaPagada: $opcion('comida_pagada', [self::SI, self::NO]),
            minutosPreparacion: is_int($datos['minutos_preparacion'] ?? null) && $datos['minutos_preparacion'] >= 0 ? $datos['minutos_preparacion'] : null,
            horaLista: preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $texto('hora_lista')) === 1 ? $texto('hora_lista') : '',
            tipoCliente: $opcion('tipo_cliente', self::TIPOS_CLIENTE),
        );
    }

    private static function fechaYHoraValidas(string $fecha, string $hora): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fecha, $partes) !== 1
            || ! checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1])) {
            return false;
        }

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hora) === 1;
    }

    /**
     * RN-61: la reacción es lo único que la IA redacta, así que solo sale si es corta, no pregunta
     * nada y no trae cifras, dinero, enlaces ni promesas. Si no pasa, el bot usa solo su frase fija.
     */
    public static function reaccionSegura(string $reaccion): string
    {
        $reaccion = trim((string) preg_replace('/\s+/u', ' ', $reaccion));
        $minusculas = mb_strtolower($reaccion);

        $insegura = $reaccion === ''
            || mb_strlen($reaccion) > self::MAX_REACCION
            || preg_match('/[\d$?¿@<>{}]|https?:|www\.|\.com|\.mx/u', $reaccion) === 1
            || array_filter(self::PALABRAS_DE_PROMESA, fn (string $palabra) => str_contains($minusculas, $palabra)) !== []
            || array_filter(self::PALABRAS_PROHIBIDAS, fn (string $palabra) => str_contains($minusculas, $palabra)) !== [];

        return $insegura ? '' : $reaccion;
    }

    /** ¿El mensaje trae algún dato del envío? */
    public function traeDatos(): bool
    {
        return $this->recogidaDireccion !== '' || $this->entregaDireccion !== '' || $this->destinatarioNombre !== ''
            || $this->destinatarioTelefono !== '' || $this->quienPagaEnvio !== self::NO_DICHO
            || $this->hayCobroProducto !== self::NO_DICHO || $this->importeProducto > 0 || $this->nombreCliente !== ''
            || $this->aceptaDireccionOfrecida !== self::NO_DICHO || $this->descripcionPaquete !== ''
            || $this->cuando !== self::NO_DICHO || $this->remitenteNombre !== '' || $this->remitenteTelefono !== ''
            || $this->recogidaLugar !== '' || $this->entregaLugar !== '' || $this->recogidaIndicaciones !== ''
            || $this->entregaIndicaciones !== '' || $this->nombreNegocio !== '' || $this->comidaPagada !== self::NO_DICHO
            || $this->minutosPreparacion !== null || $this->horaLista !== '';
    }
}
