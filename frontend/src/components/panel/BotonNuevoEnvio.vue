<script setup lang="ts">
import { ref } from 'vue'

/**
 * Acceso a la ventana "Nuevo envío" sobre el mapa (spec tenant/032 v1.1 y v1.2, sección 4 ter): la
 * misma ventana que abre el + del menú. Va a la izquierda de la pila de pestañas de la derecha y se desliza con ella:
 * se coloca con `--ancho-panel-derecho` (lo pone `PanelView`) más el ancho de una pestaña (2.25rem)
 * y una separación (0.75rem).
 */
const emit = defineEmits<{ abrir: [] }>()

const botonRef = ref<HTMLButtonElement>()

// spec 032 v1.2, RN-12: al cerrar la ventana el foco vuelve al botón que la abrió.
defineExpose({ focus: () => botonRef.value?.focus() })
</script>

<template>
  <button
    ref="botonRef"
    type="button"
    class="fixed right-[calc(var(--ancho-panel-derecho)+3rem)] top-[calc(var(--alto-barra)+0.75rem)] z-30 flex min-h-12 items-center gap-2 rounded-xl bg-green-700 px-5 text-base font-semibold text-white shadow-lg transition-[right,background-color] duration-[400ms] ease-in-out hover:bg-green-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-green-700"
    data-testid="boton-nuevo-envio"
    @click="emit('abrir')"
  >
    <span class="text-xl leading-none" aria-hidden="true">🚚</span>
    <span>Nuevo envío</span>
  </button>
</template>
