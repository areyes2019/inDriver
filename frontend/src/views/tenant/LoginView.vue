<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import { redireccionValida } from '@/lib/redireccionLogin'
import banner from '@/assets/banner.webp'

const route = useRoute()
const router = useRouter()
const auth = useTenantAuthStore()

const slug = route.params.slug as string

const email = ref('')
const password = ref('')
const error = ref('')
const loading = ref(false)

async function onSubmit() {
  error.value = ''
  loading.value = true
  try {
    await auth.login(slug, email.value, password.value)
    // spec tenant/038 (D7): si llegó aquí desde un enlace del Panel, regresa a él. El guard sigue
    // aplicando las reglas de rol a esa ruta.
    const regreso = redireccionValida(route.query.redirect, slug)
    if (regreso) {
      router.replace(regreso)
      return
    }
    // spec tenant/007 (ampliación 'vista principal'): quien opera aterriza en el mapa.
    const destino = auth.esOperativo ? 'tenant-panel' : 'tenant-clientes-lista'
    router.push({ name: destino, params: { slug } })
  } catch {
    error.value = 'Correo o contraseña incorrectos.'
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <main class="flex h-screen bg-white font-sans">
    <div class="hidden h-full w-1/2 lg:block">
      <img :src="banner" alt="" class="h-full w-full object-cover" />
    </div>

    <div
      class="flex h-full w-full flex-col items-center justify-center overflow-y-auto px-6 py-12 lg:w-1/2"
    >
      <div class="w-full max-w-sm">
        <div class="mb-8 flex items-center gap-2">
          <img
            src="/landing/logo-motopanda-96.webp"
            srcset="/landing/logo-motopanda-96.webp 1x, /landing/logo-motopanda-256.webp 2x"
            alt="Motopanda"
            class="h-20 w-20"
          />
        </div>

        <!-- spec tenant/001 (enmienda "el slug va inmediatamente después del dominio", RN-S7):
             un slug que no es de ningún tenant no muestra el formulario; el guard ya consultó
             `/me` y el store guardó el 404. -->
        <template v-if="!auth.tenantExiste">
          <h1 class="text-2xl font-semibold text-heading">
            No encontramos ningún negocio en esta dirección
          </h1>
          <p class="mt-1 text-sm text-gray-500">Revisa el enlace que te compartieron.</p>
        </template>

        <template v-else>
          <h1 class="text-2xl font-semibold text-heading">Bienvenido de nuevo</h1>
          <p class="mt-1 text-sm text-gray-500">Ingresa tus datos para continuar.</p>

          <form class="mt-8 space-y-5" @submit.prevent="onSubmit">
            <label class="block">
              <span class="mb-1 block text-sm font-medium text-heading">Correo electrónico</span>
              <input
                v-model="email"
                type="email"
                required
                autocomplete="email"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading placeholder:text-gray-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none"
              />
            </label>

            <label class="block">
              <span class="mb-1 block text-sm font-medium text-heading">Contraseña</span>
              <input
                v-model="password"
                type="password"
                required
                autocomplete="current-password"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading placeholder:text-gray-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none"
              />
            </label>

            <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>

            <button
              type="submit"
              :disabled="loading"
              class="w-full rounded-lg bg-accent px-4 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-heading disabled:cursor-not-allowed disabled:opacity-60"
            >
              Iniciar sesión
            </button>

            <RouterLink
              :to="{ name: 'tenant-forgot-password', params: { slug } }"
              class="block text-center text-sm text-accent hover:underline"
            >
              ¿Olvidaste tu contraseña?
            </RouterLink>
          </form>
        </template>

        <!-- spec 013: `<a>` y no `RouterLink`, porque `/privacidad` es una página fija que sirve
             nginx; dentro del router caería en `/:slug`. -->
        <a href="/privacidad" class="mt-10 block text-center text-xs text-gray-500 hover:underline">
          Aviso de privacidad
        </a>
      </div>
    </div>
  </main>
</template>
