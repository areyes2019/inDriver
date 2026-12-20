<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, ref, useId, watch } from 'vue'
import { useRoute } from 'vue-router'
import axios from 'axios'
import { Icon } from '@iconify/vue'
import http from '@/lib/http'
import mapService from '@/services/maps/MapService'
import type { LatLngLike } from '@/services/maps/types'
import UiAddressAutocomplete from '@/components/ui/UiAddressAutocomplete.vue'
import UiAyudaTutorial from '@/components/ui/UiAyudaTutorial.vue'
import UiModalidadPagoSelector, {
  type ModalidadPago,
} from '@/components/ui/UiModalidadPagoSelector.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import { useHorasProgramables } from '@/composables/useHorasProgramables'
import {
  cuantoFalta,
  horaAmPm,
  type ClaveDia,
  type HorasProgramablesApi,
} from '@/lib/horasProgramables'

/**
 * Ventana "Nuevo envío" (spec tenant/006, versión 2026-12-17). Reemplaza al panel deslizante Nueva
 * Entrega: mismo armado que Modificar ruta (mapa a la izquierda, campos a la derecha) y el precio
 * se calcula en el servidor al pulsar "Calcular envío", que además dibuja la ruta (NE-01 a NE-04).
 *
 * Se queda montada mientras dure la página (`v-show`): lo capturado no se pierde al cerrarla.
 */

interface Punto {
  direccion: string
  lat: number | null
  lng: number | null
}

interface ClienteFrecuente {
  id_cliente: number
  nombre: string
  telefono: string | null
}

interface DireccionClienteApi {
  id_direccion: number
  calle: string
  numero: string | null
  colonia: string | null
  ciudad: string | null
  latitud: string | number | null
  longitud: string | number | null
}

interface Calculo {
  distancia_km: number
  minutos: number | null
  importe_envio: number
  tarifa_nocturna: boolean
  trazo: LatLngLike[]
  sello: string
}

const props = defineProps<{ abierto: boolean }>()
const emit = defineEmits<{ cerrar: []; agendado: [] }>()

const slug = useRoute().params.slug as string
const auth = useTenantAuthStore()
const coberturaBounds = computed(() => auth.usuario?.cobertura_bounds ?? null)
const containerId = `nuevo-envio-${useId()}`
const tituloId = `titulo-nuevo-envio-${useId()}`

const COLOR_RECOGIDA = '#22C55E'
const COLOR_ENTREGA = '#EF4444'
const COLOR_RUTA = '#7C3AED'

const dinero = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' })

// --- Formulario ---

function formInicial() {
  return {
    id_cliente: null as number | null,
    nombre_contratante: '',
    telefono_contratante: '',
    nombre_solicitante: '',
    telefono_solicitante: '',
    descripcion_paquete: '',
    // spec tenant/006, RN-IN-02: las indicaciones de cada punto, opcionales.
    referencias_recogida: '',
    referencias_entrega: '',
    lo_antes_posible: true,
    // spec tenant/006 (versión 2026-12-20): solo hoy o mañana, y la hora de la lista. La hora final
    // la pone el servidor con la ventana de la flotilla.
    dia: 'hoy' as ClaveDia,
    hora_desde: '',
    modalidad_pago: 'RECEPTOR_PAGA_ENVIO' as ModalidadPago,
    importe_cobro: '0',
  }
}

const form = reactive(formInicial())
const recogida = ref<Punto>({ direccion: '', lat: null, lng: null })
const entrega = ref<Punto>({ direccion: '', lat: null, lng: null })
const fieldErrors = reactive<Record<string, string>>({})
const error = ref('')

watch(
  () => form.modalidad_pago,
  (modalidad) => {
    if (modalidad !== 'RECEPTOR_PAGA_ENVIO_PRODUCTOS') form.importe_cobro = '0'
  },
)

function coordenadas(punto: Punto): LatLngLike | null {
  return punto.lat !== null && punto.lng !== null ? { lat: punto.lat, lng: punto.lng } : null
}

function numero(valor: string | number | null): number | null {
  if (valor === null || valor === '') return null
  const n = Number(valor)
  return Number.isNaN(n) ? null : n
}

function limpiarErrores() {
  Object.keys(fieldErrors).forEach((key) => delete fieldErrors[key])
  error.value = ''
}

// --- Horario (spec tenant/006, versión 2026-12-20, RN-NE-08 a RN-NE-11) ---

const horas = useHorasProgramables(async () => {
  const { data } = await http.get<HorasProgramablesApi>(`/t/${slug}/pedidos/horas-programables`)
  return data
})

const abiertoAhora = computed(() => horas.datos.value?.abiertoAhora ?? true)
const horasDelDia = computed(() => horas.dia(form.dia)?.horas ?? [])
const hayHorasHoy = computed(() => (horas.dia('hoy')?.horas.length ?? 0) > 0)
const hayHorasManana = computed(() => (horas.dia('manana')?.horas.length ?? 0) > 0)

function etiquetaHora(hora: string, inicioMs: number): string {
  return form.dia === 'hoy'
    ? `${horaAmPm(hora)} (${cuantoFalta(inicioMs, horas.ahoraMs.value)})`
    : horaAmPm(hora)
}

// Fuera del horario no hay "lo antes posible" (RN-NE-09).
watch(abiertoAhora, (abierto) => {
  if (!abierto) form.lo_antes_posible = false
})

// Sin horas para hoy, queda elegido mañana (RN-NE-10).
watch([hayHorasHoy, () => horas.datos.value], ([hayHoy]) => {
  if (!hayHoy && horas.datos.value && form.dia === 'hoy') form.dia = 'manana'
})

const opcionesDia = computed(() => [
  { clave: 'hoy' as const, texto: 'Hoy', hay: hayHorasHoy.value },
  { clave: 'manana' as const, texto: 'Mañana', hay: hayHorasManana.value },
])

// Mejora 3: si la hora elegida ya no está en la lista (pasó el tiempo), se vacía y se avisa. Al
// cambiar de día solo se vacía (abajo), sin aviso.
watch([horasDelDia, () => form.dia], ([lista, dia], [, diaAntes]) => {
  if (dia !== diaAntes) return
  if (form.hora_desde !== '' && !lista.some((h) => h.hora === form.hora_desde)) {
    form.hora_desde = ''
    fieldErrors.hora_desde = 'Esa hora ya no está disponible, elige otra.'
  }
})

watch(
  () => form.dia,
  () => {
    form.hora_desde = ''
  },
)

/** La fecha que corresponde a "hoy" o "mañana" para el servidor. */
function fechaElegida(): string | null {
  return horas.dia(form.dia)?.fecha ?? null
}

// --- Cliente frecuente (NE-10) ---

const busquedaCliente = ref('')
const resultadosClientes = ref<ClienteFrecuente[]>([])
const mostrarResultados = ref(false)
const clienteElegido = ref<ClienteFrecuente | null>(null)
const direccionesCliente = ref<Array<Punto & { id: number }>>([])
let temporizadorBusqueda: ReturnType<typeof setTimeout> | undefined
let turnoBusqueda = 0

function onBuscarCliente() {
  clearTimeout(temporizadorBusqueda)
  const texto = busquedaCliente.value.trim()
  if (texto.length < 2) {
    resultadosClientes.value = []
    mostrarResultados.value = false
    return
  }

  temporizadorBusqueda = setTimeout(async () => {
    const turno = ++turnoBusqueda
    try {
      const { data } = await http.get(`/t/${slug}/clientes`, {
        params: { search: texto, estado: 'Activo' },
      })
      if (turno !== turnoBusqueda) return
      resultadosClientes.value = data.data as ClienteFrecuente[]
      mostrarResultados.value = true
    } catch {
      resultadosClientes.value = []
    }
  }, 300)
}

function textoDireccion(d: DireccionClienteApi): string {
  return [[d.calle, d.numero].filter(Boolean).join(' '), d.colonia, d.ciudad]
    .filter((parte): parte is string => Boolean(parte && parte.trim()))
    .join(', ')
}

function usarDireccionCliente(d: Punto) {
  recogida.value = { direccion: d.direccion, lat: d.lat, lng: d.lng }
  const coord = coordenadas(recogida.value)
  if (coord && mapaListo.value) mapService.centerOn(containerId, coord)
}

async function elegirCliente(cliente: ClienteFrecuente) {
  clienteElegido.value = cliente
  form.id_cliente = cliente.id_cliente
  busquedaCliente.value = ''
  mostrarResultados.value = false
  direccionesCliente.value = []

  try {
    const { data } = await http.get(`/t/${slug}/clientes/${cliente.id_cliente}/direcciones`)
    const direcciones = (data.data as DireccionClienteApi[]).map((d) => ({
      id: d.id_direccion,
      direccion: textoDireccion(d),
      lat: numero(d.latitud),
      lng: numero(d.longitud),
    }))

    if (direcciones.length === 1) usarDireccionCliente(direcciones[0]!)
    else direccionesCliente.value = direcciones
  } catch {
    // Sin sus direcciones, la recogida se captura a mano.
  }
}

function quitarCliente() {
  clienteElegido.value = null
  form.id_cliente = null
  direccionesCliente.value = []
}

// --- Direcciones (NE-07, NE-08) ---

function alElegirDireccion(
  cual: 'recogida' | 'entrega',
  posicion: { lat: number | null; lng: number | null },
) {
  const punto = cual === 'recogida' ? recogida : entrega
  punto.value = { ...punto.value, lat: posicion.lat, lng: posicion.lng }
  const coord = coordenadas(punto.value)
  if (coord && mapaListo.value) mapService.centerOn(containerId, coord)
}

async function alArrastrar(cual: 'recogida' | 'entrega', posicion: LatLngLike) {
  const punto = cual === 'recogida' ? recogida : entrega
  punto.value = { ...punto.value, lat: posicion.lat, lng: posicion.lng }

  const direccion = await mapService.reverseGeocode(posicion)
  // Si mientras Google contestaba el punto se volvió a mover, manda el último arrastre.
  if (punto.value.lat !== posicion.lat || punto.value.lng !== posicion.lng) return
  punto.value = {
    ...punto.value,
    direccion:
      direccion ?? `Ubicación en el mapa (${posicion.lat.toFixed(5)}, ${posicion.lng.toFixed(5)})`,
  }
}

// --- Mapa ---

const mapaListo = ref(false)

function pintarMarcadores() {
  if (!mapaListo.value) return
  mapService.clearMarkers(containerId)

  const puntoRecogida = coordenadas(recogida.value)
  const puntoEntrega = coordenadas(entrega.value)

  if (puntoRecogida) {
    mapService.addMarker(containerId, 'recogida', puntoRecogida, {
      title: 'Recogida',
      color: COLOR_RECOGIDA,
      draggable: true,
      onDragEnd: (posicion) => void alArrastrar('recogida', posicion),
    })
  }
  if (puntoEntrega) {
    mapService.addMarker(containerId, 'entrega', puntoEntrega, {
      title: 'Entrega',
      color: COLOR_ENTREGA,
      draggable: true,
      onDragEnd: (posicion) => void alArrastrar('entrega', posicion),
    })
  }
}

function dibujarRuta() {
  if (!mapaListo.value || !calculo.value) return
  mapService.drawPath(containerId, 'ruta', calculo.value.trazo, { color: COLOR_RUTA })
  mapService.fitToPositions(containerId, calculo.value.trazo)
}

async function prepararMapa() {
  if (!mapService.hasApiKey()) return
  await nextTick()

  if (mapaListo.value) {
    mapService.resize(containerId)
    return
  }

  const bounds = coberturaBounds.value
  await mapService.initialize(containerId, {
    center: bounds
      ? { lat: (bounds.north + bounds.south) / 2, lng: (bounds.east + bounds.west) / 2 }
      : undefined,
    zoom: 12,
  })
  mapaListo.value = true
  pintarMarcadores()
  dibujarRuta()
}

watch(
  () => [recogida.value.lat, recogida.value.lng, entrega.value.lat, entrega.value.lng],
  () => pintarMarcadores(),
)

// --- Calcular envío ---

const calculo = ref<Calculo | null>(null)
const calculando = ref(false)

// El cálculo vale para estos puntos y este horario: si cambian, hay que volver a calcular.
watch(
  () => [
    recogida.value.lat,
    recogida.value.lng,
    entrega.value.lat,
    entrega.value.lng,
    form.lo_antes_posible,
    form.dia,
    form.hora_desde,
  ],
  () => {
    if (calculo.value === null) return
    calculo.value = null
    if (mapaListo.value) mapService.clearRoute(containerId, 'ruta')
  },
)

const puedeCalcular = computed(
  () =>
    coordenadas(recogida.value) !== null &&
    coordenadas(entrega.value) !== null &&
    (form.lo_antes_posible || form.hora_desde !== '') &&
    !calculando.value,
)

/** RN-NE-04 y RN-NE-10: la lista ya solo trae horas válidas; el servidor lo revisa otra vez. */
function horarioValido(): boolean {
  if (form.lo_antes_posible) {
    if (abiertoAhora.value) return true
    fieldErrors.lo_antes_posible = 'Ahora estamos fuera del horario de atención. Programa el envío.'
    return false
  }

  if (!form.hora_desde || fechaElegida() === null) {
    fieldErrors.hora_desde = 'Elige la hora del envío o marca "Lo antes posible".'
    return false
  }
  return true
}

function mensajeDeError(err: unknown, porDefecto: string): string {
  if (axios.isAxiosError(err)) {
    const datos = err.response?.data as { message?: string; errors?: Record<string, string[]> }
    const primero = datos?.errors ? Object.values(datos.errors)[0]?.[0] : undefined
    return datos?.message ?? primero ?? porDefecto
  }
  return porDefecto
}

async function calcular() {
  limpiarErrores()
  if (!puedeCalcular.value || !horarioValido()) return

  calculando.value = true
  try {
    const { data } = await http.post(`/t/${slug}/pedidos/calcular`, {
      recogida: coordenadas(recogida.value),
      entrega: coordenadas(entrega.value),
      lo_antes_posible: form.lo_antes_posible,
      fecha_servicio: form.lo_antes_posible ? null : fechaElegida(),
      hora_desde: form.lo_antes_posible ? null : form.hora_desde,
    })
    calculo.value = {
      distancia_km: Number(data.distancia_km),
      minutos: data.minutos === null ? null : Number(data.minutos),
      importe_envio: Number(data.importe_envio),
      tarifa_nocturna: Boolean(data.tarifa_nocturna),
      trazo: data.trazo as LatLngLike[],
      sello: data.sello as string,
    }
    dibujarRuta()
  } catch (err) {
    calculo.value = null
    if (axios.isAxiosError(err) && err.response?.status === 422 && err.response.data?.errors) {
      for (const [campo, mensajes] of Object.entries(
        err.response.data.errors as Record<string, string[]>,
      )) {
        fieldErrors[campo] = mensajes[0] ?? ''
      }
    } else {
      error.value = mensajeDeError(err, 'No se pudo calcular el envío, intenta de nuevo.')
    }
  } finally {
    calculando.value = false
  }
}

// --- Agendar envío ---

const enviando = ref(false)

const puedeAgendar = computed(
  () =>
    calculo.value !== null &&
    form.nombre_solicitante.trim() !== '' &&
    form.telefono_solicitante.trim() !== '' &&
    form.descripcion_paquete.trim() !== '' &&
    !enviando.value,
)

function limpiarFormulario() {
  Object.assign(form, formInicial())
  recogida.value = { direccion: '', lat: null, lng: null }
  entrega.value = { direccion: '', lat: null, lng: null }
  clienteElegido.value = null
  busquedaCliente.value = ''
  direccionesCliente.value = []
  calculo.value = null
  limpiarErrores()
  if (mapaListo.value) {
    mapService.clearMarkers(containerId)
    mapService.clearRoute(containerId, 'ruta')
  }
}

/**
 * spec tenant/006, NE-11: la misma regla que `TelefonoMexicano::diezDigitos` del servidor: 10 dígitos,
 * con 52 o 521 delante permitidos, y sin importar espacios, guiones o paréntesis.
 */
function telefonoDeDiezDigitos(texto: string): boolean {
  return /^(?:521|52)?\d{10}$/.test(texto.replace(/\D+/g, ''))
}

async function agendar() {
  limpiarErrores()
  if (!calculo.value || !puedeAgendar.value) return

  if (!telefonoDeDiezDigitos(form.telefono_solicitante)) {
    fieldErrors.telefono_solicitante = 'El teléfono de quien recibe debe tener 10 dígitos.'
    return
  }

  enviando.value = true
  try {
    await http.post(`/t/${slug}/pedidos`, {
      ...form,
      // "Hoy" o "mañana" viaja como fecha_servicio; `undefined` no se manda.
      dia: undefined,
      // Con cliente registrado se usa su teléfono: el solicitante capturado no aplica (spec 046, RN-03).
      nombre_contratante: form.id_cliente === null ? form.nombre_contratante.trim() || null : null,
      telefono_contratante:
        form.id_cliente === null ? form.telefono_contratante.trim() || null : null,
      fecha_servicio: form.lo_antes_posible ? null : fechaElegida(),
      hora_desde: form.lo_antes_posible ? null : form.hora_desde,
      referencias_recogida: form.referencias_recogida.trim() || null,
      referencias_entrega: form.referencias_entrega.trim() || null,
      direccion_recogida: recogida.value.direccion,
      latitud_recogida: recogida.value.lat,
      longitud_recogida: recogida.value.lng,
      direccion_entrega: entrega.value.direccion,
      latitud_entrega: entrega.value.lat,
      longitud_entrega: entrega.value.lng,
      importe_envio: calculo.value.importe_envio,
      sello: calculo.value.sello,
    })
    limpiarFormulario()
    emit('agendado')
  } catch (err) {
    if (axios.isAxiosError(err) && err.response?.status === 422) {
      const datos = err.response.data as { message?: string; errors?: Record<string, string[]> }
      // El cálculo ya no sirve (venció, cambió el precio o los puntos): hay que volver a calcular.
      if (datos.errors?.sello) {
        calculo.value = null
        if (mapaListo.value) mapService.clearRoute(containerId, 'ruta')
        error.value = datos.message ?? datos.errors.sello[0] ?? 'Vuelve a calcular el envío.'
        return
      }
      for (const [campo, mensajes] of Object.entries(datos.errors ?? {})) {
        fieldErrors[campo] = mensajes[0] ?? ''
      }
      if (!datos.errors) error.value = datos.message ?? 'Revisa los datos del envío.'
    } else if (axios.isAxiosError(err) && err.response?.status === 403) {
      error.value = mensajeDeError(err, 'No puedes crear envíos con tu rol.')
    } else {
      error.value = 'No se pudo agendar el envío, intenta de nuevo.'
    }
  } finally {
    enviando.value = false
  }
}

// --- Abrir y cerrar ---

const buscadorRef = ref<HTMLInputElement>()

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.preventDefault()
    emit('cerrar')
  }
}

watch(
  () => props.abierto,
  async (visible) => {
    if (visible) {
      horas.iniciar()
      window.addEventListener('keydown', onKeydown)
      await prepararMapa()
      if (!clienteElegido.value) buscadorRef.value?.focus()
    } else {
      horas.detener()
      window.removeEventListener('keydown', onKeydown)
    }
  },
  { immediate: true },
)

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown)
  clearTimeout(temporizadorBusqueda)
  if (mapaListo.value) mapService.destroy(containerId)
})

const claseCampo =
  'w-full rounded-lg border border-default px-3 py-2 text-sm text-heading focus:ring-2 focus:ring-accent focus:outline-none'
</script>

<template>
  <div
    v-show="abierto"
    class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40 p-4"
    role="dialog"
    aria-modal="true"
    :aria-labelledby="tituloId"
    data-testid="nuevo-envio-modal"
  >
    <div class="flex h-[90vh] w-full max-w-6xl overflow-hidden rounded-2xl bg-white shadow-2xl">
      <!-- Mapa -->
      <div class="relative hidden w-3/5 bg-slate-100 md:block">
        <div v-if="mapService.hasApiKey()" :id="containerId" class="h-full w-full" />
        <p v-else class="p-5 text-sm text-black/50">
          Configura la clave de Google Maps para ver el mapa.
        </p>
        <div
          class="absolute bottom-3 left-3 flex flex-col gap-1 rounded-lg bg-white/95 px-3 py-2 text-xs text-heading shadow"
        >
          <span class="flex items-center gap-2">
            <span class="inline-block h-2.5 w-2.5 rounded-full bg-[#22C55E]"></span> Recogida
          </span>
          <span class="flex items-center gap-2">
            <span class="inline-block h-2.5 w-2.5 rounded-full bg-[#EF4444]"></span> Entrega
          </span>
          <span class="flex items-center gap-2">
            <span class="inline-block w-5 border-t-2 border-violet-600"></span> Ruta del envío
          </span>
          <span v-if="!calculo" class="text-black/50">Arrastra un punto para ajustarlo.</span>
        </div>
      </div>

      <!-- Datos -->
      <div class="flex w-full flex-col md:w-2/5">
        <header class="flex items-start justify-between gap-3 border-b border-default px-5 py-4">
          <div class="flex items-center gap-2">
            <h2 :id="tituloId" class="text-lg font-semibold text-heading">Nuevo envío</h2>
            <UiAyudaTutorial numero="04" />
          </div>
          <button
            type="button"
            class="rounded-lg bg-slate-100 p-2 text-heading hover:bg-slate-200 focus:ring-2 focus:ring-accent focus:outline-none"
            aria-label="Cerrar"
            @click="emit('cerrar')"
          >
            ✕
          </button>
        </header>

        <div class="flex-1 space-y-4 overflow-y-auto px-5 py-4">
          <!-- Cliente frecuente -->
          <div>
            <label
              :for="`${containerId}-cliente`"
              class="mb-1 block text-sm font-semibold text-heading"
            >
              Cliente frecuente
            </label>
            <div
              v-if="clienteElegido"
              class="flex items-center justify-between gap-2 rounded-lg border border-default bg-slate-50 px-3 py-2 text-sm"
            >
              <span class="text-heading">
                {{ clienteElegido.nombre }}
                <span v-if="clienteElegido.telefono" class="text-body">
                  · {{ clienteElegido.telefono }}
                </span>
              </span>
              <button
                type="button"
                class="rounded p-1 text-body hover:bg-black/5 focus:ring-2 focus:ring-accent focus:outline-none"
                aria-label="Quitar cliente frecuente"
                @click="quitarCliente"
              >
                ✕
              </button>
            </div>
            <div v-else class="relative">
              <input
                :id="`${containerId}-cliente`"
                ref="buscadorRef"
                v-model="busquedaCliente"
                type="search"
                autocomplete="off"
                placeholder="Ninguno / solicitante ocasional — busca por nombre o teléfono"
                :class="claseCampo"
                @input="onBuscarCliente"
                @focus="mostrarResultados = resultadosClientes.length > 0"
                @blur="mostrarResultados = false"
              />
              <ul
                v-if="mostrarResultados"
                class="absolute z-10 mt-1 max-h-56 w-full overflow-y-auto rounded-lg border border-gray-200 bg-white shadow-lg"
              >
                <li
                  v-for="cliente in resultadosClientes"
                  :key="cliente.id_cliente"
                  class="cursor-pointer px-3 py-2 text-sm text-heading hover:bg-accent/10"
                  @mousedown.prevent="elegirCliente(cliente)"
                >
                  {{ cliente.nombre }}
                  <span v-if="cliente.telefono" class="text-body">· {{ cliente.telefono }}</span>
                </li>
                <li v-if="resultadosClientes.length === 0" class="px-3 py-2 text-sm text-body">
                  Sin clientes con ese nombre o teléfono.
                </li>
              </ul>
            </div>
          </div>

          <!-- spec tenant/046, RN-04: a quien se le pide autorizar un cambio de ruta. -->
          <div v-if="form.id_cliente === null" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1 block text-sm font-semibold text-heading">
                🧑‍💼 Nombre del solicitante <span class="font-normal text-black/50">(opcional)</span>
              </span>
              <input
                v-model="form.nombre_contratante"
                type="text"
                maxlength="120"
                :class="claseCampo"
              />
              <span v-if="fieldErrors.nombre_contratante" class="mt-1 block text-xs text-red-600">
                {{ fieldErrors.nombre_contratante }}
              </span>
            </label>
            <label class="block">
              <span class="mb-1 block text-sm font-semibold text-heading">
                💬 WhatsApp del solicitante
                <span class="font-normal text-black/50">(opcional)</span>
              </span>
              <input
                v-model="form.telefono_contratante"
                type="tel"
                inputmode="tel"
                maxlength="20"
                :class="claseCampo"
              />
              <span v-if="fieldErrors.telefono_contratante" class="mt-1 block text-xs text-red-600">
                {{ fieldErrors.telefono_contratante }}
              </span>
            </label>
          </div>

          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <label class="block">
              <span class="mb-1 block text-sm font-semibold text-heading">
                👤 Nombre de quien recibe
              </span>
              <input v-model="form.nombre_solicitante" type="text" :class="claseCampo" />
              <span v-if="fieldErrors.nombre_solicitante" class="mt-1 block text-xs text-red-600">
                {{ fieldErrors.nombre_solicitante }}
              </span>
            </label>
            <label class="block">
              <span class="mb-1 block text-sm font-semibold text-heading">
                📞 Teléfono de quien recibe
              </span>
              <input
                v-model="form.telefono_solicitante"
                type="tel"
                inputmode="tel"
                maxlength="20"
                placeholder="10 dígitos"
                :class="claseCampo"
              />
              <span v-if="fieldErrors.telefono_solicitante" class="mt-1 block text-xs text-red-600">
                {{ fieldErrors.telefono_solicitante }}
              </span>
            </label>
          </div>

          <label class="block">
            <span class="mb-1 block text-sm font-semibold text-heading">📦 Qué se envía</span>
            <input
              v-model="form.descripcion_paquete"
              type="text"
              maxlength="150"
              placeholder="Por ejemplo: un pastel, documentos, caja con ropa"
              :class="claseCampo"
            />
            <span v-if="fieldErrors.descripcion_paquete" class="mt-1 block text-xs text-red-600">
              {{ fieldErrors.descripcion_paquete }}
            </span>
          </label>

          <div>
            <span class="mb-1 block text-sm font-semibold text-heading"
              >📍 Dirección de recogida</span
            >
            <div v-if="direccionesCliente.length > 1" class="mb-2">
              <span class="mb-1 block text-xs text-body">Recoger en:</span>
              <div class="flex flex-wrap gap-2">
                <button
                  v-for="d in direccionesCliente"
                  :key="d.id"
                  type="button"
                  class="rounded-full border px-3 py-1 text-xs font-medium transition-colors focus:ring-2 focus:ring-accent focus:outline-none"
                  :class="
                    recogida.direccion === d.direccion
                      ? 'border-transparent bg-accent-soft text-accent'
                      : 'border-default text-heading hover:bg-black/5'
                  "
                  @click="usarDireccionCliente(d)"
                >
                  {{ d.direccion }}
                </button>
              </div>
            </div>
            <UiAddressAutocomplete
              v-model="recogida.direccion"
              :bounds="coberturaBounds"
              :resuelta="recogida.lat !== null"
              mostrar-indicador
              @select="alElegirDireccion('recogida', $event)"
            />
            <span v-if="fieldErrors.direccion_recogida" class="mt-1 block text-xs text-red-600">
              {{ fieldErrors.direccion_recogida }}
            </span>
            <textarea
              v-model="form.referencias_recogida"
              rows="2"
              maxlength="500"
              placeholder="Indicaciones (opcional): a nombre de quién está, si ya está pagado, referencias"
              aria-label="Indicaciones al recoger"
              :class="claseCampo"
              class="mt-2"
            />
            <span v-if="fieldErrors.referencias_recogida" class="mt-1 block text-xs text-red-600">
              {{ fieldErrors.referencias_recogida }}
            </span>
          </div>

          <div>
            <span class="mb-1 block text-sm font-semibold text-heading"
              >🏁 Dirección de entrega</span
            >
            <UiAddressAutocomplete
              v-model="entrega.direccion"
              :bounds="coberturaBounds"
              :resuelta="entrega.lat !== null"
              mostrar-indicador
              @select="alElegirDireccion('entrega', $event)"
            />
            <span v-if="fieldErrors.direccion_entrega" class="mt-1 block text-xs text-red-600">
              {{ fieldErrors.direccion_entrega }}
            </span>
            <textarea
              v-model="form.referencias_entrega"
              rows="2"
              maxlength="500"
              placeholder="Indicaciones (opcional): portón negro, tocar fuerte, dejar con el vigilante"
              aria-label="Indicaciones al entregar"
              :class="claseCampo"
              class="mt-2"
            />
            <span v-if="fieldErrors.referencias_entrega" class="mt-1 block text-xs text-red-600">
              {{ fieldErrors.referencias_entrega }}
            </span>
          </div>

          <!-- Horario (spec tenant/006, versión 2026-12-20) -->
          <div>
            <label class="flex items-center gap-2">
              <input
                v-model="form.lo_antes_posible"
                type="checkbox"
                class="rounded border-gray-300 disabled:opacity-50"
                :disabled="!abiertoAhora"
              />
              <span class="text-sm font-semibold text-heading">Lo antes posible</span>
            </label>
            <p v-if="!abiertoAhora" class="mt-1 text-xs text-body">
              Fuera del horario de atención ({{ horas.datos.value?.horario }}): solo se puede
              programar.
            </p>
            <span v-if="fieldErrors.lo_antes_posible" class="mt-1 block text-xs text-red-600">
              {{ fieldErrors.lo_antes_posible }}
            </span>
          </div>

          <div v-if="!form.lo_antes_posible" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div>
              <span class="mb-1 block text-sm font-semibold text-heading">Día</span>
              <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="Día del envío">
                <button
                  v-for="opcion in opcionesDia"
                  :key="opcion.clave"
                  type="button"
                  role="radio"
                  :aria-checked="form.dia === opcion.clave"
                  :disabled="!opcion.hay"
                  class="rounded-lg border px-3 py-2 text-sm font-semibold transition-colors focus:ring-2 focus:ring-accent focus:outline-none disabled:cursor-not-allowed disabled:opacity-40"
                  :class="
                    form.dia === opcion.clave
                      ? 'border-transparent bg-accent-soft text-accent'
                      : 'border-default text-heading hover:bg-black/5'
                  "
                  @click="form.dia = opcion.clave"
                >
                  {{ opcion.texto }}
                </button>
              </div>
              <span v-if="fieldErrors.fecha_servicio" class="mt-1 block text-xs text-red-600">
                {{ fieldErrors.fecha_servicio }}
              </span>
            </div>
            <label class="block">
              <span class="mb-1 block text-sm font-semibold text-heading">Hora</span>
              <select v-model="form.hora_desde" :class="claseCampo">
                <option value="" disabled>
                  {{ horasDelDia.length > 0 ? 'Elige una hora' : 'Sin horas disponibles' }}
                </option>
                <option v-for="h in horasDelDia" :key="h.hora" :value="h.hora">
                  {{ etiquetaHora(h.hora, h.inicioMs) }}
                </option>
              </select>
            </label>
            <span v-if="fieldErrors.hora_desde" class="block text-xs text-red-600 sm:col-span-2">
              {{ fieldErrors.hora_desde }}
            </span>
            <span
              v-else-if="horas.fallo.value && !horas.datos.value"
              class="block text-xs text-red-600 sm:col-span-2"
            >
              No se pudieron cargar las horas. Cierra y vuelve a abrir la ventana.
            </span>
          </div>

          <!-- Pago -->
          <div>
            <span class="mb-1 block text-sm font-semibold text-heading">Modalidad de pago</span>
            <UiModalidadPagoSelector v-model="form.modalidad_pago" />
            <span v-if="fieldErrors.modalidad_pago" class="mt-1 block text-xs text-red-600">
              {{ fieldErrors.modalidad_pago }}
            </span>
          </div>

          <label v-if="form.modalidad_pago === 'RECEPTOR_PAGA_ENVIO_PRODUCTOS'" class="block">
            <span class="mb-1 block text-sm font-semibold text-heading">Importe de cobro</span>
            <input
              v-model="form.importe_cobro"
              type="number"
              step="0.01"
              min="0"
              :class="claseCampo"
            />
            <span v-if="fieldErrors.importe_cobro" class="mt-1 block text-xs text-red-600">
              {{ fieldErrors.importe_cobro }}
            </span>
          </label>

          <!-- Resumen del cálculo -->
          <section
            v-if="calculo"
            class="rounded-lg border border-accent/30 bg-accent/5 px-3 py-3 text-sm"
            aria-live="polite"
          >
            <dl class="space-y-1">
              <div class="flex justify-between">
                <dt class="text-body">Distancia</dt>
                <dd class="text-heading">{{ calculo.distancia_km.toFixed(1) }} km</dd>
              </div>
              <div v-if="calculo.minutos" class="flex justify-between">
                <dt class="text-body">Tiempo estimado</dt>
                <dd class="text-heading">{{ calculo.minutos }} min</dd>
              </div>
            </dl>
            <p v-if="calculo.tarifa_nocturna" class="mt-2 flex items-center gap-1 text-body">
              <Icon icon="lucide:moon" class="h-4 w-4" aria-hidden="true" />
              Incluye tarifa nocturna
            </p>
            <div class="mt-3 flex items-baseline justify-between border-t border-accent/20 pt-3">
              <span class="font-semibold text-heading">Total del viaje</span>
              <span class="text-xl font-bold text-heading">
                {{ dinero.format(calculo.importe_envio) }}
              </span>
            </div>
          </section>
          <p v-else class="text-sm text-body">
            Elige las dos direcciones y pulsa "Calcular envío" para ver la ruta y el precio.
          </p>

          <p
            v-if="fieldErrors.sello || fieldErrors.importe_envio"
            role="alert"
            class="text-sm text-red-600"
          >
            {{ fieldErrors.sello || fieldErrors.importe_envio }}
          </p>
          <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>
        </div>

        <footer class="flex flex-wrap justify-end gap-2 border-t border-default px-5 py-3">
          <button
            type="button"
            class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-heading hover:bg-black/5"
            @click="emit('cerrar')"
          >
            Cancelar
          </button>
          <button
            type="button"
            :disabled="!puedeCalcular"
            class="rounded-lg bg-slate-800 px-3 py-2 text-sm font-semibold text-white hover:opacity-90 disabled:opacity-60"
            @click="calcular"
          >
            {{ calculando ? 'Calculando…' : 'Calcular envío' }}
          </button>
          <button
            type="button"
            :disabled="!puedeAgendar"
            class="rounded-lg bg-accent px-3 py-2 text-sm font-semibold text-white hover:opacity-90 disabled:opacity-60"
            @click="agendar"
          >
            {{ enviando ? 'Agendando…' : 'Agendar envío' }}
          </button>
        </footer>
      </div>
    </div>
  </div>
</template>
