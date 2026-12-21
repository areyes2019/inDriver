<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { useRoute } from 'vue-router'
import axios from 'axios'
import http from '@/lib/http'
import mapService from '@/services/maps/MapService'
import type { LatLngLike } from '@/services/maps/types'
import { faseDe, sePuedeCambiarRecogida } from '@/lib/estadosPedido'
import { iniciales } from '@/lib/iniciales'
import UiAddressAutocomplete from '@/components/ui/UiAddressAutocomplete.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import { usePanelStore, type ModificacionRuta, type ViajeEnTurno } from '@/stores/panel'

/**
 * Modificar la ruta de un envío (spec tenant/046, §7.1). Es la única pantalla del cambio: la abren la
 * ficha del envío y el menú de la gotita del conductor. Calcular no guarda nada; "Solicitar
 * autorización" crea la solicitud y le escribe al cliente, y el envío solo cambia cuando el cliente
 * autoriza. Con una solicitud pendiente, la pantalla la sigue en vivo y deja retirarla o confirmar el
 * pago por acuerdo.
 */

interface Punto {
  direccion: string
  lat: number | null
  lng: number | null
}

interface Calculo {
  cambia_recogida: boolean
  cambia_entrega: boolean
  trazo_propuesto: LatLngLike[]
  distancia_vigente_km: number
  km_consolidados_nuevos: number
  distancia_pendiente_km: number
  distancia_nueva_km: number
  importe_anterior: number
  adicional: number
  importe_nuevo: number
  sin_cambio_tarifa: boolean
  minutos_estimados: number | null
  flujo: 'SIMPLE' | 'OPCIONES'
  opciones: string[]
}

type Solicitud = ModificacionRuta & { observaciones_acuerdo?: string | null }

const props = defineProps<{ viaje: ViajeEnTurno }>()
const emit = defineEmits<{ cerrar: [] }>()

const slug = useRoute().params.slug as string
const panel = usePanelStore()
const auth = useTenantAuthStore()
const containerId = `modificar-ruta-${useId()}`
const coberturaBounds = computed(() => auth.usuario?.cobertura_bounds ?? null)

const COLOR_RECOGIDA = '#22C55E'
const COLOR_ENTREGA = '#EF4444'
const COLOR_VIGENTE = '#9CA3AF'
const COLOR_PROPUESTA = '#7C3AED'

const MODALIDADES: Record<string, string> = {
  RECEPTOR_PAGA_ENVIO: 'Receptor paga envío',
  REMITENTE_PAGA_ENVIO: 'Remitente paga envío',
  RECEPTOR_PAGA_ENVIO_PRODUCTOS: 'Receptor paga envío y productos',
  // spec tenant/048: solo nace por WhatsApp.
  REMITENTE_PAGA_ENVIO_PRODUCTOS: 'Remitente paga envío · cobrar producto',
}

const OPCIONES: Record<string, string> = {
  AUTORIZAR: 'Autorizar',
  RECHAZAR: 'Rechazar',
  PAGA_RECEPTOR: 'Paga el receptor',
  PAGO_ACUERDO: 'Pago por acuerdo',
}

const PASOS: Record<string, string> = {
  CLIENTE: 'Esperando la respuesta del cliente.',
  RECEPTOR: 'El cliente eligió "Paga el receptor". Esperando que el receptor acepte.',
  ACUERDO: 'El cliente eligió "Pago por acuerdo". Confirma el acuerdo para aplicar el cambio.',
}

const MENSAJE: Record<string, string> = {
  sent: 'Enviado',
  delivered: 'Entregado',
  read: 'Leído',
  failed: 'No se pudo entregar',
}

const CIERRES: Record<string, string> = {
  RETIRADA: 'Retiraste la solicitud. El envío sigue como estaba.',
  ENVIO_CANCELADO: 'El envío se cerró antes de la respuesta.',
  MENSAJE_FALLIDO: 'El WhatsApp al cliente no se pudo entregar. El envío sigue como estaba.',
  NO_APLICABLE: 'El envío cambió antes de la respuesta y ya no se pudo aplicar. Sigue como estaba.',
}

const dinero = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' })

function pesos(valor: string | number | null | undefined): string {
  return dinero.format(Number(valor ?? 0))
}

function km(valor: number): string {
  return `${Number(valor).toFixed(1)} km`
}

function numero(valor: number | string | null | undefined): number | null {
  if (valor === null || valor === undefined || valor === '') return null
  const n = Number(valor)
  return Number.isNaN(n) ? null : n
}

// --- Datos del envío ---

const recogidaVigente = computed<Punto>(() => ({
  direccion: props.viaje.direccion_recogida,
  lat: numero(props.viaje.latitud_recogida),
  lng: numero(props.viaje.longitud_recogida),
}))
const entregaVigente = computed<Punto>(() => ({
  direccion: props.viaje.direccion_entrega,
  lat: numero(props.viaje.latitud_entrega),
  lng: numero(props.viaje.longitud_entrega),
}))

const recogida = ref<Punto>({ ...recogidaVigente.value })
const entrega = ref<Punto>({ ...entregaVigente.value })
const motivo = ref('')
const telefonoSolicitante = ref('')

const puedeCambiarRecogida = computed(() => sePuedeCambiarRecogida(props.viaje.estado))
const conductor = computed(() =>
  props.viaje.id_conductor !== null
    ? (panel.conductores.get(props.viaje.id_conductor) ?? null)
    : null,
)
const posicionConductor = computed<LatLngLike | null>(() =>
  conductor.value?.latitud != null && conductor.value?.longitud != null
    ? { lat: conductor.value.latitud, lng: conductor.value.longitud }
    : null,
)

function distinto(a: Punto, b: Punto): boolean {
  if (a.lat === null || a.lng === null || b.lat === null || b.lng === null) return false
  return a.lat.toFixed(6) !== b.lat.toFixed(6) || a.lng.toFixed(6) !== b.lng.toFixed(6)
}

const cambiaRecogida = computed(() => distinto(recogida.value, recogidaVigente.value))
const cambiaEntrega = computed(() => distinto(entrega.value, entregaVigente.value))

// --- Lo que dice el servidor de este envío ---

const disponible = ref<{ puede: boolean; mensaje: string | null }>({ puede: true, mensaje: null })
const telefonoGuardado = ref<string | null>(null)
const telefonoReceptor = ref<string | null>(null)
const cargandoInfo = ref(true)

async function cargarInfo() {
  try {
    const { data } = await http.get(`/t/${slug}/pedidos/${props.viaje.id_pedido}/modificaciones`)
    disponible.value = data.disponibilidad
    telefonoGuardado.value = data.telefono_solicitante
    telefonoReceptor.value = data.telefono_receptor
  } catch {
    // Si falla, calcular lo vuelve a validar y dice por qué.
  } finally {
    cargandoInfo.value = false
  }
}

const faltaTelefono = computed(() => !cargandoInfo.value && telefonoGuardado.value === null)

// --- Calcular ---

const calculo = ref<Calculo | null>(null)
const calculando = ref(false)
const error = ref('')

function mensajeDeError(err: unknown, porDefecto: string): string {
  if (axios.isAxiosError(err)) {
    const datos = err.response?.data as { message?: string; errors?: Record<string, string[]> }
    const primero = datos?.errors ? Object.values(datos.errors)[0]?.[0] : undefined
    return primero ?? datos?.message ?? porDefecto
  }
  return porDefecto
}

/** Solo viajan los puntos que cambiaron: el servidor compara contra lo guardado (RN-08). */
function puntosQueCambian(): Record<string, Punto> {
  const datos: Record<string, Punto> = {}
  if (cambiaRecogida.value) datos.recogida = recogida.value
  if (cambiaEntrega.value) datos.entrega = entrega.value
  return datos
}

async function recalcular() {
  error.value = ''
  if (!cambiaRecogida.value && !cambiaEntrega.value) {
    error.value = 'Elige una dirección de recogida o de entrega distinta a la actual.'
    return
  }

  calculando.value = true
  try {
    const { data } = await http.post(
      `/t/${slug}/pedidos/${props.viaje.id_pedido}/modificaciones/calcular`,
      puntosQueCambian(),
    )
    calculo.value = data
    dibujarPropuesta()
  } catch (err) {
    calculo.value = null
    error.value = mensajeDeError(err, 'No se pudo calcular la ruta.')
  } finally {
    calculando.value = false
  }
}

// Cualquier cambio de puntos deja viejo el cálculo: hay que recalcular antes de solicitar.
watch(
  () => [recogida.value.lat, recogida.value.lng, entrega.value.lat, entrega.value.lng],
  () => {
    if (calculo.value === null) return
    calculo.value = null
    mapService.clearRoute(containerId, 'propuesta')
  },
)

// --- Solicitar ---

const solicitud = ref<Solicitud | null>(props.viaje.modificacion_pendiente ?? null)
const enviando = ref(false)

const motivoValido = computed(() => {
  const largo = motivo.value.trim().length
  return largo >= 5 && largo <= 200
})
const puedeSolicitar = computed(
  () =>
    calculo.value !== null &&
    motivoValido.value &&
    (!faltaTelefono.value || telefonoSolicitante.value.replace(/\D/g, '').length >= 10) &&
    !enviando.value,
)

async function solicitar() {
  if (!puedeSolicitar.value) return

  enviando.value = true
  error.value = ''
  try {
    const { data } = await http.post(`/t/${slug}/pedidos/${props.viaje.id_pedido}/modificaciones`, {
      ...puntosQueCambian(),
      motivo: motivo.value.trim(),
      telefono_solicitante: faltaTelefono.value ? telefonoSolicitante.value : undefined,
    })
    solicitud.value = data
  } catch (err) {
    error.value = mensajeDeError(err, 'No se pudo enviar la solicitud.')
  } finally {
    enviando.value = false
  }
}

// La solicitud sigue en vivo por `pedido.modificacion` (spec tenant/046, §10).
watch(
  () => panel.ultimaModificacion,
  (cambio) => {
    if (!cambio || cambio.id_pedido !== props.viaje.id_pedido) return
    if (solicitud.value !== null && solicitud.value.uuid !== cambio.uuid) return
    solicitud.value = { ...solicitud.value, ...cambio }
  },
)

const pendiente = computed(() => solicitud.value?.estado === 'pendiente')

const resultado = computed(() => {
  const s = solicitud.value
  if (!s || s.estado === 'pendiente') return null

  switch (s.estado) {
    case 'aplicada':
    case 'autorizada':
      return { ok: true, texto: `Cambio aplicado. Precio del envío: ${pesos(s.importe_nuevo)}.` }
    case 'rechazada':
      return {
        ok: false,
        texto:
          s.rechazada_por === 'RECEPTOR'
            ? 'El receptor no aceptó pagar la diferencia. El envío sigue como estaba.'
            : 'El cliente rechazó el cambio. El envío sigue como estaba.',
      }
    case 'expirada':
      return { ok: false, texto: 'No hubo respuesta a tiempo. El envío sigue como estaba.' }
    default:
      return {
        ok: false,
        texto:
          CIERRES[s.motivo_cierre ?? ''] ?? 'La solicitud se cerró. El envío sigue como estaba.',
      }
  }
})

// --- Contador ---

const ahora = ref(Date.now())
let reloj: ReturnType<typeof setInterval> | null = null

const restante = computed(() => {
  const vence = solicitud.value?.vence_en
  if (!vence) return null
  const segundos = Math.max(0, Math.round((new Date(vence).getTime() - ahora.value) / 1000))
  return `${Math.floor(segundos / 60)}:${String(segundos % 60).padStart(2, '0')}`
})

// --- Retirar y confirmar acuerdo ---

const trabajando = ref(false)
const observaciones = ref('')

async function retirar() {
  if (!solicitud.value) return
  trabajando.value = true
  error.value = ''
  try {
    const { data } = await http.delete(`/t/${slug}/modificaciones/${solicitud.value.uuid}`)
    solicitud.value = data
  } catch (err) {
    error.value = mensajeDeError(err, 'No se pudo retirar la solicitud.')
  } finally {
    trabajando.value = false
  }
}

async function confirmarAcuerdo() {
  if (!solicitud.value) return
  trabajando.value = true
  error.value = ''
  try {
    const { data } = await http.post(
      `/t/${slug}/modificaciones/${solicitud.value.uuid}/confirmar-acuerdo`,
      { observaciones: observaciones.value.trim() || null },
    )
    solicitud.value = data
  } catch (err) {
    error.value = mensajeDeError(err, 'No se pudo confirmar el acuerdo.')
  } finally {
    trabajando.value = false
  }
}

/** Otro cambio sobre el mismo envío, después de que el anterior se cerró. */
function nuevaModificacion() {
  solicitud.value = null
  calculo.value = null
  motivo.value = ''
  recogida.value = { ...recogidaVigente.value }
  entrega.value = { ...entregaVigente.value }
  void cargarInfo()
  pintarMarcadores()
  dibujarVigente()
  mapService.clearRoute(containerId, 'propuesta')
}

// --- Mapa ---

const mapaListo = ref(false)

function coordenadas(punto: Punto): LatLngLike | null {
  return punto.lat !== null && punto.lng !== null ? { lat: punto.lat, lng: punto.lng } : null
}

function pintarMarcadores() {
  if (!mapaListo.value) return
  mapService.clearMarkers(containerId)

  const editable = !pendiente.value && resultado.value === null
  const puntoRecogida = coordenadas(recogida.value)
  const puntoEntrega = coordenadas(entrega.value)

  if (puntoRecogida) {
    mapService.addMarker(containerId, 'recogida', puntoRecogida, {
      title: 'Recogida',
      color: COLOR_RECOGIDA,
      draggable: editable && puedeCambiarRecogida.value,
      onDragEnd: (posicion) => {
        recogida.value = { ...recogida.value, ...posicion }
      },
    })
  }
  if (puntoEntrega) {
    mapService.addMarker(containerId, 'entrega', puntoEntrega, {
      title: 'Entrega',
      color: COLOR_ENTREGA,
      draggable: editable,
      onDragEnd: (posicion) => {
        entrega.value = { ...entrega.value, ...posicion }
      },
    })
  }
  if (posicionConductor.value && conductor.value) {
    mapService.addMarker(containerId, 'conductor', posicionConductor.value, {
      title: conductor.value.nombre,
      color: conductor.value.color,
      iniciales: iniciales(conductor.value.nombre),
    })
  }
}

/** La ruta que el envío sigue hoy, gris y discontinua (§7.1). */
function dibujarVigente() {
  if (!mapaListo.value) return
  const conPaquete = !puedeCambiarRecogida.value
  const desde = conPaquete
    ? (posicionConductor.value ?? coordenadas(recogidaVigente.value))
    : coordenadas(recogidaVigente.value)
  const hasta = coordenadas(entregaVigente.value)
  if (!desde || !hasta) return

  void mapService.drawRoute(containerId, 'vigente', [desde, hasta], {
    color: COLOR_VIGENTE,
    estilo: 'GUIONES',
  })
}

/** La propuesta la trae el servidor ya medida: se pinta sin volver a pedirla a Google. */
function dibujarPropuesta() {
  if (!mapaListo.value || !calculo.value) return
  mapService.drawPath(containerId, 'propuesta', calculo.value.trazo_propuesto, {
    color: COLOR_PROPUESTA,
  })
}

function alElegirDireccion(
  cual: 'recogida' | 'entrega',
  posicion: { lat: number | null; lng: number | null },
) {
  const punto = cual === 'recogida' ? recogida : entrega
  punto.value = { ...punto.value, lat: posicion.lat, lng: posicion.lng }
  const coord = coordenadas(punto.value)
  if (coord) mapService.centerOn(containerId, coord)
}

watch(
  () => [
    recogida.value.lat,
    recogida.value.lng,
    entrega.value.lat,
    entrega.value.lng,
    pendiente.value,
  ],
  () => pintarMarcadores(),
)
watch(posicionConductor, (posicion) => {
  if (posicion && mapaListo.value) mapService.updateMarker(containerId, 'conductor', posicion)
})

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') emit('cerrar')
}

onMounted(async () => {
  window.addEventListener('keydown', onKeydown)
  reloj = setInterval(() => (ahora.value = Date.now()), 1000)
  void cargarInfo()

  if (!mapService.hasApiKey()) return
  await nextTick()
  await mapService.initialize(containerId, {
    center: coordenadas(entregaVigente.value) ?? undefined,
    zoom: 13,
  })
  mapaListo.value = true
  pintarMarcadores()
  dibujarVigente()
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown)
  if (reloj !== null) clearInterval(reloj)
  if (mapaListo.value) mapService.destroy(containerId)
})
</script>

<template>
  <div
    class="fixed inset-0 z-[60] flex items-center justify-center bg-black/40 p-4"
    role="dialog"
    aria-modal="true"
    aria-labelledby="titulo-modificar-ruta"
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
            <span class="inline-block w-5 border-t-2 border-dashed border-gray-400"></span> Ruta
            actual
          </span>
          <span class="flex items-center gap-2">
            <span class="inline-block w-5 border-t-2 border-violet-600"></span> Ruta propuesta
          </span>
          <span v-if="!pendiente && !resultado" class="text-black/50">
            Arrastra un punto para ajustarlo.
          </span>
        </div>
      </div>

      <!-- Datos -->
      <div class="flex w-full flex-col md:w-2/5">
        <header class="flex items-start justify-between gap-3 border-b border-default px-5 py-4">
          <div>
            <p class="text-xs font-semibold tracking-wide text-body uppercase">
              Envío #{{ viaje.numero_pedido }} · {{ faseDe(viaje.estado) }}
            </p>
            <h2 id="titulo-modificar-ruta" class="text-lg font-semibold text-heading">
              Modificar ruta
            </h2>
            <p class="text-xs text-body">
              {{ viaje.conductor_nombre ?? 'Sin repartidor' }} ·
              {{ MODALIDADES[viaje.modalidad_pago ?? ''] ?? viaje.modalidad_pago }}
            </p>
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
          <p
            v-if="!disponible.puede"
            role="alert"
            class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800"
          >
            {{ disponible.mensaje }}
          </p>

          <!-- Solicitud en curso -->
          <section v-if="pendiente && solicitud" class="space-y-3">
            <div class="rounded-lg bg-violet-50 px-3 py-3">
              <p class="text-sm font-semibold text-heading">
                {{ PASOS[solicitud.paso ?? 'CLIENTE'] }}
              </p>
              <p v-if="restante" class="mt-1 text-sm text-body">
                Tiempo para responder: <span class="font-mono font-semibold">{{ restante }}</span>
              </p>
              <p class="mt-1 text-xs text-body">
                WhatsApp al cliente:
                {{ MENSAJE[solicitud.estado_mensaje_cliente ?? ''] ?? 'Enviando…' }}
                <template v-if="solicitud.estado_mensaje_receptor">
                  · al receptor: {{ MENSAJE[solicitud.estado_mensaje_receptor] }}
                </template>
              </p>
              <p class="mt-1 text-xs text-body">
                Precio si se aplica: {{ pesos(solicitud.importe_nuevo) }}
                <template v-if="Number(solicitud.adicional) > 0">
                  (+{{ pesos(solicitud.adicional) }})
                </template>
              </p>
            </div>

            <template v-if="solicitud.paso === 'ACUERDO'">
              <p class="text-xs text-body">
                Al confirmar, declaras que hay un acuerdo de pago con el cliente. No significa que
                el dinero ya llegó: queda en Pendientes por cambios de ruta.
              </p>
              <label for="observaciones-acuerdo" class="block text-sm font-semibold text-heading">
                Observaciones (opcional)
              </label>
              <textarea
                id="observaciones-acuerdo"
                v-model="observaciones"
                rows="2"
                maxlength="255"
                class="w-full rounded-lg border border-default px-3 py-2 text-sm text-heading focus:ring-2 focus:ring-accent focus:outline-none"
              />
              <button
                type="button"
                :disabled="trabajando"
                class="w-full rounded-lg bg-accent py-2.5 text-sm font-semibold text-white hover:opacity-90 disabled:opacity-60"
                @click="confirmarAcuerdo"
              >
                Confirmar acuerdo
              </button>
            </template>

            <button
              type="button"
              :disabled="trabajando"
              class="w-full rounded-lg border border-gray-300 py-2.5 text-sm font-semibold text-heading hover:bg-black/5 disabled:opacity-60"
              @click="retirar"
            >
              Retirar solicitud
            </button>
          </section>

          <!-- Resultado -->
          <section v-else-if="resultado" class="space-y-3">
            <p
              class="rounded-lg px-3 py-3 text-sm font-semibold"
              :class="
                resultado.ok ? 'bg-success-bg text-success-text' : 'bg-slate-100 text-heading'
              "
            >
              {{ resultado.texto }}
            </p>
            <button
              v-if="disponible.puede"
              type="button"
              class="w-full rounded-lg border border-gray-300 py-2.5 text-sm font-semibold text-heading hover:bg-black/5"
              @click="nuevaModificacion"
            >
              Hacer otro cambio
            </button>
          </section>

          <!-- Captura -->
          <template v-else>
            <div>
              <label class="mb-1 block text-sm font-semibold text-heading">Recogida</label>
              <UiAddressAutocomplete
                v-if="puedeCambiarRecogida"
                v-model="recogida.direccion"
                :bounds="coberturaBounds"
                :resuelta="true"
                mostrar-indicador
                @select="alElegirDireccion('recogida', $event)"
              />
              <p v-else class="text-sm text-body">
                {{ viaje.direccion_recogida }}
                <span class="block text-xs text-black/50">Ya se recogió: no se puede cambiar.</span>
              </p>
            </div>

            <div>
              <label class="mb-1 block text-sm font-semibold text-heading">Entrega</label>
              <UiAddressAutocomplete
                v-model="entrega.direccion"
                :bounds="coberturaBounds"
                :resuelta="true"
                mostrar-indicador
                @select="alElegirDireccion('entrega', $event)"
              />
            </div>

            <div>
              <label for="motivo-cambio" class="mb-1 block text-sm font-semibold text-heading">
                Motivo
              </label>
              <textarea
                id="motivo-cambio"
                v-model="motivo"
                rows="2"
                maxlength="200"
                placeholder="Por ejemplo: el cliente se cambió de domicilio"
                class="w-full rounded-lg border border-default px-3 py-2 text-sm text-heading focus:ring-2 focus:ring-accent focus:outline-none"
              />
              <p class="text-xs text-black/50">De 5 a 200 caracteres.</p>
            </div>

            <div v-if="faltaTelefono">
              <label
                for="telefono-solicitante"
                class="mb-1 block text-sm font-semibold text-heading"
              >
                WhatsApp de quien pidió el envío
              </label>
              <input
                id="telefono-solicitante"
                v-model="telefonoSolicitante"
                type="tel"
                inputmode="tel"
                maxlength="20"
                placeholder="10 dígitos"
                class="w-full rounded-lg border border-default px-3 py-2 text-sm text-heading focus:ring-2 focus:ring-accent focus:outline-none"
              />
              <p class="text-xs text-black/50">
                A este número se le pide la autorización. Se guarda en el envío.
              </p>
            </div>
            <p v-else-if="telefonoGuardado" class="text-xs text-body">
              Se pedirá la autorización al WhatsApp {{ telefonoGuardado }}.
            </p>
            <p v-if="telefonoReceptor" class="text-xs text-body">
              Teléfono del receptor: {{ telefonoReceptor }}
            </p>

            <!-- Comparación -->
            <section v-if="calculo" class="rounded-lg border border-default px-3 py-3 text-sm">
              <dl class="space-y-1">
                <div class="flex justify-between">
                  <dt class="text-body">Distancia actual</dt>
                  <dd class="text-heading">{{ km(calculo.distancia_vigente_km) }}</dd>
                </div>
                <div v-if="calculo.km_consolidados_nuevos > 0" class="flex justify-between">
                  <dt class="text-body">Ya recorrido</dt>
                  <dd class="text-heading">{{ km(calculo.km_consolidados_nuevos) }}</dd>
                </div>
                <div class="flex justify-between">
                  <dt class="text-body">Por recorrer con el cambio</dt>
                  <dd class="text-heading">{{ km(calculo.distancia_pendiente_km) }}</dd>
                </div>
                <div class="flex justify-between font-semibold">
                  <dt class="text-heading">Distancia nueva</dt>
                  <dd class="text-heading">{{ km(calculo.distancia_nueva_km) }}</dd>
                </div>
                <div v-if="calculo.minutos_estimados" class="flex justify-between">
                  <dt class="text-body">Tiempo estimado</dt>
                  <dd class="text-heading">{{ calculo.minutos_estimados }} min</dd>
                </div>
              </dl>
              <dl class="mt-3 space-y-1 border-t border-default pt-3">
                <div class="flex justify-between">
                  <dt class="text-body">Precio actual</dt>
                  <dd class="text-heading">{{ pesos(calculo.importe_anterior) }}</dd>
                </div>
                <template v-if="!calculo.sin_cambio_tarifa">
                  <div class="flex justify-between">
                    <dt class="text-body">Adicional</dt>
                    <dd class="text-heading">+{{ pesos(calculo.adicional) }}</dd>
                  </div>
                  <div class="flex justify-between font-semibold">
                    <dt class="text-heading">Precio nuevo</dt>
                    <dd class="text-heading">{{ pesos(calculo.importe_nuevo) }}</dd>
                  </div>
                </template>
                <p v-else class="font-semibold text-heading">Sin cambio de tarifa</p>
              </dl>
              <p class="mt-3 border-t border-default pt-3 text-xs text-body">
                El cliente verá: {{ calculo.opciones.map((o) => OPCIONES[o] ?? o).join(' · ') }}
              </p>
            </section>
          </template>

          <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>
        </div>

        <footer
          v-if="!pendiente && !resultado"
          class="flex flex-wrap justify-end gap-2 border-t border-default px-5 py-3"
        >
          <button
            type="button"
            class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-heading hover:bg-black/5"
            @click="emit('cerrar')"
          >
            Cancelar
          </button>
          <button
            type="button"
            :disabled="calculando || !disponible.puede"
            class="rounded-lg bg-slate-800 px-3 py-2 text-sm font-semibold text-white hover:opacity-90 disabled:opacity-60"
            @click="recalcular"
          >
            {{ calculando ? 'Calculando...' : 'Recalcular ruta' }}
          </button>
          <button
            type="button"
            :disabled="!puedeSolicitar || !disponible.puede"
            class="rounded-lg bg-accent px-3 py-2 text-sm font-semibold text-white hover:opacity-90 disabled:opacity-60"
            @click="solicitar"
          >
            {{ enviando ? 'Enviando...' : 'Solicitar autorización al cliente' }}
          </button>
        </footer>
      </div>
    </div>
  </div>
</template>
