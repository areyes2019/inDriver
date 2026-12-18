<script setup lang="ts">
import UiAyudaTutorial from '@/components/ui/UiAyudaTutorial.vue'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Icon } from '@iconify/vue'
import UiToggle from '@/components/ui/UiToggle.vue'
import { useModoAutomaticoStore, type EntradaBitacora } from '@/stores/modoAutomatico'

/**
 * Control de la flotilla en la barra superior (spec tenant/047, D-03 y D-04; spec tenant/034 v1.2):
 * un punto de color, "Flotilla: {nombre}", el modo escrito y una flechita que abre un menú colgado
 * de la barra con el interruptor y la bitácora de lo que hizo el sistema.
 *
 * Solo el AdminCliente mueve el interruptor (spec 034, D2); el Despachador y el espectador ven el
 * estado y la bitácora.
 */
const props = defineProps<{
  slug: string
  editable: boolean
  flotilla: string
}>()

const modo = useModoAutomaticoStore()

const abierto = ref(false)
const error = ref('')
const raizRef = ref<HTMLElement>()

// El modo va escrito además del color del punto, para no depender del color (spec 047, D-03).
const etiqueta = computed(() => {
  if (modo.pausado) return 'Pausado'
  if (modo.prendido) return 'Automático'
  return 'Manual'
})

const colorPunto = computed(() =>
  modo.pausado ? 'bg-red-500' : modo.prendido ? 'bg-green-400' : 'bg-gray-400',
)

const ACCIONES: Record<EntradaBitacora['accion'], string> = {
  REOFERTA: 'Reoferta',
  CANCELACION: 'Cancelación',
  PAUSA: 'Pausa',
  PERSONA: 'Pidió una persona',
  ATORADO: 'Pedido atorado',
}

function alternarMenu() {
  abierto.value = !abierto.value
  if (abierto.value) {
    error.value = ''
    modo.cargarBitacora(props.slug)
  }
}

async function alternar(valor: boolean) {
  if (!props.editable) return
  error.value = ''
  try {
    await modo.cambiar(props.slug, valor ? 'Si' : 'No')
  } catch {
    error.value = 'No se pudo cambiar el modo automático, intenta de nuevo.'
  }
}

function hora(iso: string | null): string {
  if (!iso) return ''
  return new Date(iso).toLocaleString('es-MX', {
    day: '2-digit',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function onTecla(event: KeyboardEvent) {
  if (event.key === 'Escape' && abierto.value) abierto.value = false
}

function onPuntero(event: PointerEvent) {
  if (abierto.value && !raizRef.value?.contains(event.target as Node)) abierto.value = false
}

onMounted(() => {
  document.addEventListener('keydown', onTecla)
  document.addEventListener('pointerdown', onPuntero)
})

onBeforeUnmount(() => {
  document.removeEventListener('keydown', onTecla)
  document.removeEventListener('pointerdown', onPuntero)
})
</script>

<template>
  <div ref="raizRef" class="relative">
    <button
      type="button"
      class="flex items-center gap-2 rounded-lg px-2.5 py-1.5 text-sm font-medium text-white transition-colors hover:bg-white/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70"
      aria-haspopup="dialog"
      :aria-expanded="abierto"
      :aria-label="`Flotilla ${flotilla}, modo ${etiqueta}`"
      @click="alternarMenu"
    >
      <span class="inline-block h-2.5 w-2.5 shrink-0 rounded-full" :class="colorPunto" />
      <!-- spec 047, sección 9: en el teléfono la barra deja solo el punto. -->
      <span class="hidden max-w-[16rem] truncate md:inline">Flotilla: {{ flotilla }}</span>
      <span class="hidden text-white/70 lg:inline">· {{ etiqueta }}</span>
      <Icon icon="tabler:chevron-down" width="16" height="16" aria-hidden="true" />
    </button>

    <div
      v-if="abierto"
      role="dialog"
      aria-label="Modo automático"
      class="absolute left-0 top-full z-[55] mt-2 flex max-h-[70vh] w-[28rem] max-w-[calc(100vw-2rem)] max-md:fixed max-md:inset-x-3 max-md:top-[calc(var(--alto-barra)+0.25rem)] max-md:mt-0 max-md:w-auto max-md:max-w-none flex-col rounded-2xl bg-white p-5 text-left shadow-xl shadow-black/20"
    >
      <div class="flex items-start justify-between gap-4">
        <div>
          <div class="flex items-center gap-2">
            <h2 class="text-base font-semibold text-heading">Modo automático</h2>
            <UiAyudaTutorial numero="08" />
          </div>
          <p class="mt-1 text-sm text-black/70">
            El sistema vuelve a ofrecer cada 5 minutos los envíos que nadie toma y los cancela a los
            30. Lo que hace queda en esta bitácora.
          </p>
        </div>
        <UiToggle
          :model-value="modo.prendido"
          :disabled="!editable || modo.guardando"
          aria-label="Prender o apagar el modo automático"
          @update:model-value="alternar"
        />
      </div>

      <p v-if="!editable" class="mt-3 text-xs text-black/50">
        Solo el administrador puede prender o apagar el modo automático.
      </p>
      <p
        v-if="modo.pausado"
        class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800"
        role="status"
      >
        Se pausó solo porque se cancelaron 5 envíos en una hora por falta de repartidor.
        <template v-if="editable">Revisa qué pasó y vuelve a prenderlo.</template>
      </p>
      <p v-if="error" role="alert" class="mt-3 text-sm text-red-600">{{ error }}</p>

      <h3 class="mt-5 text-sm font-semibold text-heading">Bitácora</h3>
      <div class="mt-2 min-h-0 flex-1 overflow-y-auto">
        <p v-if="modo.cargandoBitacora" class="py-4 text-sm text-black/50">Cargando...</p>
        <p v-else-if="modo.errorBitacora" class="py-4 text-sm text-red-600">
          {{ modo.errorBitacora }}
        </p>
        <p v-else-if="modo.bitacora.length === 0" class="py-4 text-sm text-black/50">
          Todavía no hay nada.
        </p>
        <ul v-else class="divide-y divide-gray-100">
          <li v-for="entrada in modo.bitacora" :key="entrada.id_bitacora" class="py-2.5">
            <div class="flex flex-wrap items-center gap-2 text-xs text-black/50">
              <span class="rounded-full bg-sky-100 px-2 py-0.5 font-semibold text-sky-900">
                Lo hizo la IA
              </span>
              <span class="font-semibold text-heading">{{ ACCIONES[entrada.accion] }}</span>
              <span>{{ hora(entrada.created_at) }}</span>
            </div>
            <p class="mt-1 text-sm text-body">{{ entrada.detalle }}</p>
          </li>
        </ul>
      </div>
    </div>
  </div>
</template>
