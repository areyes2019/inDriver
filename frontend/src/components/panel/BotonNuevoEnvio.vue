<script setup lang="ts">
/**
 * Acceso a Nueva Entrega sobre el mapa (spec tenant/032 v1.1, sección 4 ter): el mismo panel que
 * abre el + del menú. Va a la izquierda de la pila de pestañas de la derecha y se desliza con ella:
 * se coloca con `--ancho-panel-derecho` (lo pone `PanelView`) más el ancho de una pestaña (2.25rem)
 * y una separación (0.75rem).
 */
const emit = defineEmits<{ abrir: [] }>()
</script>

<template>
  <button
    type="button"
    class="fixed right-[calc(var(--ancho-panel-derecho)+3rem)] top-3 z-30 flex min-h-12 items-center gap-2 rounded-xl bg-green-700 px-5 text-base font-semibold text-white shadow-lg transition-[right,background-color] duration-[400ms] ease-in-out hover:bg-green-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-green-700"
    data-testid="boton-nuevo-envio"
    @click="emit('abrir')"
  >
    <span class="text-xl leading-none" aria-hidden="true">🚚</span>
    <span>Nuevo envío</span>
  </button>
</template>
