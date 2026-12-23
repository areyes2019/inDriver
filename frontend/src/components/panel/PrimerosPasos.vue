<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Icon } from '@iconify/vue'
import http from '@/lib/http'
import { usePanelStore } from '@/stores/panel'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * Primeros pasos de una flotilla de prueba (spec 051, T-05 y §8.4). Tres renglones que se palomean
 * solos con lo que ya pasó en la flotilla; la tarjeta desaparece al completar los tres. Solo la ve
 * el AdminCliente de una prueba.
 */
const auth = useTenantAuthStore()
const panel = usePanelStore()

const visible = ref(false)
const pasos = ref({ repartidor: false, envio: false, seguimiento: false })
const codigo = ref('')
let reloj: ReturnType<typeof setInterval> | undefined

const aplica = computed(
  () => auth.usuario?.prueba === true && auth.usuario?.rol === 'AdminCliente' && !auth.esEspectador,
)

// D-01: un solo mensaje con la app y el código de la flotilla.
const enlaceInvitar = computed(() => {
  if (!codigo.value) return ''
  const negocio = auth.usuario?.flotilla?.nombre ?? 'mi flotilla'
  const texto = `Únete a ${negocio} en Vlyyt: descarga la app ${auth.usuario?.enlace_app ?? ''} y usa el código ${codigo.value}`
  return `https://wa.me/?text=${encodeURIComponent(texto)}`
})

const renglones = computed(() => [
  { clave: 'repartidor', texto: 'Invita a tu primer repartidor', hecho: pasos.value.repartidor },
  { clave: 'envio', texto: 'Crea tu primer envío', hecho: pasos.value.envio },
  { clave: 'seguimiento', texto: 'Sigue tu envío en el mapa', hecho: pasos.value.seguimiento },
])

async function cargar() {
  if (!aplica.value) return
  try {
    const { data } = await http.get(`/t/${auth.slug}/primeros-pasos`)
    visible.value = data.visible === true
    pasos.value = { ...pasos.value, ...data.pasos }
    if (!visible.value && reloj) clearInterval(reloj)
  } catch {
    // Si falla, la tarjeta simplemente no se ve.
  }
}

async function cargarCodigo() {
  try {
    const { data } = await http.get(`/t/${auth.slug}/codigo-registro`)
    codigo.value = data.codigo ?? ''
  } catch {
    codigo.value = ''
  }
}

onMounted(async () => {
  if (!aplica.value) return
  await cargar()
  if (visible.value) {
    void cargarCodigo()
    reloj = setInterval(cargar, 30_000)
  }
})
onBeforeUnmount(() => clearInterval(reloj))

// Un envío nuevo o que cambia de estado puede palomear un paso: se vuelve a preguntar.
watch(
  () => panel.viajesOrdenados.map((v) => `${v.id_pedido}:${v.estado}`).join(','),
  () => {
    if (visible.value) void cargar()
  },
)
</script>

<template>
  <div
    v-if="aplica && visible"
    class="mx-3 mb-2 rounded-xl bg-violet-50 p-3 ring-1 ring-violet-100"
    aria-label="Primeros pasos"
  >
    <p class="text-sm font-bold text-heading">Primeros pasos</p>
    <ul class="mt-2 space-y-1.5">
      <li v-for="r in renglones" :key="r.clave" class="flex items-center gap-2 text-sm">
        <Icon
          :icon="r.hecho ? 'tabler:circle-check-filled' : 'tabler:circle'"
          width="18"
          height="18"
          :class="r.hecho ? 'text-emerald-500' : 'text-slate-300'"
          aria-hidden="true"
        />
        <span :class="r.hecho ? 'text-slate-400 line-through' : 'text-slate-700'">{{
          r.texto
        }}</span>
        <a
          v-if="r.clave === 'repartidor' && !r.hecho && enlaceInvitar"
          :href="enlaceInvitar"
          target="_blank"
          rel="noopener"
          class="ml-auto flex items-center gap-1 rounded-full bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white"
        >
          <Icon icon="tabler:brand-whatsapp" width="14" height="14" aria-hidden="true" />
          Compartir
        </a>
      </li>
    </ul>
    <!-- RN-28 -->
    <a
      v-if="auth.usuario?.soporte?.ayuda"
      :href="auth.usuario.soporte.ayuda"
      target="_blank"
      rel="noopener"
      class="mt-2 block text-xs text-slate-500 underline"
    >
      ¿Necesitas ayuda? WhatsApp {{ auth.usuario.soporte.visible }}
    </a>
  </div>
</template>
