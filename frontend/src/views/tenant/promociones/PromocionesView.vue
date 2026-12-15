<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import http from '@/lib/http'
import realtimeService from '@/services/realtime'
import TenantLayout from '@/layouts/TenantLayout.vue'
import UiCard from '@/components/ui/UiCard.vue'
import UiStat from '@/components/ui/UiStat.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import PromocionFormModal from '@/components/promociones/PromocionFormModal.vue'
import RepartidorPromocionModal from '@/components/promociones/RepartidorPromocionModal.vue'
import {
  ETIQUETA_ESTADO,
  dia,
  dinero,
  fecha,
  type DetallePromocion,
  type Promocion,
} from '@/components/promociones/tipos'

/**
 * Promociones de envíos gratis (spec tenant/044, §6.2): la lista, y al abrir una, sus números, una
 * fila por repartidor con lo que se le debe y los clientes que activaron el código. Todos los
 * números vienen calculados del backend.
 */

const route = useRoute()
const router = useRouter()
const auth = useTenantAuthStore()
const slug = computed(() => route.params.slug as string)
const idAbierta = computed(() => (route.params.id ? Number(route.params.id) : null))
const puedeEditar = computed(() => !auth.esEspectador)

// --- Lista ---

const promociones = ref<Promocion[]>([])
const cargandoLista = ref(true)
const errorLista = ref('')

async function fetchLista() {
  errorLista.value = ''
  try {
    const { data } = await http.get(`/t/${slug.value}/promociones`)
    promociones.value = data.data
  } catch {
    errorLista.value = 'No se pudieron cargar las promociones.'
  } finally {
    cargandoLista.value = false
  }
}

// --- Detalle ---

const detalle = ref<DetallePromocion | null>(null)
const errorDetalle = ref('')

async function fetchDetalle() {
  const id = idAbierta.value
  if (id === null) {
    detalle.value = null
    return
  }

  errorDetalle.value = ''
  try {
    const { data } = await http.get(`/t/${slug.value}/promociones/${id}`)
    if (idAbierta.value === id) detalle.value = data.data
  } catch {
    errorDetalle.value = 'No se pudo cargar la promoción.'
  }
}

watch(idAbierta, fetchDetalle)

function abrir(promocion: Promocion) {
  router.push({
    name: 'tenant-promociones',
    params: { slug: slug.value, id: promocion.id_promocion },
  })
}

function volver() {
  router.push({ name: 'tenant-promociones', params: { slug: slug.value } })
}

// --- Crear, editar, pausar ---

const formAbierto = ref(false)
const editando = ref<Promocion | null>(null)
const mensaje = ref('')

function nueva() {
  editando.value = null
  formAbierto.value = true
}

function editar(promocion: Promocion) {
  editando.value = promocion
  formAbierto.value = true
}

function onGuardada(promocion: Promocion) {
  formAbierto.value = false
  mensaje.value = `Promoción ${promocion.codigo} guardada.`
  fetchLista()
  fetchDetalle()
}

async function cambiarEstado(promocion: Promocion) {
  const { data } = await http.patch(`/t/${slug.value}/promociones/${promocion.id_promocion}/estado`)
  mensaje.value =
    data.data.estado === 'PAUSADA'
      ? `${promocion.codigo} quedó pausada.`
      : `${promocion.codigo} se reanudó.`
  fetchLista()
  fetchDetalle()
}

// --- Repartidor ---

const repartidorAbierto = ref<number | null>(null)

function onPagado() {
  fetchDetalle()
  fetchLista()
}

// --- Tiempo real: una entrega puede haber confirmado un envío gratis ---

function onPedidoCambio() {
  fetchLista()
  fetchDetalle()
}

onMounted(async () => {
  await Promise.all([fetchLista(), fetchDetalle()])
  realtimeService.subscribe(slug.value)?.bind('pedido.entregado', onPedidoCambio)
})

onUnmounted(() => {
  realtimeService.subscribe(slug.value)?.unbind('pedido.entregado', onPedidoCambio)
})
</script>

<template>
  <TenantLayout>
    <div class="space-y-6">
      <p v-if="mensaje" class="text-sm text-green-600">{{ mensaje }}</p>

      <!-- Lista -->
      <UiCard
        v-if="idAbierta === null"
        title="Promociones"
        subtitle="Envíos gratis con código por WhatsApp"
      >
        <template #header>
          <div class="flex w-full items-center justify-between gap-3">
            <div>
              <h2 class="text-base font-semibold text-heading">Promociones</h2>
              <p class="text-sm text-black/50">
                Envíos gratis con código por WhatsApp. Tú le pagas al repartidor lo que no cobró.
              </p>
            </div>
            <button
              v-if="puedeEditar"
              type="button"
              class="rounded-lg bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90"
              @click="nueva"
            >
              Nueva promoción
            </button>
          </div>
        </template>

        <p v-if="errorLista" role="alert" class="text-sm text-red-600">{{ errorLista }}</p>
        <p v-else-if="cargandoLista" class="text-sm text-black/50">Cargando...</p>

        <div v-else class="overflow-x-auto">
          <table class="w-full min-w-[760px] text-left text-sm">
            <thead>
              <tr
                class="border-b border-gray-200 text-xs font-semibold tracking-wide text-black/50 uppercase"
              >
                <th class="py-2 pr-4">Nombre</th>
                <th class="py-2 pr-4">Código</th>
                <th class="py-2 pr-4">Estado</th>
                <th class="py-2 pr-4">Usados</th>
                <th class="py-2 pr-4">Vigencia</th>
                <th class="py-2 pr-4">Generado</th>
                <th class="py-2 pr-4">Pendiente de pagar</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="promociones.length === 0">
                <td colspan="7" class="py-6 text-center text-black/50">
                  Todavía no hay promociones.
                </td>
              </tr>
              <tr
                v-for="promocion in promociones"
                :key="promocion.id_promocion"
                class="cursor-pointer border-b border-gray-100 text-heading hover:bg-black/[0.03]"
                @click="abrir(promocion)"
              >
                <td class="py-2 pr-4 font-medium">{{ promocion.nombre }}</td>
                <td class="py-2 pr-4 font-mono">🎁 {{ promocion.codigo }}</td>
                <td class="py-2 pr-4">
                  <UiBadge
                    :text="ETIQUETA_ESTADO[promocion.estado_visible].texto"
                    :color="ETIQUETA_ESTADO[promocion.estado_visible].color"
                  />
                </td>
                <td class="py-2 pr-4">
                  {{ promocion.usados + promocion.en_camino }} de {{ promocion.tope_envios }}
                </td>
                <td class="py-2 pr-4">
                  {{ dia(promocion.fecha_inicio) }} – {{ dia(promocion.fecha_fin) }}
                </td>
                <td class="py-2 pr-4">{{ dinero(promocion.generado) }}</td>
                <td class="py-2 pr-4 font-medium">{{ dinero(promocion.pendiente) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </UiCard>

      <!-- Detalle -->
      <template v-else>
        <button
          type="button"
          class="text-sm font-medium text-accent hover:underline"
          @click="volver"
        >
          ← Promociones
        </button>
        <p v-if="errorDetalle" role="alert" class="text-sm text-red-600">{{ errorDetalle }}</p>
        <p v-else-if="!detalle" class="text-sm text-black/50">Cargando...</p>

        <template v-if="detalle">
          <UiCard :title="detalle.nombre">
            <template #header>
              <div class="flex w-full flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-3">
                  <h2 class="text-base font-semibold text-heading">{{ detalle.nombre }}</h2>
                  <span class="font-mono text-sm">🎁 {{ detalle.codigo }}</span>
                  <UiBadge
                    :text="ETIQUETA_ESTADO[detalle.estado_visible].texto"
                    :color="ETIQUETA_ESTADO[detalle.estado_visible].color"
                  />
                </div>
                <div v-if="puedeEditar" class="flex gap-2">
                  <button
                    type="button"
                    class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-heading hover:bg-black/5"
                    @click="cambiarEstado(detalle)"
                  >
                    {{ detalle.estado === 'PAUSADA' ? 'Reanudar' : 'Pausar' }}
                  </button>
                  <button
                    type="button"
                    class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-heading hover:bg-black/5"
                    @click="editar(detalle)"
                  >
                    Editar
                  </button>
                </div>
              </div>
            </template>

            <p class="mb-4 text-sm text-black/60">
              {{ detalle.envios_por_cliente }} envíos gratis por cliente · tope de
              {{ detalle.tope_envios }} envíos · del {{ dia(detalle.fecha_inicio) }} al
              {{ dia(detalle.fecha_fin) }}
            </p>

            <div class="flex flex-wrap gap-4">
              <UiStat
                icon="flat-color-icons:shipped"
                label="En camino"
                :value="detalle.en_camino"
              />
              <UiStat icon="flat-color-icons:ok" label="Usados" :value="detalle.usados" />
              <UiStat
                icon="flat-color-icons:package"
                label="Disponibles"
                :value="detalle.disponibles"
              />
              <UiStat
                icon="flat-color-icons:positive-dynamic"
                label="Generado"
                :value="dinero(detalle.generado)"
              />
              <UiStat
                icon="flat-color-icons:money-transfer"
                label="Pagado"
                :value="dinero(detalle.pagado)"
              />
              <UiStat
                icon="flat-color-icons:alarm-clock"
                label="Pendiente"
                :value="dinero(detalle.pendiente)"
              />
            </div>
          </UiCard>

          <UiCard
            title="Por repartidor"
            subtitle="Lo que cada repartidor dejó de cobrar y lo que le has pagado"
          >
            <div class="overflow-x-auto">
              <table class="w-full min-w-[640px] text-left text-sm">
                <thead>
                  <tr
                    class="border-b border-gray-200 text-xs font-semibold tracking-wide text-black/50 uppercase"
                  >
                    <th class="py-2 pr-4">Repartidor</th>
                    <th class="py-2 pr-4">Envíos gratis</th>
                    <th class="py-2 pr-4">Generado</th>
                    <th class="py-2 pr-4">Pagado</th>
                    <th class="py-2 pr-4">Pendiente</th>
                    <th class="py-2 pr-4"></th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-if="detalle.reporte.conductores.length === 0">
                    <td colspan="6" class="py-6 text-center text-black/50">
                      Todavía no hay envíos gratis entregados.
                    </td>
                  </tr>
                  <tr
                    v-for="fila in detalle.reporte.conductores"
                    :key="fila.id_conductor"
                    class="border-b border-gray-100 text-heading"
                  >
                    <td class="py-2 pr-4 font-medium">{{ fila.nombre }}</td>
                    <td class="py-2 pr-4">{{ fila.envios }}</td>
                    <td class="py-2 pr-4">{{ dinero(fila.generado) }}</td>
                    <td class="py-2 pr-4">{{ dinero(fila.pagado) }}</td>
                    <td class="py-2 pr-4 font-medium">{{ dinero(fila.pendiente) }}</td>
                    <td class="py-2 pr-4 text-right">
                      <button
                        type="button"
                        class="rounded-lg px-2 py-1 text-sm font-semibold text-accent hover:bg-accent-soft"
                        @click="repartidorAbierto = fila.id_conductor"
                      >
                        {{ fila.pendiente > 0 && puedeEditar ? 'Registrar pago' : 'Ver' }}
                      </button>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </UiCard>

          <UiCard title="Clientes que activaron el código">
            <div class="overflow-x-auto">
              <table class="w-full min-w-[480px] text-left text-sm">
                <thead>
                  <tr
                    class="border-b border-gray-200 text-xs font-semibold tracking-wide text-black/50 uppercase"
                  >
                    <th class="py-2 pr-4">Cliente</th>
                    <th class="py-2 pr-4">Teléfono</th>
                    <th class="py-2 pr-4">Activó</th>
                    <th class="py-2 pr-4">Envíos gratis usados</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-if="detalle.clientes.length === 0">
                    <td colspan="4" class="py-6 text-center text-black/50">
                      Nadie ha escrito el código todavía.
                    </td>
                  </tr>
                  <tr
                    v-for="(cliente, i) in detalle.clientes"
                    :key="i"
                    class="border-b border-gray-100 text-heading"
                  >
                    <td class="py-2 pr-4">{{ cliente.nombre ?? '—' }}</td>
                    <td class="py-2 pr-4">{{ cliente.telefono ?? '—' }}</td>
                    <td class="py-2 pr-4">{{ fecha(cliente.activada_en) }}</td>
                    <td class="py-2 pr-4">
                      {{ cliente.usados }} de {{ detalle.envios_por_cliente }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </UiCard>
        </template>
      </template>
    </div>

    <PromocionFormModal
      v-if="formAbierto"
      :slug="slug"
      :promocion="editando"
      @cerrar="formAbierto = false"
      @guardada="onGuardada"
    />

    <RepartidorPromocionModal
      v-if="repartidorAbierto !== null && detalle"
      :slug="slug"
      :id-promocion="detalle.id_promocion"
      :id-conductor="repartidorAbierto"
      :puede-editar="puedeEditar"
      @cerrar="repartidorAbierto = null"
      @pagado="onPagado"
    />
  </TenantLayout>
</template>
