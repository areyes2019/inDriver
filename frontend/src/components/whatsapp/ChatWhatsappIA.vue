<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Icon } from '@iconify/vue'
import BandejaWhatsapp from '@/components/whatsapp/BandejaWhatsapp.vue'
import UiAyudaTutorial from '@/components/ui/UiAyudaTutorial.vue'
import { useBandejaWhatsappStore, type EstadoChat } from '@/stores/bandejaWhatsapp'

/**
 * Chat "WhatsApp IA" (spec tenant/047, D-37 a D-40; spec 031, RN-90). El único lugar de la bandeja:
 * sustituye a la pantalla de Conversaciones y a la pestaña de WhatsApp del Panel.
 *
 * - `columna`: en el Panel ocupa la columna derecha y arranca abierto.
 * - `flotante`: en las demás pantallas flota a la derecha y arranca cerrado.
 *
 * En un teléfono ocupa toda la pantalla debajo de la barra y minimizado no deja encabezado: lo
 * sustituye el ícono de WhatsApp de la barra, con su globo (spec 047, sección 9).
 *
 * Minimizar deja solo el encabezado arriba a la derecha (D-39); agrandar lo vuelve una ventana al
 * centro con lista y conversación lado a lado (D-40). La bandeja se monta la primera vez que se abre
 * y se conserva: quien minimiza y vuelve encuentra la conversación donde la dejó.
 */
const props = defineProps<{ modo: 'columna' | 'flotante' }>()
const estado = defineModel<EstadoChat>('estado', { required: true })

const bandeja = useBandejaWhatsappStore()
const agrandado = ref(false)
const montado = ref(estado.value === 'abierto')

watch(estado, (nuevo) => {
  if (nuevo === 'abierto') montado.value = true
  else agrandado.value = false
})

const esperando = computed(() => bandeja.esperando)

const clasesPanel = computed(() => {
  if (agrandado.value) {
    return 'fixed left-1/2 top-1/2 z-[47] h-[85vh] w-[min(72rem,94vw)] -translate-x-1/2 -translate-y-1/2 shadow-2xl'
  }
  // spec 047, sección 9: en un teléfono, en cualquier pantalla, el chat ocupa todo debajo de la barra.
  const telefono =
    'max-md:fixed max-md:inset-x-0 max-md:bottom-0 max-md:top-(--alto-barra) max-md:z-[46] max-md:rounded-none'
  return props.modo === 'columna'
    ? `${telefono} md:w-[24rem] md:shrink-0`
    : `${telefono} md:fixed md:bottom-3 md:right-3 md:top-[calc(var(--alto-barra)+0.75rem)] md:z-[44] md:w-[24rem] md:shadow-xl`
})

function minimizar() {
  agrandado.value = false
  estado.value = 'minimizado'
}

// D-40: Escape regresa la ventana agrandada a su tamaño; nunca cierra el chat, para no perder lo
// que se está escribiendo.
function onTecla(evento: KeyboardEvent) {
  if (evento.key === 'Escape' && agrandado.value) agrandado.value = false
}
onMounted(() => document.addEventListener('keydown', onTecla))
onBeforeUnmount(() => document.removeEventListener('keydown', onTecla))
</script>

<template>
  <!-- Minimizado: solo el encabezado, arriba a la derecha (D-39) -->
  <button
    v-if="estado === 'minimizado'"
    type="button"
    class="fixed right-3 top-[calc(var(--alto-barra)+0.75rem)] z-[44] hidden w-[18rem] md:flex items-center gap-3 rounded-2xl bg-sidebar px-4 py-2.5 text-left text-white shadow-lg transition-colors hover:bg-sidebar-hover focus:outline-none focus-visible:ring-2 focus-visible:ring-white"
    aria-label="Abrir el chat de WhatsApp"
    @click="estado = 'abierto'"
  >
    <span
      class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-whatsapp"
      aria-hidden="true"
    >
      <Icon icon="tabler:brand-whatsapp" width="18" height="18" />
    </span>
    <span class="min-w-0 flex-1">
      <span class="block text-sm font-bold">WhatsApp IA</span>
      <span class="block truncate text-xs text-sidebar-texto">
        Conversaciones ({{ esperando }} nuevas)
      </span>
    </span>
    <span
      v-if="esperando > 0"
      class="flex h-5 min-w-5 items-center justify-center rounded-full bg-red-500 px-1.5 text-[11px] font-bold"
      aria-hidden="true"
    >
      {{ esperando }}
    </span>
    <Icon icon="tabler:chevron-down" width="16" height="16" aria-hidden="true" />
  </button>

  <!-- Fondo de la ventana agrandada (D-40) -->
  <div
    v-if="agrandado && estado === 'abierto'"
    class="fixed inset-0 z-[46] bg-black/40"
    aria-hidden="true"
    @click="agrandado = false"
  />

  <aside
    v-if="montado"
    v-show="estado === 'abierto'"
    class="flex flex-col overflow-hidden rounded-2xl bg-white ring-1 ring-black/5"
    :class="clasesPanel"
    :role="agrandado ? 'dialog' : undefined"
    :aria-modal="agrandado ? 'true' : undefined"
    aria-label="WhatsApp IA"
  >
    <!-- Encabezado morado (D-38) -->
    <header class="flex items-center gap-3 bg-sidebar px-4 py-2.5 text-white">
      <span
        class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-whatsapp"
        aria-hidden="true"
      >
        <Icon icon="tabler:brand-whatsapp" width="18" height="18" />
      </span>
      <div class="min-w-0 flex-1">
        <h2 class="flex items-center gap-1.5 text-sm font-bold">
          WhatsApp IA
          <UiAyudaTutorial numero="07" />
        </h2>
        <p class="flex items-center gap-1.5 text-xs text-sidebar-texto">
          Conversaciones ({{ esperando }} nuevas)
          <span
            v-if="esperando > 0"
            class="flex h-4 min-w-4 items-center justify-center rounded-full bg-red-500 px-1 text-[10px] font-bold text-white"
            aria-hidden="true"
          >
            {{ esperando }}
          </span>
        </p>
      </div>
      <!-- En el teléfono ya ocupa toda la pantalla: no hay qué agrandar. -->
      <button
        type="button"
        class="hidden rounded-lg p-1.5 hover:bg-white/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-white md:block"
        :aria-label="agrandado ? 'Regresar a su tamaño' : 'Agrandar'"
        :title="agrandado ? 'Regresar a su tamaño' : 'Agrandar'"
        @click="agrandado = !agrandado"
      >
        <Icon
          :icon="agrandado ? 'tabler:arrows-minimize' : 'tabler:arrows-maximize'"
          width="18"
          height="18"
          aria-hidden="true"
        />
      </button>
      <button
        type="button"
        class="rounded-lg p-1.5 hover:bg-white/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-white"
        aria-label="Minimizar"
        title="Minimizar"
        @click="minimizar"
      >
        <Icon icon="tabler:minus" width="18" height="18" aria-hidden="true" />
      </button>
    </header>

    <div class="min-h-0 flex-1">
      <BandejaWhatsapp :compacta="!agrandado" :visible="estado === 'abierto'" />
    </div>
  </aside>
</template>
