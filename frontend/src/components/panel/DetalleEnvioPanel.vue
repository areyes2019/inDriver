<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { Icon } from '@iconify/vue'
import axios from 'axios'
import http from '@/lib/http'
import {
  faseDe,
  sePuedeCancelar,
  sePuedeCerrarPorIncidencia,
  sePuedeModificarRuta,
} from '@/lib/estadosPedido'
import { usePanelStore } from '@/stores/panel'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import UiConfirmDialog from '@/components/ui/UiConfirmDialog.vue'
import IndicacionesViaje from '@/components/panel/IndicacionesViaje.vue'
import AvisosAgenteLista from '@/components/panel/AvisosAgenteLista.vue'
import type { ViajeEnTurno } from '@/stores/panel'

const props = defineProps<{ viaje: ViajeEnTurno | null }>()

const emit = defineEmits<{ cerrar: []; cancelado: []; modificarRuta: [idPedido: number] }>()

const route = useRoute()
const slug = route.params.slug as string

const confirmando = ref(false)
const cancelando = ref(false)
const errorCancelar = ref<string | null>(null)
const motivoIncidencia = ref('')
const panel = usePanelStore()
const auth = useTenantAuthStore()
// spec tenant/050 §5.8, E5-05: los avisos del agente de este envío, si la flotilla los tiene prendidos.
const avisosDelEnvio = ref(0)

// spec tenant/046, §12: el botón sale con la flotilla encendida, en los estados de §5 y para quien
// opera (RN-01); un espectador solo mira.
const modificable = computed(
  () =>
    props.viaje !== null &&
    auth.usuario?.modificar_ruta === true &&
    !auth.esEspectador &&
    sePuedeModificarRuta(props.viaje.estado),
)
const pendienteRuta = computed(() => props.viaje?.modificacion_pendiente ?? null)

const TEXTO_PASO: Record<string, string> = {
  CLIENTE: 'Esperando respuesta del cliente',
  RECEPTOR: 'Esperando que el receptor acepte',
  ACUERDO: 'Falta confirmar el pago por acuerdo',
}

// --- Historial de modificaciones (RN-62) ---

interface ModificacionHistorial {
  uuid: string
  estado: string
  motivo: string
  motivo_cierre: string | null
  rechazada_por: string | null
  importe_anterior: string
  importe_nuevo: string
  adicional: string
  cubre_adicional: string | null
  recogida_nueva: { direccion: string } | null
  entrega_nueva: { direccion: string } | null
  usuario: string | null
  created_at: string | null
}

const ESTADO_HISTORIAL: Record<string, string> = {
  pendiente: 'Pendiente',
  autorizada: 'Autorizada',
  aplicada: 'Aplicada',
  rechazada: 'Rechazada',
  expirada: 'Sin respuesta',
  cancelada: 'Cancelada',
}

const historialAbierto = ref(false)
const historial = ref<ModificacionHistorial[] | null>(null)
const errorHistorial = ref(false)
const fechaCorta = new Intl.DateTimeFormat('es-MX', { dateStyle: 'short', timeStyle: 'short' })

async function cargarHistorial() {
  const viaje = props.viaje
  if (!viaje) return
  errorHistorial.value = false
  try {
    const { data } = await http.get(`/t/${slug}/pedidos/${viaje.id_pedido}/modificaciones`)
    if (props.viaje?.id_pedido === viaje.id_pedido) historial.value = data.modificaciones
  } catch {
    errorHistorial.value = true
  }
}

function alternarHistorial() {
  historialAbierto.value = !historialAbierto.value
  if (historialAbierto.value) void cargarHistorial()
}

// Una solicitud que cambia mientras el historial está abierto se refleja sin recargar a mano.
watch(
  () => panel.ultimaModificacion,
  (cambio) => {
    if (historialAbierto.value && cambio?.id_pedido === props.viaje?.id_pedido)
      void cargarHistorial()
  },
)

const formatoImporte = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' })

/**
 * spec tenant/027, RN-26: el detalle sigue al envío en vivo. Si termina mientras está abierto, no
 * se cierra solo —eso le arrancaría la pantalla de las manos a quien la está leyendo—: muestra en
 * qué acabó y deja de ofrecer cancelar, porque ya no hay nada que cancelar.
 */
const ESTADOS_FINALES: Record<string, { texto: string; clase: string }> = {
  ENTREGADO: { texto: faseDe('ENTREGADO'), clase: 'bg-success-bg text-success-text' },
  CANCELADO: { texto: faseDe('CANCELADO'), clase: 'bg-red-100 text-red-700' },
  INCIDENCIA: { texto: faseDe('INCIDENCIA'), clase: 'bg-red-100 text-red-700' },
  DEVUELTO: { texto: faseDe('DEVUELTO'), clase: 'bg-red-100 text-red-700' },
}

const cerrado = computed(() => (props.viaje ? (ESTADOS_FINALES[props.viaje.estado] ?? null) : null))

// Spec tenant/006: se cancela hasta En recogida; con el paquete encima solo queda la incidencia.
// spec tenant/031: lo que el repartidor le cobra al vendedor si el comprador no pagó.
const cobroAlVendedor = computed(() => {
  const viaje = props.viaje
  if (viaje === null || (viaje.estado !== 'EN_REGRESO' && viaje.estado !== 'DEVUELTO')) return null

  // spec tenant/048, §7: con el envío descontado del adelanto, el restaurante solo paga la comida
  // y el regreso. spec tenant/044, RN-23: con envío gratis, el vendedor no paga el envío.
  const envio =
    viaje.modalidad_pago === 'REMITENTE_PAGA_ENVIO_PRODUCTOS' || viaje.promocion
      ? 0
      : Number(viaje.importe_envio ?? 0)
  return Number(viaje.importe_cobro ?? 0) + envio + Number(viaje.tarifa_regreso ?? 0)
})

/**
 * spec tenant/048, §7 (combinación 3): el repartidor cobra la comida al entregar y al recoger le
 * entrega al restaurante la comida menos el envío. Si la comida no alcanza, el restaurante le paga
 * la diferencia (A-03). Con promoción no se descuenta nada (A-04).
 */
const comidaConEnvioDescontado = computed(() => {
  const viaje = props.viaje
  if (viaje === null || viaje.modalidad_pago !== 'REMITENTE_PAGA_ENVIO_PRODUCTOS') return null

  const comida = Number(viaje.importe_cobro ?? 0)
  const alRecoger = comida - (viaje.promocion ? 0 : Number(viaje.importe_envio ?? 0))
  return { comida, alRecoger }
})

const cancelable = computed(() => (props.viaje ? sePuedeCancelar(props.viaje.estado) : false))
const porIncidencia = computed(() =>
  props.viaje ? sePuedeCerrarPorIncidencia(props.viaje.estado) : false,
)

function importeFormateado(importe: string | number | null): string {
  if (importe === null || importe === '') return '—'
  const valor = typeof importe === 'number' ? importe : Number(importe)
  return Number.isNaN(valor) ? '—' : formatoImporte.format(valor)
}

// Cambiar de viaje seleccionado no debe arrastrar el error ni el diálogo del anterior.
watch(
  () => props.viaje?.id_pedido,
  () => {
    confirmando.value = false
    errorCancelar.value = null
    motivoIncidencia.value = ''
    historialAbierto.value = false
    historial.value = null
  },
)

async function cancelarViaje() {
  const viaje = props.viaje
  if (viaje === null) return

  confirmando.value = false
  cancelando.value = true
  errorCancelar.value = null

  try {
    await http.patch(
      `/t/${slug}/pedidos/${viaje.id_pedido}/estado`,
      porIncidencia.value
        ? { estado: 'INCIDENCIA', motivo: motivoIncidencia.value.trim() }
        : { estado: 'CANCELADO', cancelado_por: 'ADMIN' },
    )
    emit('cancelado')
  } catch (err) {
    // 422: el viaje ya no se puede cancelar porque cambió de estado y esta pantalla no se enteró.
    // Reintentar daría el mismo error; lo que hace falta es poner la lista al día.
    if (axios.isAxiosError(err) && err.response?.status === 422) {
      errorCancelar.value = 'Este viaje ya cambió de estado. Actualizamos la lista.'
      void panel.sincronizar()
    } else {
      errorCancelar.value = 'No se pudo cancelar el viaje.'
    }
  } finally {
    cancelando.value = false
  }
}

function onKeydown(event: KeyboardEvent) {
  if (event.key !== 'Escape') return
  if (props.viaje === null) return
  if (confirmando.value) {
    confirmando.value = false
    return
  }
  emit('cerrar')
}

onMounted(() => window.addEventListener('keydown', onKeydown))
onUnmounted(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <!--
    spec tenant/047, D-19: ventana al centro con fondo oscurecido, como "Nuevo envío" y "Modificar
    ruta". Capa 48: encima de la barra (45) y del riel (40), debajo del diálogo de confirmar (50) y de
    Modificar ruta (60), que se abren desde aquí.
  -->
  <div
    v-if="viaje"
    class="fixed inset-0 z-[48] flex items-center justify-center bg-black/40 p-4"
    @click.self="emit('cerrar')"
  >
    <section
      role="dialog"
      aria-modal="true"
      aria-label="Detalle del envío"
      class="flex max-h-[85vh] w-full max-w-lg flex-col overflow-hidden rounded-2xl bg-white shadow-xl"
    >
      <header class="flex items-start justify-between gap-3 border-b border-default px-5 py-4">
        <div>
          <p class="text-xs font-semibold uppercase tracking-wide text-body">Viaje seleccionado</p>
          <h2 class="text-lg font-semibold text-heading">Detalle del envío</h2>
        </div>
        <button
          type="button"
          class="rounded-lg bg-slate-100 p-2 text-heading transition-colors hover:bg-slate-200 focus:outline-none focus:ring-2 focus:ring-accent"
          aria-label="Cerrar detalle del envío"
          @click="emit('cerrar')"
        >
          <svg
            width="16"
            height="16"
            viewBox="0 0 16 16"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
            aria-hidden="true"
          >
            <path d="M3 3l10 10M13 3L3 13" />
          </svg>
        </button>
      </header>

      <div v-if="viaje" class="flex-1 overflow-y-auto">
        <!-- Ruta: la línea punteada va detrás y los dos puntos la tapan en sus extremos. -->
        <section class="relative px-5 py-4">
          <span
            class="absolute left-[25px] top-8 bottom-8 border-l-2 border-dashed border-accent"
            aria-hidden="true"
          ></span>

          <div class="relative flex gap-3">
            <span
              class="relative z-10 mt-1.5 h-3 w-3 shrink-0 rounded-full bg-green-500 ring-4 ring-white"
              aria-hidden="true"
            ></span>
            <div class="min-w-0">
              <p class="text-xs font-semibold uppercase tracking-wide text-body">Recogida</p>
              <p class="text-sm text-heading">{{ viaje.direccion_recogida }}</p>
            </div>
          </div>

          <div class="relative mt-4 flex gap-3">
            <span
              class="relative z-10 mt-1.5 h-3 w-3 shrink-0 rounded-full bg-red-500 ring-4 ring-white"
              aria-hidden="true"
            ></span>
            <div class="min-w-0">
              <p class="text-xs font-semibold uppercase tracking-wide text-body">Entrega</p>
              <p class="text-sm text-heading">{{ viaje.direccion_entrega }}</p>
            </div>
          </div>
        </section>

        <section class="border-t border-default px-5 py-4">
          <p
            class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-body"
          >
            <Icon icon="flat-color-icons:todo-list" width="16" height="16" aria-hidden="true" />
            Datos de envío
          </p>

          <div class="mt-3 flex items-center gap-2">
            <Icon icon="flat-color-icons:businessman" width="18" height="18" aria-hidden="true" />
            <span class="text-sm text-body">Recibe:</span>
            <span class="text-sm font-semibold text-heading">
              {{ viaje.nombre_solicitante ?? '—' }}
            </span>
          </div>
          <div class="mt-2 flex items-center gap-2">
            <Icon icon="flat-color-icons:phone" width="18" height="18" aria-hidden="true" />
            <span class="text-sm text-body">Teléfono:</span>
            <span class="text-sm font-semibold text-heading">
              {{ viaje.telefono_solicitante ?? '—' }}
            </span>
          </div>
          <!-- spec tenant/046, RN-02: quien contrató, cuando no es un cliente registrado. -->
          <div
            v-if="!viaje.id_cliente && (viaje.nombre_contratante || viaje.telefono_contratante)"
            class="mt-2 flex items-center gap-2"
          >
            <Icon icon="flat-color-icons:manager" width="18" height="18" aria-hidden="true" />
            <span class="text-sm text-body">Solicitante:</span>
            <span class="truncate text-sm font-semibold text-heading">
              {{
                [viaje.nombre_contratante, viaje.telefono_contratante].filter(Boolean).join(' · ')
              }}
            </span>
          </div>
          <!-- spec 006: los envíos de antes del 2026-12-14 no lo tienen; ahí no se muestra. -->
          <div v-if="viaje.descripcion_paquete" class="mt-2 flex items-center gap-2">
            <Icon icon="flat-color-icons:package" width="18" height="18" aria-hidden="true" />
            <span class="text-sm text-body">Lleva:</span>
            <span class="text-sm font-semibold text-heading">
              {{ viaje.descripcion_paquete }}
            </span>
          </div>
        </section>

        <!-- spec tenant/047 por la 031 v1.9; v1.12 (D-68): indicaciones, quién entrega y notas del cliente. -->
        <section class="border-t border-default px-5 py-4 empty:hidden">
          <IndicacionesViaje :viaje="viaje" />
        </section>

        <!-- Avisos del agente de este envío: tenant/050 §5.8 (E5-05) -->
        <section
          v-if="auth.usuario?.agente_eventos"
          v-show="avisosDelEnvio > 0"
          class="border-t border-default px-5 py-4"
        >
          <p class="mb-2 text-sm font-semibold text-heading">Avisos del agente</p>
          <AvisosAgenteLista
            :slug="slug"
            :id-pedido="viaje.id_pedido"
            compacto
            @cantidad="avisosDelEnvio = $event"
          />
        </section>

        <!-- En qué va el envío ahora mismo: cambia solo, sin cerrar ni recargar el panel (RN-26). -->
        <section class="border-t border-default px-5 py-4">
          <div class="flex items-center justify-between gap-2">
            <span class="text-sm text-body">Estado</span>
            <span
              v-if="cerrado"
              class="rounded-full px-2.5 py-0.5 text-xs font-semibold"
              :class="cerrado.clase"
            >
              {{ cerrado.texto }}
            </span>
            <span v-else class="text-sm font-semibold text-heading">
              {{ faseDe(viaje.estado) }}
            </span>
          </div>
          <div v-if="viaje.conductor_nombre" class="mt-2 flex items-center justify-between gap-2">
            <span class="text-sm text-body">Conductor</span>
            <span class="truncate text-sm font-semibold text-heading">
              {{ viaje.conductor_nombre }}
            </span>
          </div>
        </section>

        <section class="border-t border-default px-5 py-4">
          <div class="flex items-center justify-between">
            <span class="flex items-center gap-2 text-sm text-body">
              {{ viaje.promocion ? 'Envío normal' : 'Envío' }}
              <!-- spec tenant/045, RN-16 -->
              <span
                v-if="viaje.tarifa_nocturna"
                class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-heading"
              >
                🌙 Nocturna
              </span>
            </span>
            <span class="text-sm font-semibold text-heading">
              {{ importeFormateado(viaje.importe_envio) }}
            </span>
          </div>
          <!-- spec tenant/044, §6.3: el repartidor no le cobra el envío al cliente. -->
          <template v-if="viaje.promocion">
            <div class="mt-2 flex items-center justify-between">
              <span class="text-sm text-body">🎁 Promoción {{ viaje.promocion.codigo }}</span>
              <span class="text-sm font-semibold text-success-text">
                −{{ importeFormateado(viaje.importe_envio) }}
              </span>
            </div>
            <div class="mt-2 flex items-center justify-between">
              <span class="text-sm text-body">Envío a cobrar</span>
              <span class="text-sm font-semibold text-heading">{{ importeFormateado(0) }}</span>
            </div>
          </template>
          <template v-if="comidaConEnvioDescontado">
            <div class="mt-2 flex items-center justify-between">
              <span class="text-sm text-body">Forma de pago</span>
              <span class="text-sm font-semibold text-heading">
                Remitente paga envío · cobrar producto
              </span>
            </div>
            <div class="mt-2 flex items-center justify-between">
              <span class="text-sm text-body">Cobrar al recibir</span>
              <span class="text-sm font-semibold text-heading">
                {{ importeFormateado(comidaConEnvioDescontado.comida) }}
              </span>
            </div>
            <div class="mt-2 flex items-center justify-between">
              <span class="text-sm text-body">
                {{
                  comidaConEnvioDescontado.alRecoger >= 0
                    ? 'Entrega al recoger'
                    : 'Recibe del restaurante al recoger'
                }}
              </span>
              <span class="text-sm font-semibold text-heading">
                {{ importeFormateado(Math.abs(comidaConEnvioDescontado.alRecoger)) }}
              </span>
            </div>
          </template>
          <div v-if="cobroAlVendedor !== null" class="mt-2 flex items-center justify-between">
            <span class="text-sm text-body">Cobro al vendedor por el regreso</span>
            <span class="text-sm font-semibold text-heading">
              {{ importeFormateado(cobroAlVendedor) }}
            </span>
          </div>
        </section>

        <!-- spec tenant/046: modificar la ruta con autorización del cliente, y su historial. -->
        <section
          v-if="modificable || pendienteRuta || auth.usuario?.modificar_ruta"
          class="border-t border-default px-5 py-4"
        >
          <div
            v-if="pendienteRuta"
            class="mb-3 rounded-lg bg-violet-50 px-3 py-2 text-sm text-heading"
            role="status"
          >
            <p class="font-semibold">Cambio de ruta en espera</p>
            <p class="text-xs text-body">{{ TEXTO_PASO[pendienteRuta.paso ?? 'CLIENTE'] }}</p>
          </div>
          <button
            v-if="modificable"
            type="button"
            class="flex w-full items-center justify-center gap-2 rounded-lg border border-accent py-2.5 text-sm font-semibold text-accent transition-colors hover:bg-accent hover:text-white focus:ring-2 focus:ring-accent focus:outline-none"
            @click="emit('modificarRuta', viaje.id_pedido)"
          >
            <Icon icon="tabler:route" width="18" height="18" aria-hidden="true" />
            {{ pendienteRuta ? 'Ver cambio de ruta' : 'Modificar ruta' }}
          </button>

          <button
            type="button"
            class="mt-3 text-sm font-semibold text-heading underline"
            :aria-expanded="historialAbierto"
            @click="alternarHistorial"
          >
            {{
              historialAbierto
                ? 'Ocultar historial de modificaciones'
                : 'Historial de modificaciones'
            }}
          </button>
          <div v-if="historialAbierto" class="mt-2 space-y-2">
            <p v-if="errorHistorial" class="text-sm text-red-600">
              No se pudo cargar el historial.
            </p>
            <p v-else-if="historial === null" class="text-sm text-black/50">Cargando...</p>
            <p v-else-if="historial.length === 0" class="text-sm text-black/50">
              Este envío no tiene cambios de ruta.
            </p>
            <article
              v-for="item in historial ?? []"
              :key="item.uuid"
              class="rounded-lg border border-default px-3 py-2 text-xs text-body"
            >
              <p class="flex justify-between gap-2">
                <span class="font-semibold text-heading">{{
                  ESTADO_HISTORIAL[item.estado] ?? item.estado
                }}</span>
                <span>{{
                  item.created_at ? fechaCorta.format(new Date(item.created_at)) : ''
                }}</span>
              </p>
              <p v-if="item.recogida_nueva">Recogida: {{ item.recogida_nueva.direccion }}</p>
              <p v-if="item.entrega_nueva">Entrega: {{ item.entrega_nueva.direccion }}</p>
              <p>
                {{ importeFormateado(item.importe_anterior) }} →
                {{ importeFormateado(item.importe_nuevo) }}
                <template v-if="item.cubre_adicional === 'RECEPTOR'"> · paga el receptor</template>
                <template v-else-if="item.cubre_adicional === 'ACUERDO'">
                  · pago por acuerdo</template
                >
              </p>
              <p>Motivo: {{ item.motivo }}</p>
              <p v-if="item.usuario">Pidió: {{ item.usuario }}</p>
            </article>
          </div>
        </section>

        <section v-if="!cerrado" class="px-5 pb-6">
          <button
            v-if="cancelable"
            type="button"
            :disabled="cancelando"
            class="w-full rounded-lg bg-red-500 py-3 text-sm font-semibold text-white transition-colors hover:bg-red-600 disabled:cursor-not-allowed disabled:opacity-60 focus:outline-none focus:ring-2 focus:ring-red-500 focus:ring-offset-2"
            @click="confirmando = true"
          >
            {{ cancelando ? 'Cancelando...' : 'Cancelar viaje' }}
          </button>

          <template v-else-if="porIncidencia">
            <label for="motivo-incidencia" class="mb-1 block text-sm font-semibold text-heading">
              Motivo de la incidencia
            </label>
            <p class="mb-2 text-xs text-body">
              El conductor ya lleva el paquete. Usa esto solo en una emergencia.
            </p>
            <textarea
              id="motivo-incidencia"
              v-model="motivoIncidencia"
              rows="3"
              maxlength="120"
              class="mb-3 w-full rounded-lg border border-default px-3 py-2 text-sm text-heading focus:outline-none focus:ring-2 focus:ring-red-500"
            />
            <button
              type="button"
              :disabled="cancelando || motivoIncidencia.trim() === ''"
              class="w-full rounded-lg bg-red-500 py-3 text-sm font-semibold text-white transition-colors hover:bg-red-600 disabled:cursor-not-allowed disabled:opacity-60 focus:outline-none focus:ring-2 focus:ring-red-500 focus:ring-offset-2"
              @click="confirmando = true"
            >
              {{ cancelando ? 'Cerrando...' : 'Cerrar por incidencia' }}
            </button>
          </template>

          <div v-if="errorCancelar" class="mt-3 flex flex-col items-start gap-1">
            <p class="text-sm text-red-600">{{ errorCancelar }}</p>
            <button
              type="button"
              class="text-sm font-semibold text-heading underline"
              @click="confirmando = true"
            >
              Reintentar
            </button>
          </div>
        </section>
      </div>

      <UiConfirmDialog
        :open="confirmando && viaje !== null"
        :title="porIncidencia ? 'Cerrar por incidencia' : 'Cancelar viaje'"
        :message="
          !viaje
            ? ''
            : porIncidencia
              ? `El viaje #${viaje.numero_pedido} saldrá del panel y quedará como INCIDENCIA. Esta acción no se puede deshacer.`
              : `El viaje #${viaje.numero_pedido} saldrá del panel y quedará como CANCELADO. Esta acción no se puede deshacer.`
        "
        :confirm-label="porIncidencia ? 'Sí, cerrar' : 'Sí, cancelar'"
        cancel-label="No, volver"
        @confirm="cancelarViaje"
        @cancel="confirmando = false"
      />
    </section>
  </div>
</template>
