<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import CajaMensajeRepartidor from '@/components/panel/CajaMensajeRepartidor.vue'
import MensajesGeneralesLista from '@/components/panel/MensajesGeneralesLista.vue'
import { usePanelStore, type ConductorActivo, type MensajeGeneral } from '@/stores/panel'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * La tarjeta del repartidor que abre el clic en su globo (spec tenant/047 v1.10, RN-MD-20 a
 * RN-MD-27; spec tenant/033 v1.1, D-10): nombre, estado, el chat de hoy y la caja para escribirle.
 * Desde la v1.12 (D-67) es el único chat con el repartidor; con viaje, los mensajes llevan su folio
 * (RN-MD-50). Conserva "Modificar ruta" del menú de la gotita (spec tenant/046, §12).
 *
 * Vive dentro del globito de Google (`MapaConductores` la teletransporta ahí). Se cierra con su ✕,
 * un clic en el mapa (los dos los atiende Google), un clic fuera o Esc.
 */
const props = defineProps<{
  conductor: ConductorActivo
  /** Envíos del repartidor que se pueden modificar; vacío si no aplica o no tiene permiso. */
  envios: { id_pedido: number; numero_pedido: string }[]
}>()

const emit = defineEmits<{ cerrar: []; modificarRuta: [idPedido: number] }>()

const panel = usePanelStore()
const auth = useTenantAuthStore()

const raiz = ref<HTMLElement | null>(null)

/** `null` mientras llegan. */
const mensajes = computed<MensajeGeneral[] | null>(
  () => panel.mensajesGenerales.get(props.conductor.id_conductor) ?? null,
)

/** RN-MD-20: "Libre" o "En viaje · PED-000123". */
const estado = computed(() =>
  props.conductor.pedido_asignado
    ? `En viaje · ${props.conductor.pedido_asignado.numero_pedido}`
    : 'Libre',
)

/** RN-MD-23: el espectador mira sin escribir. */
const puedeEscribir = computed(() => !auth.esEspectador)

function enviar(texto: string): Promise<void> {
  return panel.escribirMensajeGeneral(props.conductor.id_conductor, texto)
}

/** RN-MD-21: Esc y clic fuera cierran. El clic en otro globo abre su tarjeta enseguida. */
function alTeclear(evento: KeyboardEvent) {
  if (evento.key === 'Escape') emit('cerrar')
}
function alPresionar(evento: PointerEvent) {
  const objetivo = evento.target as Node | null
  // El globito de Google envuelve la tarjeta con su ✕: lo que pase dentro no cuenta como "fuera".
  const globito = raiz.value?.closest('.gm-style-iw-c') ?? raiz.value
  if (objetivo && globito && !globito.contains(objetivo)) emit('cerrar')
}

onMounted(() => {
  document.addEventListener('keydown', alTeclear)
  document.addEventListener('pointerdown', alPresionar, true)
})
onBeforeUnmount(() => {
  document.removeEventListener('keydown', alTeclear)
  document.removeEventListener('pointerdown', alPresionar, true)
})
</script>

<template>
  <section
    ref="raiz"
    class="flex w-72 flex-col gap-2 text-sm"
    :aria-label="`Repartidor ${conductor.nombre}`"
    data-testid="tarjeta-conductor"
  >
    <header class="flex items-center gap-2 pr-6">
      <span
        class="h-3 w-3 shrink-0 rounded-full"
        :style="{ backgroundColor: conductor.color }"
        aria-hidden="true"
      />
      <div class="min-w-0">
        <p class="truncate font-semibold text-heading">{{ conductor.nombre }}</p>
        <p class="text-xs text-body">{{ estado }}</p>
      </div>
    </header>

    <div v-if="envios.length" class="flex flex-col gap-1">
      <button
        v-for="envio in envios"
        :key="envio.id_pedido"
        type="button"
        class="rounded-lg border border-default bg-slate-50 px-2 py-1.5 text-left text-xs font-medium text-heading hover:bg-slate-100"
        @click="emit('modificarRuta', envio.id_pedido)"
      >
        {{ envios.length === 1 ? 'Modificar ruta' : `Modificar ruta #${envio.numero_pedido}` }}
      </button>
    </div>

    <div class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2">
      <p class="text-xs font-semibold text-amber-800">Mensajes de hoy</p>
      <MensajesGeneralesLista :mensajes="mensajes" />

      <CajaMensajeRepartidor
        v-if="puedeEscribir"
        :id-conductor="conductor.id_conductor"
        :enviar="enviar"
      />
    </div>
  </section>
</template>
