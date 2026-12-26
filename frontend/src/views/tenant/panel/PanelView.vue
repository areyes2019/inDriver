<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import TenantLayout from '@/layouts/TenantLayout.vue'
import ViajesEnTurnoTarjeta from '@/components/panel/ViajesEnTurnoTarjeta.vue'
import ViajesTomados from '@/components/panel/ViajesTomados.vue'
import MapaConductores from '@/components/panel/MapaConductores.vue'
import ConductoresActivos from '@/components/panel/ConductoresActivos.vue'
import NuevoEnvioModal from '@/components/panel/NuevoEnvioModal.vue'
import DetalleEnvioPanel from '@/components/panel/DetalleEnvioPanel.vue'
import ChatWhatsappIA from '@/components/whatsapp/ChatWhatsappIA.vue'
import ModificarRutaPanel from '@/components/panel/ModificarRutaPanel.vue'
import { usePanelStore, type ViajeEnTurno } from '@/stores/panel'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import type { EstadoChat } from '@/stores/bandejaWhatsapp'
import realtimeService from '@/services/realtime'

const route = useRoute()
const router = useRouter()
const slug = route.params.slug as string

// Un solo dueño del estado del Panel y una sola suscripción al canal (spec tenant/027, RN-02 y
// RN-04): antes cada componente pedía sus datos y ataba sus propios listeners, y un mismo evento
// disparaba tres recargas contra el mismo limitador.
const panel = usePanelStore()

onMounted(() => panel.iniciar(slug))
onUnmounted(() => {
  panel.detener()
  realtimeService.unsubscribe()
})

const mapaRef = ref<InstanceType<typeof MapaConductores>>()
const recuadroMapaRef = ref<HTMLElement>()
const nuevaEntregaAbierta = ref(false)

// spec tenant/047, RN-10: un viaje seleccionado a la vez en cada lado. Seleccionar solo pinta la
// tarjeta y enfoca el mapa; el detalle se abre aparte, con "Ver detalle" (D-27, D-19).
const idSeleccionadoEnTurno = ref<number | null>(null)
const idSeleccionadoTomado = ref<number | null>(null)
// El viaje abierto en la ventana del Detalle.
const idViajeDetalle = ref<number | null>(null)

// El detalle lee del store y no de una copia congelada al hacer clic (spec tenant/027, RN-26): así
// el envío abierto refleja en vivo su cambio de estado, y si termina se queda visible hasta que la
// persona lo cierre en vez de desaparecerle de las manos.
const ultimoViajeVisto = ref<ViajeEnTurno | null>(null)

const viajeDetalle = computed<ViajeEnTurno | null>(() => {
  if (idViajeDetalle.value === null) return null

  // Un envío que termina sale de la lista, pero el detalle abierto se queda con la última versión
  // que vio —ya con su estado final— hasta que la persona lo cierre (RN-26).
  return panel.viajes.get(idViajeDetalle.value) ?? ultimoViajeVisto.value
})

watch(viajeDetalle, (viaje) => {
  if (viaje) ultimoViajeVisto.value = viaje
})

// Excepción a RN-26: un viaje que cancela alguien más (el cliente desde su app o el modo
// automático) ya no tiene nada que atender, así que su ficha se cierra sola.
watch(
  () => panel.ultimaCancelacion,
  (cancelacion) => {
    if (cancelacion && cancelacion.id_pedido === idViajeDetalle.value) {
      idViajeDetalle.value = null
    }
  },
)

// La ventana "Nuevo envío" (spec 006, versión 2026-12-17): la abre "+ Nuevo envío" de la tarjeta de
// Viajes en turno (spec 047, D-16 y D-22).
function abrirNuevaEntrega() {
  nuevaEntregaAbierta.value = true
}

// Ya no hay que recargar nada: el envío recién agendado entra a la lista por `pedido.creado`
// —que sale siempre, se publique o no— y el cancelado sale por `pedido.cancelado`.
function cerrarNuevaEntrega() {
  nuevaEntregaAbierta.value = false
}

function numero(valor: number | string | null | undefined): number | null {
  const n = typeof valor === 'number' ? valor : Number(valor)
  return valor === null || valor === undefined || valor === '' || Number.isNaN(n) ? null : n
}

/** D-27: el viaje sin repartidor no tiene moto; el mapa centra su recogida. */
function onSeleccionarEnTurno(viaje: ViajeEnTurno) {
  idSeleccionadoEnTurno.value = viaje.id_pedido
  const lat = numero(viaje.latitud_recogida)
  const lng = numero(viaje.longitud_recogida)
  if (lat !== null && lng !== null) panel.enfocarPunto(lat, lng)
}

/** D-33: el viaje tomado se ubica por la moto de su repartidor. */
function onSeleccionarTomado(viaje: ViajeEnTurno) {
  idSeleccionadoTomado.value = viaje.id_pedido
  if (viaje.id_conductor !== null) panel.enfocarConductor(viaje.id_conductor)
}

function verDetalle(viaje: ViajeEnTurno) {
  ultimoViajeVisto.value = viaje
  idViajeDetalle.value = viaje.id_pedido
}

function onViajeCancelado() {
  idViajeDetalle.value = null
}

// spec tenant/046, §12: la ficha del envío y la gotita del mapa abren la misma pantalla.
const idPedidoModificando = ref<number | null>(null)
const viajeModificando = computed<ViajeEnTurno | null>(() =>
  idPedidoModificando.value !== null ? (panel.viajes.get(idPedidoModificando.value) ?? null) : null,
)

// Si el envío sale del Panel (se entregó o se canceló) ya no hay nada que modificar.
watch(viajeModificando, (viaje) => {
  if (viaje === null) idPedidoModificando.value = null
})

// spec tenant/047, D-17: la Flotilla vive dentro del recuadro del mapa, arranca abierta y convive
// con el chat.
//
// spec 047, sección 9: en un teléfono el chat ocuparía toda la pantalla y la Flotilla casi todo el
// mapa, así que ahí los dos arrancan cerrados; el ícono de la barra y la pestaña los abren.
const esTelefono = window.matchMedia('(max-width: 47.99rem)').matches
const flotillaAbierta = ref(!esTelefono)

// spec tenant/047, D-37 y D-39: el chat es la columna derecha y arranca abierto. El ícono de WhatsApp
// de la barra lo minimiza y lo vuelve a abrir; minimizado, el mapa y Viajes tomados ganan su ancho.
const estadoChat = ref<EstadoChat>(esTelefono ? 'minimizado' : 'abierto')

function alternarChat() {
  estadoChat.value = estadoChat.value === 'abierto' ? 'minimizado' : 'abierto'
}

// Google no se entera solo de que su contenedor cambió de tamaño (al abrir o cerrar el chat, o al
// cambiar la ventana) y dejaría una franja gris (spec tenant/023).
let observador: ResizeObserver | undefined
onMounted(() => {
  if (!recuadroMapaRef.value) return
  observador = new ResizeObserver(() => mapaRef.value?.redimensionar())
  observador.observe(recuadroMapaRef.value)
})
onUnmounted(() => observador?.disconnect())

// spec 047 v1.11, RN-MD-42: el botón 💬 desde otra pantalla trae aquí con `?repartidor=ID`. En
// cuanto llegan los repartidores conectados se centra su globo y se abre su tarjeta; si ya se
// desconectó, no hay globo y solo se limpia la dirección.
watch(
  [() => route.query.repartidor, () => panel.primeraCarga],
  ([repartidor, cargando]) => {
    if (typeof repartidor !== 'string' || cargando) return
    const id = Number(repartidor)
    if (Number.isInteger(id) && panel.conductores.has(id)) {
      panel.enfocarConductor(id)
      void panel.abrirTarjeta(id)
    }
    const resto = { ...route.query }
    delete resto.repartidor
    void router.replace({ query: resto })
  },
  { immediate: true },
)

const auth = useTenantAuthStore()
// spec 031, RN-54: el chat solo para quien puede ver la bandeja.
const puedeVerBandeja = computed(
  () => auth.usuario?.rol === 'AdminCliente' || auth.usuario?.rol === 'Despachador',
)
// D-22: el espectador no ve "+ Nuevo envío".
const puedeCrear = computed(() => auth.esOperativo && !auth.esEspectador)
</script>

<template>
  <TenantLayout ancho-completo chat-en-pantalla @whatsapp="alternarChat">
    <!-- Acomodo del Panel de Despacho: tenant/047-panel-de-despacho.md, sección 6 -->
    <div
      class="flex flex-col gap-3 bg-slate-100 p-3 pl-[calc(var(--riel-ocupado)+0.75rem)] md:h-[calc(100dvh-var(--alto-barra))] md:flex-row"
    >
      <div class="flex min-w-0 flex-1 flex-col gap-3">
        <!-- En el teléfono se apilan: Viajes en turno, mapa, Viajes tomados (spec 047, sección 9) -->
        <div class="flex min-h-0 flex-1 flex-col gap-3 md:flex-row">
          <!-- Viajes en turno, tarjeta fija arriba a la izquierda: tenant/047 (parte 3; D-54, 17rem), tenant/008 (versión 2026-12-17) -->
          <ViajesEnTurnoTarjeta
            class="h-[24rem] w-full shrink-0 md:h-auto md:w-[17rem]"
            :seleccionado-id="idSeleccionadoEnTurno"
            :puede-crear="puedeCrear"
            @seleccionar="onSeleccionarEnTurno"
            @ver-detalle="verDetalle"
            @nuevo-envio="abrirNuevaEntrega"
          />
          <!-- Mapa en recuadro, con la Flotilla dentro: tenant/047 (D-15, D-17), tenant/009, tenant/023 -->
          <div
            ref="recuadroMapaRef"
            class="relative h-[60vh] min-w-0 flex-1 overflow-hidden rounded-2xl shadow-sm ring-1 ring-black/5 md:h-auto"
          >
            <MapaConductores ref="mapaRef" @modificar-ruta="idPedidoModificando = $event" />
            <ConductoresActivos
              :abierto="flotillaAbierta"
              :despejar-arriba="puedeVerBandeja && estadoChat === 'minimizado'"
              @alternar="flotillaAbierta = !flotillaAbierta"
            />
          </div>
        </div>
        <!-- Viajes tomados, abajo, con filtros, ficha, hitos y ETA: tenant/047 (parte 4, D-29 a D-36) -->
        <ViajesTomados
          class="shrink-0 md:h-[clamp(16rem,38vh,21rem)]"
          :seleccionado-id="idSeleccionadoTomado"
          @seleccionar="onSeleccionarTomado"
          @ver-detalle="verDetalle"
        />
      </div>
      <!-- Chat de WhatsApp, columna derecha a todo lo alto: tenant/047 (D-37), tenant/031 -->
      <ChatWhatsappIA v-if="puedeVerBandeja" v-model:estado="estadoChat" modo="columna" />
    </div>

    <!-- Ventana "Nuevo envío" (mapa, campos y "Calcular envío"): tenant/006-crud-pedidos.md (versión 2026-12-17) -->
    <NuevoEnvioModal
      v-if="puedeCrear"
      :abierto="nuevaEntregaAbierta"
      @cerrar="cerrarNuevaEntrega"
      @agendado="cerrarNuevaEntrega"
    />
    <!-- Detalle del envío en ventana al centro: tenant/047 (D-19), tenant/008 -->
    <DetalleEnvioPanel
      :viaje="viajeDetalle"
      @cerrar="idViajeDetalle = null"
      @cancelado="onViajeCancelado"
      @modificar-ruta="idPedidoModificando = $event"
    />
    <!-- Modificar la ruta con autorización del cliente: tenant/046-modificar-ruta-con-autorizacion.md -->
    <ModificarRutaPanel
      v-if="viajeModificando"
      :key="viajeModificando.id_pedido"
      :viaje="viajeModificando"
      @cerrar="idPedidoModificando = null"
    />
  </TenantLayout>
</template>
