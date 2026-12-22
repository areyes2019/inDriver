<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\Auditoria;
use App\Models\Tenant\AutomaticoBitacora;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Despachador;
use App\Services\ModoAutomaticoService;
use App\Support\MarcaFlotilla;
use App\Support\SaldoViajesTenant;
use App\Support\TelefonoMexicano;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ConfiguracionController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json($this->estadoActual());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tarifa_banderazo' => ['required', 'numeric', 'min:0'],
            'km_incluidos_banderazo' => ['required', 'numeric', 'gt:0'],
            'tarifa_km_adicional' => ['required', 'numeric', 'min:0'],
            'modalidad_conductores' => ['required', Rule::in(['Prepago', 'Comision'])],
            'costo_viaje_prepago' => ['required_if:modalidad_conductores,Prepago', 'nullable', 'numeric', 'min:0'],
            'comision_porcentaje' => ['required_if:modalidad_conductores,Comision', 'nullable', 'numeric', 'min:0', 'max:100'],
            'usar_despachadores' => ['required', Rule::in(['Sí', 'No'])],
        ]);
        $nocturna = $this->validarTarifaNocturna($request);

        $usabaDespachadoresAntes = ConfiguracionTenant::obtener(ConfiguracionTenant::USAR_DESPACHADORES, 'No');

        DB::transaction(function () use ($data, $usabaDespachadoresAntes, $nocturna) {
            ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, (string) $data['tarifa_banderazo']);
            ConfiguracionTenant::establecer(ConfiguracionTenant::KM_INCLUIDOS, (string) $data['km_incluidos_banderazo']);
            ConfiguracionTenant::establecer(ConfiguracionTenant::KM_ADICIONAL, (string) $data['tarifa_km_adicional']);
            ConfiguracionTenant::establecer(ConfiguracionTenant::MODALIDAD, $data['modalidad_conductores']);
            ConfiguracionTenant::establecer(ConfiguracionTenant::COSTO_VIAJE_PREPAGO, isset($data['costo_viaje_prepago']) ? (string) $data['costo_viaje_prepago'] : null);
            ConfiguracionTenant::establecer(ConfiguracionTenant::COMISION_PORCENTAJE, isset($data['comision_porcentaje']) ? (string) $data['comision_porcentaje'] : null);
            ConfiguracionTenant::establecer(ConfiguracionTenant::USAR_DESPACHADORES, $data['usar_despachadores']);

            // spec tenant/045, D-09: apagada se conserva lo escrito; un campo vacío no borra nada.
            if ($nocturna !== null) {
                foreach ($nocturna as $clave => $valor) {
                    if ($valor !== null) {
                        ConfiguracionTenant::establecer($clave, $valor);
                    }
                }
            }

            if ($usabaDespachadoresAntes === 'Sí' && $data['usar_despachadores'] === 'No') {
                Despachador::whereIn('estado', ['Activo', 'Suspendido'])->update(['estado' => 'Inactivo']);
            }
        });

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'configuraciones_tenant',
            'accion' => 'EDICION',
            'descripcion' => 'Edición de la configuración de tarifas y comisión del tenant',
        ]);

        return response()->json($this->estadoActual());
    }

    /**
     * Tarifa nocturna (spec tenant/045, §5 y D-09). Si la petición no trae el interruptor, no se toca
     * (devuelve `null`). Encendida exige los cuatro campos y horas distintas; apagada no exige nada.
     *
     * @return array<string, string|null>|null Clave de `configuraciones_tenant` → valor a guardar.
     */
    private function validarTarifaNocturna(Request $request): ?array
    {
        if (! $request->has('tarifa_nocturna_activa')) {
            return null;
        }

        $data = $request->validate([
            'tarifa_nocturna_activa' => ['required', 'boolean'],
            'tarifa_nocturna_desde' => ['required_if_accepted:tarifa_nocturna_activa', 'nullable', 'date_format:H:i'],
            'tarifa_nocturna_hasta' => ['required_if_accepted:tarifa_nocturna_activa', 'nullable', 'date_format:H:i'],
            'tarifa_nocturna_banderazo' => ['required_if_accepted:tarifa_nocturna_activa', 'nullable', 'numeric', 'min:0'],
            'tarifa_nocturna_km_adicional' => ['required_if_accepted:tarifa_nocturna_activa', 'nullable', 'numeric', 'min:0'],
        ], [
            'tarifa_nocturna_desde.required_if_accepted' => 'Falta la hora de inicio.',
            'tarifa_nocturna_hasta.required_if_accepted' => 'Falta la hora de fin.',
            'tarifa_nocturna_banderazo.required_if_accepted' => 'Falta el banderazo nocturno.',
            'tarifa_nocturna_km_adicional.required_if_accepted' => 'Falta el kilómetro adicional nocturno.',
            'tarifa_nocturna_desde.date_format' => 'Escribe la hora de inicio como HH:MM.',
            'tarifa_nocturna_hasta.date_format' => 'Escribe la hora de fin como HH:MM.',
        ]);

        $activa = filter_var($data['tarifa_nocturna_activa'], FILTER_VALIDATE_BOOLEAN);

        if ($activa && $data['tarifa_nocturna_desde'] === $data['tarifa_nocturna_hasta']) {
            throw ValidationException::withMessages([
                'tarifa_nocturna_hasta' => 'La hora de inicio y la de fin no pueden ser iguales.',
            ]);
        }

        $texto = fn (string $campo): ?string => isset($data[$campo]) ? (string) $data[$campo] : null;

        return [
            ConfiguracionTenant::NOCTURNA_ACTIVA => $activa ? '1' : '0',
            ConfiguracionTenant::NOCTURNA_DESDE => $texto('tarifa_nocturna_desde'),
            ConfiguracionTenant::NOCTURNA_HASTA => $texto('tarifa_nocturna_hasta'),
            ConfiguracionTenant::NOCTURNA_BANDERAZO => $texto('tarifa_nocturna_banderazo'),
            ConfiguracionTenant::NOCTURNA_KM_ADICIONAL => $texto('tarifa_nocturna_km_adicional'),
        ];
    }

    /**
     * Interruptor del modo automático (spec tenant/034, §7). `Pausado` no se puede mandar: lo pone
     * solo el sistema (RN-24). Mandar `Si` desde `Pausado` lo reactiva (RN-25).
     *
     * La ruta ya lo restringe a AdminCliente; el Despachador lo ve por `show()` (D2).
     */
    public function modoAutomatico(Request $request, ModoAutomaticoService $modo): JsonResponse
    {
        $data = $request->validate([
            'modo_automatico' => ['required', Rule::in([ModoAutomaticoService::SI, ModoAutomaticoService::NO])],
        ]);

        $modo->cambiar($data['modo_automatico']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'configuraciones_tenant',
            'accion' => 'EDICION',
            'descripcion' => $data['modo_automatico'] === ModoAutomaticoService::SI
                ? 'Se prendió el modo automático'
                : 'Se apagó el modo automático',
        ]);

        return response()->json(['modo_automatico' => $modo->estado()]);
    }

    /**
     * Las últimas 100 entradas de la bitácora del modo automático (spec tenant/034, RN-26).
     */
    public function bitacoraAutomatico(): JsonResponse
    {
        $entradas = AutomaticoBitacora::query()
            ->with(['pedido' => fn ($q) => $q->withoutGlobalScopes()->select('id_pedido', 'numero_pedido')])
            ->orderByDesc('created_at')
            ->orderByDesc('id_bitacora')
            ->limit(100)
            ->get()
            ->map(fn (AutomaticoBitacora $entrada) => [
                'id_bitacora' => $entrada->id_bitacora,
                'accion' => $entrada->accion,
                'detalle' => $entrada->detalle,
                'id_pedido' => $entrada->id_pedido,
                'numero_pedido' => $entrada->pedido?->numero_pedido,
                'created_at' => $entrada->created_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $entradas]);
    }

    /**
     * @return array<string, mixed>
     */
    private function estadoActual(): array
    {
        $tarifaBanderazo = ConfiguracionTenant::obtener(ConfiguracionTenant::BANDERAZO);
        $kmIncluidosBanderazo = ConfiguracionTenant::obtener(ConfiguracionTenant::KM_INCLUIDOS);
        $tarifaKmAdicional = ConfiguracionTenant::obtener(ConfiguracionTenant::KM_ADICIONAL);

        return [
            'tarifa_banderazo' => $tarifaBanderazo,
            'km_incluidos_banderazo' => $kmIncluidosBanderazo,
            'tarifa_km_adicional' => $tarifaKmAdicional,
            'tarifas_configuradas' => $tarifaBanderazo !== null && $kmIncluidosBanderazo !== null && $tarifaKmAdicional !== null,
            'modalidad_conductores' => ConfiguracionTenant::obtener(ConfiguracionTenant::MODALIDAD, 'Prepago'),
            'costo_viaje_prepago' => ConfiguracionTenant::obtener(ConfiguracionTenant::COSTO_VIAJE_PREPAGO),
            'comision_porcentaje' => ConfiguracionTenant::obtener(ConfiguracionTenant::COMISION_PORCENTAJE),
            'usar_despachadores' => ConfiguracionTenant::obtener(ConfiguracionTenant::USAR_DESPACHADORES, 'No'),
            // spec tenant/045, §5: el Despachador también la lee; solo AdminCliente la cambia.
            'tarifa_nocturna_activa' => ConfiguracionTenant::obtener(ConfiguracionTenant::NOCTURNA_ACTIVA) === '1',
            'tarifa_nocturna_desde' => ConfiguracionTenant::obtener(ConfiguracionTenant::NOCTURNA_DESDE),
            'tarifa_nocturna_hasta' => ConfiguracionTenant::obtener(ConfiguracionTenant::NOCTURNA_HASTA),
            'tarifa_nocturna_banderazo' => ConfiguracionTenant::obtener(ConfiguracionTenant::NOCTURNA_BANDERAZO),
            'tarifa_nocturna_km_adicional' => ConfiguracionTenant::obtener(ConfiguracionTenant::NOCTURNA_KM_ADICIONAL),
            'saldo_viajes_tenant' => SaldoViajesTenant::actualONull(),
            'modo_automatico' => ConfiguracionTenant::obtener(ConfiguracionTenant::MODO_AUTOMATICO, ModoAutomaticoService::NO),
            'app_clientes' => ConfiguracionTenant::obtener(ConfiguracionTenant::APP_CLIENTES, 'No'),
            'avisar_quien_recibe' => ConfiguracionTenant::obtener(ConfiguracionTenant::AVISAR_QUIEN_RECIBE, 'No'),
            'audios_whatsapp' => ConfiguracionTenant::obtener(ConfiguracionTenant::AUDIOS_WHATSAPP, 'No'),
            'envio_comida_whatsapp' => ConfiguracionTenant::obtener(ConfiguracionTenant::ENVIO_COMIDA_WHATSAPP, 'No'),
            'agente_ventas_whatsapp' => ConfiguracionTenant::obtener(ConfiguracionTenant::AGENTE_VENTAS_WHATSAPP, 'No'),
            // spec tenant/050 (parte 3b) y spec 047 v1.4: el agente de logística, su tope y lo gastado hoy.
            'agente_logistica' => ConfiguracionTenant::agenteLogistica() ? 'Si' : 'No',
            'agente_tope_usd_dia' => ConfiguracionTenant::agenteTopeUsdDia(),
            'agente_gasto_hoy_usd' => round(AgenteEjecucion::gastoDeHoy(), 4),
            // spec tenant/050 §5.8: los avisos por eventos, su tope, lo gastado hoy y sus tiempos.
            'agente_eventos' => ConfiguracionTenant::agenteEventos() ? 'Si' : 'No',
            'agente_eventos_tope_usd_dia' => ConfiguracionTenant::agenteEventosTopeUsdDia(),
            'agente_eventos_gasto_hoy_usd' => round(AgenteEjecucion::gastoDeHoy(AgenteEjecucion::ORIGEN_EVENTO), 4),
            'agente_eventos_tiempos' => ConfiguracionTenant::agenteEventosTiempos(),
            // spec 031 v1.17, RN-176.
            'agente_telefonos_prueba' => ConfiguracionTenant::agenteTelefonosPrueba(),
            // spec tenant/044, D-07: solo se lee; lo cambia Moto Panda.
            'promociones' => ConfiguracionTenant::promocionesHabilitadas(),
            'app_logo_url' => MarcaFlotilla::logoUrl(),
            'app_banner_url' => MarcaFlotilla::bannerUrl(),
        ];
    }

    /**
     * Interruptor del aviso por WhatsApp a quien recibe (spec tenant/031, D30 y RN-82).
     */
    public function avisarQuienRecibe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'avisar_quien_recibe' => ['required', Rule::in(['Si', 'No'])],
        ]);

        ConfiguracionTenant::establecer(ConfiguracionTenant::AVISAR_QUIEN_RECIBE, $data['avisar_quien_recibe']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'configuraciones_tenant',
            'accion' => 'EDICION',
            'descripcion' => $data['avisar_quien_recibe'] === 'Si'
                ? 'Se prendió el aviso por WhatsApp a quien recibe'
                : 'Se apagó el aviso por WhatsApp a quien recibe',
        ]);

        return response()->json(['avisar_quien_recibe' => $data['avisar_quien_recibe']]);
    }

    /**
     * Interruptor de los audios del cliente por WhatsApp (spec tenant/031 v1.10, D33 y RN-149).
     */
    public function audiosWhatsapp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'audios_whatsapp' => ['required', Rule::in(['Si', 'No'])],
        ]);

        ConfiguracionTenant::establecer(ConfiguracionTenant::AUDIOS_WHATSAPP, $data['audios_whatsapp']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'configuraciones_tenant',
            'accion' => 'EDICION',
            'descripcion' => $data['audios_whatsapp'] === 'Si'
                ? 'Se prendió pasar a texto los audios de WhatsApp'
                : 'Se apagó pasar a texto los audios de WhatsApp',
        ]);

        return response()->json(['audios_whatsapp' => $data['audios_whatsapp']]);
    }

    /**
     * Interruptor del envío de comida por WhatsApp (spec tenant/048, D-07).
     */
    public function envioComidaWhatsapp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'envio_comida_whatsapp' => ['required', Rule::in(['Si', 'No'])],
        ]);

        ConfiguracionTenant::establecer(ConfiguracionTenant::ENVIO_COMIDA_WHATSAPP, $data['envio_comida_whatsapp']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'configuraciones_tenant',
            'accion' => 'EDICION',
            'descripcion' => $data['envio_comida_whatsapp'] === 'Si'
                ? 'Se prendió el envío de comida por WhatsApp'
                : 'Se apagó el envío de comida por WhatsApp',
        ]);

        return response()->json(['envio_comida_whatsapp' => $data['envio_comida_whatsapp']]);
    }

    /**
     * Interruptor del agente de ventas por WhatsApp (spec tenant/049, RN-59).
     */
    public function agenteVentasWhatsapp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'agente_ventas_whatsapp' => ['required', Rule::in(['Si', 'No'])],
        ]);

        ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_VENTAS_WHATSAPP, $data['agente_ventas_whatsapp']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'configuraciones_tenant',
            'accion' => 'EDICION',
            'descripcion' => $data['agente_ventas_whatsapp'] === 'Si'
                ? 'Se prendió el agente de ventas por WhatsApp'
                : 'Se apagó el agente de ventas por WhatsApp',
        ]);

        return response()->json(['agente_ventas_whatsapp' => $data['agente_ventas_whatsapp']]);
    }

    /**
     * Interruptor del agente de logística (spec tenant/050, C-01, y spec 047 v1.4). Apagado, el bot de
     * WhatsApp queda como siempre.
     */
    public function agenteLogistica(Request $request): JsonResponse
    {
        $data = $request->validate([
            'agente_logistica' => ['required', Rule::in(['Si', 'No'])],
        ]);

        ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, $data['agente_logistica']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'configuraciones_tenant',
            'accion' => 'EDICION',
            'descripcion' => $data['agente_logistica'] === 'Si'
                ? 'Se prendió el agente de logística por WhatsApp'
                : 'Se apagó el agente de logística por WhatsApp',
        ]);

        return response()->json(['agente_logistica' => $data['agente_logistica']]);
    }

    /**
     * Teléfonos de prueba del agente de logística (spec tenant/031 v1.17, RN-176): con números, solo
     * esas conversaciones van al agente. Vacío, todos los clientes registrados.
     */
    public function agenteTelefonosPrueba(Request $request): JsonResponse
    {
        $data = $request->validate([
            'agente_telefonos_prueba' => ['present', 'nullable', 'string', 'max:300'],
        ]);

        $escritos = array_values(array_filter(
            array_map('trim', preg_split('/[,;\n]+/', (string) $data['agente_telefonos_prueba']) ?: []),
            fn (string $telefono) => $telefono !== '',
        ));
        $telefonos = [];

        foreach ($escritos as $escrito) {
            $diez = TelefonoMexicano::diezDigitos($escrito);

            if ($diez === null) {
                throw ValidationException::withMessages(['agente_telefonos_prueba' => "El teléfono {$escrito} no tiene 10 dígitos."]);
            }

            $telefonos[$diez] = $diez;
        }

        if (count($telefonos) > ConfiguracionTenant::AGENTE_MAX_TELEFONOS_PRUEBA) {
            throw ValidationException::withMessages(['agente_telefonos_prueba' => 'Son '.ConfiguracionTenant::AGENTE_MAX_TELEFONOS_PRUEBA.' teléfonos de prueba como máximo.']);
        }

        $telefonos = array_values($telefonos);
        ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_TELEFONOS_PRUEBA, implode(',', $telefonos));

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'configuraciones_tenant',
            'accion' => 'EDICION',
            'descripcion' => $telefonos === []
                ? 'El agente de logística atiende a todos los clientes registrados'
                : 'El agente de logística solo atiende a: '.implode(', ', $telefonos),
        ]);

        return response()->json(['agente_telefonos_prueba' => $telefonos]);
    }

    /**
     * Tope de gasto del agente de logística por día, en dólares (spec tenant/050, C-03).
     */
    public function agenteTope(Request $request): JsonResponse
    {
        $data = $request->validate([
            'agente_tope_usd_dia' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $tope = round((float) $data['agente_tope_usd_dia'], 2);
        ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_TOPE_USD_DIA, (string) $tope);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'configuraciones_tenant',
            'accion' => 'EDICION',
            'descripcion' => 'Tope diario del agente de logística: USD '.number_format($tope, 2),
        ]);

        return response()->json(['agente_tope_usd_dia' => $tope]);
    }

    /**
     * Interruptor de los avisos del agente por eventos operativos (spec tenant/050, §5.8, E5-02), aparte
     * del agente de WhatsApp.
     */
    public function agenteEventos(Request $request): JsonResponse
    {
        $data = $request->validate([
            'agente_eventos' => ['required', Rule::in(['Si', 'No'])],
        ]);

        ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_EVENTOS, $data['agente_eventos']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'configuraciones_tenant',
            'accion' => 'EDICION',
            'descripcion' => $data['agente_eventos'] === 'Si'
                ? 'Se prendieron los avisos del agente por eventos'
                : 'Se apagaron los avisos del agente por eventos',
        ]);

        return response()->json(['agente_eventos' => $data['agente_eventos']]);
    }

    /**
     * Tope diario y tiempos de los avisos por eventos (spec tenant/050, §5.8, E5-06 y E5-07).
     */
    public function agenteEventosAjustes(Request $request): JsonResponse
    {
        $reglas = ['agente_eventos_tope_usd_dia' => ['required', 'numeric', 'min:0', 'max:100']];

        foreach (ConfiguracionTenant::AGENTE_EVENTOS_TIEMPOS_RANGO as $llave => [$minimo, $maximo]) {
            $reglas["tiempos.{$llave}"] = ['required', 'integer', "min:{$minimo}", "max:{$maximo}"];
        }

        $data = $request->validate($reglas);
        $tope = round((float) $data['agente_eventos_tope_usd_dia'], 2);
        $tiempos = array_map('intval', array_intersect_key($data['tiempos'], ConfiguracionTenant::AGENTE_EVENTOS_TIEMPOS_OMISION));

        ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_EVENTOS_TOPE_USD_DIA, (string) $tope);
        ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_EVENTOS_TIEMPOS, (string) json_encode($tiempos));

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'configuraciones_tenant',
            'accion' => 'EDICION',
            'descripcion' => 'Avisos del agente: tope USD '.number_format($tope, 2).' y tiempos '.json_encode($tiempos),
        ]);

        return response()->json([
            'agente_eventos_tope_usd_dia' => $tope,
            'agente_eventos_tiempos' => ConfiguracionTenant::agenteEventosTiempos(),
        ]);
    }

    /**
     * Interruptor de la app de clientes (spec tenant/035, D17). Apagado, la app de esta flotilla no
     * deja registrarse, entrar ni pedir.
     */
    public function appClientes(Request $request): JsonResponse
    {
        $data = $request->validate([
            'app_clientes' => ['required', Rule::in(['Si', 'No'])],
        ]);

        ConfiguracionTenant::establecer(ConfiguracionTenant::APP_CLIENTES, $data['app_clientes']);

        Auditoria::create([
            'id_usuario' => $request->user('usuario')->id_usuario,
            'tabla_afectada' => 'configuraciones_tenant',
            'accion' => 'EDICION',
            'descripcion' => $data['app_clientes'] === 'Si'
                ? 'Se prendió la app de clientes'
                : 'Se apagó la app de clientes',
        ]);

        return response()->json(['app_clientes' => $data['app_clientes']]);
    }
}
