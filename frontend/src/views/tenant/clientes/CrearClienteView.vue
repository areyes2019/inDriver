<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import axios from 'axios'
import http from '@/lib/http'
import TenantLayout from '@/layouts/TenantLayout.vue'
import UiCard from '@/components/ui/UiCard.vue'

const route = useRoute()
const router = useRouter()
const slug = route.params.slug as string

const form = reactive({
  nombre: '',
  telefono: '',
  email: '',
  referencia: '',
})

// spec tenant/031, D21: solo se manda si se marca; sin marcar, al cliente nunca se le preguntó.
const avisosWhatsapp = ref(false)

const fieldErrors = reactive<Record<string, string>>({})
const error = ref('')
const success = ref('')
const loading = ref(false)

async function onSubmit() {
  error.value = ''
  success.value = ''
  Object.keys(fieldErrors).forEach((key) => delete fieldErrors[key])
  loading.value = true

  try {
    await http.post(
      `/t/${slug}/clientes`,
      avisosWhatsapp.value ? { ...form, avisos_whatsapp: true } : form,
    )
    success.value = 'Cliente creado correctamente.'
    setTimeout(() => router.push({ name: 'tenant-clientes-lista', params: { slug } }), 1200)
  } catch (err) {
    if (axios.isAxiosError(err) && err.response?.status === 422) {
      const errors = err.response.data?.errors ?? {}
      for (const [field, messages] of Object.entries(errors)) {
        fieldErrors[field] = (messages as string[])[0] ?? ''
      }
    } else {
      error.value = 'No se pudo crear el cliente, intenta de nuevo.'
    }
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <TenantLayout>
    <UiCard title="Nuevo cliente">
      <form class="max-w-lg space-y-5" @submit.prevent="onSubmit">
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-heading">Nombre</span>
          <input
            v-model="form.nombre"
            type="text"
            required
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading placeholder:text-gray-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none"
          />
          <span v-if="fieldErrors.nombre" class="mt-1 block text-sm text-red-600">
            {{ fieldErrors.nombre }}
          </span>
        </label>

        <label class="block">
          <span class="mb-1 block text-sm font-medium text-heading">Teléfono</span>
          <input
            v-model="form.telefono"
            type="tel"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading placeholder:text-gray-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none"
          />
          <span v-if="fieldErrors.telefono" class="mt-1 block text-sm text-red-600">
            {{ fieldErrors.telefono }}
          </span>
        </label>

        <label class="block">
          <span class="mb-1 block text-sm font-medium text-heading">Correo electrónico</span>
          <input
            v-model="form.email"
            type="email"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading placeholder:text-gray-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none"
          />
          <span v-if="fieldErrors.email" class="mt-1 block text-sm text-red-600">
            {{ fieldErrors.email }}
          </span>
        </label>

        <label class="block">
          <span class="mb-1 block text-sm font-medium text-heading">Referencia</span>
          <input
            v-model="form.referencia"
            type="text"
            placeholder="Ej. cómo identificarlo, punto de referencia..."
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading placeholder:text-gray-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none"
          />
          <span v-if="fieldErrors.referencia" class="mt-1 block text-sm text-red-600">
            {{ fieldErrors.referencia }}
          </span>
        </label>

        <div class="rounded-lg border border-gray-200 p-3">
          <label class="flex items-start gap-3">
            <input
              v-model="avisosWhatsapp"
              type="checkbox"
              class="mt-0.5 h-4 w-4 rounded border-gray-300 text-accent focus:ring-accent"
            />
            <span>
              <span class="block text-sm font-medium text-heading">Acepta avisos por WhatsApp</span>
              <span class="block text-xs text-gray-500">
                Solo márcalo si el cliente aceptó. Recibirá "repartidor asignado" y "entregado" de
                sus envíos.
              </span>
            </span>
          </label>
          <span v-if="fieldErrors.avisos_whatsapp" class="mt-1 block text-sm text-red-600">
            {{ fieldErrors.avisos_whatsapp }}
          </span>
        </div>

        <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>
        <p v-if="success" class="text-sm text-green-600">{{ success }}</p>

        <div class="mt-2 border-t border-gray-100 pt-4">
          <button
            type="submit"
            :disabled="loading"
            class="w-full rounded-lg bg-accent px-4 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-heading disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto"
          >
            Crear cliente
          </button>
        </div>
      </form>
    </UiCard>
  </TenantLayout>
</template>
