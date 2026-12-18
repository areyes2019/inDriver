<script setup lang="ts">
import UiAyudaTutorial from '@/components/ui/UiAyudaTutorial.vue'
import { ref, watch } from 'vue'
import { Icon } from '@iconify/vue'
import BandejaWhatsapp from '@/components/whatsapp/BandejaWhatsapp.vue'

/**
 * Panel de chat de WhatsApp del Panel (spec tenant/032, paso 3, y tenant/031, RN-54): la misma
 * bandeja que la pantalla de Conversaciones, en una columna, para que el despachador tenga el chat a
 * la vista sin dejar el mapa.
 *
 * Monta la bandeja la primera vez que se abre y la conserva después: así no se pide la lista ni se
 * abre la suscripción a quien nunca abre el chat, y quien lo cierra y lo vuelve a abrir encuentra la
 * conversación donde la dejó. `Escape` no lo cierra, para no perder lo que se está escribiendo.
 *
 * spec tenant/047, Fase 2: es la columna derecha del Panel de Despacho, a todo lo alto; ya no flota
 * sobre el mapa. Cerrada no ocupa lugar y el mapa se estira. La Fase 4 la reemplaza por el chat
 * "WhatsApp IA".
 */
const props = defineProps<{ abierto: boolean }>()

const montado = ref(props.abierto)

watch(
  () => props.abierto,
  (abierto) => {
    if (abierto) montado.value = true
  },
)
</script>

<template>
  <aside
    v-show="abierto"
    class="flex w-[24rem] shrink-0 flex-col overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-black/5"
    aria-label="Chat de WhatsApp"
  >
    <header class="flex items-center gap-2 border-b border-default px-4 py-3">
      <Icon
        icon="tabler:brand-whatsapp"
        width="18"
        height="18"
        class="text-whatsapp"
        aria-hidden="true"
      />
      <h2 class="text-xs font-semibold uppercase tracking-wide text-body">WhatsApp</h2>
      <UiAyudaTutorial numero="07" />
    </header>

    <div class="min-h-0 flex-1">
      <BandejaWhatsapp v-if="montado" compacta />
    </div>
  </aside>
</template>
