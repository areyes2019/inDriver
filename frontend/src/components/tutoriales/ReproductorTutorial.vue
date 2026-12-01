<script setup lang="ts">
/**
 * Ventana emergente con el video de un tutorial (spec tenant/038, §8). La usan la sección de
 * Tutoriales (con Anterior y Siguiente) y los botones de ayuda (sin ellos, D8).
 *
 * El `iframe` solo existe mientras la ventana está montada (D4): al cerrarla el video deja de sonar.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { Icon } from '@iconify/vue'
import { type Tutorial, urlReproductor, urlYoutube } from '@/data/tutoriales'

const props = withDefaults(
  defineProps<{
    tutorial: Tutorial
    anterior?: Tutorial | null
    siguiente?: Tutorial | null
    /** Al cerrar, regresar el foco a lo que lo tenía al abrir. La sección lo maneja ella misma. */
    devolverFoco?: boolean
  }>(),
  { anterior: null, siguiente: null, devolverFoco: true },
)

const emit = defineEmits<{
  cerrar: []
  ir: [numero: string]
}>()

const ventanaRef = ref<HTMLElement>()
const tituloId = `tutorial-titulo-${Math.random().toString(36).slice(2, 8)}`
const src = computed(() => urlReproductor(props.tutorial))

let focoPrevio: HTMLElement | null = null
let overflowPrevio = ''

function enfocables(): HTMLElement[] {
  if (!ventanaRef.value) return []
  return Array.from(
    ventanaRef.value.querySelectorAll<HTMLElement>(
      'a[href], button:not([disabled]), iframe, [tabindex]:not([tabindex="-1"])',
    ),
  )
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') {
    event.preventDefault()
    emit('cerrar')
    return
  }
  // Con el foco dentro del video, las teclas las recibe YouTube y no llegan aquí.
  if (event.key === 'ArrowLeft' && props.anterior) {
    event.preventDefault()
    emit('ir', props.anterior.numero)
    return
  }
  if (event.key === 'ArrowRight' && props.siguiente) {
    event.preventDefault()
    emit('ir', props.siguiente.numero)
    return
  }
  // El foco no sale de la ventana mientras está abierta.
  if (event.key === 'Tab') {
    const lista = enfocables()
    if (lista.length === 0) return
    const primero = lista[0]!
    const ultimo = lista[lista.length - 1]!
    const activo = document.activeElement
    const dentro = ventanaRef.value?.contains(activo) ?? false
    if (event.shiftKey && (activo === primero || !dentro)) {
      event.preventDefault()
      ultimo.focus()
    } else if (!event.shiftKey && (activo === ultimo || !dentro)) {
      event.preventDefault()
      primero.focus()
    }
  }
}

onMounted(async () => {
  focoPrevio = document.activeElement instanceof HTMLElement ? document.activeElement : null
  overflowPrevio = document.body.style.overflow
  document.body.style.overflow = 'hidden'
  document.addEventListener('keydown', onKeydown)
  await nextTick()
  ventanaRef.value?.querySelector<HTMLElement>('[data-cerrar]')?.focus()
})

onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKeydown)
  document.body.style.overflow = overflowPrevio
  if (props.devolverFoco) focoPrevio?.focus()
})
</script>

<template>
  <Teleport to="body">
    <div
      class="fixed inset-0 z-[60] flex items-center justify-center bg-black/80 p-0 backdrop-blur-sm sm:p-6"
      @click.self="emit('cerrar')"
    >
      <div
        ref="ventanaRef"
        role="dialog"
        aria-modal="true"
        :aria-labelledby="tituloId"
        class="w-full max-w-[960px] text-white"
      >
        <div class="flex items-start justify-between gap-4 px-4 pb-3 sm:px-0">
          <div class="min-w-0">
            <p class="text-xs font-semibold tracking-widest text-white/60">
              TUTORIAL {{ tutorial.numero }}
            </p>
            <h2 :id="tituloId" class="text-lg font-semibold leading-snug sm:text-xl">
              {{ tutorial.titulo }}
            </h2>
          </div>
          <button
            type="button"
            data-cerrar
            aria-label="Cerrar video"
            class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-white/10 transition-colors hover:bg-white/20 focus:outline-none focus-visible:ring-2 focus-visible:ring-white"
            @click="emit('cerrar')"
          >
            <Icon icon="tabler:x" width="22" height="22" aria-hidden="true" />
          </button>
        </div>

        <div class="relative aspect-video w-full overflow-hidden bg-black shadow-2xl sm:rounded-xl">
          <iframe
            :key="tutorial.youtubeId"
            :src="src"
            :title="`Tutorial ${tutorial.numero}: ${tutorial.titulo}`"
            class="absolute inset-0 h-full w-full"
            allow="autoplay; encrypted-media; picture-in-picture; fullscreen"
            allowfullscreen
            referrerpolicy="strict-origin-when-cross-origin"
          />
        </div>

        <div class="flex items-center justify-between gap-3 px-4 pt-3 sm:px-0">
          <a
            :href="urlYoutube(tutorial)"
            target="_blank"
            rel="noopener noreferrer"
            class="inline-flex items-center gap-1 text-xs text-white/60 underline-offset-2 hover:text-white hover:underline"
          >
            Ver en YouTube
            <Icon icon="tabler:external-link" width="14" height="14" aria-hidden="true" />
          </a>
        </div>

        <nav
          v-if="anterior || siguiente"
          aria-label="Otros tutoriales"
          class="mt-3 grid grid-cols-2 gap-3 px-4 sm:px-0"
        >
          <button
            v-if="anterior"
            type="button"
            class="col-start-1 flex min-w-0 items-center gap-3 rounded-xl bg-white/10 px-4 py-3 text-left transition-colors hover:bg-white/20 focus:outline-none focus-visible:ring-2 focus-visible:ring-white"
            @click="emit('ir', anterior.numero)"
          >
            <Icon
              icon="tabler:arrow-left"
              width="20"
              height="20"
              class="shrink-0"
              aria-hidden="true"
            />
            <span class="min-w-0">
              <span class="block text-xs text-white/60">Anterior</span>
              <span class="block truncate text-sm font-medium">{{ anterior.titulo }}</span>
            </span>
          </button>
          <button
            v-if="siguiente"
            type="button"
            class="col-start-2 flex min-w-0 items-center justify-end gap-3 rounded-xl bg-white/10 px-4 py-3 text-right transition-colors hover:bg-white/20 focus:outline-none focus-visible:ring-2 focus-visible:ring-white"
            @click="emit('ir', siguiente.numero)"
          >
            <span class="min-w-0">
              <span class="block text-xs text-white/60">Siguiente</span>
              <span class="block truncate text-sm font-medium">{{ siguiente.titulo }}</span>
            </span>
            <Icon
              icon="tabler:arrow-right"
              width="20"
              height="20"
              class="shrink-0"
              aria-hidden="true"
            />
          </button>
        </nav>
      </div>
    </div>
  </Teleport>
</template>
