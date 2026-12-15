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
        self::INTENCION_SALUDO, self::INTENCION_DESPEDIDA, self::INTENCION_SIN_RESPUESTA, self::INTENCION_OTRA,
    ];

    /**
     * RN-61: una reacción con alguna de estas palabras puede estar prometiendo tiempos, precios o
     * disponibilidad, así que no sale.
     */
    private const PALABRAS_DE_PROMESA = [
        'minuto', 'hora', 'precio', 'cuesta', 'cobra', 'pago', 'pesos', 'gratis', 'descuento', 'promo',
        'llega', 'llegar', 'camino', 'garantiz', 'prometo', 'seguro que', 'ahorita sale', 'ya sale', 'disponible',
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
    ) {}

    /**
     * Esquema de la salida estructurada. Sin campos nulos: "no lo menciona" es cadena vacía o
     * `no_dicho`, para que el modelo nunca tenga que inventar un valor.
     *
     * @return array<string, mixed>
     */
    public static function esquema(): array
    {
        $texto = fn (string $descripcion) => ['type' => 'string', 'description' => $descripcion];
        $siNo = fn (string $descripcion) => ['type' => 'string', 'enum' => [self::SI, self::NO, self::NO_DICHO], 'description' => $descripcion];

        return [
            'type' => 'object',
            'properties' => [
                'intencion' => [
                    'type' => 'string',
                    'enum' => self::INTENCIONES,
                    'description' => 'pedido_envio si da o corrige datos de un envío, o pide uno; confirmar si acepta el resumen ("sí", "va", "confírmalo"); cancelar si ya no quiere el envío; hablar_con_persona si pide hablar con alguien; saludo_o_charla si solo saluda, agradece o platica sin datos ("hola", "¿cómo estás?", "espérame", "ok", "gracias"); despedida si se despide o deja el envío para después ("cuando lo ocupe lo pido", "luego te escribo", "suerte", "bye", "gracias, es todo"), aunque traiga algún dato o una pregunta; pregunta_no_frecuente si pregunta algo sobre el servicio que no está en <preguntas_frecuentes>; otra en cualquier otro caso.',
                ],
                'descripcion_paquete' => $texto('Qué se va a enviar, breve y con las palabras del cliente ("un pastel", "documentos", "caja con ropa"). Vacío si el mensaje no lo dice.'),
                'pregunta_frecuente' => $texto('El id de la pregunta de <preguntas_frecuentes> que hace el cliente, copiado tal cual. Vacío si no hace ninguna de esas preguntas.'),
                'reaccion' => $texto('Reacción corta y cálida a lo que dijo el cliente, como la diría una persona de la flotilla por WhatsApp: una o dos frases, máximo 100 caracteres, sin preguntas, sin cifras, sin precios, sin tiempos ni promesas. Si te piden saludar, incluye el saludo indicado. Vacío si no hace falta reaccionar.'),
                'recogida_direccion' => $texto('Dirección donde se recoge, como la escribió el cliente. Vacío si el mensaje no la menciona.'),
                'entrega_direccion' => $texto('Dirección donde se entrega, como la escribió el cliente. Vacío si el mensaje no la menciona.'),
                'destinatario_nombre' => $texto('Nombre de quien recibe. Vacío si el mensaje no lo menciona.'),
                'destinatario_telefono' => $texto('Teléfono de quien recibe, solo dígitos. Vacío si el mensaje no lo menciona.'),
                'quien_paga_envio' => [
                    'type' => 'string',
                    'enum' => [self::PAGA_REMITENTE, self::PAGA_DESTINATARIO, self::NO_DICHO],
                    'description' => 'remitente si paga el cliente que escribe ("yo", "yo pago"); destinatario si paga quien recibe; no_dicho si el mensaje no lo dice.',
                ],
                'hay_cobro_producto' => $siNo('si cuando hay que cobrarle a quien recibe el precio de un producto; no si dice que no hay nada que cobrar; no_dicho si el mensaje no lo dice.'),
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
                'descripcion_paquete', 'reaccion', 'pregunta_frecuente', 'cuando', 'fecha', 'hora',
            ],
            'additionalProperties' => false,
        ];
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
            intencion: in_array($intencion, self::INTENCIONES, true) ? $intencion : self::INTENCION_OTRA,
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
            || array_filter(self::PALABRAS_DE_PROMESA, fn (string $palabra) => str_contains($minusculas, $palabra)) !== [];

        return $insegura ? '' : $reaccion;
    }

    /** ¿El mensaje trae algún dato del envío? */
    public function traeDatos(): bool
    {
        return $this->recogidaDireccion !== '' || $this->entregaDireccion !== '' || $this->destinatarioNombre !== ''
            || $this->destinatarioTelefono !== '' || $this->quienPagaEnvio !== self::NO_DICHO
            || $this->hayCobroProducto !== self::NO_DICHO || $this->importeProducto > 0 || $this->nombreCliente !== ''
            || $this->aceptaDireccionOfrecida !== self::NO_DICHO || $this->descripcionPaquete !== ''
            || $this->cuando !== self::NO_DICHO;
    }
}
