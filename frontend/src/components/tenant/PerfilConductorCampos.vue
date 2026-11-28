<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import http from '@/lib/http'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import type { PerfilConductor } from '@/lib/perfilConductor'

/**
 * Licencia, despachador y vehículo de un conductor. Lo usan "Nuevo conductor" (spec tenant/003 y
 * tenant/004) y "Autorizar" una solicitud de registro (spec tenant/037, D7), para pedir lo mismo
 * en los dos lados.
 */
interface DespachadorActivo {
  id_despachador: number
  nombre: string
}

const props = defineProps<{
  slug: string
  errores: Record<string, string>
}>()

const perfil = defineModel<PerfilConductor>({ required: true })

const auth = useTenantAuthStore()
const usaDespachadores = computed(() => auth.usuario?.usar_despachadores === 'Sí')
// spec tenant/037 v1.1, RN-32: la licencia está suspendida; se ve, pero no se captura.
const pideLicencia = computed(() => auth.usuario?.pedir_licencia === true)
const despachadoresActivos = ref<DespachadorActivo[]>([])
// Con 0 o 1 despachador activo no se pide el campo: sin ninguno no hay nada que elegir, y con uno
// solo se asigna automático en el backend (spec tenant/011).
const requiereElegirDespachador = computed(() => despachadoresActivos.value.length >= 2)

function actualizar<K extends keyof PerfilConductor>(campo: K, valor: PerfilConductor[K]) {
  perfil.value = { ...perfil.value, [campo]: valor }
}

function valorDe(evento: Event): string {
  return (evento.target as HTMLInputElement | HTMLSelectElement).value
}

const claseCampo =
  'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading placeholder:text-gray-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none'

onMounted(async () => {
  if (!usaDespachadores.value) return
  try {
    const { data } = await http.get(`/t/${props.slug}/despachadores/activos`)
    despachadoresActivos.value = data.data
  } catch {
    despachadoresActivos.value = []
  }
})
</script>

<template>
  <div class="space-y-5">
    <label v-if="requiereElegirDespachador" class="block">
      <span class="mb-1 block text-sm font-medium text-heading">Despachador responsable</span>
      <select
        :value="perfil.id_despachador"
        required
        :class="claseCampo"
        @change="actualizar('id_despachador', valorDe($event))"
      >
        <option value="" disabled>Selecciona un despachador</option>
        <option
          v-for="despachador in despachadoresActivos"
          :key="despachador.id_despachador"
          :value="despachador.id_despachador"
        >
          {{ despachador.nombre }}
        </option>
      </select>
      <span v-if="errores.id_despachador" class="mt-1 block text-sm text-red-600">
        {{ errores.id_despachador }}
      </span>
    </label>

    <label class="block">
      <span class="mb-1 block text-sm font-medium text-heading">Número de licencia</span>
      <input
        :value="perfil.numero_licencia"
        type="text"
        :required="pideLicencia"
        :disabled="!pideLicencia"
        :class="[claseCampo, 'disabled:bg-gray-100 disabled:text-gray-400']"
        @input="actualizar('numero_licencia', valorDe($event))"
      />
      <span v-if="errores.numero_licencia" class="mt-1 block text-sm text-red-600">
        {{ errores.numero_licencia }}
      </span>
    </label>

    <label class="block">
      <span class="mb-1 block text-sm font-medium text-heading">
        Fecha de vencimiento de licencia
      </span>
      <input
        :value="perfil.fecha_vencimiento_licencia"
        type="date"
        :disabled="!pideLicencia"
        :class="[claseCampo, 'disabled:bg-gray-100 disabled:text-gray-400']"
        @input="actualizar('fecha_vencimiento_licencia', valorDe($event))"
      />
      <span v-if="errores.fecha_vencimiento_licencia" class="mt-1 block text-sm text-red-600">
        {{ errores.fecha_vencimiento_licencia }}
      </span>
      <span v-if="!pideLicencia" class="mt-1 block text-xs text-black/50">
        La licencia y su vencimiento: Por ahora no es obligatorio.
      </span>
    </label>

    <div class="border-t border-gray-100 pt-4">
      <h3 class="mb-3 text-sm font-semibold text-heading">Datos del vehículo</h3>

      <div class="space-y-5">
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-heading">Placa</span>
          <input
            :value="perfil.placa"
            type="text"
            required
            :class="claseCampo"
            @input="actualizar('placa', valorDe($event))"
          />
          <span v-if="errores.placa" class="mt-1 block text-sm text-red-600">
            {{ errores.placa }}
          </span>
        </label>

        <label class="block">
          <span class="mb-1 block text-sm font-medium text-heading">Marca</span>
          <input
            :value="perfil.marca"
            type="text"
            required
            :class="claseCampo"
            @input="actualizar('marca', valorDe($event))"
          />
          <span v-if="errores.marca" class="mt-1 block text-sm text-red-600">
            {{ errores.marca }}
          </span>
        </label>
      </div>
    </div>
  </div>
</template>
