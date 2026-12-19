<script setup lang="ts">
import { computed, ref } from 'vue'
import { Icon } from '@iconify/vue'
import { usePanelStore, type ViajeEnTurno } from '@/stores/panel'
import { useOrdenEstable } from '@/composables/useOrdenEstable'
import { faseDe } from '@/lib/estadosPedido'
import { iniciales } from '@/lib/iniciales'
import { colorDeEstado, estaTerminado, pasaFiltro, type FiltroTomados } from '@/lib/viajesTomados'
import { colorDeLetra } from '@/services/maps/globoConductor'
import FichaViaje from '@/components/panel/FichaViaje.vue'

/**
 * "Viajes tomados" del Panel de Despacho (spec tenant/047, D-29 a D-36): un renglón por viaje que
 * tomó un repartidor, con filtros, y a la derecha la ficha del seleccionado con sus hitos y el ETA.
 * Los terminados se quedan el resto del día (RN-07). No pide datos: lee de `usePanelStore`.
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

// Lo que sigue en camino arriba; lo terminado hoy, abajo.
const {
  elementos: todos,
  congelar,
  descongelar,
} = useOrdenEstable(
  () => {
    const lista = panel.viajesOrdenados.filter(tomado)
    return [
      ...lista.filter((viaje) => !estaTerminado(viaje.estado)),
      ...lista.filter((viaje) => estaTerminado(viaje.estado)),
    ]
  },
  (viaje) => viaje.id_pedido,
)

const tomados = computed(() => todos.value.filter(tomado))

const FILTROS: { valor: FiltroTomados; texto: string }[] = [
  { valor: 'todos', texto: 'Todos' },
  { valor: 'recogida', texto: 'En recogida' },
  { valor: 'entrega', texto: 'En entrega' },
  { valor: 'completados', texto: 'Completados' },
]

const filtro = ref<FiltroTomados>('todos')

const visibles = computed(() =>
  tomados.value.filter((viaje) => pasaFiltro(viaje.estado, filtro.value)),
)

function cuantos(valor: FiltroTomados): number {
  return tomados.value.filter((viaje) => pasaFiltro(viaje.estado, valor)).length
}

/** D-33: sin elección, o si la elegida quedó fuera del filtro, la ficha muestra el primero. */
const actual = computed<ViajeEnTurno | null>(() => {
  const elegido = visibles.value.find((viaje) => viaje.id_pedido === props.seleccionadoId)
  return elegido ?? visibles.value[0] ?? null
})

/** El color fijo del repartidor (spec tenant/033), el mismo de su moto en el mapa. */
function colorRepartidor(viaje: ViajeEnTurno): string {
  return (
    panel.conductoresOrdenados.find((conductor) => conductor.id_conductor === viaje.id_conductor)
      ?.color ?? '#7c3aed'
  )
}
</script>

<template>
  <section
    class="flex min-h-0 flex-col overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-black/5"
    aria-label="Viajes tomados"
  >
    <header class="flex flex-wrap items-center gap-2 px-4 pb-2 pt-3">
      <Icon
        icon="tabler:motorbike"
        width="22"
        height="22"
        class="text-heading"
        aria-hidden="true"
      />
      <h2 class="text-base font-bold text-heading">
        Viajes tomados <span class="text-sidebar-activo">({{ tomados.length }})</span>
      </h2>
      <div class="ml-auto flex flex-wrap gap-1" role="group" aria-label="Filtrar viajes tomados">
        <button
          v-for="opcion in FILTROS"
          :key="opcion.valor"
          type="button"
          class="rounded-full px-3 py-1 text-xs font-semibold transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-sidebar-activo"
          :class="
            filtro === opcion.valor
              ? 'bg-sidebar-activo text-white'
              : 'bg-slate-100 text-heading hover:bg-slate-200'
          "
          :aria-pressed="filtro === opcion.valor"
          @click="filtro = opcion.valor"
        >
          {{ opcion.texto }}
          <span v-if="opcion.valor !== 'todos'" class="opacity-75">{{
            cuantos(opcion.valor)
          }}</span>
        </button>
      </div>
    </header>

    <p v-if="panel.hayDatos && visibles.length === 0" class="px-4 pb-3 text-sm text-body">
      {{
        filtro === 'todos' ? 'Todavía no hay viajes tomados hoy' : 'No hay viajes en este filtro'
      }}
    </p>

    <!-- En el teléfono, lista arriba y ficha abajo (spec 047, sección 9) -->
    <div v-else class="flex min-h-0 flex-1 flex-col gap-3 px-3 pb-3 md:flex-row md:gap-4">
      <ul
        class="max-h-56 w-full shrink-0 space-y-1 overflow-y-auto pr-1 md:max-h-none md:w-[19rem]"
        @pointerenter="congelar"
        @pointerleave="descongelar"
      >
        <li v-for="viaje in visibles" :key="viaje.id_pedido">
          <button
            type="button"
            class="flex w-full items-center gap-3 rounded-xl border p-2 text-left transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-sidebar-activo"
            :class="
              actual?.id_pedido === viaje.id_pedido
                ? 'border-violet-300 bg-violet-50'
                : panel.estaResaltado(`viaje:${viaje.id_pedido}`)
                  ? 'border-transparent bg-accent-soft'
                  : 'border-transparent hover:bg-slate-50'
            "
            :aria-pressed="actual?.id_pedido === viaje.id_pedido"
            @click="emit('seleccionar', viaje)"
          >
            <span
              class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-sm font-bold"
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
                <!-- spec tenant/047 por la 031 v1.9: nota del cliente que nadie ha visto. -->
                <span
                  v-if="viaje.notas_sin_ver"
                  class="ml-1 rounded-full bg-amber-100 px-1.5 text-xs font-semibold text-amber-800"
                  title="Nota nueva del cliente"
                  >📝 {{ viaje.notas_sin_ver }}</span
                >
              </span>
              <span class="block truncate text-xs text-body">
                {{ viaje.conductor_nombre ?? 'Sin repartidor' }}
              </span>
            </span>
            <span class="flex shrink-0 items-center gap-1.5 text-xs font-semibold text-heading">
              <span
                class="h-2 w-2 rounded-full"
                :class="colorDeEstado(viaje.estado)"
                aria-hidden="true"
              />
              {{ faseDe(viaje.estado) }}
            </span>
          </button>
        </li>
      </ul>

      <div
        class="min-w-0 flex-1 border-t border-slate-100 pt-3 md:border-l md:border-t-0 md:pl-4 md:pt-0"
      >
        <FichaViaje
          v-if="actual"
          :key="actual.id_pedido"
          :viaje="actual"
          @ver-detalle="emit('verDetalle', $event)"
        />
      </div>
    </div>
  </section>
</template>
