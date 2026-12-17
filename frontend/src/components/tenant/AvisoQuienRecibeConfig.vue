<script setup lang="ts">
import { computed, ref } from 'vue'
import http from '@/lib/http'
import UiAlert from '@/components/ui/UiAlert.vue'
import UiToggle from '@/components/ui/UiToggle.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * Interruptor del aviso por WhatsApp a quien recibe (spec tenant/031, D30 y RN-82). Solo
 * AdminCliente. Llega apagado: cada aviso es una plantilla que Meta cobra.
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
    await http.put(`/t/${props.slug}/configuracion/avisar-quien-recibe`, {
      avisar_quien_recibe: valor ? 'Si' : 'No',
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
        <p class="font-semibold text-heading">Avisar por WhatsApp a quien recibe</p>
        <p class="mt-1 text-sm text-body">
          Cuando el repartidor va en camino a entregar, le escribimos a quien recibe quién le manda
          el paquete, el nombre del repartidor y el folio. Si responde BAJA, no le volvemos a
          escribir.
        </p>
        <p class="mt-2 text-sm text-body">
          Meta cobra cada aviso. No se manda si quien recibe es la misma persona que pidió el envío.
        </p>
      </div>
      <UiToggle
        :model-value="prendido"
        :disabled="guardando || !puedeEditar"
        aria-label="Avisar por WhatsApp a quien recibe"
        @update:model-value="cambiar"
      />
    </div>

    <UiAlert v-if="error" variant="error">{{ error }}</UiAlert>
  </div>
</template>
