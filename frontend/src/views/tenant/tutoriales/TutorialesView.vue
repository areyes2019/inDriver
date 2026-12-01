<script setup lang="ts">
/**
 * Sección de Tutoriales (spec tenant/038, §7). El video abierto vive en la dirección
 * (`/tutoriales/04`, D6) para poder mandar el enlace por WhatsApp.
 */
import { computed, defineAsyncComponent, nextTick, reactive, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Icon } from '@iconify/vue'
import TenantLayout from '@/layouts/TenantLayout.vue'
import {
  buscarTutorial,
  normalizarNumeroTutorial,
  TUTORIALES,
  urlMiniatura,
} from '@/data/tutoriales'

const ReproductorTutorial = defineAsyncComponent(
  () => import('@/components/tutoriales/ReproductorTutorial.vue'),
)

const route = useRoute()
const router = useRouter()
const slug = computed(() => route.params.slug as string)

const numeroAbierto = computed(() => normalizarNumeroTutorial(route.params.numero))
const abierto = computed(() => (numeroAbierto.value ? buscarTutorial(numeroAbierto.value) : null))
const indice = computed(() => TUTORIALES.findIndex((t) => t.numero === numeroAbierto.value))
const anterior = computed(() => (indice.value > 0 ? TUTORIALES[indice.value - 1] : null))
const siguiente = computed(() =>
  indice.value >= 0 && indice.value < TUTORIALES.length - 1 ? TUTORIALES[indice.value + 1] : null,
)

const miniaturaFallida = reactive<Record<string, boolean>>({})
const tarjetas = new Map<string, HTMLElement>()

function irA(numero: string | null) {
  router.replace({
    name: 'tenant-tutoriales',
    params: { slug: slug.value, numero: numero ?? '' },
  })
}

// RN-02 y RN-03: un número que no existe se quita de la dirección; '4' se corrige a '04'.
watch(
  () => route.params.numero,
  (valor) => {
    if (!valor) return
    const numero = normalizarNumeroTutorial(valor)
    if (numero !== valor) irA(numero)
  },
  { immediate: true },
)

async function cerrar() {
  const numero = numeroAbierto.value
  irA(null)
  await nextTick()
  if (numero) tarjetas.get(numero)?.focus()
}
</script>

<template>
  <TenantLayout>
    <header class="mb-6 md:mb-8">
      <h1 class="text-2xl font-bold text-heading">Tutoriales</h1>
      <p class="mt-1 text-sm text-body">
        Aprende a usar tu Panel paso a paso. Cada video dura menos de 3 minutos.
      </p>
    </header>

    <ul class="grid grid-cols-1 gap-5 md:grid-cols-2 lg:grid-cols-3" role="list">
      <li v-for="t in TUTORIALES" :key="t.numero">
        <button
          :ref="
            (el) => (el ? tarjetas.set(t.numero, el as HTMLElement) : tarjetas.delete(t.numero))
          "
          type="button"
          class="group flex h-full w-full flex-col overflow-hidden rounded-2xl bg-white text-left shadow-sm shadow-black/5 ring-1 ring-black/5 transition duration-200 hover:-translate-y-1 hover:shadow-lg hover:shadow-black/10 focus:outline-none focus-visible:-translate-y-1 focus-visible:ring-2 focus-visible:ring-accent"
          :aria-label="`Ver tutorial ${t.numero}: ${t.titulo} (${t.duracion})`"
          @click="irA(t.numero)"
        >
          <span class="relative block aspect-video w-full overflow-hidden bg-sidebar">
            <img
              v-if="!miniaturaFallida[t.numero]"
              :src="urlMiniatura(t)"
              alt=""
              loading="lazy"
              class="h-full w-full object-cover transition-transform duration-300 group-hover:scale-[1.03]"
              @error="miniaturaFallida[t.numero] = true"
            />
            <span
              v-else
              class="flex h-full w-full items-center justify-center text-5xl font-bold text-white/30"
              aria-hidden="true"
            >
              {{ t.numero }}
            </span>
            <span
              class="absolute inset-0 flex items-center justify-center bg-black/0 transition-colors duration-200 group-hover:bg-black/20"
              aria-hidden="true"
            >
              <span
                class="flex h-14 w-14 items-center justify-center rounded-full bg-white/90 text-heading shadow-lg transition duration-200 group-hover:scale-110 group-hover:bg-accent group-hover:text-white group-focus-visible:bg-accent group-focus-visible:text-white"
              >
                <Icon icon="tabler:player-play-filled" width="24" height="24" class="ml-0.5" />
              </span>
            </span>
            <span
              class="absolute bottom-2 right-2 rounded-md bg-black/75 px-1.5 py-0.5 text-xs font-semibold text-white"
              aria-hidden="true"
            >
              {{ t.duracion }}
            </span>
          </span>
          <span class="flex flex-1 flex-col p-4">
            <span class="text-xs font-semibold tracking-widest text-accent">{{ t.numero }}</span>
            <span class="mt-1 font-semibold leading-snug text-heading">{{ t.titulo }}</span>
            <span class="mt-1 line-clamp-2 text-sm text-body">{{ t.descripcion }}</span>
          </span>
        </button>
      </li>
    </ul>

    <ReproductorTutorial
      v-if="abierto"
      :tutorial="abierto"
      :anterior="anterior"
      :siguiente="siguiente"
      :devolver-foco="false"
      @cerrar="cerrar"
      @ir="irA"
    />
  </TenantLayout>
</template>
