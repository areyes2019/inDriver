<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import http from '@/lib/http'
import UiConfirmDialog from '@/components/ui/UiConfirmDialog.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * El código con el que los repartidores se registran desde la app (spec tenant/037, RN-03 y
 * RN-06): verlo, copiarlo, compartirlo por WhatsApp y generar otro. Solo AdminCliente.
 */
const props = defineProps<{ slug: string }>()

const auth = useTenantAuthStore()
const puedeRegenerar = computed(() => !auth.esEspectador)

const codigo = ref<string | null>(null)
const playStoreUrl = ref<string | null>(null)
const nombreFlotilla = ref('')
const error = ref('')
const aviso = ref('')
const confirmando = ref(false)
const regenerando = ref(false)

const mensajeWhatsapp = computed(() => {
  const partes = [
    `Descarga la app Panda Express en Google Play y regístrate como repartidor de ${nombreFlotilla.value} con el código ${codigo.value}`,
  ]
  if (playStoreUrl.value) partes.push(playStoreUrl.value)
  return partes.join(' ')
})

const urlWhatsapp = computed(
  () => `https://wa.me/?text=${encodeURIComponent(mensajeWhatsapp.value)}`,
)

onMounted(async () => {
  try {
    const { data } = await http.get(`/t/${props.slug}/codigo-registro`)
    codigo.value = data.codigo
    playStoreUrl.value = data.play_store_url ?? null
    nombreFlotilla.value = data.nombre_comercial ?? ''
  } catch {
    error.value = 'No se pudo cargar el código.'
  }
})

async function copiar() {
  if (!codigo.value) return
  try {
    await navigator.clipboard.writeText(codigo.value)
    aviso.value = 'Código copiado.'
  } catch {
    aviso.value = 'No se pudo copiar; selecciónalo y cópialo a mano.'
  }
}

async function regenerar() {
  confirmando.value = false
  regenerando.value = true
  error.value = ''
  try {
    const { data } = await http.post(`/t/${props.slug}/codigo-registro/regenerar`)
    codigo.value = data.codigo
    aviso.value = 'Se generó un código nuevo. El anterior ya no sirve.'
  } catch {
    error.value = 'No se pudo generar otro código, intenta de nuevo.'
  } finally {
    regenerando.value = false
  }
}
</script>

<template>
  <section class="space-y-4">
    <div>
      <h3 class="text-sm font-semibold text-heading">
        Código para que tus repartidores se registren
      </h3>
      <p class="mt-1 text-sm text-black/60">
        Compártelo con tus repartidores. Lo escriben en la app Panda Express al registrarse o al
        iniciar sesión. Cada solicitud nueva aparece en «Solicitudes de registro» para que la
        autorices.
      </p>
    </div>

    <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>

    <template v-if="codigo">
      <p
        class="inline-block rounded-xl bg-black/5 px-5 py-3 font-mono text-3xl font-bold tracking-widest text-heading select-all"
        aria-label="Código de registro"
      >
        {{ codigo }}
      </p>

      <div class="flex flex-wrap gap-3">
        <button
          type="button"
          class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-heading hover:bg-black/5"
          @click="copiar"
        >
          Copiar
        </button>
        <a
          :href="urlWhatsapp"
          target="_blank"
          rel="noopener"
          class="rounded-lg bg-green-600 px-4 py-2 text-sm font-semibold text-white hover:bg-green-700"
        >
          Compartir por WhatsApp
        </a>
        <button
          v-if="puedeRegenerar"
          type="button"
          :disabled="regenerando"
          class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50 disabled:opacity-60"
          @click="confirmando = true"
        >
          Generar otro código
        </button>
      </div>

      <p v-if="aviso" role="status" class="text-sm text-black/70">{{ aviso }}</p>
    </template>

    <UiConfirmDialog
      :open="confirmando"
      title="Generar otro código"
      message="El código actual dejará de servir para registrarse y para iniciar sesión. Los repartidores que ya tienen la app abierta no se ven afectados."
      confirm-label="Generar otro"
      @confirm="regenerar"
      @cancel="confirmando = false"
    />
  </section>
</template>
