<script setup lang="ts">
import { ref } from 'vue'
import { RouterLink } from 'vue-router'
import { Icon } from '@iconify/vue'

/**
 * Menú lateral del tenant (spec tenant/032 v1.3 y tenant/047, D-10 a D-14): un riel de solo íconos,
 * fijo a la izquierda debajo de la barra superior y a todo lo alto. No se abre: el nombre de cada
 * ícono sale en un globo al pasar el mouse o el foco del teclado.
 *
 * Sus medidas salen de las variables CSS que define `TenantLayout` (`--alto-barra`, `--riel-ancho`).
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
const globo = ref<{ texto: string; top: number } | null>(null)

function mostrarGlobo(texto: string, event: Event) {
  const rect = (event.currentTarget as HTMLElement).getBoundingClientRect()
  globo.value = { texto, top: rect.top + rect.height / 2 }
}

function ocultarGlobo() {
  globo.value = null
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
    data-tapa-mapa="izquierda"
    class="fixed bottom-0 left-0 top-(--alto-barra) z-40 flex w-(--riel-ancho) flex-col items-center bg-sidebar py-3 text-sidebar-texto"
  >
    <ul class="flex min-h-0 w-full flex-1 flex-col items-center gap-1.5 overflow-y-auto">
      <li v-for="item in items" :key="item.to">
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
            @click="
              (e) => {
                ocultarGlobo()
                navigate(e)
              }
            "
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
    <div v-if="mostrarConfiguracion" class="mt-2 border-t border-sidebar-borde pt-3">
      <button
        type="button"
        :class="[claseIcono, 'hover:bg-sidebar-hover hover:text-white']"
        aria-label="Configuración"
        @click="
          () => {
            ocultarGlobo()
            emit('configuracion')
          }
        "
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
    class="pointer-events-none fixed left-[calc(var(--riel-ancho)+0.5rem)] z-50 -translate-y-1/2 whitespace-nowrap rounded-md bg-heading px-2 py-1 text-xs font-medium text-white shadow-md"
    :style="{ top: `${globo.top}px` }"
  >
    {{ globo.texto }}
  </div>
</template>
