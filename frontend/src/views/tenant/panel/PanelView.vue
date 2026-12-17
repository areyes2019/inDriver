<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import TenantLayout from '@/layouts/TenantLayout.vue'
import ServiciosEnTurno from '@/components/panel/ServiciosEnTurno.vue'
import MapaConductores from '@/components/panel/MapaConductores.vue'
import ConductoresActivos from '@/components/panel/ConductoresActivos.vue'
import NuevoEnvioModal from '@/components/panel/NuevoEnvioModal.vue'
import SaldoViajesTenant from '@/components/panel/SaldoViajesTenant.vue'
import DetalleEnvioPanel from '@/components/panel/DetalleEnvioPanel.vue'
import ChatWhatsappPanel from '@/components/panel/ChatWhatsappPanel.vue'
import ModificarRutaPanel from '@/components/panel/ModificarRutaPanel.vue'
import BotonNuevoEnvio from '@/components/panel/BotonNuevoEnvio.vue'
import PestanasPanelDerecho, {
  type PanelDerecho,
} from '@/components/panel/PestanasPanelDerecho.vue'
import { usePanelStore, type ViajeEnTurno } from '@/stores/panel'
import { useBandejaWhatsappStore } from '@/stores/bandejaWhatsapp'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import realtimeService from '@/services/realtime'

const slug = useRoute().params.slug as string

// Un solo dueño del estado del Panel y una sola suscripción al canal (spec tenant/027, RN-02 y
// RN-04): antes cada componente pedía sus datos y ataba sus propios listeners, y un mismo evento
// disparaba tres recargas contra el mismo limitador.
const panel = usePanelStore()

onMounted(() => panel.iniciar(slug))
onUnmounted(() => {
  panel.detener()
  realtimeService.unsubscribe()
})

const layoutRef = ref<InstanceType<typeof TenantLayout>>()
const mapaRef = ref<InstanceType<typeof MapaConductores>>()
const nuevaEntregaAbierta = ref(false)
// Viajes en turno arranca cerrado y se abre desde su icono del menú lateral (spec tenant/032, paso 2).
const viajesEnTurnoAbierto = ref(false)
// Cuál viaje está abierto en el detalle vive aquí y no en ServiciosEnTurno: es el único punto que
// ve a los tres paneles deslizantes, y por eso el único que puede garantizar cuáles están abiertos
// a la vez (spec tenant/008 y tenant/032, RN-08).
const idViajeSeleccionado = ref<number | null>(null)

// El contador del icono de Viajes en turno: los mismos que la sección "Viajes pendientes" de la
// lista (spec 008). Se calcula aquí para que el layout no dependa del store del Panel.
const viajesPendientes = computed(
  () =>
    panel.viajesOrdenados.filter(
      (viaje) => viaje.estado === 'PENDIENTE' || viaje.estado === 'PUBLICADO',
    ).length,
)

// El detalle lee del store y no de una copia congelada al hacer clic (spec tenant/027, RN-26): así
// el envío abierto refleja en vivo su cambio de estado, y si termina se queda visible hasta que la
// persona lo cierre en vez de desaparecerle de las manos.
const ultimoViajeVisto = ref<ViajeEnTurno | null>(null)

const viajeSeleccionado = computed<ViajeEnTurno | null>(() => {
  if (idViajeSeleccionado.value === null) return null

  // Un envío que termina sale de la lista, pero el detalle abierto se queda con la última versión
  // que vio —ya con su estado final— hasta que la persona lo cierre (RN-26).
  return panel.viajes.get(idViajeSeleccionado.value) ?? ultimoViajeVisto.value
})

watch(viajeSeleccionado, (viaje) => {
  if (viaje) ultimoViajeVisto.value = viaje
})

// Excepción a RN-26: un viaje que cancela alguien más (el cliente desde su app o el modo
// automático) ya no tiene nada que atender, así que su ficha se cierra sola.
watch(
  () => panel.ultimaCancelacion,
  (cancelacion) => {
    if (cancelacion && cancelacion.id_pedido === idViajeSeleccionado.value) {
      idViajeSeleccionado.value = null
    }
  },
)

// Nueva Entrega y Viajes en turno nunca están abiertos a la vez, y el detalle solo existe con la
// lista abierta (spec 032, RN-08). Desde la spec 032 v1.2, "Nueva Entrega" es la ventana "Nuevo
// envío" (spec 006, versión 2026-12-17), que abren el + del menú y el botón verde del mapa.
const botonNuevoEnvioRef = ref<InstanceType<typeof BotonNuevoEnvio>>()
// Quién abrió la ventana, para devolverle el foco al cerrarla (spec 032 v1.2, RN-12).
let abiertaDesde: 'menu' | 'boton' = 'menu'

function abrirDesdeBoton() {
  abiertaDesde = 'boton'
  alternarNuevaEntrega()
}

function alternarNuevaEntrega() {
  nuevaEntregaAbierta.value = !nuevaEntregaAbierta.value
  if (nuevaEntregaAbierta.value) {
    viajesEnTurnoAbierto.value = false
    idViajeSeleccionado.value = null
  }
}

function alternarViajesEnTurno() {
  viajesEnTurnoAbierto.value = !viajesEnTurnoAbierto.value
  if (viajesEnTurnoAbierto.value) nuevaEntregaAbierta.value = false
  else idViajeSeleccionado.value = null
}

// `Escape` dentro de la lista: se cierra junto con su detalle y el foco vuelve a su icono.
function cerrarViajesEnTurno() {
  viajesEnTurnoAbierto.value = false
  idViajeSeleccionado.value = null
  layoutRef.value?.focusViajesEnTurno()
}

function cerrarNuevaEntrega() {
  nuevaEntregaAbierta.value = false
  const desde = abiertaDesde
  abiertaDesde = 'menu'
  // El botón verde vuelve a montarse al cerrar: hay que esperar a que exista para enfocarlo.
  void nextTick(() =>
    desde === 'boton' ? botonNuevoEnvioRef.value?.focus() : layoutRef.value?.focusNuevaEntrega(),
  )
}

// Ya no hay que recargar nada: el envío recién agendado entra a la lista por `pedido.creado`
// —que sale siempre, se publique o no— y el cancelado sale por `pedido.cancelado`.
function onAgendado() {
  cerrarNuevaEntrega()
}

function onSeleccionarViaje(viaje: ViajeEnTurno) {
  ultimoViajeVisto.value = viaje
  idViajeSeleccionado.value = viaje.id_pedido
  nuevaEntregaAbierta.value = false
}

function onViajeCancelado() {
  idViajeSeleccionado.value = null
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

// El panel de flotilla tapa o destapa un 20% del mapa al colapsarse: Google no se entera solo del
// cambio de tamaño y dejaría esa franja en gris (spec tenant/023).
function onColapsoTerminado() {
  mapaRef.value?.redimensionar()
}

// Lado derecho (spec tenant/032, paso 3): Flotilla y chat de WhatsApp comparten el lado y nunca están
// abiertos a la vez (RN-09). La Flotilla arranca abierta; tocar la pestaña del abierto lo cierra.
const panelDerecho = ref<PanelDerecho | null>('flotilla')

function alternarPanelDerecho(cual: PanelDerecho) {
  panelDerecho.value = panelDerecho.value === cual ? null : cual
}

const ANCHO_PANEL_DERECHO: Record<PanelDerecho, string> = { flotilla: '20%', chat: '26rem' }

// La leen la pila de pestañas y los avisos flotantes de la Flotilla para colocarse.
const variablesPanelDerecho = computed(() => ({
  '--ancho-panel-derecho': panelDerecho.value ? ANCHO_PANEL_DERECHO[panelDerecho.value] : '0px',
}))

const auth = useTenantAuthStore()
const bandeja = useBandejaWhatsappStore()
// RN-10: la pestaña de WhatsApp solo para quien puede ver la bandeja (spec 031, RN-54).
const puedeVerBandeja = computed(
  () => auth.usuario?.rol === 'AdminCliente' || auth.usuario?.rol === 'Despachador',
)
// spec 032 v1.1, RN-11: la misma condición con la que `TenantLayout` muestra el +, y oculto mientras
// Nueva Entrega está abierto.
const mostrarBotonNuevoEnvio = computed(
  () => auth.esOperativo && !auth.esEspectador && !nuevaEntregaAbierta.value,
)
</script>

<template>
  <TenantLayout
    ref="layoutRef"
    ancho-completo
    :nueva-entrega-abierta="nuevaEntregaAbierta"
    :viajes-en-turno-abierto="viajesEnTurnoAbierto"
    :viajes-pendientes="viajesPendientes"
    :conexion-panel="panel.conexion"
    @toggle-nueva-entrega="alternarNuevaEntrega"
    @toggle-viajes-en-turno="alternarViajesEnTurno"
  >
    <div :style="variablesPanelDerecho">
      <!-- Viajes en turno, panel junto al menú lateral (20% de ancho) que se abre y cierra desde su icono: tenant/008-servicios.md, tenant/012-datos-reales-servicios-en-turno.md, tenant/032-menu-lateral.md -->
      <ServiciosEnTurno
        :abierto="viajesEnTurnoAbierto"
        :seleccionado-id="idViajeSeleccionado"
        @seleccionar="onSeleccionarViaje"
        @cerrar="cerrarViajesEnTurno"
      />
      <!-- Mapa de fondo, a toda la ventana de borde a borde (también por detrás del menú lateral); los paneles flotan encima: tenant/009-mapa.md, tenant/023-rediseno-panel-flotilla.md, tenant/032-menu-lateral.md -->
      <div class="h-screen w-screen">
        <MapaConductores ref="mapaRef" @modificar-ruta="idPedidoModificando = $event" />
      </div>
      <!-- Saldo de viajes del tenant, píldora fija centrada sobre el mapa: tenant/007-panel-despachador.md (ampliación "vista principal"), tenant/027 §12 -->
      <SaldoViajesTenant />
      <!-- Botón verde "Nuevo envío" arriba a la derecha del mapa, a la izquierda de las pestañas; abre Nueva Entrega como el +: tenant/032-menu-lateral.md (v1.1, sección 4 ter) -->
      <BotonNuevoEnvio
        v-if="mostrarBotonNuevoEnvio"
        ref="botonNuevoEnvioRef"
        @abrir="abrirDesdeBoton"
      />
      <!-- Columna derecha (flotilla), fija y colapsable sobre el 20% derecho; excluyente con el chat: tenant/023-rediseno-panel-flotilla.md, tenant/032-menu-lateral.md -->
      <ConductoresActivos
        :abierto="panelDerecho === 'flotilla'"
        @colapso-terminado="onColapsoTerminado"
      />
      <!-- Chat de WhatsApp, 26rem a la derecha; excluyente con la flotilla: tenant/031-pedidos-por-whatsapp.md, tenant/032-menu-lateral.md -->
      <ChatWhatsappPanel v-if="puedeVerBandeja" :abierto="panelDerecho === 'chat'" />
      <!-- Pestañas de la derecha (Flotilla y WhatsApp), pegadas al panel derecho abierto: tenant/032-menu-lateral.md -->
      <PestanasPanelDerecho
        :abierto="panelDerecho"
        :esperando="bandeja.esperando"
        :mostrar-chat="puedeVerBandeja"
        @alternar="alternarPanelDerecho"
      />
      <!-- Ventana "Nuevo envío" (mapa, campos y "Calcular envío"); la abren el + y el botón verde, y abrirla cierra Viajes en turno: tenant/006-crud-pedidos.md (versión 2026-12-17), tenant/032-menu-lateral.md (v1.2) -->
      <NuevoEnvioModal
        v-if="auth.esOperativo && !auth.esEspectador"
        :abierto="nuevaEntregaAbierta"
        @cerrar="cerrarNuevaEntrega"
        @agendado="onAgendado"
      />
      <!-- Panel deslizante con el detalle del viaje seleccionado, sobre la columna izquierda: tenant/008-servicios.md -->
      <DetalleEnvioPanel
        :viaje="viajeSeleccionado"
        @cerrar="idViajeSeleccionado = null"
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
    </div>
  </TenantLayout>
</template>
