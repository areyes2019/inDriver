<script setup lang="ts">
import { computed, ref } from 'vue'
import http from '@/lib/http'
import UiAlert from '@/components/ui/UiAlert.vue'
import UiToggle from '@/components/ui/UiToggle.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * Interruptor del envío de comida por WhatsApp (spec tenant/048, D-07). Solo AdminCliente. Llega
 * apagado: apagado, el bot ofrece los dos botones de siempre.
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
    await http.put(`/t/${props.slug}/configuracion/envio-comida-whatsapp`, {
      envio_comida_whatsapp: valor ? 'Si' : 'No',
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
        <p class="font-semibold text-heading">Envío de comida por WhatsApp</p>
        <p class="mt-1 text-sm text-body">
          El bot suma el botón "🍔 Enviar comida" para restaurantes: pregunta el negocio, a quién se
          entrega, si la comida ya está pagada, quién paga el envío y en cuánto estará lista.
        </p>
        <p class="mt-2 text-sm text-body">
          Si la comida se cobra al entregar y el envío lo paga el restaurante, el viaje solo se
          ofrece a repartidores con la app 1.8.0 o más nueva. Apagado, el bot queda como siempre.
        </p>
      </div>
      <UiToggle
        :model-value="prendido"
        :disabled="guardando || !puedeEditar"
        aria-label="Envío de comida por WhatsApp"
        @update:model-value="cambiar"
      />
    </div>

    <UiAlert v-if="error" variant="error">{{ error }}</UiAlert>
  </div>
</template>
