<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import ModoAutomaticoControl from '@/components/tenant/ModoAutomaticoControl.vue'
import SaldoViajesTenant from '@/components/panel/SaldoViajesTenant.vue'
import UiBarraSuperior, { type UsuarioBarra } from '@/components/ui/UiBarraSuperior.vue'
import UiSidebar, { type ItemSidebar } from '@/components/ui/UiSidebar.vue'
import MensajesRepartidoresBoton from '@/components/panel/MensajesRepartidoresBoton.vue'
import { useBandejaWhatsappStore, type EstadoChat } from '@/stores/bandejaWhatsapp'
import { useMensajesRepartidoresStore } from '@/stores/mensajesRepartidores'
import ChatWhatsappIA from '@/components/whatsapp/ChatWhatsappIA.vue'
import { useModoAutomaticoStore } from '@/stores/modoAutomatico'
import { useSolicitudesRegistroStore } from '@/stores/solicitudesRegistro'
import { usePendientesCambioRutaStore } from '@/stores/pendientesCambioRuta'
import { useAvisosAgenteStore } from '@/stores/avisosAgente'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import { EVENTO_ESPECTADOR_BLOQUEADO } from '@/lib/http'

const props = withDefaults(
  defineProps<{
    /**
     * spec tenant/023 y tenant/032: solo el Panel lo activa. Saca al `<main>` del carril centrado de
     * 1280px y de todo relleno, para que el Panel acomode sus piezas de borde a borde debajo de la
     * barra; el resto de las pantallas del tenant conserva el carril.
     */
    anchoCompleto?: boolean
    /**
     * spec tenant/047, D-06 y D-37: la pantalla tiene su propio chat de WhatsApp (el Panel). Con él, el
     * ícono de la barra emite `whatsapp`; sin él, abre y cierra el chat flotante del layout.
     */
    chatEnPantalla?: boolean
  }>(),
  { anchoCompleto: false, chatEnPantalla: false },
)

const emit = defineEmits<{ whatsapp: [] }>()

const route = useRoute()
const router = useRouter()
const auth = useTenantAuthStore()
const modoAutomatico = useModoAutomaticoStore()

const slug = computed(() => route.params.slug as string)
const enPanel = computed(() => route.name === 'tenant-panel')
const esDespachador = computed(() => auth.usuario?.rol === 'Despachador')
const esAdminCliente = computed(() => auth.usuario?.rol === 'AdminCliente')
// Modo espectador de ADMIN_CENTRAL: ve todo, no cambia nada. Los interruptores quedan de solo
// lectura y Nueva Entrega no aparece; el backend rechaza cualquier otra escritura.
const esEspectador = computed(() => auth.esEspectador)
const puedeEditar = computed(() => esAdminCliente.value && !esEspectador.value)
const avisoBloqueado = ref(false)
let temporizadorAviso: ReturnType<typeof setTimeout> | undefined

function onEspectadorBloqueado() {
  avisoBloqueado.value = true
  clearTimeout(temporizadorAviso)
  temporizadorAviso = setTimeout(() => (avisoBloqueado.value = false), 3000)
}

onMounted(() => window.addEventListener(EVENTO_ESPECTADOR_BLOQUEADO, onEspectadorBloqueado))
onUnmounted(() => {
  window.removeEventListener(EVENTO_ESPECTADOR_BLOQUEADO, onEspectadorBloqueado)
  clearTimeout(temporizadorAviso)
})
const usaDespachadores = computed(() => auth.usuario?.usar_despachadores === 'Sí')

// spec tenant/034: el botón del modo automático vive en el pie del menú y se carga en cuanto hay
// sesión y slug, sin que cada vista tenga que pedirlo.
watch(
  [slug, () => auth.usuario],
  ([slugActual, usuario]) => {
    if (slugActual && usuario && !modoAutomatico.cargado) {
      modoAutomatico.cargar(slugActual)
    }
  },
  { immediate: true },
)
// El rol "operativo" (el que crea pedidos y ve el Panel) lo decide el store (spec tenant/011),
// que es el mismo que consultan el router y el login.
const esOperativo = computed(() => auth.esOperativo)

// spec tenant/031, RN-55 y RN-60: cuántas conversaciones de WhatsApp esperan a una persona. Sin
// sonido ni push: solo el número en el menú y en la pestaña de WhatsApp del Panel, que se mueve con
// cada aviso del canal del Panel. Vive en un store para que los dos lean el mismo (spec 032).
const puedeVerBandeja = computed(() => esAdminCliente.value || esDespachador.value)
const bandeja = useBandejaWhatsappStore()
let usaBandeja = false

watch(
  [slug, puedeVerBandeja],
  ([slugActual, puede]) => {
    if (usaBandeja) {
      bandeja.detener()
      usaBandeja = false
    }
    if (!slugActual || !puede) return
    bandeja.iniciar(slugActual)
    usaBandeja = true
  },
  { immediate: true },
)

// spec tenant/047 v1.11, RN-MD-40 y RN-MD-44: las respuestas de repartidores que nadie ha abierto,
// en el botón 💬 de la barra y en la pestaña. Las ven AdminCliente y Despachador (también el
// espectador, que no marca nada como leído).
const mensajesRepartidores = useMensajesRepartidoresStore()
let usaMensajesRepartidores = false

watch(
  [slug, puedeVerBandeja],
  ([slugActual, puede]) => {
    if (usaMensajesRepartidores) {
      mensajesRepartidores.detener()
      usaMensajesRepartidores = false
    }
    if (!slugActual || !puede) return
    mensajesRepartidores.iniciar(slugActual)
    usaMensajesRepartidores = true
  },
  { immediate: true },
)

// spec tenant/037, RN-13: cuántas solicitudes de registro de repartidores esperan respuesta. Las
// ven AdminCliente y Despachador; solo AdminCliente las atiende.
const solicitudes = useSolicitudesRegistroStore()
let usaSolicitudes = false

watch(
  [slug, puedeVerBandeja],
  ([slugActual, puede]) => {
    if (usaSolicitudes) {
      solicitudes.detener()
      usaSolicitudes = false
    }
    if (!slugActual || !puede) return
    solicitudes.iniciar(slugActual)
    usaSolicitudes = true
  },
  { immediate: true },
)

// spec tenant/046, RN-32: pendientes por cambios de ruta, con la flotilla que tenga encendido
// "Modificar ruta". Los ven y los resuelven AdminCliente y Despachador (RN-01).
const pendientesCambioRuta = usePendientesCambioRutaStore()
const veCambiosDeRuta = computed(
  () => puedeVerBandeja.value && auth.usuario?.modificar_ruta === true,
)
let usaPendientesCambioRuta = false

watch(
  [slug, veCambiosDeRuta],
  ([slugActual, puede]) => {
    if (usaPendientesCambioRuta) {
      pendientesCambioRuta.detener()
      usaPendientesCambioRuta = false
    }
    if (!slugActual || !puede) return
    pendientesCambioRuta.iniciar(slugActual)
    usaPendientesCambioRuta = true
  },
  { immediate: true },
)

// spec tenant/050 §5.8, E5-05: los avisos del agente, con la flotilla que los tenga prendidos. Los
// ven y los atienden AdminCliente y Despachador.
const avisosAgente = useAvisosAgenteStore()
const veAvisosAgente = computed(
  () => puedeVerBandeja.value && auth.usuario?.agente_eventos === true,
)
let usaAvisosAgente = false

watch(
  [slug, veAvisosAgente],
  ([slugActual, puede]) => {
    if (usaAvisosAgente) {
      avisosAgente.detener()
      usaAvisosAgente = false
    }
    if (!slugActual || !puede) return
    avisosAgente.iniciar(slugActual)
    usaAvisosAgente = true
  },
  { immediate: true },
)

onUnmounted(() => {
  if (usaBandeja) bandeja.detener()
  if (usaMensajesRepartidores) mensajesRepartidores.detener()
  if (usaSolicitudes) solicitudes.detener()
  if (usaPendientesCambioRuta) pendientesCambioRuta.detener()
  if (usaAvisosAgente) avisosAgente.detener()
})

// Destinos del menú lateral (spec tenant/032), con las mismas reglas de rol que tenía la barra
// superior. Panel es exacto: todas las demás rutas del tenant empiezan con `/panel`.
const items = computed<ItemSidebar[]>(() => {
  const panel: ItemSidebar = {
    label: 'Panel',
    to: `/${slug.value}/panel`,
    icon: 'tabler:map',
    exacto: true,
  }
  // spec tenant/047, D-14: Conversaciones ya no está en el menú; el único acceso a WhatsApp es el
  // ícono de la barra superior (D-06).

  const solicitudesRegistro: ItemSidebar = {
    label: 'Solicitudes de registro',
    to: `/${slug.value}/panel/solicitudes-registro`,
    icon: 'tabler:user-plus',
    badge: solicitudes.pendientes,
  }

  // spec tenant/046, RN-32: cobros de acuerdos con clientes y ajustes a favor de repartidores.
  const cambiosDeRuta: ItemSidebar[] = veCambiosDeRuta.value
    ? [
        {
          label: 'Pendientes por cambios de ruta',
          to: `/${slug.value}/panel/cambios-de-ruta`,
          icon: 'tabler:route',
          badge: pendientesCambioRuta.porResolver,
        },
      ]
    : []

  const avisos: ItemSidebar[] = veAvisosAgente.value
    ? [
        {
          label: 'Avisos del agente',
          to: `/${slug.value}/panel/avisos-agente`,
          icon: 'tabler:bell-ringing',
          badge: avisosAgente.abiertos,
        },
      ]
    : []

  // spec tenant/038 (D9): al final del menú, para todos los roles.
  const tutoriales: ItemSidebar = {
    label: 'Tutoriales',
    to: `/${slug.value}/panel/tutoriales`,
    icon: 'tabler:school',
  }

  if (esDespachador.value) {
    return esOperativo.value
      ? [panel, ...avisos, solicitudesRegistro, ...cambiosDeRuta, tutoriales]
      : [...avisos, solicitudesRegistro, ...cambiosDeRuta, tutoriales]
  }

  const lista: ItemSidebar[] = []

  if (esOperativo.value) {
    lista.push(panel)
  }
  lista.push(...avisos)

  lista.push(
    { label: 'Clientes', to: `/${slug.value}/panel/clientes`, icon: 'tabler:user' },
    { label: 'Usuarios', to: `/${slug.value}/panel/usuarios`, icon: 'tabler:users' },
  )

  if (usaDespachadores.value) {
    lista.push({
      label: 'Despachadores',
      to: `/${slug.value}/panel/despachadores`,
      icon: 'tabler:headset',
    })
  }

  lista.push({
    label: 'Conductores',
    to: `/${slug.value}/panel/conductores`,
    icon: 'tabler:steering-wheel',
  })
  lista.push(solicitudesRegistro)

  // spec tenant/044, D-07: solo si Moto Panda habilitó las promociones de la flotilla.
  if (auth.usuario?.promociones) {
    lista.push({
      label: 'Promociones',
      to: `/${slug.value}/panel/promociones`,
      icon: 'tabler:gift',
    })
  }

  lista.push(...cambiosDeRuta)
  lista.push(tutoriales)

  return lista
})

// spec tenant/047, D-08 y D-09: iniciales, rol y la ciudad de la flotilla.
const usuarioBarra = computed<UsuarioBarra | null>(() => {
  const usuario = auth.usuario
  if (!usuario) return null

  const rol = esEspectador.value
    ? 'Espectador'
    : usuario.rol === 'AdminCliente'
      ? 'Administrador'
      : usuario.rol

  return {
    nombre: `${usuario.nombre} ${usuario.apellido_paterno}`,
    correo: usuario.email,
    iniciales: `${usuario.nombre.charAt(0)}${usuario.apellido_paterno.charAt(0)}`.toUpperCase(),
    rol,
    ciudad: usuario.flotilla?.ciudad ?? null,
  }
})

const nombreFlotilla = computed(() => auth.usuario?.flotilla?.nombre ?? slug.value)

// spec tenant/047, D-37: fuera del Panel el chat flota a la derecha y arranca cerrado.
const estadoChat = ref<EstadoChat>('cerrado')

// D-06: en el Panel abre su chat; fuera de él, el chat flotante. Abierto, el ícono lo cierra.
function onWhatsapp() {
  if (props.chatEnPantalla) {
    emit('whatsapp')
    return
  }
  estadoChat.value = estadoChat.value === 'abierto' ? 'cerrado' : 'abierto'
}

function onCambiarPassword() {
  router.push({ name: 'tenant-cambiar-password', params: { slug: slug.value } })
}

async function onLogout() {
  if (esEspectador.value) {
    await onSalirEspectador()
    return
  }
  await auth.logout()
  router.push({ name: 'tenant-login', params: { slug: slug.value } })
}

// El espectador llega en una pestaña que abrió el detalle del tenant: al salir se cierra el lado del
// Panel (la sesión del admin sigue viva) y se intenta cerrar la pestaña.
async function onSalirEspectador() {
  try {
    await auth.logout()
  } finally {
    window.close()
    router.push({ name: 'admin-tenants-lista' })
  }
}

function onClickConfiguracion() {
  const name =
    auth.usuario?.rol === 'AdminCliente' ? 'tenant-configuracion' : 'tenant-cambiar-password'
  router.push({ name, params: { slug: slug.value } })
}
</script>

<template>
  <!-- Medidas de la barra y del riel: clase `layout-tenant` en main.css (spec 047, secciones 6 y 9) -->
  <div class="layout-tenant min-h-screen bg-black/[0.03]">
    <!--
      Modo espectador de ADMIN_CENTRAL: aviso fijo abajo al centro, sin mover el layout del Panel.
    -->
    <div
      v-if="esEspectador"
      class="fixed bottom-4 left-1/2 z-50 flex -translate-x-1/2 items-center gap-3 rounded-full bg-heading px-4 py-2 text-xs font-semibold text-white shadow-lg"
      role="status"
    >
      <span>
        {{
          avisoBloqueado
            ? 'Modo espectador: esa acción está bloqueada'
            : 'Modo espectador — solo lectura'
        }}
      </span>
      <button
        type="button"
        class="rounded-full bg-white/15 px-3 py-1 hover:bg-white/25"
        @click="onSalirEspectador"
      >
        Salir
      </button>
    </div>
    <!-- Barra superior morada: tenant/047-panel-de-despacho.md (parte 1) -->
    <UiBarraSuperior
      :usuario="usuarioBarra"
      :espectador="esEspectador"
      :mostrar-whatsapp="puedeVerBandeja"
      :esperando="bandeja.esperando"
      @whatsapp="onWhatsapp"
      @cambiar-password="onCambiarPassword"
      @cerrar-sesion="onLogout"
    >
      <template #flotilla>
        <ModoAutomaticoControl
          v-if="puedeVerBandeja"
          :slug="slug"
          :editable="puedeEditar"
          :flotilla="nombreFlotilla"
        />
        <!-- El saldo solo lo trae el store del Panel (spec 047, D-05). -->
        <!-- En el teléfono la barra no lleva textos (spec 047, sección 9). -->
        <div v-if="enPanel" class="hidden md:block"><SaldoViajesTenant /></div>
      </template>
      <template #mensajes>
        <!-- Mensajes de repartidores: tenant/047 v1.11 (RN-MD-40 a RN-MD-45) -->
        <MensajesRepartidoresBoton v-if="puedeVerBandeja" />
      </template>
    </UiBarraSuperior>
    <!-- Menú lateral de solo íconos: tenant/032-menu-lateral.md (v1.3), tenant/047 (parte 2) -->
    <UiSidebar :items="items" @configuracion="onClickConfiguracion" />
    <!--
      Arriba se reserva el alto de la barra y a la izquierda el ancho del riel. El Panel no lleva
      relleno lateral: acomoda sus piezas desde el riel hasta el borde derecho.
    -->
    <!-- Chat "WhatsApp IA" flotante fuera del Panel: tenant/047 (D-37), tenant/031 (RN-90) -->
    <ChatWhatsappIA
      v-if="puedeVerBandeja && !chatEnPantalla"
      v-model:estado="estadoChat"
      modo="flotante"
    />
    <main v-if="anchoCompleto" class="pb-(--abajo-ocupado) pt-(--alto-barra)">
      <slot />
    </main>
    <main v-else class="pb-(--abajo-ocupado) pl-(--riel-ocupado) pt-(--alto-barra)">
      <div class="mx-auto max-w-screen-xl p-4 md:p-8">
        <slot />
      </div>
    </main>
  </div>
</template>
