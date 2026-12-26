import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import http from '@/lib/http'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import { useMensajesRepartidoresStore } from '@/stores/mensajesRepartidores'
import realtimeService, { type EstadoConexion } from '@/services/realtime'
import type { EstiloRuta, LatLngLike } from '@/services/maps/types'

/**
 * Estado del `/panel` (spec tenant/027).
 *
 * Es la única fuente de verdad de las dos listas laterales y del mapa. Antes cada componente tenía
 * la suya y la recargaba entera con cada evento del canal: `ServiciosEnTurno` paginaba el historial
 * completo de `GET /pedidos`, `ConductoresActivos` y `MapaConductores` pedían por separado
 * `GET /conductores/activos`, y los tres a la vez contra un limitador de 20 peticiones por minuto.
 * El resultado era el 429 que dejaba los dos paneles en "No se pudo cargar", más un parpadeo en
 * cada evento porque la lista se vaciaba para volver a llenarse.
 *
 * Aquí no se recarga: se aplica. Cada evento trae la fila ya resuelta (spec tenant/027, §5) y se
 * escribe encima de la que está en memoria. Solo se vuelve a pedir la lista en los cuatro casos de
 * RN-11 —abrir, reconectar, volver de segundo plano y evento sobre una fila desconocida—, y esas
 * peticiones se agrupan (RN-12) y fusionan por id sin vaciar nada (RN-13).
 */

export type EstadoPedido =
  | 'PENDIENTE'
  | 'PUBLICADO'
  | 'TOMADO'
  | 'ARRIBADO'
  | 'EN_CAMINO'
  | 'ARRIBADO_A_ENTREGA'
  | 'EN_REGRESO'
  | 'DEVUELTO'
  | 'ENTREGADO'
  | 'CANCELADO'
  | 'INCIDENCIA'

export const ESTADOS_FINALES: EstadoPedido[] = ['ENTREGADO', 'CANCELADO', 'INCIDENCIA', 'DEVUELTO']

export interface ViajeEnTurno {
  id_pedido: number
  numero_pedido: string
  direccion_recogida: string
  direccion_entrega: string
  latitud_recogida?: number | string | null
  longitud_recogida?: number | string | null
  latitud_entrega?: number | string | null
  longitud_entrega?: number | string | null
  estado: EstadoPedido
  lo_antes_posible: boolean
  fecha_servicio: string | null
  hora_desde: string | null
  nombre_solicitante: string | null
  telefono_solicitante: string | null
  descripcion_paquete?: string | null
  importe_envio: string | number | null
  /** spec tenant/047, D-25: cuándo se creó, para "Hace X min". Lo mandan `en-turno` y `pedido.creado`. */
  created_at?: string | null
  importe_cobro?: string | number | null
  tarifa_regreso?: string | number | null
  /** spec tenant/044, §6.3: el envío va gratis con esta promoción; `importe_envio` sigue siendo la tarifa normal. */
  promocion?: { codigo: string; importe_normal: string } | null
  /** spec tenant/045, RN-16: se cobró con la tarifa nocturna. */
  tarifa_nocturna?: boolean
  id_conductor: number | null
  conductor_nombre: string | null
  modalidad_pago?: string
  /** spec tenant/047, D-34: el celular del repartidor, para la ficha de Viajes tomados. */
  conductor_celular?: string | null
  /** spec tenant/047, RN-08: la primera hora en que el viaje llegó a cada estado; solo `en-turno` la manda. */
  hitos?: Hitos | null
  /** spec tenant/046, RN-04: quien contrató sin ser cliente registrado. */
  id_cliente?: number | null
  cliente_nombre?: string | null
  nombre_contratante?: string | null
  telefono_contratante?: string | null
  version_ruta?: number
  /** La solicitud de cambio de ruta esperando respuesta, o `null` (spec tenant/046, RN-05). */
  modificacion_pendiente?: ModificacionRuta | null
  /** spec tenant/047 por la 031 v1.9: indicaciones de cada punto y quién entrega en la recogida. */
  referencias_recogida?: string | null
  referencias_entrega?: string | null
  contacto_recogida_nombre?: string | null
  contacto_recogida_telefono?: string | null
  /** Las notas que llegaron después de confirmar, en orden. */
  notas?: NotaPedido[]
  /** Notas del cliente que nadie ha visto: el viaje se marca en la lista. */
  notas_sin_ver?: number
}

export interface NotaPedido {
  id_nota?: number | null
  texto: string
  /** spec 047 v1.1, sección 14: también lo que escribe despacho y lo que contesta el repartidor. */
  origen: 'CLIENTE' | 'DESPACHADOR' | 'REPARTIDOR'
  /** Quién escribió en el Panel ("Laura Torres"); solo en las de despacho. */
  nombre_usuario?: string | null
  visto_en?: string | null
  created_at: string | null
}

/** spec 047 v1.1, RN-MD-05: lo que marca el viaje en la lista hasta que se abre su ficha. */
export function notaMarcaElViaje(origen: NotaPedido['origen']): boolean {
  return origen === 'CLIENTE' || origen === 'REPARTIDOR'
}

export type EstadoConHito =
  'TOMADO' | 'ARRIBADO' | 'EN_CAMINO' | 'ARRIBADO_A_ENTREGA' | 'EN_REGRESO' | 'ENTREGADO'

export type Hitos = Record<EstadoConHito, string | null>

const ESTADOS_CON_HITO: EstadoConHito[] = [
  'TOMADO',
  'ARRIBADO',
  'EN_CAMINO',
  'ARRIBADO_A_ENTREGA',
  'EN_REGRESO',
  'ENTREGADO',
]

function hitosVacios(): Hitos {
  return {
    TOMADO: null,
    ARRIBADO: null,
    EN_CAMINO: null,
    ARRIBADO_A_ENTREGA: null,
    EN_REGRESO: null,
    ENTREGADO: null,
  }
}

/** Una solicitud de cambio de ruta tal como la manda el servidor (spec tenant/046, §10). */
export interface ModificacionRuta {
  uuid: string
  estado: 'pendiente' | 'autorizada' | 'aplicada' | 'rechazada' | 'expirada' | 'cancelada'
  paso: 'CLIENTE' | 'RECEPTOR' | 'ACUERDO' | null
  motivo_cierre: string | null
  rechazada_por: string | null
  cambia_recogida: boolean
  cambia_entrega: boolean
  estado_mensaje_cliente: string | null
  estado_mensaje_receptor: string | null
  vence_en: string | null
  importe_nuevo: string | number
  adicional: string | number
  version_ruta: number | null
}

/** Qué línea toca dibujar, ya decidido por el servidor (spec tenant/026, RN-13). */
export interface Seguimiento {
  hito: 'H1' | 'H2'
  estilo: EstiloRuta
  color: string
  /** `null` en H1: el origen es la posición viva del conductor. */
  origen: LatLngLike | null
  destino: LatLngLike
}

export interface PedidoAsignado {
  id_pedido: number
  numero_pedido: string
  estado: EstadoPedido
  direccion_recogida: string
  latitud_recogida: number
  longitud_recogida: number
  direccion_entrega: string
  latitud_entrega: number
  longitud_entrega: number
  seguimiento: Seguimiento | null
}

export interface ConductorActivo {
  id_conductor: number
  nombre: string
  disponibilidad: string
  color: string
  placa: string | null
  marca: string | null
  saldo_viajes: number
  latitud: number | null
  longitud: number | null
  pedido_asignado: PedidoAsignado | null
  /** spec 047 v1.10, RN-MD-25: respuestas de la conversación general que nadie ha visto (📝). */
  mensajes_sin_leer?: number
}

/** Un mensaje de la conversación general con un repartidor, sin envío (spec 047 v1.10). */
export interface MensajeGeneral {
  id_mensaje: number
  id_conductor: number
  texto: string
  origen: 'DESPACHADOR' | 'REPARTIDOR'
  /** Quién escribió en el Panel ("Laura Torres"); solo en los de despacho. */
  nombre_usuario: string | null
  /** RN-MD-26: cuándo lo vio el repartidor (✓✓). Solo en los de despacho. */
  visto_en: string | null
  created_at: string | null
}

interface EventoBase {
  event_id?: string
}

/** RN-12: los disparos de reconciliación se agrupan en esta ventana. */
const DEBOUNCE_SINCRONIZACION_MS = 500
/** RN-14: cada cuánto se pide el estado real mientras el socket está caído. */
const SONDEO_RESPALDO_MS = 30_000
/** RN-11 (c): volver a la pestaña reconcilia solo si estuvo oculta más que esto. */
const OCULTA_PARA_RECONCILIAR_MS = 60_000
/** RN-22: cuánto dura el resaltado de la fila que acaba de cambiar. */
const RESALTADO_MS = 600
/** RN-06: cuántos `event_id` se recuerdan para descartar repetidos. */
const EVENTOS_RECORDADOS = 200
/** spec 047 v1.11, RN-MD-47: los avisos de la conversación general, que van al canal del Panel. */
const EVENTOS_DEL_CANAL_PANEL = new Set(['conductor.mensaje', 'conductor.mensajes-actualizados'])
/** §7: espera creciente entre reintentos cuando la reconciliación falla. */
const REINTENTOS_MS = [2_000, 4_000, 8_000, 16_000, 30_000]

export const usePanelStore = defineStore('panel', () => {
  const viajes = ref(new Map<number, ViajeEnTurno>())
  const conductores = ref(new Map<number, ConductorActivo>())
  const conexion = ref<EstadoConexion>('conectando')
  /** RN-16: el único estado que muestra esqueleto. Se apaga en la primera carga que sale bien. */
  const primeraCarga = ref(true)
  /** RN-18: hubo un fallo de red y lo que está en pantalla puede estar viejo. */
  const desincronizado = ref(false)
  /** RN-22: claves (`viaje:12`, `conductor:3`, `saldo-tenant`) de las filas que acaban de cambiar. */
  const resaltados = ref(new Set<string>())
  /**
   * Viajes que le quedan al tenant frente a ADMIN_CENTRAL (spec tenant/027 §12). Llega en el `meta`
   * de `pedidos/en-turno`, se reemplaza por `saldo-tenant.cambiado` y se reconcilia con las listas
   * (RN-40). `null` solo antes de la primera carga.
   */
  const saldoViajesTenant = ref<number | null>(null)
  /**
   * Último viaje que se canceló en vivo (por el cliente desde su app o por el modo automático),
   * para que el Panel cierre su ficha si la tenía abierta.
   */
  const ultimaCancelacion = ref<{ id_pedido: number } | null>(null)
  /** Último conductor que se puso en línea, para que la flotilla saque su aviso (spec tenant/019). */
  const ultimaConexionDeConductor = ref<{
    id_conductor: number
    nombre: string
    en: number
  } | null>(null)
  /**
   * Conductor que el despachador pidió ver en el mapa desde la Flotilla (spec tenant/023 v1.1, D-55).
   * `marca` sube en cada clic para que dos clics seguidos sobre el mismo conductor vuelvan a centrar.
   */
  const enfoqueConductor = ref<{ id_conductor: number; marca: number } | null>(null)
  /** spec tenant/047, D-27: un viaje sin repartidor no tiene moto; el mapa centra su recogida. */
  const enfoquePunto = ref<{ lat: number; lng: number; marca: number } | null>(null)
  /**
   * Último cambio de una solicitud de cambio de ruta (spec tenant/046, §10), para que la pantalla de
   * modificación abierta muestre en vivo en qué terminó.
   */
  const ultimaModificacion = ref<(ModificacionRuta & { id_pedido: number }) | null>(null)
  /** spec 047 v1.10, RN-MD-21: el repartidor cuya tarjeta está abierta en el mapa (una a la vez). */
  const tarjetaAbierta = ref<number | null>(null)
  /** Los mensajes de hoy de cada repartidor cuya tarjeta se abrió (D-60). */
  const mensajesGenerales = ref(new Map<number, MensajeGeneral[]>())

  let slug = ''
  let iniciado = false
  let temporizadorSincronizacion: ReturnType<typeof setTimeout> | null = null
  let temporizadorReintento: ReturnType<typeof setTimeout> | null = null
  let temporizadorSondeo: ReturnType<typeof setInterval> | null = null
  let sincronizacionEnVuelo: Promise<void> | null = null
  let sincronizacionPendiente = false
  let intentosFallidos = 0
  let ocultaDesde: number | null = null
  let dejarDeObservarConexion: (() => void) | null = null

  const eventosVistos = new Set<string>()
  const ordenDeEventos: string[] = []
  /** RN-11e: conductores por los que ya se preguntó al servidor, para no preguntar en cada posición. */
  const conductoresPreguntados = new Set<number>()

  // ---------------------------------------------------------------------------------------------
  // Lecturas
  // ---------------------------------------------------------------------------------------------

  /**
   * El mismo orden que devuelve `GET /pedidos/en-turno` (RN-03). Se repite aquí porque un viaje que
   * llega por evento tiene que caer en su sitio sin volver a preguntarle al servidor dónde va.
   */
  const viajesOrdenados = computed<ViajeEnTurno[]>(() =>
    [...viajes.value.values()].sort((a, b) => {
      if (a.lo_antes_posible !== b.lo_antes_posible) return a.lo_antes_posible ? -1 : 1
      const hora = (a.hora_desde ?? '').localeCompare(b.hora_desde ?? '')
      return hora !== 0 ? hora : b.id_pedido - a.id_pedido
    }),
  )

  const conductoresOrdenados = computed<ConductorActivo[]>(() =>
    [...conductores.value.values()].sort((a, b) => a.nombre.localeCompare(b.nombre)),
  )

  const enLinea = computed(() => conductores.value.size)

  /** RN-19: el vacío solo se pinta cuando el servidor confirmó cero, nunca por un fallo. */
  const hayDatos = computed(() => !primeraCarga.value)

  function estaResaltado(clave: string): boolean {
    return resaltados.value.has(clave)
  }

  // ---------------------------------------------------------------------------------------------
  // Ciclo de vida
  // ---------------------------------------------------------------------------------------------

  /**
   * spec 047 v1.11, RN-MD-47: la conversación general llega por `tenant.{slug}.panel`, que solo
   * escuchan el dueño y los despachadores (el aviso lleva el texto). Hasta la v1.10 se escuchaba en el
   * de conductores y la respuesta, el 📝 y el ✓✓ solo aparecían al reconciliar.
   */
  function canalDe(evento: string) {
    return EVENTOS_DEL_CANAL_PANEL.has(evento)
      ? realtimeService.subscribePanel(slug)
      : realtimeService.subscribe(slug)
  }

  function iniciar(nuevoSlug: string) {
    if (iniciado && slug === nuevoSlug) return
    if (iniciado) detener()

    // Volver al Panel del mismo tenant conserva lo que había y solo lo reconcilia: no hay razón para
    // enseñar un esqueleto de algo que ya se sabe. Cambiar de tenant sí borra todo — el store es un
    // singleton y de otro modo se vería un instante la operación de otra empresa.
    if (slug !== '' && slug !== nuevoSlug) {
      viajes.value.clear()
      conductores.value.clear()
      mensajesGenerales.value.clear()
      tarjetaAbierta.value = null
      resaltados.value.clear()
      ultimaConexionDeConductor.value = null
      primeraCarga.value = true
      desincronizado.value = false
    }

    slug = nuevoSlug
    iniciado = true

    for (const [evento, manejador] of Object.entries(REDUCTORES)) {
      canalDe(evento)?.bind(evento, manejador)
    }

    dejarDeObservarConexion = realtimeService.alCambiarEstado(onCambioDeConexion)
    document.addEventListener('visibilitychange', onCambioDeVisibilidad)

    void sincronizar()
  }

  function detener() {
    if (!iniciado) return

    for (const [evento, manejador] of Object.entries(REDUCTORES)) {
      canalDe(evento)?.unbind(evento, manejador)
    }

    dejarDeObservarConexion?.()
    dejarDeObservarConexion = null
    document.removeEventListener('visibilitychange', onCambioDeVisibilidad)

    if (temporizadorSincronizacion !== null) clearTimeout(temporizadorSincronizacion)
    if (temporizadorReintento !== null) clearTimeout(temporizadorReintento)
    if (temporizadorSondeo !== null) clearInterval(temporizadorSondeo)
    temporizadorSincronizacion = null
    temporizadorReintento = null
    temporizadorSondeo = null

    iniciado = false
  }

  /**
   * RN-11 (b) y RN-14. Volver de una caída obliga a reconciliar una vez: mientras el socket estuvo
   * abajo pudo pasar cualquier cosa. Y mientras siga abajo corre el sondeo de respaldo, que es la
   * única petición periódica del Panel — con el socket vivo no hay ninguna.
   */
  function onCambioDeConexion(estado: EstadoConexion) {
    const veniaCaido = conexion.value === 'caido'
    conexion.value = estado

    if (estado === 'vivo') {
      if (temporizadorSondeo !== null) {
        clearInterval(temporizadorSondeo)
        temporizadorSondeo = null
      }
      if (veniaCaido) agendarSincronizacion()
      return
    }

    if (estado === 'caido' && temporizadorSondeo === null) {
      temporizadorSondeo = setInterval(() => agendarSincronizacion(), SONDEO_RESPALDO_MS)
    }
  }

  /**
   * RN-11 (c). Una pestaña en segundo plano deja de recibir eventos de forma fiable —el navegador
   * puede suspender el socket—, así que al volver se reconstruye el estado con **una** petición, no
   * con una por cada evento que se perdió.
   */
  function onCambioDeVisibilidad() {
    if (document.visibilityState === 'hidden') {
      ocultaDesde = Date.now()
      return
    }

    const estuvoOculta =
      ocultaDesde !== null && Date.now() - ocultaDesde > OCULTA_PARA_RECONCILIAR_MS
    ocultaDesde = null
    if (estuvoOculta) agendarSincronizacion()
  }

  // ---------------------------------------------------------------------------------------------
  // Reconciliación (RN-11 a RN-14)
  // ---------------------------------------------------------------------------------------------

  /**
   * RN-11e: llega la posición de un conductor que el Panel no tiene. Es el mismo caso que RN-11d
   * —un evento sobre una fila que debería existir— pero en el evento de mayor frecuencia del
   * sistema, así que no puede pedir una reconciliación cada vez: una posición que llega cada 15 s
   * dispararía una petición cada 15 s, para siempre, cuando el conductor legítimamente no es de
   * este Panel (ya salió de turno). Se pregunta **una vez** por conductor; si la
   * reconciliación no lo trae, es que no es nuestro y se deja de preguntar.
   */
  function preguntarPorConductorDesconocido(idConductor: number) {
    if (conductoresPreguntados.has(idConductor)) return

    conductoresPreguntados.add(idConductor)
    agendarSincronizacion()
  }

  function agendarSincronizacion() {
    if (temporizadorSincronizacion !== null) return

    temporizadorSincronizacion = setTimeout(() => {
      temporizadorSincronizacion = null
      void sincronizar()
    }, DEBOUNCE_SINCRONIZACION_MS)
  }

  async function sincronizar(): Promise<void> {
    // Nunca dos en vuelo (RN-12): la que llega mientras hay otra corriendo se apunta para después,
    // porque puede traer algo que la que ya salió no alcanzó a pedir.
    if (sincronizacionEnVuelo !== null) {
      sincronizacionPendiente = true
      return sincronizacionEnVuelo
    }

    sincronizacionEnVuelo = ejecutarSincronizacion()

    try {
      await sincronizacionEnVuelo
    } finally {
      sincronizacionEnVuelo = null
    }

    if (sincronizacionPendiente) {
      sincronizacionPendiente = false
      agendarSincronizacion()
    }
  }

  async function ejecutarSincronizacion(): Promise<void> {
    if (temporizadorReintento !== null) {
      clearTimeout(temporizadorReintento)
      temporizadorReintento = null
    }

    try {
      const [respuestaViajes, respuestaConductores] = await Promise.all([
        http.get(`/t/${slug}/pedidos/en-turno`),
        http.get(`/t/${slug}/conductores/activos`),
      ])

      fusionarViajes(respuestaViajes.data.data as ViajeEnTurno[])
      fusionarConductores(respuestaConductores.data.data as ConductorActivo[])
      fijarSaldoTenant(respuestaViajes.data.meta?.saldo_viajes_tenant)

      primeraCarga.value = false
      desincronizado.value = false
      intentosFallidos = 0
    } catch {
      // RN-17: no se toca lo que ya está en pantalla. Un fallo de red no puede borrar la operación
      // que el despachador está mirando; solo se avisa de que puede estar vieja (RN-18).
      desincronizado.value = true
      programarReintento()
    }
  }

  function programarReintento() {
    const espera = REINTENTOS_MS[Math.min(intentosFallidos, REINTENTOS_MS.length - 1)]
    intentosFallidos += 1

    if (temporizadorReintento !== null) clearTimeout(temporizadorReintento)
    temporizadorReintento = setTimeout(() => {
      temporizadorReintento = null
      void sincronizar()
    }, espera)
  }

  /** RN-13: fusiona por id. Nunca se vacía la lista para volver a llenarla. */
  function fusionarViajes(lista: ViajeEnTurno[]) {
    const vistos = new Set<number>()

    for (const viaje of lista) {
      vistos.add(viaje.id_pedido)
      const actual = viajes.value.get(viaje.id_pedido)
      viajes.value.set(viaje.id_pedido, actual ? { ...actual, ...viaje } : viaje)
    }

    // Borrar durante la iteración es seguro: el iterador de `Map` contempla que se le quiten claves.
    for (const id of viajes.value.keys()) {
      if (!vistos.has(id)) viajes.value.delete(id)
    }
  }

  function fusionarConductores(lista: ConductorActivo[]) {
    const vistos = new Set<number>()

    for (const conductor of lista) {
      vistos.add(conductor.id_conductor)
      // Llegó: si vuelve a faltar más adelante será otra desincronización, y merece otra pregunta.
      conductoresPreguntados.delete(conductor.id_conductor)
      const actual = conductores.value.get(conductor.id_conductor)
      conductores.value.set(
        conductor.id_conductor,
        actual ? { ...actual, ...conductor } : conductor,
      )
    }

    for (const id of conductores.value.keys()) {
      if (!vistos.has(id)) conductores.value.delete(id)
    }
  }

  // ---------------------------------------------------------------------------------------------
  // Aplicación de eventos (RN-05 a RN-10)
  // ---------------------------------------------------------------------------------------------

  /** RN-06: el mismo aviso puede llegar dos veces (socket y push). El segundo no hace nada. */
  function yaProcesado(evento: EventoBase): boolean {
    const id = evento.event_id
    if (!id) return false

    if (eventosVistos.has(id)) return true

    eventosVistos.add(id)
    ordenDeEventos.push(id)
    if (ordenDeEventos.length > EVENTOS_RECORDADOS) {
      const viejo = ordenDeEventos.shift()
      if (viejo !== undefined) eventosVistos.delete(viejo)
    }

    return false
  }

  function ignorar(evento: EventoBase): boolean {
    return yaProcesado(evento)
  }

  function resaltar(clave: string) {
    resaltados.value.add(clave)
    setTimeout(() => resaltados.value.delete(clave), RESALTADO_MS)
  }

  /** La Flotilla pide y el mapa, que observa `enfoqueConductor`, se mueve (spec tenant/023 v1.1). */
  function enfocarConductor(idConductor: number) {
    enfoqueConductor.value = {
      id_conductor: idConductor,
      marca: (enfoqueConductor.value?.marca ?? 0) + 1,
    }
    resaltar(`conductor:${idConductor}`)
  }

  /** Igual que `enfocarConductor`, pero hacia un punto del mapa (spec tenant/047, D-27). */
  function enfocarPunto(lat: number, lng: number) {
    enfoquePunto.value = { lat, lng, marca: (enfoquePunto.value?.marca ?? 0) + 1 }
  }

  /**
   * RN-39: se escribe el saldo que manda el servidor, nunca se suma ni se resta. Solo se resalta
   * cuando de verdad cambió: la reconciliación lo vuelve a traer y no debe destellar por eso.
   */
  function fijarSaldoTenant(valor: unknown) {
    if (typeof valor !== 'number') return
    if (saldoViajesTenant.value !== null && saldoViajesTenant.value !== valor) {
      resaltar('saldo-tenant')
    }
    saldoViajesTenant.value = valor
  }

  function esFinal(estado: EstadoPedido | undefined): boolean {
    return estado !== undefined && ESTADOS_FINALES.includes(estado)
  }

  /**
   * RN-08: un evento sobre una fila que no está en memoria no es un error, pero si esa fila debería
   * existir es señal de que nos perdimos algo — se pide el estado real una sola vez (RN-11 d).
   */
  function viajeConocido(idPedido: number): ViajeEnTurno | null {
    const viaje = viajes.value.get(idPedido)
    if (!viaje) agendarSincronizacion()
    return viaje ?? null
  }

  function actualizarViaje(idPedido: number, cambios: Partial<ViajeEnTurno>) {
    const viaje = viajes.value.get(idPedido)
    if (!viaje) return

    // RN-09: solo se escriben los campos que vinieron en el evento; el resto se queda como estaba.
    viajes.value.set(idPedido, { ...viaje, ...limpiar(cambios) })
    resaltar(`viaje:${idPedido}`)
  }

  /** Un campo ausente en la carga del evento no significa "ponlo en nulo". */
  function limpiar<T extends object>(cambios: T): Partial<T> {
    return Object.fromEntries(
      Object.entries(cambios).filter(([, valor]) => valor !== undefined),
    ) as Partial<T>
  }

  /**
   * spec tenant/047, RN-08: anota la hora del hito solo la primera vez que el viaje llega a ese
   * estado. Si el evento no trae la hora del servidor se usa la del navegador; la siguiente
   * reconciliación la corrige.
   */
  function conHito(
    viaje: ViajeEnTurno,
    estado: EstadoPedido | undefined,
    cuando: string | undefined,
  ): Hitos | undefined {
    if (estado === undefined || !ESTADOS_CON_HITO.includes(estado as EstadoConHito))
      return undefined

    const hitos = viaje.hitos ?? hitosVacios()
    if (hitos[estado as EstadoConHito] !== null) return undefined

    return { ...hitos, [estado]: cuando ?? new Date().toISOString() }
  }

  /**
   * Un viaje que termina. Si llegó a tener repartidor se queda el resto del día en Viajes tomados con
   * su estado final (spec tenant/047, RN-07); si nunca lo tuvo, sale. El estado se escribe antes de
   * quitar la fila para que el detalle abierto muestre en qué terminó (spec tenant/027, RN-26).
   */
  function terminarViaje(idPedido: number, estadoFinal: EstadoPedido, cuando?: string) {
    const viaje = viajes.value.get(idPedido)
    if (!viaje) return

    viajes.value.set(idPedido, {
      ...viaje,
      estado: estadoFinal,
      hitos: conHito(viaje, estadoFinal, cuando) ?? viaje.hitos,
    })
    resaltar(`viaje:${idPedido}`)

    if (viaje.id_conductor === null) viajes.value.delete(idPedido)
  }

  function actualizarConductor(idConductor: number, cambios: Partial<ConductorActivo>) {
    const conductor = conductores.value.get(idConductor)
    if (!conductor) return

    conductores.value.set(idConductor, { ...conductor, ...limpiar(cambios) })
    resaltar(`conductor:${idConductor}`)
  }

  /** El conductor pasa a "Ocupado": el badge sale de traer un pedido activo (spec tenant/023). */
  function ocuparConductor(
    idConductor: number | null | undefined,
    idPedido: number,
    estado: EstadoPedido,
    seguimiento: Seguimiento | null,
    saldoViajes: number | null | undefined,
  ) {
    if (idConductor === null || idConductor === undefined) return

    const conductor = conductores.value.get(idConductor)
    if (!conductor) {
      agendarSincronizacion()
      return
    }

    const viaje = viajes.value.get(idPedido)

    actualizarConductor(idConductor, {
      saldo_viajes: saldoViajes ?? undefined,
      pedido_asignado: {
        id_pedido: idPedido,
        numero_pedido: viaje?.numero_pedido ?? conductor.pedido_asignado?.numero_pedido ?? '',
        estado,
        direccion_recogida: viaje?.direccion_recogida ?? '',
        latitud_recogida: Number(viaje?.latitud_recogida ?? 0),
        longitud_recogida: Number(viaje?.longitud_recogida ?? 0),
        direccion_entrega: viaje?.direccion_entrega ?? '',
        latitud_entrega: Number(viaje?.latitud_entrega ?? 0),
        longitud_entrega: Number(viaje?.longitud_entrega ?? 0),
        seguimiento,
      },
    })
  }

  function liberarConductor(
    idConductor: number | null | undefined,
    saldoViajes: number | null | undefined,
  ) {
    if (idConductor === null || idConductor === undefined) return

    actualizarConductor(idConductor, {
      pedido_asignado: null,
      saldo_viajes: saldoViajes ?? undefined,
    })
  }

  /** La fila llega resuelta del servidor: se escribe encima de la que hubiera, sin vaciar nada. */
  function insertarViaje(payload: ViajeEnTurno) {
    const actual = viajes.value.get(payload.id_pedido)
    viajes.value.set(payload.id_pedido, actual ? { ...actual, ...payload } : payload)
    resaltar(`viaje:${payload.id_pedido}`)
  }

  // ---------------------------------------------------------------------------------------------
  // Un reductor por evento (RN-07)
  // ---------------------------------------------------------------------------------------------

  interface EventoPedido extends EventoBase {
    id_pedido: number
    estado?: EstadoPedido
    id_conductor?: number | null
    id_conductor_anterior?: number | null
    conductor_nombre?: string | null
    seguimiento?: Seguimiento | null
    saldo_viajes?: number | null
    tarifa_regreso?: string | number | null
    /** spec tenant/047, RN-08: hora del servidor en que ocurrió el cambio. */
    ocurrido_en?: string
  }

  const REDUCTORES: Record<string, (payload: never) => void> = {
    /**
     * El envío acaba de darse de alta. Es el único aviso que llega siempre: `pedido.disponible`
     * depende de que el envío se publique y de que haya conductores elegibles en ese momento, así
     * que un agendado —o uno creado con la flotilla desconectada— no producía ninguno y la fila no
     * aparecía hasta recargar la página.
     */
    'pedido.creado': (payload: ViajeEnTurno & EventoBase) => {
      if (ignorar(payload)) return
      insertarViaje(payload)
    },

    /** Trae el `PedidoResource` completo: la fila se inserta tal cual. */
    'pedido.disponible': (payload: ViajeEnTurno & EventoBase) => {
      if (ignorar(payload)) return
      insertarViaje(payload)
    },

    'pedido.tomado': (payload: EventoPedido) => {
      if (ignorar(payload)) return

      viajeConocido(payload.id_pedido)
      // Una toma nueva empieza los hitos desde cero: los de quien lo devolvió no son de este.
      actualizarViaje(payload.id_pedido, {
        estado: payload.estado ?? 'TOMADO',
        id_conductor: payload.id_conductor ?? null,
        conductor_nombre: payload.conductor_nombre ?? null,
        hitos: { ...hitosVacios(), TOMADO: payload.ocurrido_en ?? new Date().toISOString() },
      })
      // El celular no viene en el evento: lo trae la reconciliación.
      agendarSincronizacion()
      ocuparConductor(
        payload.id_conductor,
        payload.id_pedido,
        payload.estado ?? 'TOMADO',
        payload.seguimiento ?? null,
        payload.saldo_viajes,
      )
    },

    'pedido.estado-cambiado': (payload: EventoPedido) => {
      if (ignorar(payload)) return

      if (esFinal(payload.estado)) {
        terminarViaje(payload.id_pedido, payload.estado as EstadoPedido, payload.ocurrido_en)
        liberarConductor(payload.id_conductor, payload.saldo_viajes)
        return
      }

      const viaje = viajeConocido(payload.id_pedido)
      actualizarViaje(payload.id_pedido, {
        estado: payload.estado,
        tarifa_regreso: payload.tarifa_regreso,
        hitos: viaje ? conHito(viaje, payload.estado, payload.ocurrido_en) : undefined,
      })
      ocuparConductor(
        payload.id_conductor,
        payload.id_pedido,
        payload.estado ?? 'TOMADO',
        payload.seguimiento ?? null,
        payload.saldo_viajes,
      )
    },

    'pedido.entregado': (payload: EventoPedido) => {
      if (ignorar(payload)) return

      terminarViaje(payload.id_pedido, 'ENTREGADO', payload.ocurrido_en)
      liberarConductor(payload.id_conductor, payload.saldo_viajes)
    },

    'pedido.cancelado': (payload: EventoPedido) => {
      if (ignorar(payload)) return

      terminarViaje(payload.id_pedido, 'CANCELADO', payload.ocurrido_en)
      liberarConductor(payload.id_conductor, payload.saldo_viajes)
      // Objeto nuevo cada vez: dos cancelaciones del mismo id también disparan el `watch`.
      ultimaCancelacion.value = { id_pedido: payload.id_pedido }
    },

    /** El Panel cerró por una emergencia un viaje En entrega (spec tenant/022, RN-17). */
    'pedido.incidencia': (payload: EventoPedido) => {
      if (ignorar(payload)) return

      terminarViaje(payload.id_pedido, 'INCIDENCIA', payload.ocurrido_en)
      liberarConductor(payload.id_conductor, payload.saldo_viajes)
    },

    /**
     * El conductor canceló En recogida (spec tenant/006): el viaje regresa a "Viajes pendientes", y
     * como la sección se deriva del estado (RN-29), basta con escribirlo. Aquí `id_conductor` ya
     * viene nulo: a quien hay que liberar es al anterior.
     */
    'pedido.devuelto': (payload: EventoPedido) => {
      if (ignorar(payload)) return

      viajeConocido(payload.id_pedido)
      actualizarViaje(payload.id_pedido, {
        estado: payload.estado ?? 'PUBLICADO',
        id_conductor: null,
        conductor_nombre: null,
        hitos: null,
        conductor_celular: null,
      })
      liberarConductor(payload.id_conductor_anterior, payload.saldo_viajes)
    },

    /** Se agotaron las rondas de oferta (spec tenant/020, RN-04): vuelve a PENDIENTE y sin dueño. */
    'pedido.requiere-asignacion-manual': (payload: EventoPedido) => {
      if (ignorar(payload)) return

      viajeConocido(payload.id_pedido)
      actualizarViaje(payload.id_pedido, {
        estado: payload.estado ?? 'PENDIENTE',
        id_conductor: null,
        conductor_nombre: null,
      })
      liberarConductor(payload.id_conductor, payload.saldo_viajes)
    },

    'conductor.disponibilidad-cambiada': (
      payload: EventoBase & {
        id_conductor: number
        disponibilidad: string
        conductor: ConductorActivo | null
      },
    ) => {
      if (ignorar(payload)) return

      if (payload.disponibilidad === 'FUERA_DE_SERVICIO' || payload.conductor === null) {
        conductores.value.delete(payload.id_conductor)
        return
      }

      const actual = conductores.value.get(payload.id_conductor)
      conductores.value.set(
        payload.id_conductor,
        actual ? { ...actual, ...payload.conductor } : payload.conductor,
      )
      resaltar(`conductor:${payload.id_conductor}`)

      if (!actual) {
        ultimaConexionDeConductor.value = {
          id_conductor: payload.id_conductor,
          nombre: payload.conductor.nombre,
          en: Date.now(),
        }
      }
    },

    /** RN-07: se escribe el saldo resultante que manda el servidor, no se le suma el delta. */
    'saldo.acreditado': (payload: EventoBase & { id_conductor: number; saldo_viajes?: number }) => {
      if (ignorar(payload)) return
      if (payload.saldo_viajes === undefined || payload.saldo_viajes === null) {
        agendarSincronizacion()
        return
      }

      actualizarConductor(payload.id_conductor, { saldo_viajes: payload.saldo_viajes })
    },

    /**
     * spec tenant/027 §12: un envío entregado consumió un viaje del tenant, o ADMIN_CENTRAL
     * acreditó un paquete. `ignorar()` lo descarta por `event_id` (RN-41).
     */
    'saldo-tenant.cambiado': (payload: EventoBase & { saldo_viajes_tenant?: number | null }) => {
      if (ignorar(payload)) return
      if (payload.saldo_viajes_tenant === undefined || payload.saldo_viajes_tenant === null) {
        agendarSincronizacion()
        return
      }

      fijarSaldoTenant(payload.saldo_viajes_tenant)
    },

    /**
     * spec tenant/046, §10: cambió una solicitud de cambio de ruta. Mientras está pendiente se guarda
     * en el envío; al cerrarse se quita, y si se aplicó se pide el envío de nuevo, porque cambiaron
     * sus direcciones y su precio.
     */
    'pedido.modificacion': (payload: EventoBase & ModificacionRuta & { id_pedido: number }) => {
      if (ignorar(payload)) return

      ultimaModificacion.value = { ...payload }
      if (!viajeConocido(payload.id_pedido)) return

      const viaje = viajes.value.get(payload.id_pedido) as ViajeEnTurno
      viajes.value.set(payload.id_pedido, {
        ...viaje,
        modificacion_pendiente: payload.estado === 'pendiente' ? { ...payload } : null,
      })
      resaltar(`viaje:${payload.id_pedido}`)

      if (payload.estado === 'aplicada') agendarSincronizacion()
    },

    /**
     * spec tenant/047 por la 031 v1.9: llegó una nota a un envío. Se agrega a la ficha y, si es del
     * cliente, el viaje queda marcado hasta que alguien abra su ficha.
     */
    'pedido.nota': (
      payload: EventoBase & {
        id_pedido: number
        id_nota?: number | null
        texto: string
        origen: NotaPedido['origen']
        nombre_usuario?: string | null
        created_at: string | null
      },
    ) => {
      if (ignorar(payload)) return
      const viaje = viajeConocido(payload.id_pedido)
      if (!viaje) return
      // Quien la escribió en este Panel ya la agregó con la respuesta del servidor.
      if (payload.id_nota && viaje.notas?.some((n) => n.id_nota === payload.id_nota)) return

      viajes.value.set(payload.id_pedido, {
        ...viaje,
        notas: [
          ...(viaje.notas ?? []),
          {
            id_nota: payload.id_nota ?? null,
            texto: payload.texto,
            origen: payload.origen,
            nombre_usuario: payload.nombre_usuario ?? null,
            created_at: payload.created_at,
          },
        ],
        notas_sin_ver: (viaje.notas_sin_ver ?? 0) + (notaMarcaElViaje(payload.origen) ? 1 : 0),
      })
      resaltar(`viaje:${payload.id_pedido}`)
    },

    /**
     * spec 047 v1.10, RN-MD-24 y RN-MD-25: llegó un mensaje a la conversación general de un
     * repartidor. Si su tarjeta está abierta se agrega y queda leído; si no, el globo suma 📝.
     */
    'conductor.mensaje': (payload: EventoBase & MensajeGeneral) => {
      if (ignorar(payload)) return
      agregarMensajeGeneral(payload)

      if (payload.origen !== 'REPARTIDOR') return
      if (tarjetaAbierta.value === payload.id_conductor) {
        // v1.11: el globo no llegó a sumarla, pero en el servidor sí está sin leer.
        void marcarMensajesLeidos(payload.id_conductor, true)
        return
      }
      const conductor = conductores.value.get(payload.id_conductor)
      if (conductor) {
        conductores.value.set(payload.id_conductor, {
          ...conductor,
          mensajes_sin_leer: (conductor.mensajes_sin_leer ?? 0) + 1,
        })
      }
    },

    /** RN-MD-25 y RN-MD-26: el repartidor vio los mensajes (✓✓) o alguien abrió su tarjeta (📝). */
    'conductor.mensajes-actualizados': (
      payload: EventoBase & {
        id_conductor: number
        tipo: 'VISTOS' | 'LEIDOS'
        hasta_id: number | null
        en: string | null
      },
    ) => {
      if (ignorar(payload)) return

      if (payload.tipo === 'LEIDOS') {
        const conductor = conductores.value.get(payload.id_conductor)
        if (conductor?.mensajes_sin_leer) {
          conductores.value.set(payload.id_conductor, { ...conductor, mensajes_sin_leer: 0 })
        }
        return
      }

      const lista = mensajesGenerales.value.get(payload.id_conductor)
      if (!lista || payload.hasta_id === null) return
      mensajesGenerales.value.set(
        payload.id_conductor,
        lista.map((m) =>
          m.origen === 'DESPACHADOR' &&
          m.visto_en === null &&
          m.id_mensaje <= (payload.hasta_id ?? 0)
            ? { ...m, visto_en: payload.en }
            : m,
        ),
      )
    },

    /**
     * El evento de mayor frecuencia del sistema (spec tenant/021). Mueve al conductor y nada más:
     * ni resalta la fila ni toca la lista, o el panel entero estaría destellando todo el día.
     */
    'ubicacion.actualizada': (
      payload: EventoBase & { id_conductor: number; latitud: number; longitud: number },
    ) => {
      if (yaProcesado(payload)) return

      const conductor = conductores.value.get(payload.id_conductor)
      if (!conductor) {
        preguntarPorConductorDesconocido(payload.id_conductor)
        return
      }

      conductores.value.set(payload.id_conductor, {
        ...conductor,
        latitud: payload.latitud,
        longitud: payload.longitud,
      })
    },
  }

  /**
   * spec tenant/047 por la 031 v1.9: al abrir la ficha, las notas del cliente quedan vistas para
   * toda la flotilla. Se marca aquí primero para no esperar la respuesta.
   */
  async function verNotas(idPedido: number) {
    const viaje = viajes.value.get(idPedido)
    if (!viaje || !viaje.notas_sin_ver) return

    viajes.value.set(idPedido, { ...viaje, notas_sin_ver: 0 })
    try {
      await http.post(`/t/${slug}/pedidos/${idPedido}/notas/vistas`)
    } catch {
      // Si falla, la siguiente sincronización vuelve a traer la marca.
    }
  }

  /**
   * spec 047 v1.1, RN-MD-01: el despachador le escribe al repartidor. La nota se agrega con la
   * respuesta del servidor; el evento `pedido.nota` que llega después se descarta por su id.
   */
  async function escribirAlRepartidor(idPedido: number, texto: string) {
    const { data } = await http.post<NotaPedido>(`/t/${slug}/pedidos/${idPedido}/notas`, { texto })
    const viaje = viajes.value.get(idPedido)
    if (!viaje || viaje.notas?.some((n) => n.id_nota === data.id_nota)) return

    viajes.value.set(idPedido, { ...viaje, notas: [...(viaje.notas ?? []), data] })
  }

  /** Agrega un mensaje general a la lista ya cargada, sin repetirlo si ya llegó por el otro camino. */
  function agregarMensajeGeneral(mensaje: MensajeGeneral) {
    const lista = mensajesGenerales.value.get(mensaje.id_conductor)
    if (!lista || lista.some((m) => m.id_mensaje === mensaje.id_mensaje)) return
    mensajesGenerales.value.set(mensaje.id_conductor, [...lista, mensaje])
  }

  /**
   * spec 047 v1.10, RN-MD-20 y RN-MD-21: abre la tarjeta del repartidor (cierra la que estuviera
   * abierta), trae los mensajes de hoy y quita su 📝.
   */
  async function abrirTarjeta(idConductor: number) {
    tarjetaAbierta.value = idConductor
    void marcarMensajesLeidos(idConductor)
    try {
      const { data } = await http.get<{ data: MensajeGeneral[] }>(
        `/t/${slug}/conductores/${idConductor}/mensajes`,
      )
      // Lo que llegó por socket mientras se pedían se conserva.
      const previos = mensajesGenerales.value.get(idConductor) ?? []
      const ids = new Set(data.data.map((m) => m.id_mensaje))
      mensajesGenerales.value.set(idConductor, [
        ...data.data,
        ...previos.filter((m) => !ids.has(m.id_mensaje)),
      ])
    } catch {
      if (!mensajesGenerales.value.has(idConductor)) mensajesGenerales.value.set(idConductor, [])
    }
  }

  function cerrarTarjeta() {
    tarjetaAbierta.value = null
  }

  /**
   * RN-MD-25: el 📝 se quita aquí primero, sin esperar al servidor. El espectador no marca nada.
   * `forzar` avisa al servidor aunque el globo no tenga 📝: la respuesta que llega con la tarjeta
   * abierta no se suma al globo, pero en el servidor está sin leer (spec 047 v1.11, RN-MD-47).
   */
  async function marcarMensajesLeidos(idConductor: number, forzar = false) {
    // RN-MD-23: el espectador mira sin cambiar nada; su 403 sacaría el aviso de solo lectura.
    if (useTenantAuthStore().esEspectador) return
    const conductor = conductores.value.get(idConductor)
    if (conductor?.mensajes_sin_leer) {
      conductores.value.set(idConductor, { ...conductor, mensajes_sin_leer: 0 })
    }
    const botonMensajes = useMensajesRepartidoresStore()
    const sinLeerEnBoton =
      botonMensajes.conversaciones.find((c) => c.id_conductor === idConductor)?.sin_leer ?? 0
    if (!forzar && !conductor?.mensajes_sin_leer && sinLeerEnBoton === 0) return
    botonMensajes.marcarLeidasLocal(idConductor)
    try {
      await http.post(`/t/${slug}/conductores/${idConductor}/mensajes/leidos`)
      // El botón 💬 pudo sumarla mientras tanto; el aviso LEIDOS también la quita.
      botonMensajes.marcarLeidasLocal(idConductor)
    } catch {
      // Si falla (o es espectador), la siguiente sincronización vuelve a traer la marca.
    }
  }

  /** RN-MD-22 a RN-MD-24: el mensaje se agrega con la respuesta del servidor. */
  async function escribirMensajeGeneral(idConductor: number, texto: string) {
    const { data } = await http.post<MensajeGeneral>(
      `/t/${slug}/conductores/${idConductor}/mensajes`,
      { texto },
    )
    if (!mensajesGenerales.value.has(idConductor)) mensajesGenerales.value.set(idConductor, [])
    agregarMensajeGeneral(data)
  }

  return {
    tarjetaAbierta,
    mensajesGenerales,
    abrirTarjeta,
    cerrarTarjeta,
    escribirMensajeGeneral,
    viajes,
    conductores,
    conexion,
    primeraCarga,
    desincronizado,
    hayDatos,
    viajesOrdenados,
    conductoresOrdenados,
    enLinea,
    saldoViajesTenant,
    ultimaCancelacion,
    ultimaConexionDeConductor,
    enfoqueConductor,
    enfoquePunto,
    enfocarPunto,
    enfocarConductor,
    ultimaModificacion,
    estaResaltado,
    iniciar,
    detener,
    sincronizar,
    verNotas,
    escribirAlRepartidor,
  }
})
