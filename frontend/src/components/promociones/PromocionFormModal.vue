<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import axios from 'axios'
import http from '@/lib/http'
import type { Promocion } from './tipos'

/**
 * Crear o editar una promoción de envíos gratis (spec tenant/044, §6.2). Con usos, el código y los
 * envíos por cliente quedan fijos (RN-04); el backend lo vuelve a comprobar.
 */

const props = defineProps<{
  slug: string
  promocion?: Promocion | null
}>()

const emit = defineEmits<{
  cerrar: []
  guardada: [promocion: Promocion]
}>()

const hoy = new Date().toISOString().slice(0, 10)
const editando = computed(() => !!props.promocion)
const bloqueada = computed(() => props.promocion?.tiene_usos === true)

const form = reactive({
  nombre: props.promocion?.nombre ?? '',
  codigo: props.promocion?.codigo ?? '',
  envios_por_cliente: String(props.promocion?.envios_por_cliente ?? 3),
  tope_envios: String(props.promocion?.tope_envios ?? 50),
  fecha_inicio: props.promocion?.fecha_inicio ?? hoy,
  fecha_fin: props.promocion?.fecha_fin ?? hoy,
})

/** RN-01: lo mismo que guardará el servidor, para que el dueño vea el código final. */
const codigoNormalizado = computed(() =>
  form.codigo
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .toUpperCase()
    .replace(/[^A-Z0-9]/g, ''),
)

const guardando = ref(false)
const error = ref('')

async function guardar() {
  guardando.value = true
  error.value = ''

  const datos = {
    ...form,
    envios_por_cliente: Number(form.envios_por_cliente),
    tope_envios: Number(form.tope_envios),
  }

  try {
    const { data } = editando.value
      ? await http.put(`/t/${props.slug}/promociones/${props.promocion!.id_promocion}`, datos)
      : await http.post(`/t/${props.slug}/promociones`, datos)
    emit('guardada', data.data)
  } catch (err) {
    if (axios.isAxiosError(err) && err.response?.status === 422) {
      const errors = err.response.data?.errors ?? {}
      error.value =
        (Object.values(errors)[0] as string[])?.[0] ?? 'Revisa los datos de la promoción.'
    } else {
      error.value = 'No se pudo guardar la promoción, intenta de nuevo.'
    }
  } finally {
    guardando.value = false
  }
}

const claseInput =
  'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none disabled:bg-black/5'
</script>

<template>
  <Teleport to="body">
    <div
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
      role="dialog"
      aria-modal="true"
      :aria-label="editando ? 'Editar promoción' : 'Nueva promoción'"
    >
      <form
        class="w-full max-w-md rounded-2xl bg-white p-5 shadow-lg shadow-black/10"
        @submit.prevent="guardar"
      >
        <h2 class="text-base font-semibold text-heading">
          {{ editando ? 'Editar promoción' : 'Nueva promoción de envíos gratis' }}
        </h2>
        <p class="mt-1 text-sm text-black/60">
          El cliente escribe el código en WhatsApp y sus envíos salen gratis. Tú le pagas al
          repartidor lo que no cobró.
        </p>

        <label class="mt-4 block">
          <span class="mb-1 block text-sm font-medium text-heading">Nombre</span>
          <input
            v-model="form.nombre"
            type="text"
            maxlength="80"
            required
            placeholder="Lanzamiento"
            :class="claseInput"
          />
        </label>

        <label class="mt-3 block">
          <span class="mb-1 block text-sm font-medium text-heading">Código</span>
          <input
            v-model="form.codigo"
            type="text"
            maxlength="30"
            required
            :disabled="bloqueada"
            placeholder="PANDA04"
            :class="claseInput"
          />
          <span
            v-if="codigoNormalizado && codigoNormalizado !== form.codigo"
            class="mt-1 block text-xs text-black/50"
          >
            Se guardará como <strong>{{ codigoNormalizado }}</strong>
          </span>
        </label>

        <div class="mt-3 grid grid-cols-2 gap-3">
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-heading"
              >Envíos gratis por cliente</span
            >
            <input
              v-model="form.envios_por_cliente"
              type="number"
              min="1"
              max="100"
              required
              :disabled="bloqueada"
              :class="claseInput"
            />
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-heading">Tope total de envíos</span>
            <input v-model="form.tope_envios" type="number" min="1" required :class="claseInput" />
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-heading">Desde</span>
            <input v-model="form.fecha_inicio" type="date" required :class="claseInput" />
          </label>
          <label class="block">
            <span class="mb-1 block text-sm font-medium text-heading">Hasta</span>
            <input
              v-model="form.fecha_fin"
              type="date"
              required
              :min="form.fecha_inicio"
              :class="claseInput"
            />
          </label>
        </div>

        <p v-if="bloqueada" class="mt-3 text-xs text-black/50">
          La promoción ya tiene envíos: el código y los envíos por cliente ya no se pueden cambiar.
        </p>
        <p v-if="error" role="alert" class="mt-3 text-sm text-red-600">{{ error }}</p>

        <div class="mt-5 flex justify-end gap-3">
          <button
            type="button"
            class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-heading hover:bg-black/5"
            @click="emit('cerrar')"
          >
            Cancelar
          </button>
          <button
            type="submit"
            :disabled="guardando"
            class="rounded-lg bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-60"
          >
            {{ editando ? 'Guardar cambios' : 'Crear promoción' }}
          </button>
        </div>
      </form>
    </div>
  </Teleport>
</template>
