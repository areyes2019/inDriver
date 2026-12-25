<?php

declare(strict_types=1);

namespace App\Models\Tenant;

use App\Support\TelefonoMexicano;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['clave', 'valor'])]
class ConfiguracionTenant extends Model
{
    protected $table = 'configuraciones_tenant';

    protected $primaryKey = 'id_configuracion';

    public const BANDERAZO = 'tarifa_banderazo';

    public const KM_INCLUIDOS = 'km_incluidos_banderazo';

    public const KM_ADICIONAL = 'tarifa_km_adicional';

    /**
     * Tarifa nocturna (spec tenant/045, §5): interruptor `'1'`/`'0'`, horario `HH:MM` a `HH:MM`
     * (puede cruzar la medianoche) y su propio banderazo y kilómetro adicional. Los kilómetros
     * incluidos son los de día. Ver `App\Services\TarifaService`.
     */
    public const NOCTURNA_ACTIVA = 'tarifa_nocturna_activa';

    public const NOCTURNA_DESDE = 'tarifa_nocturna_desde';

    public const NOCTURNA_HASTA = 'tarifa_nocturna_hasta';

    public const NOCTURNA_BANDERAZO = 'tarifa_nocturna_banderazo';

    public const NOCTURNA_KM_ADICIONAL = 'tarifa_nocturna_km_adicional';

    public const MODALIDAD = 'modalidad_conductores';

    public const COSTO_VIAJE_PREPAGO = 'costo_viaje_prepago';

    public const COMISION_PORCENTAJE = 'comision_porcentaje';

    public const USAR_DESPACHADORES = 'usar_despachadores';

    /** Modo automático (spec tenant/034): `No`, `Si` o `Pausado`. Sin fijar, `No`. */
    public const MODO_AUTOMATICO = 'modo_automatico';

    /** Última vez que el modo automático pasó a `Si` (spec tenant/034, RN-04 y RN-24). */
    public const MODO_AUTOMATICO_DESDE = 'modo_automatico_desde';

    /** App de clientes (spec tenant/035, D17): `No` o `Si`. Sin fijar, `No`. */
    public const APP_CLIENTES = 'app_clientes';

    /**
     * Horario de atención de la app de clientes (spec tenant/035, RN-28 y RN-29): JSON por día ISO
     * (`1` lunes … `7` domingo) con `["HH:mm", "HH:mm"]` o `null` si ese día no se atiende. Sin
     * fijar, se atiende las 24 horas. Ver `App\Support\HorarioAtencion`.
     */
    public const HORARIO_ATENCION = 'horario_atencion';

    /** Minutos de la ventana de un pedido programado desde la app (RN-28): 15 a 240, 60 por defecto. */
    public const VENTANA_PROGRAMADO_MIN = 'ventana_programado_min';

    /**
     * Logo y banner de la app de clientes (spec tenant/035, RN-60 y RN-61): la marca de versión de
     * los archivos guardados por `App\Support\MarcaFlotilla`. Sin fijar, la app usa los de MotoPanda.
     */
    public const APP_LOGO = 'app_logo';

    public const APP_BANNER = 'app_banner';

    /** Mapa integrado en la flotilla (spec tenant/041, §11.3): `Si` o `No`. Sin fijar, `No`. */
    public const NAVEGACION_INTEGRADA = 'navegacion_integrada';

    /** Modo de viaje del mapa integrado (D-06): `DOS_RUEDAS` o `AUTO`. Sin fijar, `DOS_RUEDAS`. */
    public const NAVEGACION_MODO_VIAJE = 'navegacion_modo_viaje';

    /**
     * Promociones de envío gratis (spec tenant/044, D-07): `No` o `Si`. Sin fijar, `No`. Solo la
     * escribe la administración central; el Panel de la flotilla la lee pero no la cambia.
     */
    public const PROMOCIONES = 'promociones';

    /**
     * Modificar la ruta con autorización del cliente (spec tenant/046, RN-65): `No` o `Si`. Sin fijar,
     * `No`. En esta versión se enciende en la base, a petición del dueño.
     */
    public const MODIFICAR_RUTA = 'modificar_ruta_activa';

    /**
     * Aviso por WhatsApp a quien recibe cuando el envío va en camino (spec tenant/031, D30 y RN-82):
     * `No` o `Si`. Sin fijar, `No`. Lo cambia el administrador de la flotilla.
     */
    public const AVISAR_QUIEN_RECIBE = 'avisar_quien_recibe';

    /**
     * spec tenant/031 v1.9, RN-140: aviso temporal del número nuevo a quien escribe por primera vez
     * ("Si" o "No"), su texto (vacío: el de `FrasesBot`) y su último día (AAAA-MM-DD, hora de la flotilla).
     */
    public const AVISO_NUMERO_NUEVO = 'aviso_numero_nuevo';

    public const AVISO_NUMERO_NUEVO_TEXTO = 'aviso_numero_nuevo_texto';

    public const AVISO_NUMERO_NUEVO_HASTA = 'aviso_numero_nuevo_hasta';

    /**
     * Pasar a texto los audios del cliente por WhatsApp (spec tenant/031 v1.10, D33 y RN-149): `No`
     * o `Si`. Sin fijar, `No`. Lo cambia el administrador de la flotilla.
     */
    public const AUDIOS_WHATSAPP = 'audios_whatsapp';

    public static function audiosWhatsapp(): bool
    {
        return static::obtener(self::AUDIOS_WHATSAPP, 'No') === 'Si';
    }

    /**
     * El botón "🍔 Enviar comida" del bot de WhatsApp (spec tenant/048, D-07): `No` o `Si`. Sin fijar,
     * `No`: el bot sigue con dos botones. Lo cambia el administrador de la flotilla.
     */
    public const ENVIO_COMIDA_WHATSAPP = 'envio_comida_whatsapp';

    public static function envioComidaWhatsapp(): bool
    {
        return static::obtener(self::ENVIO_COMIDA_WHATSAPP, 'No') === 'Si';
    }

    /**
     * El agente de ventas del bot de WhatsApp (spec tenant/049, RN-01): `No` o `Si`. Sin fijar, `No`:
     * el bot se comporta como antes de la spec. Lo cambia el administrador de la flotilla.
     */
    public const AGENTE_VENTAS_WHATSAPP = 'agente_ventas_whatsapp';

    public static function agenteVentasWhatsapp(): bool
    {
        return static::obtener(self::AGENTE_VENTAS_WHATSAPP, 'No') === 'Si';
    }

    /**
     * El agente de logística atiende el texto libre de WhatsApp (spec tenant/050, §12 y C-01): `No` o
     * `Si`. Sin fijar, `No`: el bot de siempre atiende todo, idéntico a antes del agente.
     */
    public const AGENTE_LOGISTICA = 'agente_logistica';

    /** C-03: tope de gasto del agente por día, en dólares. Sin fijar, 2. */
    public const AGENTE_TOPE_USD_DIA = 'agente_tope_usd_dia';

    public const AGENTE_TOPE_USD_DIA_OMISION = '2';

    /**
     * spec tenant/031 v1.17, RN-176: si tiene números (10 dígitos, separados por coma), el agente solo
     * atiende esas conversaciones. Vacía, a todos los clientes registrados.
     */
    public const AGENTE_TELEFONOS_PRUEBA = 'agente_telefonos_prueba';

    public const AGENTE_MAX_TELEFONOS_PRUEBA = 10;

    /**
     * spec tenant/050 §5.8, E5-02: los avisos del agente por eventos operativos, `No` o `Si`, aparte
     * del agente de WhatsApp. Sin fijar, `No`.
     */
    public const AGENTE_EVENTOS = 'agente_eventos';

    /** E5-07: tope propio de los eventos por día, en dólares. Sin fijar, 1. */
    public const AGENTE_EVENTOS_TOPE_USD_DIA = 'agente_eventos_tope_usd_dia';

    public const AGENTE_EVENTOS_TOPE_USD_DIA_OMISION = '1';

    /** E5-06: los tiempos de los eventos (JSON con las llaves de `AGENTE_EVENTOS_TIEMPOS_OMISION`). */
    public const AGENTE_EVENTOS_TIEMPOS = 'agente_eventos_tiempos';

    /**
     * E5-06: minutos para avisar de cada evento por tiempo, cada cuánto se revisa un aviso abierto y
     * tras cuántas revisiones sin cambio necesita una persona. Los demás eventos avisan al momento.
     *
     * @var array<string, int>
     */
    public const AGENTE_EVENTOS_TIEMPOS_OMISION = [
        'sin_repartidor' => 10,
        'retraso_recogida' => 30,
        'retraso_entrega' => 60,
        'gps_perdido' => 10,
        'programado_sin_tomar' => 10,
        'revisar_cada' => 10,
        'revisiones_max' => 3,
    ];

    /** Rango que admite cada tiempo: [mínimo, máximo]. */
    public const AGENTE_EVENTOS_TIEMPOS_RANGO = [
        'sin_repartidor' => [1, 240],
        'retraso_recogida' => [5, 240],
        'retraso_entrega' => [5, 480],
        'gps_perdido' => [3, 120],
        'programado_sin_tomar' => [1, 240],
        'revisar_cada' => [2, 120],
        'revisiones_max' => [1, 10],
    ];

    public static function agenteEventos(): bool
    {
        return static::obtener(self::AGENTE_EVENTOS, 'No') === 'Si';
    }

    public static function agenteEventosTopeUsdDia(): float
    {
        return max(0.0, (float) static::obtener(self::AGENTE_EVENTOS_TOPE_USD_DIA, self::AGENTE_EVENTOS_TOPE_USD_DIA_OMISION));
    }

    /**
     * Los guardados encima de los de omisión; un valor fuera de rango vuelve al de omisión.
     *
     * @return array<string, int>
     */
    public static function agenteEventosTiempos(): array
    {
        $guardados = json_decode((string) static::obtener(self::AGENTE_EVENTOS_TIEMPOS, '{}'), true);
        $tiempos = self::AGENTE_EVENTOS_TIEMPOS_OMISION;

        foreach ($tiempos as $llave => $omision) {
            $valor = is_array($guardados) ? ($guardados[$llave] ?? null) : null;
            [$minimo, $maximo] = self::AGENTE_EVENTOS_TIEMPOS_RANGO[$llave];

            if (is_numeric($valor) && (int) $valor >= $minimo && (int) $valor <= $maximo) {
                $tiempos[$llave] = (int) $valor;
            }
        }

        return $tiempos;
    }

    public static function agenteLogistica(): bool
    {
        return static::obtener(self::AGENTE_LOGISTICA, 'No') === 'Si';
    }

    public static function agenteTopeUsdDia(): float
    {
        return max(0.0, (float) static::obtener(self::AGENTE_TOPE_USD_DIA, self::AGENTE_TOPE_USD_DIA_OMISION));
    }

    /**
     * @return list<string> Los teléfonos de prueba, a 10 dígitos.
     */
    public static function agenteTelefonosPrueba(): array
    {
        $guardados = (string) static::obtener(self::AGENTE_TELEFONOS_PRUEBA, '');

        return array_values(array_filter(explode(',', $guardados), fn (string $telefono) => $telefono !== ''));
    }

    /** RN-176: si el agente atiende a este teléfono, según la lista de prueba. El interruptor va aparte. */
    public static function agenteAtiendeA(?string $telefono): bool
    {
        $prueba = self::agenteTelefonosPrueba();

        return $prueba === [] || in_array(TelefonoMexicano::diezDigitos((string) $telefono), $prueba, true);
    }

    public static function avisarQuienRecibe(): bool
    {
        return static::obtener(self::AVISAR_QUIEN_RECIBE, 'No') === 'Si';
    }

    public static function modificarRutaActiva(): bool
    {
        return static::obtener(self::MODIFICAR_RUTA, 'No') === 'Si';
    }

    public static function promocionesHabilitadas(): bool
    {
        return static::obtener(self::PROMOCIONES, 'No') === 'Si';
    }

    public static function appClientesPrendida(): bool
    {
        return static::obtener(self::APP_CLIENTES, 'No') === 'Si';
    }

    /**
     * spec tenant/050 §5.10, E7-02: valores que valen solo en este proceso y nunca se escriben en la
     * base (la evaluación del agente fija el modo y los teléfonos de prueba de cada caso). Vacío, todo
     * se lee de la base como siempre.
     *
     * @var array<string, string|null>
     */
    private static array $enMemoria = [];

    /**
     * Fija valores solo en memoria, encima de lo guardado, hasta `limpiarEnMemoria()`.
     *
     * @param  array<string, string|null>  $valores
     */
    public static function fijarEnMemoria(array $valores): void
    {
        self::$enMemoria = [...self::$enMemoria, ...$valores];
    }

    public static function limpiarEnMemoria(): void
    {
        self::$enMemoria = [];
    }

    public static function obtener(string $clave, ?string $default = null): ?string
    {
        if (array_key_exists($clave, self::$enMemoria)) {
            return self::$enMemoria[$clave] ?? $default;
        }

        return static::query()->where('clave', $clave)->value('valor') ?? $default;
    }

    public static function establecer(string $clave, ?string $valor): void
    {
        static::query()->updateOrCreate(['clave' => $clave], ['valor' => $valor]);
    }
}
