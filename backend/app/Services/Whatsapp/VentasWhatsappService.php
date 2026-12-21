<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappEventoComercial;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\TarifaService;

/**
 * Lo comercial del bot de WhatsApp (spec tenant/049): los textos de venta, la ficha de cada
 * conversación, sus estados y la bitácora del embudo. La conversación (pasos, hoja, confirmación)
 * sigue en `ConversacionWhatsappService`, que consulta esta clase.
 */
class VentasWhatsappService
{
    /** RN-06: los tres botones de la bienvenida comercial. */
    public const BOTON_COMO_FUNCIONA = 'venta_como_funciona';

    public const BOTON_PRECIOS = 'venta_precios';

    public const BOTON_PRUEBA = 'venta_prueba';

    /** RN-09, RN-10 y RN-15. */
    public const BOTON_OTRA_PREGUNTA = 'venta_otra_pregunta';

    /** RN-15. */
    public const BOTON_COTIZAR = 'venta_cotizar';

    public const BOTON_PEDIR = 'venta_pedir';

    /** RN-21. */
    public const BOTON_PEDIR_COTIZADO = 'cotizacion_pedir';

    public const BOTON_OTRA_DIRECCION = 'cotizacion_otra';

    public const BOTON_SOLO_COTIZABA = 'cotizacion_solo';

    /** RN-34. */
    public const BOTON_COMENZAR = 'venta_comenzar';

    public const BOTON_DUDAS = 'venta_dudas';

    public const BOTON_SOLO_INFO = 'venta_solo_info';

    /** RN-36 a RN-39. */
    public const BOTON_REGISTRO_SI = 'registro_si';

    public const BOTON_REGISTRO_CORREGIR = 'registro_corregir';

    public const BOTON_PRIMER_ENVIO = 'venta_primer_envio';

    public const BOTON_MAS_TARDE = 'venta_mas_tarde';

    /** RN-43. */
    public const BOTON_RETOMAR_SI = 'retomar_si';

    public const BOTON_RETOMAR_OTRO = 'retomar_otro';

    public const BOTON_RETOMAR_NO = 'retomar_no';

    /** Todos los botones de esta spec: el bot los atiende antes que los demás. */
    public const BOTONES = [
        self::BOTON_COMO_FUNCIONA, self::BOTON_PRECIOS, self::BOTON_PRUEBA, self::BOTON_OTRA_PREGUNTA, self::BOTON_COTIZAR,
        self::BOTON_PEDIR, self::BOTON_PEDIR_COTIZADO, self::BOTON_OTRA_DIRECCION, self::BOTON_SOLO_COTIZABA,
        self::BOTON_COMENZAR, self::BOTON_DUDAS, self::BOTON_SOLO_INFO, self::BOTON_REGISTRO_SI, self::BOTON_REGISTRO_CORREGIR,
        self::BOTON_PRIMER_ENVIO, self::BOTON_MAS_TARDE, self::BOTON_RETOMAR_SI, self::BOTON_RETOMAR_OTRO, self::BOTON_RETOMAR_NO,
    ];

    /** RN-48: el orden en que avanza el estado. */
    private const ORDEN = [
        WhatsappConversacion::ESTADO_NUEVO => 1,
        WhatsappConversacion::ESTADO_INFORMADO => 2,
        WhatsappConversacion::ESTADO_EN_PRUEBA => 3,
        WhatsappConversacion::ESTADO_PRUEBA_COMPLETADA => 4,
        WhatsappConversacion::ESTADO_INTERESADO => 5,
    ];

    public function __construct(
        private readonly FrasesBot $frases,
        private readonly TarifaService $tarifas,
    ) {}

    /** RN-01. */
    public function activo(): bool
    {
        return ConfiguracionTenant::agenteVentasWhatsapp();
    }

    /** RN-57: una línea de la bitácora, sin datos personales. */
    public function registrar(WhatsappConversacion $conversacion, string $evento, ?string $paso = null, ?string $sentido = null): void
    {
        WhatsappEventoComercial::create([
            'id_conversacion' => $conversacion->id_conversacion,
            'evento' => $evento,
            'paso' => $paso !== null ? mb_substr($paso, 0, 40) : null,
            'sentido' => $sentido,
        ]);
    }

    public function yaRegistro(WhatsappConversacion $conversacion, string $evento): bool
    {
        return $conversacion->eventosComerciales()->where('evento', $evento)->exists();
    }

    /** RN-48 y RN-57: la primera vez que un prospecto habla con el agente encendido. */
    public function marcarProspecto(WhatsappConversacion $conversacion): void
    {
        if ($conversacion->estado_comercial !== null) {
            return;
        }

        $conversacion->update(['estado_comercial' => WhatsappConversacion::ESTADO_NUEVO]);

        if (! $this->yaRegistro($conversacion, WhatsappEventoComercial::PROSPECTO_NUEVO)) {
            $this->registrar($conversacion, WhatsappEventoComercial::PROSPECTO_NUEVO);
        }
    }

    /** RN-48: el estado solo avanza. */
    public function avanzarEstado(WhatsappConversacion $conversacion, string $estado): void
    {
        $actual = self::ORDEN[$conversacion->estado_comercial ?? WhatsappConversacion::ESTADO_NUEVO] ?? 1;

        if (self::ORDEN[$estado] > $actual) {
            $conversacion->update(['estado_comercial' => $estado]);
        }
    }

    /** RN-48: una prueba abandonada regresa el estado al que tenía antes de empezarla. */
    public function volverDeLaPrueba(WhatsappConversacion $conversacion): void
    {
        if ($conversacion->estado_comercial !== WhatsappConversacion::ESTADO_EN_PRUEBA) {
            return;
        }

        $conversacion->update(['estado_comercial' => $conversacion->pruebas_completadas > 0
            ? WhatsappConversacion::ESTADO_PRUEBA_COMPLETADA
            : WhatsappConversacion::ESTADO_INFORMADO]);
    }

    /**
     * RN-30, RN-44 a RN-46: cierra una prueba o una cotización. Una prueba que se cierra sin
     * completarse deja el evento de abandono con el paso donde se quedó y regresa el estado.
     */
    public function cerrarHoja(WhatsappSolicitud $solicitud, string $estado): void
    {
        $abierta = in_array($solicitud->estado, [WhatsappSolicitud::ABIERTA, WhatsappSolicitud::CONFIRMANDO], true);
        $paso = $solicitud->paso;
        $solicitud->estado = $estado;

        if ($solicitud->esPrueba()) {
            $this->borrarDatosDeOtros($solicitud);
        }

        $solicitud->save();

        $conversacion = $solicitud->conversacion;

        if ($abierta && $solicitud->esPrueba() && $conversacion !== null) {
            $this->registrar($conversacion, WhatsappEventoComercial::PRUEBA_ABANDONADA, $paso, $solicitud->sentido);
            $this->volverDeLaPrueba($conversacion);
        }
    }

    /**
     * RN-35 y D-06: de una prueba no se guardan los datos de quien recibe ni de otra persona: nombre,
     * teléfono, dirección de entrega e indicaciones.
     */
    public function borrarDatosDeOtros(WhatsappSolicitud $solicitud): void
    {
        $solicitud->fill([
            'destinatario_nombre' => null,
            'destinatario_telefono' => null,
            'contacto_recogida_nombre' => null,
            'contacto_recogida_telefono' => null,
            'entrega_texto' => null,
            'entrega_direccion' => null,
            'entrega_lat' => null,
            'entrega_lng' => null,
            'entrega_referencias' => null,
            'recogida_referencias' => null,
        ]);

        // Al recibir, la recogida es la dirección de la otra persona.
        if ($solicitud->recibe()) {
            $solicitud->fill(['recogida_texto' => null, 'recogida_direccion' => null, 'recogida_lat' => null, 'recogida_lng' => null]);
        }
    }

    /** RN-54: el servidor solo cambia el tipo cuando la IA da uno. */
    public function recordarTipo(WhatsappConversacion $conversacion, string $tipo): void
    {
        if (in_array($tipo, ExtraccionPedido::TIPOS_CLIENTE, true) && $conversacion->tipo_cliente !== $tipo) {
            $conversacion->update(['tipo_cliente' => $tipo]);
        }
    }

    /** v1.2, RN-29 bis: el nombre y el negocio que un prospecto dijo, aunque nadie se los preguntara. */
    public function recordarNombreYNegocio(WhatsappConversacion $conversacion, ExtraccionPedido $extraccion): void
    {
        $datos = array_filter([
            'nombre_contacto' => $extraccion->nombreCliente !== '' ? mb_substr($extraccion->nombreCliente, 0, 120) : null,
            'nombre_negocio' => $extraccion->nombreNegocio !== '' ? mb_substr($extraccion->nombreNegocio, 0, 120) : null,
        ]);

        if ($datos !== []) {
            $conversacion->update($datos);
        }
    }

    /** RN-50: nombre, negocio y recogida de una prueba o cotización. */
    public function recordarDeLaHoja(WhatsappConversacion $conversacion, WhatsappSolicitud $solicitud): void
    {
        $datos = array_filter([
            'nombre_contacto' => $solicitud->nombre_contacto,
            'nombre_negocio' => $solicitud->nombre_negocio,
        ], fn ($valor) => $valor !== null && trim((string) $valor) !== '');

        // La recogida es la del cliente solo si él la entrega: al recibir es la de otra persona.
        if ($solicitud->tieneRecogida() && ! $solicitud->recibe() && ! $solicitud->entregaOtraPersona()) {
            $datos += [
                'recogida_direccion' => mb_substr((string) $solicitud->recogida_direccion, 0, 255),
                'recogida_lat' => $solicitud->recogida_lat,
                'recogida_lng' => $solicitud->recogida_lng,
            ];
        }

        if ($solicitud->esComida() && $conversacion->tipo_cliente === null) {
            $datos['tipo_cliente'] = WhatsappConversacion::TIPO_RESTAURANTE;
        }

        if ($datos !== []) {
            $conversacion->update($datos);
        }
    }

    /**
     * RN-06: la bienvenida comercial completa, o la corta si el bot acaba de hablar con él.
     */
    public function bienvenida(bool $completa, ?string $evitar = null): RespuestaBot
    {
        $texto = $completa
            ? $this->frases->decir('venta_bienvenida', [
                'momento' => $this->frases->momentoDelDia(),
                'flotilla' => $this->flotilla(),
                'cosas' => ConfiguracionTenant::envioComidaWhatsapp()
                    ? 'paquetes, documentos, compras y pedidos de comida'
                    : 'paquetes, documentos y compras',
            ], $evitar)
            : $this->frases->decir('venta_en_que_ayudo', [], $evitar);

        return new RespuestaBot($texto, $this->botonesBienvenida());
    }

    /** @return array<string, string> */
    public function botonesBienvenida(): array
    {
        return [self::BOTON_COMO_FUNCIONA => '¿Cómo funciona?', self::BOTON_PRECIOS => 'Conocer precios', self::BOTON_PRUEBA => 'Envío de prueba'];
    }

    /** RN-09. */
    public function comoFunciona(): RespuestaBot
    {
        return new RespuestaBot(
            $this->frases->decir('venta_como_funciona', ['flotilla' => $this->flotilla()]),
            [self::BOTON_PRUEBA => 'Hacer una prueba', self::BOTON_PRECIOS => 'Conocer precios', self::BOTON_OTRA_PREGUNTA => 'Otra pregunta'],
        );
    }

    /**
     * RN-12 a RN-14: las tarifas de la flotilla, o `null` si le falta alguna de las de día.
     */
    public function textoDePrecios(): ?string
    {
        $dia = $this->tarifas->delHorario(false);

        if ($dia === null) {
            return null;
        }

        $km = $this->numero($dia['km_incluidos']);
        $lineas = [
            "🛵 Primeros {$km} km: {$this->pesos($dia['banderazo'])}",
            "➕ Cada km adicional: {$this->pesos($dia['km_adicional'])}",
        ];

        $noche = $this->tarifas->delHorario(true);

        if ($noche !== null && $noche['nocturna']) {
            $desde = (string) ConfiguracionTenant::obtener(ConfiguracionTenant::NOCTURNA_DESDE);
            $hasta = (string) ConfiguracionTenant::obtener(ConfiguracionTenant::NOCTURNA_HASTA);
            $lineas[] = "🌙 De {$this->horaCorta($desde)} a {$this->horaCorta($hasta)}: primeros {$km} km {$this->pesos($noche['banderazo'])}, cada km adicional {$this->pesos($noche['km_adicional'])}";
        }

        return $this->frases->decir('venta_precios', ['flotilla' => $this->flotilla(), 'lineas' => implode("\n", $lineas)]);
    }

    /** RN-15: sin pedido a medias, la respuesta de precios invita a cotizar. */
    public function precios(): ?RespuestaBot
    {
        $texto = $this->textoDePrecios();

        if ($texto === null) {
            return null;
        }

        return new RespuestaBot(
            $texto."\n\n".$this->frases->decir('venta_precios_cotizar'),
            [self::BOTON_COTIZAR => 'Cotizar un envío', self::BOTON_PEDIR => 'Pedir un envío', self::BOTON_OTRA_PREGUNTA => 'Otra pregunta'],
        );
    }

    /** RN-27: los tres botones de sentido, con los ids de siempre y los títulos de la prueba. */
    public function botonesDePrueba(string $enviar, string $recibir, string $comida): array
    {
        $botones = [$enviar => 'Enviar un paquete', $recibir => 'Recibir un paquete'];

        if (ConfiguracionTenant::envioComidaWhatsapp()) {
            $botones[$comida] = 'Enviar comida';
        }

        return $botones;
    }

    /** RN-21. */
    public function cotizacion(WhatsappSolicitud $solicitud, ?int $minutos): RespuestaBot
    {
        $distancia = $this->numero((float) $solicitud->km).' km'.($minutos !== null && $minutos > 0 ? " · ⏱️ unos {$minutos} min de recorrido" : '');

        return new RespuestaBot(
            $this->frases->decir('cotizacion', [
                'recogida' => $this->corta((string) $solicitud->recogida_direccion),
                'entrega' => $this->corta((string) $solicitud->entrega_direccion),
                'distancia' => $distancia,
                'precio' => $this->pesos((float) $solicitud->importe_envio).($solicitud->tarifa_nocturna ? ' 🌙' : ''),
            ]),
            [self::BOTON_PEDIR_COTIZADO => 'Pedir este envío', self::BOTON_OTRA_DIRECCION => 'Otra dirección', self::BOTON_SOLO_COTIZABA => 'Solo cotizaba'],
        );
    }

    /** RN-24. */
    public function soloCotizaba(WhatsappConversacion $conversacion): RespuestaBot
    {
        $tipo = $conversacion->tipo_cliente;
        $despedida = in_array($tipo, [WhatsappConversacion::TIPO_RESTAURANTE, WhatsappConversacion::TIPO_VENDEDOR], true)
            ? $this->frases->decir('despedida_'.$tipo)
            : '¡Estamos para ayudarte! 🐼🛵';

        return new RespuestaBot($this->frases->decir('cotizacion_solo', ['despedida' => $despedida]));
    }

    /** RN-34: la prueba completada, con los beneficios de su tipo de cliente (RN-55). */
    public function felicidades(WhatsappConversacion $conversacion, WhatsappSolicitud $solicitud): RespuestaBot
    {
        $comida = $solicitud->esComida();
        $negocio = trim((string) ($solicitud->nombre_negocio ?? $conversacion->nombre_negocio));

        return new RespuestaBot(
            $this->frases->decir('prueba_felicidades', [
                'nombre' => $this->conNombre($solicitud->nombre_contacto ?? $conversacion->nombre_contacto),
                'flotilla' => $this->flotilla(),
                'cosa' => $comida ? 'pedido' : 'paquete',
                'quien' => $comida ? 'tu cliente' : ($solicitud->recibe() ? 'quien te lo manda' : 'quien recibe'),
                'beneficios' => $this->frases->decir('beneficios_'.$this->tipo($conversacion)),
                'en_negocio' => $negocio !== '' ? ' en tu negocio' : '',
            ]),
            $this->botonesDespuesDeLaPrueba(),
        );
    }

    /** @return array<string, string> */
    public function botonesDespuesDeLaPrueba(): array
    {
        return [self::BOTON_COMENZAR => 'Quiero comenzar', self::BOTON_DUDAS => 'Tengo algunas dudas', self::BOTON_SOLO_INFO => 'Solo información'];
    }

    /** RN-40: después de contestar una duda, la invitación a comenzar. */
    public function invitarAComenzar(): RespuestaBot
    {
        return new RespuestaBot(
            $this->frases->decir('venta_te_gustaria_comenzar'),
            [self::BOTON_COMENZAR => 'Quiero comenzar', self::BOTON_OTRA_PREGUNTA => 'Otra pregunta', self::BOTON_SOLO_INFO => 'Solo información'],
        );
    }

    /** RN-41. */
    public function soloInformacion(WhatsappConversacion $conversacion): RespuestaBot
    {
        $negocio = trim((string) $conversacion->nombre_negocio);

        return new RespuestaBot($this->frases->decir('venta_solo_info', [
            'nombre' => $this->conNombre($conversacion->nombre_contacto),
            'flotilla' => $this->flotilla(),
            'que' => $negocio !== '' ? "enviar un pedido de {$negocio}" : 'hacer un envío',
            'despedida' => $this->frases->decir('despedida_'.$this->tipo($conversacion)),
        ]));
    }

    /** RN-36: el registro corto con lo que hay en la ficha (solo las líneas con dato). */
    public function registroCorto(WhatsappConversacion $conversacion): RespuestaBot
    {
        $lineas = array_filter([
            '👤 '.trim((string) $conversacion->nombre_contacto),
            trim((string) $conversacion->nombre_negocio) !== '' ? '🏪 '.trim((string) $conversacion->nombre_negocio) : null,
            $conversacion->tieneRecogidaRecordada() ? '📍 '.$this->corta((string) $conversacion->recogida_direccion) : null,
        ]);

        return new RespuestaBot(
            $this->frases->decir('registro_corto', ['lineas' => implode("\n", $lineas)]),
            [self::BOTON_REGISTRO_SI => 'Sí, regístrame', self::BOTON_REGISTRO_CORREGIR => 'Corregir'],
        );
    }

    /** RN-38. */
    public function primerEnvio(string $clave): RespuestaBot
    {
        return new RespuestaBot(
            $this->frases->decir($clave),
            [self::BOTON_PRIMER_ENVIO => 'Sí, hagamos uno', self::BOTON_MAS_TARDE => 'Más tarde'],
        );
    }

    /** RN-43. */
    public function ofrecerRetomar(WhatsappConversacion $conversacion, WhatsappSolicitud $solicitud): RespuestaBot
    {
        $negocio = trim((string) $solicitud->nombre_negocio);
        $que = match (true) {
            $solicitud->esCotizacion() => 'cotización',
            $negocio !== '' => "envío de prueba de {$negocio}",
            default => 'envío de prueba',
        };

        return new RespuestaBot(
            $this->frases->decir('retomar_comercial', [
                'nombre' => $this->conNombre($solicitud->nombre_contacto ?? $conversacion->nombre_contacto),
                'que' => $que,
            ]),
            [self::BOTON_RETOMAR_SI => 'Sí, seguimos', self::BOTON_RETOMAR_OTRO => 'Empezar otro', self::BOTON_RETOMAR_NO => 'Ahora no'],
        );
    }

    /** RN-55: sin tipo, la versión para particulares. */
    private function tipo(WhatsappConversacion $conversacion): string
    {
        return in_array($conversacion->tipo_cliente, ExtraccionPedido::TIPOS_CLIENTE, true)
            ? (string) $conversacion->tipo_cliente
            : WhatsappConversacion::TIPO_PARTICULAR;
    }

    /** ", Ana" con el primer nombre; nada si no hay. */
    private function conNombre(?string $nombre): string
    {
        $primero = explode(' ', trim((string) $nombre))[0];

        return $primero === '' ? '' : ", {$primero}";
    }

    private function flotilla(): string
    {
        $nombre = trim((string) (tenant()?->nombre_comercial ?? ''));

        return $nombre !== '' ? $nombre : 'la flotilla';
    }

    /** "Real del Seminario 122, Valle del Real, 38010 Celaya, Gto." → "Real del Seminario 122, Valle del Real". */
    private function corta(string $direccion): string
    {
        return implode(',', array_slice(explode(',', $direccion), 0, 2));
    }

    /** RN-12: "$45" si es entero, "$5.50" si trae centavos. */
    private function pesos(float $importe): string
    {
        return '$'.$this->numero($importe);
    }

    /** "3", "2.5", "5.13". */
    private function numero(float $valor): string
    {
        return floor($valor) === $valor ? number_format($valor, 0) : rtrim(rtrim(number_format($valor, 2), '0'), '.');
    }

    /** RN-13: "21:00" → "9 pm", "06:30" → "6:30 am". */
    private function horaCorta(string $hora): string
    {
        if (preg_match('/^(\d{1,2}):(\d{2})/', $hora, $partes) !== 1) {
            return $hora;
        }

        $h = (int) $partes[1];
        $doce = $h % 12 === 0 ? 12 : $h % 12;

        return $doce.($partes[2] !== '00' ? ':'.$partes[2] : '').($h < 12 ? ' am' : ' pm');
    }
}
