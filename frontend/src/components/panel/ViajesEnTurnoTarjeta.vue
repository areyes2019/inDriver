<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Icon } from '@iconify/vue'
import { usePanelStore, type ViajeEnTurno } from '@/stores/panel'
import { useOrdenEstable } from '@/composables/useOrdenEstable'
import { coloniaOTramo } from '@/lib/colonia'
import UiEstadoConexion from '@/components/ui/UiEstadoConexion.vue'

/**
 * Tarjeta "Viajes en turno" del Panel de Despacho (spec tenant/047, D-20 a D-28; spec tenant/008,
 * versión 2026-12-17). Fija arriba a la izquierda: solo los viajes que nadie ha tomado. Los tomados
 * se ven en "Viajes tomados".
 *
 * Sustituye a `ServiciosEnTurno`. No pide datos: lee de `usePanelStore` (spec tenant/027).
 */
withDefaults(
  defineProps<{
    seleccionadoId?: number | null
    /** El espectador no ve "+ Nuevo envío" (D-22). */
    puedeCrear?: boolean
  }>(),
  { seleccionadoId: null, puedeCrear: false },
)

const emit = defineEmits<{
  seleccionar: [viaje: ViajeEnTurno]
  verDetalle: [viaje: ViajeEnTurno]
  nuevoEnvio: []
}>()

const panel = usePanelStore()

// RN-06: el lado se deriva del estado cada vez que se pinta.
function sinTomar(viaje: ViajeEnTurno): boolean {
  return viaje.estado === 'PENDIENTE' || viaje.estado === 'PUBLICADO'
}

// spec 027, RN-25: mientras el puntero está encima, nada se mueve debajo del clic.
const {
  elementos: todos,
  congelar,
  descongelar,
} = useOrdenEstable(
  () => panel.viajesOrdenados.filter(sinTomar),
  (viaje) => viaje.id_pedido,
)

const viajes = computed(() => todos.value.filter(sinTomar))

// D-25: "Hace X min" avanza solo, una vez por minuto.
const ahora = ref(Date.now())
let reloj: ReturnType<typeof setInterval> | undefined
onMounted(() => (reloj = setInterval(() => (ahora.value = Date.now()), 60_000)))
onBeforeUnmount(() => clearInterval(reloj))

const formatoHora = new Intl.DateTimeFormat('es-MX', { hour: '2-digit', minute: '2-digit' })
const formatoDia = new Intl.DateTimeFormat('es-MX', {
  weekday: 'short',
  day: 'numeric',
  month: 'short',
})

function diaLocal(fecha: Date): string {
  return `${fecha.getFullYear()}-${fecha.getMonth()}-${fecha.getDate()}`
}

/** D-25: los programados dicen para cuándo; los demás, cuánto llevan esperando. */
function cuando(viaje: ViajeEnTurno): string {
  if (!viaje.lo_antes_posible && viaje.fecha_servicio) {
    const hora = (viaje.hora_desde ?? '00:00').slice(0, 5)
    const fecha = new Date(`${viaje.fecha_servicio}T${hora}:00`)
    if (!Number.isNaN(fecha.getTime())) {
      const hoy = new Date(ahora.value)
      const manana = new Date(hoy)
      manana.setDate(hoy.getDate() + 1)
      const horaTexto = formatoHora.format(fecha)
      if (diaLocal(fecha) === diaLocal(hoy)) return `hoy ${horaTexto}`
      if (diaLocal(fecha) === diaLocal(manana)) return `mañana ${horaTexto}`
      return `${formatoDia.format(fecha)} ${horaTexto}`
    }
  }

  if (!viaje.created_at) return ''
  const minutos = Math.max(
    0,
    Math.floor((ahora.value - new Date(viaje.created_at).getTime()) / 60_000),
  )
  if (minutos < 1) return 'Ahora'
  if (minutos < 60) return `Hace ${minutos} min`
  const horas = Math.floor(minutos / 60)
  return `Hace ${horas} h`
}

const formatoImporte = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' })

/** D-24: el importe del envío, o "Gratis" con promoción. */
function precio(viaje: ViajeEnTurno): string {
  if (viaje.promocion) return 'Gratis'
  const valor = Number(viaje.importe_envio)
  return viaje.importe_envio === null || Number.isNaN(valor) ? '—' : formatoImporte.format(valor)
}

/** D-23: quien envía. Sin cliente ni contratante, el primer tramo de la recogida. */
function quienEnvia(viaje: ViajeEnTurno): string {
  return (
    viaje.cliente_nombre ||
    viaje.nombre_contratante ||
    viaje.direccion_recogida.split(',')[0]?.trim() ||
    ''
  )
}
</script>

<template>
  <section
    class="flex min-h-0 flex-col overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-black/5"
    aria-label="Viajes en turno"
  >
    <header class="flex items-center gap-2 px-4 pb-2 pt-3">
      <Icon
        icon="tabler:motorbike"
        width="22"
        height="22"
        class="text-heading"
        aria-hidden="true"
      />
      <h2 class="text-base font-bold text-heading">
        Viajes en turno <span class="text-sidebar-activo">({{ viajes.length }})</span>
      </h2>
      <UiEstadoConexion punto :estado="panel.conexion" :desincronizado="panel.desincronizado" />
      <button
        v-if="puedeCrear"
        type="button"
        class="ml-auto flex shrink-0 items-center gap-1 rounded-full bg-sidebar-activo px-3 py-1.5 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-violet-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-sidebar-activo focus-visible:ring-offset-2"
        @click="emit('nuevoEnvio')"
      >
        <Icon icon="tabler:plus" width="16" height="16" aria-hidden="true" />
        Nuevo envío
      </button>
    </header>

    <UiEstadoConexion
      :estado="panel.conexion"
      :desincronizado="panel.desincronizado"
      @actualizar="panel.sincronizar()"
    />

    <div
      class="min-h-0 flex-1 overflow-y-auto px-3 pb-3"
      @pointerenter="congelar"
      @pointerleave="descongelar"
    >
      <!-- spec 027, RN-16: el esqueleto es solo de la primera carga. -->
      <ul v-if="!panel.hayDatos" class="flex flex-col gap-2" aria-hidden="true">
        <li v-for="n in 3" :key="n" class="flex animate-pulse gap-3 rounded-xl p-3">
          <span class="h-10 w-10 shrink-0 rounded-full bg-slate-200"></span>
          <span class="flex-1 space-y-2">
            <span class="block h-3 w-1/2 rounded bg-slate-200"></span>
            <span class="block h-3 w-3/4 rounded bg-slate-100"></span>
          </span>
        </li>
      </ul>

      <p v-else-if="viajes.length === 0" class="px-1 py-3 text-sm text-body">
        No hay viajes esperando repartidor
      </p>

      <TransitionGroup v-else tag="ul" name="lista" class="flex flex-col">
        <li
          v-for="viaje in viajes"
          :key="viaje.id_pedido"
          class="border-b border-slate-100 last:border-b-0"
        >
          <div
            class="rounded-xl border transition-colors"
            :class="
              viaje.id_pedido === seleccionadoId
                ? 'border-amber-300 bg-amber-50'
                : panel.estaResaltado(`viaje:${viaje.id_pedido}`)
                  ? 'border-transparent bg-accent-soft'
                  : 'border-transparent hover:bg-slate-50'
            "
          >
            <button
              type="button"
              class="flex w-full items-start gap-3 rounded-xl p-2.5 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-sidebar-activo"
              :aria-pressed="viaje.id_pedido === seleccionadoId"
              @click="emit('seleccionar', viaje)"
            >
              <!-- D-23: por ahora siempre la cajita; los íconos por tipo de envío llegarán después. -->
              <span
                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-violet-50 text-heading"
                aria-hidden="true"
              >
                <Icon icon="tabler:package" width="22" height="22" />
              </span>
              <span class="min-w-0 flex-1">
                <span class="flex items-center gap-2">
                  <span class="truncate text-sm font-bold text-heading">
                    #{{ viaje.numero_pedido }}
                  </span>
                  <span
                    v-if="viaje.tarifa_nocturna"
                    class="shrink-0 text-sm"
                    title="Se cobró con la tarifa nocturna"
                    >🌙</span
                  >
                  <span
                    class="ml-auto shrink-0 rounded-md bg-amber-200/80 px-2 py-0.5 text-xs font-bold text-heading"
                    :title="
                      viaje.promocion ? `Envío gratis con ${viaje.promocion.codigo}` : undefined
                    "
                  >
                    {{ precio(viaje) }}
                  </span>
                </span>
                <span class="mt-0.5 flex items-baseline gap-2">
                  <span class="min-w-0 flex-1 truncate text-sm text-heading">{{
                    quienEnvia(viaje)
                  }}</span>
                  <span class="shrink-0 text-xs text-body">{{ cuando(viaje) }}</span>
                </span>
                <span class="block truncate text-sm text-body">
                  → {{ coloniaOTramo(viaje.direccion_entrega) }}
                </span>
              </span>
            </button>
            <div v-if="viaje.id_pedido === seleccionadoId" class="flex justify-end px-2.5 pb-2.5">
              <button
                type="button"
                class="flex items-center gap-1 rounded-full border border-sidebar-activo px-3 py-1 text-xs font-semibold text-sidebar-activo transition-colors hover:bg-violet-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-sidebar-activo"
                @click="emit('verDetalle', viaje)"
              >
                Ver detalle
                <Icon icon="tabler:chevron-right" width="14" height="14" aria-hidden="true" />
              </button>
            </div>
          </div>
        </li>
      </TransitionGroup>
    </div>
  </section>
</template>

<style scoped>
/* spec 027, RN-21: entrada, salida y reacomodo animados. */
.lista-enter-active,
.lista-leave-active,
.lista-move {
  transition:
    opacity 200ms ease,
    transform 300ms ease;
}

.lista-enter-from {
  opacity: 0;
  transform: translateX(-12px);
}

.lista-leave-to {
  opacity: 0;
  transform: translateX(12px);
}

.lista-leave-active {
  position: absolute;
  width: calc(100% - 1.5rem);
}

/* spec 027, RN-27: con movimiento reducido no hay desplazamientos. */
@media (prefers-reduced-motion: reduce) {
  .lista-enter-active,
  .lista-leave-active,
  .lista-move {
    transition: none;
  }

  .lista-enter-from,
  .lista-leave-to {
    transform: none;
  }
}
</style>
