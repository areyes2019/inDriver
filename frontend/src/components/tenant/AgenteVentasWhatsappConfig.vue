<script setup lang="ts">
import { computed, ref } from 'vue'
import http from '@/lib/http'
import UiAlert from '@/components/ui/UiAlert.vue'
import UiToggle from '@/components/ui/UiToggle.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * Interruptor del agente de ventas por WhatsApp (spec tenant/049, RN-01). Solo AdminCliente.
 * Llega apagado: apagado, el bot queda como siempre.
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
    await http.put(`/t/${props.slug}/configuracion/agente-ventas-whatsapp`, {
      agente_ventas_whatsapp: valor ? 'Si' : 'No',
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
        <p class="font-semibold text-heading">Agente de ventas por WhatsApp</p>
        <p class="mt-1 text-sm text-body">
          A quien escribe por primera vez, el bot le explica el servicio, le muestra las tarifas,
          le cotiza un envío sin registrarse y le ofrece un envío de prueba simulado: no se crea
          ningún pedido ni se avisa a los repartidores.
        </p>
        <p class="mt-2 text-sm text-body">
          Al terminar la prueba le ofrece registrarse con los datos que ya dio. Apagado, el bot
          queda como siempre.
        </p>
      </div>
      <UiToggle
        :model-value="prendido"
        :disabled="guardando || !puedeEditar"
        aria-label="Agente de ventas por WhatsApp"
        @update:model-value="cambiar"
      />
    </div>

    <UiAlert v-if="error" variant="error">{{ error }}</UiAlert>
  </div>
</template>
