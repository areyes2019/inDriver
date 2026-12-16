<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import ModoAutomaticoControl from '@/components/tenant/ModoAutomaticoControl.vue'
import UiSidebar, { type AccionSidebar, type ItemSidebar } from '@/components/ui/UiSidebar.vue'
import { type EstadoConexion } from '@/services/realtime'
import { useBandejaWhatsappStore } from '@/stores/bandejaWhatsapp'
import { useModoAutomaticoStore } from '@/stores/modoAutomatico'
import { useSolicitudesRegistroStore } from '@/stores/solicitudesRegistro'
import { usePendientesCambioRutaStore } from '@/stores/pendientesCambioRuta'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import { EVENTO_ESPECTADOR_BLOQUEADO } from '@/lib/http'

const props = withDefaults(
  defineProps<{
    nuevaEntregaAbierta?: boolean
    /**
     * spec tenant/023 y tenant/032: solo el Panel lo activa. Saca al `<main>` del carril centrado de
     * 1280px y de todo relleno, para que el mapa llegue a los cuatro bordes de la ventana, también
     * por detrás del menú lateral; el resto de las pantallas del tenant conserva el carril.
     */
    anchoCompleto?: boolean
    /**
     * spec tenant/032 (paso 2) y tenant/008: el icono de Viajes en turno del menú lateral. El Panel
     * es dueño del estado y de los datos; el layout no depende del store del Panel.
     */
    viajesEnTurnoAbierto?: boolean
    viajesPendientes?: number
    conexionPanel?: EstadoConexion
  }>(),
  {
    nuevaEntregaAbierta: false,
    anchoCompleto: false,
    viajesEnTurnoAbierto: false,
    viajesPendientes: 0,
    conexionPanel: 'vivo',
  },
)

const emit = defineEmits<{
  'toggle-nueva-entrega': []
  'toggle-viajes-en-turno': []
}>()

const ACCION_NUEVA_ENTREGA = 'nueva-entrega'
const ACCION_VIAJES_EN_TURNO = 'viajes-en-turno'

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
// Nueva Entrega y Viajes en turno se muestran con la misma condición: solo en el Panel y para el rol
// operativo (spec 032, RN-05).
const mostrarAccionesPanel = computed(() => enPanel.value && esOperativo.value)

const sidebarRef = ref<InstanceType<typeof UiSidebar>>()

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

onUnmounted(() => {
  if (usaBandeja) bandeja.detener()
  if (usaSolicitudes) solicitudes.detener()
  if (usaPendientesCambioRuta) pendientesCambioRuta.detener()
})

onMounted(() => {
  if (mostrarAccionesPanel.value) {
    nextTick(() => sidebarRef.value?.focusAccion(ACCION_NUEVA_ENTREGA))
  }
})

function onAccion(id: string) {
  if (id === ACCION_NUEVA_ENTREGA) emit('toggle-nueva-entrega')
  else if (id === ACCION_VIAJES_EN_TURNO) emit('toggle-viajes-en-turno')
}

// Solo el + tiene atajo con flechas (spec 006); Viajes en turno no (spec 032).
function onAccionTeclado(id: string, event: KeyboardEvent) {
  if (id !== ACCION_NUEVA_ENTREGA) return
  if ((event.key === 'ArrowRight' || event.key === 'ArrowDown') && !props.nuevaEntregaAbierta) {
    event.preventDefault()
    emit('toggle-nueva-entrega')
  }
}

const accionesPanel = computed<AccionSidebar[]>(() => {
  if (!mostrarAccionesPanel.value) return []

  const viajesEnTurno: AccionSidebar = {
    id: ACCION_VIAJES_EN_TURNO,
    label: 'Viajes en turno',
    icon: 'tabler:truck-delivery',
    expandida: props.viajesEnTurnoAbierto,
    badge: props.viajesPendientes,
    conexion: props.conexionPanel,
  }

  if (esEspectador.value) return [viajesEnTurno]

  return [
    {
      id: ACCION_NUEVA_ENTREGA,
      label: 'Nueva Entrega',
      icon: 'tabler:plus',
      expandida: props.nuevaEntregaAbierta,
      destacada: true,
    },
    viajesEnTurno,
  ]
})

defineExpose({
  focusNuevaEntrega: () => sidebarRef.value?.focusAccion(ACCION_NUEVA_ENTREGA),
  focusViajesEnTurno: () => sidebarRef.value?.focusAccion(ACCION_VIAJES_EN_TURNO),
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
  // La pantalla a pantalla completa de la bandeja. Dentro del Panel, el chat vive además en el panel
  // de la pestaña de WhatsApp (spec 032, D-12).
  const conversaciones: ItemSidebar = {
    label: 'Conversaciones',
    to: `/${slug.value}/panel/conversaciones`,
    icon: 'tabler:messages',
    badge: bandeja.esperando,
  }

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

  // spec tenant/038 (D9): al final del menú, para todos los roles.
  const tutoriales: ItemSidebar = {
    label: 'Tutoriales',
    to: `/${slug.value}/panel/tutoriales`,
    icon: 'tabler:school',
  }

  if (esDespachador.value) {
    return esOperativo.value
      ? [panel, conversaciones, solicitudesRegistro, ...cambiosDeRuta, tutoriales]
      : [conversaciones, solicitudesRegistro, ...cambiosDeRuta, tutoriales]
  }

  const lista: ItemSidebar[] = []

  if (esOperativo.value) {
    lista.push(panel)
  }

  lista.push(conversaciones)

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

const usuarioMenu = computed(() => {
  const usuario = auth.usuario
  if (!usuario) return null

  return {
    nombre: `${usuario.nombre} ${usuario.apellido_paterno}`,
    correo: usuario.email,
    iniciales: `${usuario.nombre.charAt(0)}${usuario.apellido_paterno.charAt(0)}`.toUpperCase(),
  }
})

// Medidas del riel (spec tenant/032, §5). Los paneles del Panel las leen para colocarse junto al
// riel.
const variablesRiel = computed(() => ({
  '--riel-ancho': '4rem',
  '--riel-ancho-abierto': '15rem',
  '--riel-margen': '0.75rem',
  '--riel-ocupado': 'calc(var(--riel-ancho) + 2 * var(--riel-margen))',
}))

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
  <div class="min-h-screen bg-black/[0.03]" :style="variablesRiel">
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
    <!-- Menú lateral en lugar de la barra superior: tenant/032-menu-lateral.md -->
    <UiSidebar
      ref="sidebarRef"
      logo-text="Motopanda"
      :items="items"
      :acciones="accionesPanel"
      :usuario="usuarioMenu"
      @accion="onAccion"
      @accion-teclado="onAccionTeclado"
      @configuracion="onClickConfiguracion"
      @cambiar-password="onCambiarPassword"
      @cerrar-sesion="onLogout"
    >
      <template #pie="{ abierto }">
        <ModoAutomaticoControl
          v-if="puedeVerBandeja"
          :slug="slug"
          :editable="puedeEditar"
          :compacto="!abierto"
        />
      </template>
    </UiSidebar>
    <!--
      Sin barra superior no hay franja que reservar arriba: solo, a la izquierda, el riel
      cerrado (`--riel-ocupado`). El Panel no lleva relleno: el mapa va
      de borde a borde, también por detrás del riel.
    -->
    <main v-if="anchoCompleto">
      <slot />
    </main>
    <main v-else class="pl-(--riel-ocupado)">
      <div class="mx-auto max-w-screen-xl p-4 md:p-8">
        <slot />
      </div>
    </main>
  </div>
</template>
