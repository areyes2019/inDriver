<script setup lang="ts">
/**
 * Botón "¿Necesitas ayuda?" (spec tenant/038, §9): abre el tutorial de la pantalla en la misma
 * ventana emergente de la sección, sin cambiar de ruta y sin Anterior ni Siguiente (D8). Lo que el
 * usuario lleva capturado detrás no se toca.
 */
import { computed, defineAsyncComponent, ref } from 'vue'
import { Icon } from '@iconify/vue'
import { buscarTutorial } from '@/data/tutoriales'

// El reproductor solo se descarga cuando alguien lo abre (D5).
const ReproductorTutorial = defineAsyncComponent(
  () => import('@/components/tutoriales/ReproductorTutorial.vue'),
)

const props = withDefaults(
  defineProps<{
    numero: string
    /** `claro` para fondos blancos; `oscuro` para el menú lateral o encabezados oscuros. */
    tono?: 'claro' | 'oscuro'
  }>(),
  { tono: 'claro' },
)

const tutorial = computed(() => buscarTutorial(props.numero))
const abierto = ref(false)
const etiqueta = computed(() => (tutorial.value ? `Ver tutorial: ${tutorial.value.titulo}` : ''))
</script>

<template>
  <template v-if="tutorial">
    <button
      type="button"
      :aria-label="etiqueta"
      :title="etiqueta"
      class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
      :class="
        tono === 'oscuro'
          ? 'bg-white/10 text-white hover:bg-white/20'
          : 'bg-accent-soft text-accent hover:bg-accent hover:text-white'
      "
      @click.stop="abierto = true"
    >
      <Icon icon="tabler:player-play-filled" width="14" height="14" aria-hidden="true" />
    </button>
    <ReproductorTutorial v-if="abierto" :tutorial="tutorial" @cerrar="abierto = false" />
  </template>
</template>
