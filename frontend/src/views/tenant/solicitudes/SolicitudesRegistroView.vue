<script setup lang="ts">
import UiAyudaTutorial from '@/components/ui/UiAyudaTutorial.vue'
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import axios from 'axios'
import http from '@/lib/http'
import TenantLayout from '@/layouts/TenantLayout.vue'
import UiCard from '@/components/ui/UiCard.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiConfirmDialog from '@/components/ui/UiConfirmDialog.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import { useSolicitudesRegistroStore } from '@/stores/solicitudesRegistro'

/**
 * Solicitudes de registro de repartidores que se registraron desde la app (spec tenant/037, RN-14
 * a RN-17). El repartidor ya mandó sus datos y su moto (v1.1): el AdminCliente solo revisa y
 * autoriza con un clic, o rechaza. Solo se elige despachador si la flotilla tiene 2 o más activos.
 * El Despachador solo las ve.
 */
interface Solicitud {
  id_usuario: number
  nombre: string
  apellido_paterno: string
  apellido_materno: string | null
  telefono: string | null
  email: string
  estado: 'Pendiente' | 'Activo' | 'Rechazado' | 'Suspendido' | 'Inactivo'
  created_at: string
  placa: string | null
  marca: string | null
}

interface DespachadorActivo {
  id_despachador: number
  nombre: string
}

type Pestana = 'Pendiente' | 'Activo' | 'Rechazado'

const PESTANAS: { valor: Pestana; label: string }[] = [
  { valor: 'Pendiente', label: 'Pendientes' },
  { valor: 'Activo', label: 'Autorizadas' },
  { valor: 'Rechazado', label: 'Rechazadas' },
]

const ETIQUETA_ESTADO: Record<
  string,
  { texto: string; color: 'orange' | 'green' | 'red' | 'gray' }
> = {
  Pendiente: { texto: 'Pendiente', color: 'orange' },
  Activo: { texto: 'Autorizada', color: 'green' },
  Rechazado: { texto: 'Rechazada', color: 'red' },
  Suspendido: { texto: 'Autorizada · suspendido', color: 'gray' },
  Inactivo: { texto: 'Autorizada · inactivo', color: 'gray' },
}

const route = useRoute()
const slug = computed(() => route.params.slug as string)
const auth = useTenantAuthStore()
const puedeAtender = computed(() => auth.usuario?.rol === 'AdminCliente')
const contador = useSolicitudesRegistroStore()

const pestana = ref<Pestana>('Pendiente')
const solicitudes = ref<Solicitud[]>([])
const page = ref(1)
const lastPage = ref(1)
const loading = ref(false)
const error = ref('')
const aviso = ref('')

const porAutorizar = ref<Solicitud | null>(null)
const idDespachador = ref<string | number>('')
const errorAutorizar = ref('')
const autorizando = ref(false)

// spec tenant/011: con 0 o 1 despachador activo el backend lo resuelve solo; con 2 o más hay que
// elegir.
const usaDespachadores = computed(() => auth.usuario?.usar_despachadores === 'Sí')
const despachadoresActivos = ref<DespachadorActivo[]>([])
const requiereDespachador = computed(() => despachadoresActivos.value.length >= 2)

async function cargarDespachadores() {
  if (!usaDespachadores.value || !puedeAtender.value) return
  try {
    const { data } = await http.get(`/t/${slug.value}/despachadores/activos`)
    despachadoresActivos.value = data.data
  } catch {
    despachadoresActivos.value = []
  }
}
cargarDespachadores()

const porRechazar = ref<Solicitud | null>(null)

function nombreCompleto(s: Solicitud): string {
  return [s.nombre, s.apellido_paterno, s.apellido_materno].filter(Boolean).join(' ')
}

function fecha(valor: string): string {
  return new Date(valor).toLocaleString('es-MX', { dateStyle: 'medium', timeStyle: 'short' })
}

async function cargar() {
  loading.value = true
  error.value = ''
  try {
    const { data } = await http.get(`/t/${slug.value}/solicitudes-registro`, {
      params: { estado: pestana.value, page: page.value },
    })
    solicitudes.value = data.data
    lastPage.value = data.last_page ?? 1
  } catch {
    error.value = 'No se pudo cargar la lista de solicitudes.'
  } finally {
    loading.value = false
  }
}

watch([pestana, page], cargar, { immediate: true })

function cambiarPestana(valor: Pestana) {
  page.value = 1
  pestana.value = valor
}

// Si llega una solicitud nueva mientras se ve la pestaña de pendientes, la lista se pone al día.
watch(
  () => contador.pendientes,
  () => {
    if (pestana.value === 'Pendiente' && !porAutorizar.value) cargar()
  },
)

function mensajeDeError(err: unknown, porDefecto: string): string {
  if (axios.isAxiosError(err) && err.response?.status === 409) {
    return 'Esta solicitud ya fue atendida.'
  }
  return porDefecto
}

async function despuesDeAtender() {
  await Promise.all([cargar(), contador.cargar(slug.value)])
}

function abrirAutorizar(solicitud: Solicitud) {
  aviso.value = ''
  errorAutorizar.value = ''
  idDespachador.value = ''
  porAutorizar.value = solicitud
}

async function autorizar() {
  const solicitud = porAutorizar.value
  if (!solicitud) return

  autorizando.value = true
  errorAutorizar.value = ''

  try {
    const { data } = await http.post(
      `/t/${slug.value}/solicitudes-registro/${solicitud.id_usuario}/autorizar`,
      requiereDespachador.value ? { id_despachador: idDespachador.value } : {},
    )
    porAutorizar.value = null
    aviso.value = data.bienvenida_enviada
      ? `Se autorizó a ${nombreCompleto(solicitud)} y se le envió la bienvenida por correo.`
      : `Se autorizó a ${nombreCompleto(solicitud)}, pero no se pudo mandar el correo. Puedes usar «Reenviar acceso» en Conductores.`
    await despuesDeAtender()
  } catch (err) {
    if (axios.isAxiosError(err) && err.response?.status === 422) {
      const errores = (err.response.data?.errors ?? {}) as Record<string, string[]>
      errorAutorizar.value =
        errores.id_despachador?.[0] ?? Object.values(errores)[0]?.[0] ?? 'Revisa los datos.'
    } else if (axios.isAxiosError(err) && err.response?.status === 409) {
      errorAutorizar.value = err.response.data?.message ?? 'Esta solicitud ya fue atendida.'
      await despuesDeAtender()
    } else {
      errorAutorizar.value = mensajeDeError(err, 'No se pudo autorizar, intenta de nuevo.')
    }
  } finally {
    autorizando.value = false
  }
}

function pedirRechazo(solicitud: Solicitud) {
  aviso.value = ''
  porRechazar.value = solicitud
}

async function rechazar() {
  const solicitud = porRechazar.value
  if (!solicitud) return

  try {
    await http.post(`/t/${slug.value}/solicitudes-registro/${solicitud.id_usuario}/rechazar`)
    porRechazar.value = null
    aviso.value = `Se rechazó la solicitud de ${nombreCompleto(solicitud)}.`
  } catch (err) {
    porRechazar.value = null
    aviso.value = mensajeDeError(err, 'No se pudo rechazar, intenta de nuevo.')
  }
  await despuesDeAtender()
}
</script>

<template>
  <TenantLayout>
    <UiCard title="Solicitudes de registro">
      <template #header>
        <div class="flex items-center gap-2">
          <h2 class="text-base font-semibold text-heading">Solicitudes de registro</h2>
          <UiAyudaTutorial numero="03" />
        </div>
      </template>
      <p class="mb-4 text-sm text-black/60">
        Repartidores que se registraron desde la app Moto Panda con el código de tu flotilla. No
        pueden trabajar hasta que los autorices.
      </p>

      <div class="mb-4 flex gap-2" role="tablist" aria-label="Estado de las solicitudes">
        <button
          v-for="p in PESTANAS"
          :key="p.valor"
          type="button"
          role="tab"
          :aria-selected="pestana === p.valor"
          class="rounded-full px-3 py-1.5 text-sm font-medium transition-colors"
          :class="
            pestana === p.valor
              ? 'bg-accent text-white'
              : 'bg-black/5 text-heading hover:bg-black/10'
          "
          @click="cambiarPestana(p.valor)"
        >
          {{ p.label }}
          <span
            v-if="p.valor === 'Pendiente' && contador.pendientes > 0"
            class="ml-1 inline-flex min-w-5 items-center justify-center rounded-full bg-red-600 px-1.5 text-xs font-semibold text-white"
            >{{ contador.pendientes }}</span
          >
        </button>
      </div>

      <p
        v-if="aviso"
        role="status"
        class="mb-4 rounded-lg bg-black/5 px-3 py-2 text-sm text-heading"
      >
        {{ aviso }}
      </p>
      <p v-if="error" role="alert" class="mb-4 text-sm text-red-600">{{ error }}</p>

      <div class="overflow-x-auto">
        <table class="w-full min-w-[720px] text-left text-sm">
          <thead>
            <tr
              class="border-b border-gray-100 text-xs font-semibold tracking-wide text-black/50 uppercase"
            >
              <th class="py-2 pr-4">Nombre</th>
              <th class="py-2 pr-4">Celular</th>
              <th class="py-2 pr-4">Correo</th>
              <th class="py-2 pr-4">Moto</th>
              <th class="py-2 pr-4">Fecha de registro</th>
              <th class="py-2 pr-4">Estado</th>
              <th v-if="puedeAtender && pestana === 'Pendiente'" class="py-2 pr-4">Acciones</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="loading">
              <td colspan="7" class="py-6 text-center text-black/50">Cargando...</td>
            </tr>
            <tr v-else-if="solicitudes.length === 0">
              <td colspan="7" class="py-6 text-center text-black/50">
                {{
                  pestana === 'Pendiente' ? 'No hay solicitudes pendientes.' : 'No hay solicitudes.'
                }}
              </td>
            </tr>
            <tr
              v-for="solicitud in solicitudes"
              v-else
              :key="solicitud.id_usuario"
              class="border-b border-gray-50"
            >
              <td class="py-2 pr-4 font-medium">{{ nombreCompleto(solicitud) }}</td>
              <td class="py-2 pr-4">{{ solicitud.telefono ?? '—' }}</td>
              <td class="py-2 pr-4">{{ solicitud.email }}</td>
              <td class="py-2 pr-4">
                <template v-if="solicitud.placa">
                  <span class="font-mono font-semibold">{{ solicitud.placa }}</span>
                  <span class="block text-xs text-black/60">{{ solicitud.marca }}</span>
                </template>
                <span v-else class="text-black/40">—</span>
              </td>
              <td class="py-2 pr-4">{{ fecha(solicitud.created_at) }}</td>
              <td class="py-2 pr-4">
                <UiBadge
                  :text="ETIQUETA_ESTADO[solicitud.estado]?.texto ?? solicitud.estado"
                  :color="ETIQUETA_ESTADO[solicitud.estado]?.color ?? 'gray'"
                />
              </td>
              <td v-if="puedeAtender && pestana === 'Pendiente'" class="py-2 pr-4">
                <div class="flex gap-2">
                  <button
                    type="button"
                    class="rounded-lg bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:bg-heading"
                    @click="abrirAutorizar(solicitud)"
                  >
                    Autorizar
                  </button>
                  <button
                    type="button"
                    class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-red-700 hover:bg-red-50"
                    @click="pedirRechazo(solicitud)"
                  >
                    Rechazar
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="lastPage > 1" class="mt-4 flex items-center justify-end gap-3 text-sm">
        <button
          type="button"
          class="rounded-lg border border-gray-300 px-3 py-1.5 disabled:opacity-50"
          :disabled="page <= 1"
          @click="page--"
        >
          Anterior
        </button>
        <span class="text-black/60">Página {{ page }} de {{ lastPage }}</span>
        <button
          type="button"
          class="rounded-lg border border-gray-300 px-3 py-1.5 disabled:opacity-50"
          :disabled="page >= lastPage"
          @click="page++"
        >
          Siguiente
        </button>
      </div>
    </UiCard>

    <Teleport to="body">
      <div
        v-if="porAutorizar"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
        role="dialog"
        aria-modal="true"
        aria-label="Autorizar repartidor"
      >
        <form
          class="max-h-full w-full max-w-sm overflow-y-auto rounded-2xl bg-white p-5 shadow-lg shadow-black/10"
          @submit.prevent="autorizar"
        >
          <h2 class="text-base font-semibold text-heading">
            Autorizar a {{ nombreCompleto(porAutorizar) }}
          </h2>
          <p class="mt-1 text-sm text-black/60">
            Podrá empezar a trabajar y le llegará la bienvenida por correo.
          </p>

          <dl
            class="mt-4 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 rounded-xl bg-black/5 p-3 text-sm"
          >
            <dt class="text-black/50">Celular</dt>
            <dd class="text-heading">{{ porAutorizar.telefono ?? '—' }}</dd>
            <dt class="text-black/50">Correo</dt>
            <dd class="break-all text-heading">{{ porAutorizar.email }}</dd>
            <dt class="text-black/50">Moto</dt>
            <dd class="text-heading">
              <span class="font-mono font-semibold">{{ porAutorizar.placa ?? '—' }}</span>
              {{ porAutorizar.marca ? `· ${porAutorizar.marca}` : '' }}
            </dd>
          </dl>

          <label v-if="requiereDespachador" class="mt-4 block">
            <span class="mb-1 block text-sm font-medium text-heading">Despachador responsable</span>
            <select
              v-model="idDespachador"
              required
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none"
            >
              <option value="" disabled>Selecciona un despachador</option>
              <option
                v-for="d in despachadoresActivos"
                :key="d.id_despachador"
                :value="d.id_despachador"
              >
                {{ d.nombre }}
              </option>
            </select>
          </label>

          <p v-if="errorAutorizar" role="alert" class="mt-4 text-sm text-red-600">
            {{ errorAutorizar }}
          </p>

          <div class="mt-5 flex justify-end gap-3">
            <button
              type="button"
              class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-heading hover:bg-black/5"
              @click="porAutorizar = null"
            >
              Cancelar
            </button>
            <button
              type="submit"
              :disabled="autorizando"
              class="rounded-lg bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:bg-heading disabled:cursor-not-allowed disabled:opacity-60"
            >
              Autorizar
            </button>
          </div>
        </form>
      </div>
    </Teleport>

    <UiConfirmDialog
      :open="porRechazar !== null"
      title="Rechazar solicitud"
      :message="`¿Rechazar la solicitud de ${porRechazar ? nombreCompleto(porRechazar) : ''}? No se puede deshacer.`"
      confirm-label="Rechazar"
      @confirm="rechazar"
      @cancel="porRechazar = null"
    />
  </TenantLayout>
</template>
