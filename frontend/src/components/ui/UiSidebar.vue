<script setup lang="ts">
import { ref } from 'vue'
import { RouterLink } from 'vue-router'
import { Icon } from '@iconify/vue'

/**
 * Menú lateral del tenant (spec tenant/032 v1.3 y tenant/047, D-10 a D-14): un riel de solo íconos,
 * fijo a la izquierda debajo de la barra superior y a todo lo alto. No se abre: el nombre de cada
 * ícono sale en un globo al pasar el mouse o el foco del teclado.
 *
 * Sus medidas salen de las variables CSS de `.layout-tenant` (`--alto-barra`, `--riel-ancho`,
 * `--riel-abajo`). En un teléfono (spec 047, sección 9) el riel es una barra de íconos abajo, con
 * desplazamiento horizontal, y el nombre sale al dejar presionado un ícono.
 */
export interface ItemSidebar {
  label: string
  to: string
  icon: string
  /** Contador rojo sobre el ícono; con 0 o sin él no se ve nada. */
  badge?: number
  /** Activo solo con la ruta exacta. Panel lo necesita: todas las demás rutas empiezan igual. */
  exacto?: boolean
}

withDefaults(
  defineProps<{
    items: ItemSidebar[]
    mostrarConfiguracion?: boolean
  }>(),
  { mostrarConfiguracion: true },
)

const emit = defineEmits<{ configuracion: [] }>()

/**
 * Un solo globo, `fixed`, para todos los íconos. La lista tiene scroll propio (spec 047, RN-05) y un
 * globo dentro de ella quedaría recortado por el `overflow`; fuera del riel se dibuja completo.
 */
const globo = ref<{ texto: string; top: number; left: number; abajo: boolean } | null>(null)

function mostrarGlobo(texto: string, event: Event) {
  const rect = (event.currentTarget as HTMLElement).getBoundingClientRect()
  // Abajo (teléfono) el globo sale encima del ícono; a la izquierda, a su derecha.
  const abajo = window.matchMedia('(max-width: 47.99rem)').matches
  globo.value = {
    texto,
    top: abajo ? rect.top - 8 : rect.top + rect.height / 2,
    left: rect.left + rect.width / 2,
    abajo,
  }
}

function ocultarGlobo() {
  globo.value = null
}

// Pulsación larga (teléfono): muestra el nombre y no navega al soltar.
let temporizadorPulsacion: ReturnType<typeof setTimeout> | undefined
let fuePulsacionLarga = false

function iniciarPulsacion(texto: string, event: TouchEvent) {
  fuePulsacionLarga = false
  const objetivo = event.currentTarget
  clearTimeout(temporizadorPulsacion)
  temporizadorPulsacion = setTimeout(() => {
    fuePulsacionLarga = true
    mostrarGlobo(texto, { currentTarget: objetivo } as Event)
  }, 500)
}

function terminarPulsacion() {
  clearTimeout(temporizadorPulsacion)
  if (fuePulsacionLarga) setTimeout(ocultarGlobo, 1200)
}

/** Un toque normal navega; el que vino de una pulsación larga solo enseñó el nombre. */
function alTocar(event: MouseEvent, accion: () => void) {
  if (fuePulsacionLarga) {
    event.preventDefault()
    fuePulsacionLarga = false
    return
  }
  ocultarGlobo()
  accion()
}

function etiquetaItem(item: ItemSidebar): string {
  return item.badge ? `${item.label} (${item.badge} pendientes)` : item.label
}

const claseIcono =
  'group relative flex h-11 w-11 items-center justify-center rounded-lg transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70'
</script>

<template>
  <nav
    aria-label="Menú principal"
    class="fixed inset-x-0 bottom-0 z-40 flex h-(--riel-abajo) items-center bg-sidebar px-2 text-sidebar-texto md:inset-x-auto md:left-0 md:top-(--alto-barra) md:h-auto md:w-(--riel-ancho) md:flex-col md:px-0 md:py-3"
  >
    <ul
      class="flex min-h-0 min-w-0 flex-1 items-center gap-1.5 overflow-x-auto md:w-full md:flex-col md:overflow-y-auto md:overflow-x-hidden"
    >
      <li v-for="item in items" :key="item.to" class="shrink-0">
        <RouterLink v-slot="{ href, navigate, isActive, isExactActive }" :to="item.to" custom>
          <a
            :href="href"
            :class="[
              claseIcono,
              (item.exacto ? isExactActive : isActive)
                ? 'bg-sidebar-activo text-white shadow-md'
                : 'hover:bg-sidebar-hover hover:text-white',
            ]"
            :aria-current="(item.exacto ? isExactActive : isActive) ? 'page' : undefined"
            :aria-label="etiquetaItem(item)"
            @click="(e: MouseEvent) => alTocar(e, () => navigate(e))"
            @touchstart.passive="iniciarPulsacion(item.label, $event)"
            @touchend="terminarPulsacion"
            @touchmove.passive="terminarPulsacion"
            @contextmenu.prevent
            @mouseenter="mostrarGlobo(item.label, $event)"
            @mouseleave="ocultarGlobo"
            @focus="mostrarGlobo(item.label, $event)"
            @blur="ocultarGlobo"
          >
            <Icon :icon="item.icon" width="22" height="22" aria-hidden="true" />
            <span
              v-if="item.badge"
              aria-hidden="true"
              class="absolute -right-1 -top-1 inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-semibold leading-none text-white"
              >{{ item.badge }}</span
            >
          </a>
        </RouterLink>
      </li>
    </ul>

    <!-- Configuración, separada y fija abajo aunque la lista tenga scroll (spec 047, D-14 y RN-05). -->
    <div
      v-if="mostrarConfiguracion"
      class="ml-2 border-l border-sidebar-borde pl-2 md:ml-0 md:mt-2 md:border-l-0 md:border-t md:pl-0 md:pt-3"
    >
      <button
        type="button"
        :class="[claseIcono, 'hover:bg-sidebar-hover hover:text-white']"
        aria-label="Configuración"
        @click="(e: MouseEvent) => alTocar(e, () => emit('configuracion'))"
        @touchstart.passive="iniciarPulsacion('Configuración', $event)"
        @touchend="terminarPulsacion"
        @touchmove.passive="terminarPulsacion"
        @contextmenu.prevent
        @mouseenter="mostrarGlobo('Configuración', $event)"
        @mouseleave="ocultarGlobo"
        @focus="mostrarGlobo('Configuración', $event)"
        @blur="ocultarGlobo"
      >
        <Icon icon="tabler:settings" width="22" height="22" aria-hidden="true" />
      </button>
    </div>
  </nav>

  <div
    v-if="globo"
    aria-hidden="true"
    class="pointer-events-none fixed z-50 whitespace-nowrap rounded-md bg-heading px-2 py-1 text-xs font-medium text-white shadow-md"
    :class="
      globo.abajo
        ? '-translate-x-1/2 -translate-y-full'
        : 'left-[calc(var(--riel-ancho)+0.5rem)] -translate-y-1/2'
    "
    :style="
      globo.abajo ? { top: `${globo.top}px`, left: `${globo.left}px` } : { top: `${globo.top}px` }
    "
  >
    {{ globo.texto }}
  </div>
</template>
