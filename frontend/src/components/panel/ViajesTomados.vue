<script setup lang="ts">
import { computed } from 'vue'
import { Icon } from '@iconify/vue'
import { usePanelStore, type ViajeEnTurno } from '@/stores/panel'
import { useOrdenEstable } from '@/composables/useOrdenEstable'
import { faseDe } from '@/lib/estadosPedido'
import { iniciales } from '@/lib/iniciales'
import { colorDeLetra } from '@/services/maps/globoConductor'

/**
 * "Viajes tomados" del Panel de Despacho (spec tenant/047, parte 4). Versión de la Fase 2: una lista
 * sencilla de los viajes que ya tomó un repartidor —folio, repartidor y en qué va— para no perderlos
 * de vista mientras llega la Fase 3 con los filtros, la ficha y los hitos.
 */
const props = withDefaults(defineProps<{ seleccionadoId?: number | null }>(), {
  seleccionadoId: null,
})

const emit = defineEmits<{
  seleccionar: [viaje: ViajeEnTurno]
  verDetalle: [viaje: ViajeEnTurno]
}>()

const panel = usePanelStore()

// RN-06: todo lo que no está esperando repartidor.
function tomado(viaje: ViajeEnTurno): boolean {
  return viaje.estado !== 'PENDIENTE' && viaje.estado !== 'PUBLICADO'
}

const {
  elementos: todos,
  congelar,
  descongelar,
} = useOrdenEstable(
  () => panel.viajesOrdenados.filter(tomado),
  (viaje) => viaje.id_pedido,
)

const viajes = computed(() => todos.value.filter(tomado))

/** D-31: azul en recogida, verde en entrega. */
function colorEstado(viaje: ViajeEnTurno): string {
  return viaje.estado === 'TOMADO' || viaje.estado === 'ARRIBADO' ? 'bg-blue-500' : 'bg-green-500'
}

/** El color fijo del repartidor (spec tenant/033), el mismo de su moto en el mapa. */
function colorRepartidor(viaje: ViajeEnTurno): string {
  return (
    panel.conductoresOrdenados.find((conductor) => conductor.id_conductor === viaje.id_conductor)
      ?.color ?? '#7c3aed'
  )
}

function estaSeleccionado(viaje: ViajeEnTurno): boolean {
  return viaje.id_pedido === props.seleccionadoId
}
</script>

<template>
  <section
    class="flex min-h-0 flex-col overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-black/5"
    aria-label="Viajes tomados"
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
        Viajes tomados <span class="text-sidebar-activo">({{ viajes.length }})</span>
      </h2>
    </header>

    <div
      class="min-h-0 flex-1 overflow-y-auto px-3 pb-3"
      @pointerenter="congelar"
      @pointerleave="descongelar"
    >
      <p v-if="panel.hayDatos && viajes.length === 0" class="px-1 py-2 text-sm text-body">
        No hay viajes en curso
      </p>

      <ul v-else class="grid grid-cols-[repeat(auto-fill,minmax(15rem,1fr))] gap-2">
        <li v-for="viaje in viajes" :key="viaje.id_pedido">
          <div
            class="h-full rounded-xl border transition-colors"
            :class="
              estaSeleccionado(viaje)
                ? 'border-violet-300 bg-violet-50'
                : panel.estaResaltado(`viaje:${viaje.id_pedido}`)
                  ? 'border-transparent bg-accent-soft'
                  : 'border-slate-100 hover:bg-slate-50'
            "
          >
            <button
              type="button"
              class="flex w-full items-center gap-3 rounded-xl p-2.5 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-sidebar-activo"
              :aria-pressed="estaSeleccionado(viaje)"
              @click="emit('seleccionar', viaje)"
            >
              <span
                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-sm font-bold"
                :style="{
                  backgroundColor: colorRepartidor(viaje),
                  color: colorDeLetra(colorRepartidor(viaje)),
                }"
                aria-hidden="true"
              >
                {{ iniciales(viaje.conductor_nombre ?? '') }}
              </span>
              <span class="min-w-0 flex-1">
                <span class="block truncate text-sm font-bold text-heading">
                  #{{ viaje.numero_pedido }}
                </span>
                <span class="block truncate text-sm text-heading">
                  {{ viaje.conductor_nombre ?? 'Sin repartidor' }}
                </span>
              </span>
              <span class="flex shrink-0 items-center gap-1.5 text-xs font-semibold text-heading">
                <span class="h-2 w-2 rounded-full" :class="colorEstado(viaje)" aria-hidden="true" />
                {{ faseDe(viaje.estado) }}
              </span>
            </button>
            <div v-if="estaSeleccionado(viaje)" class="flex justify-end px-2.5 pb-2.5">
              <button
                type="button"
                class="flex items-center gap-1 rounded-full border border-sidebar-activo px-3 py-1 text-xs font-semibold text-sidebar-activo transition-colors hover:bg-white focus:outline-none focus-visible:ring-2 focus-visible:ring-sidebar-activo"
                @click="emit('verDetalle', viaje)"
              >
                Ver detalle
                <Icon icon="tabler:chevron-right" width="14" height="14" aria-hidden="true" />
              </button>
            </div>
          </div>
        </li>
      </ul>
    </div>
  </section>
</template>
