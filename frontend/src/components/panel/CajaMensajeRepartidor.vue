<script setup lang="ts">
import { ref, watch } from 'vue'
import { Icon } from '@iconify/vue'
import axios from 'axios'

/**
 * La caja para escribirle a un repartidor en el chat único (spec tenant/047 v1.10, RN-MD-22 a
 * RN-MD-24; v1.12, D-67 y RN-MD-54). La usan la tarjeta del globo y el botón 💬 de la barra, este
 * también para quien está desconectado. Quien la usa decide a dónde se manda.
 */
const props = defineProps<{
  /** Cambia al pasar a otro repartidor: la caja se limpia. */
  idConductor: number
  enviar: (texto: string) => Promise<void>
}>()

const texto = ref('')
const enviando = ref(false)
const error = ref('')

watch(
  () => props.idConductor,
  () => {
    texto.value = ''
    error.value = ''
  },
)

async function mandar() {
  const limpio = texto.value.trim()
  if (limpio === '' || enviando.value) return

  enviando.value = true
  error.value = ''
  try {
    await props.enviar(limpio)
    texto.value = ''
  } catch (err) {
    const datos = axios.isAxiosError(err)
      ? (err.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined)
      : undefined
    error.value = datos?.errors?.texto?.[0] ?? datos?.message ?? 'No se pudo enviar el mensaje.'
  } finally {
    enviando.value = false
  }
}
</script>

<template>
  <form class="mt-2 flex items-end gap-2" @submit.prevent="mandar">
    <textarea
      v-model="texto"
      rows="1"
      maxlength="500"
      placeholder="Escribir al repartidor…"
      aria-label="Escribir al repartidor"
      class="min-h-9 flex-1 resize-none rounded-lg border border-default bg-white px-2 py-1.5 text-sm text-heading focus:ring-2 focus:ring-accent focus:outline-none"
      @keydown.enter.exact.prevent="mandar"
    />
    <button
      type="submit"
      class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-sidebar-activo text-white disabled:opacity-50"
      :disabled="enviando || texto.trim() === ''"
      aria-label="Enviar al repartidor"
    >
      <Icon icon="tabler:send" width="16" height="16" aria-hidden="true" />
    </button>
  </form>
  <p v-if="error" class="mt-1 text-xs text-red-600" role="alert">{{ error }}</p>
</template>
