<script setup lang="ts">
import { computed, ref } from 'vue'
import http from '@/lib/http'
import UiAlert from '@/components/ui/UiAlert.vue'
import UiToggle from '@/components/ui/UiToggle.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * Interruptor de los audios del cliente por WhatsApp (spec tenant/031 v1.10, D33 y RN-149). Solo
 * AdminCliente. Llega apagado: apagado, el bot contesta que solo lee texto y ubicaciones.
 */
const props = defineProps<{ slug: string }>()
const prendido = defineModel<boolean>({ required: true })

const auth = useTenantAuthStore()
const puedeEditar = computed(() => !auth.esEspectador)

const guardando = ref(false)
const error = ref('')

async function cambiar(valor: boolean): Promise<void> {
  const anterior = prendido.value
  prendido.value = valor
  guardando.value = true
  error.value = ''
  try {
    await http.put(`/t/${props.slug}/configuracion/audios-whatsapp`, {
      audios_whatsapp: valor ? 'Si' : 'No',
    })
  } catch {
    prendido.value = anterior
    error.value = 'No se pudo cambiar. Intenta de nuevo.'
  } finally {
    guardando.value = false
  }
}
</script>

<template>
  <div class="max-w-2xl space-y-5">
    <div class="flex items-start justify-between gap-6 rounded-lg border border-gray-200 p-4">
      <div>
        <p class="font-semibold text-heading">Entender los audios de los clientes</p>
        <p class="mt-1 text-sm text-body">
          Cuando un cliente manda un audio de hasta 2 minutos, el bot lo pasa a texto y le contesta
          como si lo hubiera escrito. En la bandeja puedes escuchar el audio y leer lo que dijo.
        </p>
        <p class="mt-2 text-sm text-body">
          Si el audio dura más o no se escucha bien, le avisamos que lo atiende una persona y queda
          marcado en la bandeja. Apagado, el bot le pide que lo escriba.
        </p>
      </div>
      <UiToggle
        :model-value="prendido"
        :disabled="guardando || !puedeEditar"
        aria-label="Entender los audios de los clientes"
        @update:model-value="cambiar"
      />
    </div>

    <UiAlert v-if="error" variant="error">{{ error }}</UiAlert>
  </div>
</template>
