<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import TenantLayout from '@/layouts/TenantLayout.vue'
import UiCard from '@/components/ui/UiCard.vue'
import AvisosAgenteLista from '@/components/panel/AvisosAgenteLista.vue'

/**
 * Avisos del agente (spec tenant/050, §5.8, E5-05): las situaciones que detectó el sistema con lo que
 * el agente investigó y las opciones. Los abiertos primero, por prioridad; los cerrados del día al
 * final. AdminCliente y Despachador.
 */
const route = useRoute()
const slug = computed(() => route.params.slug as string)
</script>

<template>
  <TenantLayout>
    <UiCard>
      <template #header>
        <div>
          <h2 class="text-base font-semibold text-heading">Avisos del agente</h2>
          <p class="text-sm text-black/50">
            Lo que el sistema detectó en los envíos, lo que revisó el agente y qué puedes hacer. El
            agente no cambia envíos ni le escribe a nadie: tú decides.
          </p>
        </div>
      </template>

      <AvisosAgenteLista :slug="slug" />
    </UiCard>
  </TenantLayout>
</template>
