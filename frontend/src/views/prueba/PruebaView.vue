<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import axios from 'axios'
import { Icon } from '@iconify/vue'
import http, { ensureCsrfCookie } from '@/lib/http'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * "Quiero una prueba" (spec 051). Formulario de 4 pasos pensado primero para celular (D-01):
 * tus datos, tu negocio, tu acceso y el código por WhatsApp. Nada se manda al servidor antes del
 * paso 3 (A-22). Al confirmar el código, la pantalla de espera (T-03) muestra el código de la
 * flotilla mientras se crea, y entra sola al Panel (RN-13).
 */

interface Ciudad {
  clave: string
  nombre: string
}

interface DatosEspera {
  slug: string
  codigo_flotilla: string
  nombre_comercial: string
  enlace_app: string
  compartir: string
}

type Paso = 1 | 2 | 3 | 4 | 'espera'

const route = useRoute()
const router = useRouter()
const auth = useTenantAuthStore()

const PASOS = ['Tus datos', 'Tu negocio', 'Tu acceso', 'Confirmar'] as const

const REPARTIDORES_HOY = [
  { clave: 'ninguno', texto: 'Ninguno' },
  { clave: '1-5', texto: '1 a 5' },
  { clave: '6-10', texto: '6 a 10' },
  { clave: 'mas-10', texto: 'Más de 10' },
]

const NUMERO_EXCLUSIVO = [
  { clave: 'ya-lo-tengo', texto: 'Sí, ya lo tengo' },
  { clave: 'puedo-conseguirlo', texto: 'Sí, puedo conseguirlo' },
  { clave: 'no', texto: 'No' },
]

const QUIEN_DESPACHA = [
  { clave: 'despachador', texto: 'Tengo una persona dedicada a despachar' },
  { clave: 'yo-en-la-calle', texto: 'Yo despacho desde mi WhatsApp mientras ando en la calle' },
  { clave: 'sin-repartidores', texto: 'Todavía no tengo repartidores' },
]

/** Dónde vive cada campo, para regresar al paso con el error. */
const PASO_DE_CAMPO: Record<string, 1 | 2 | 3> = {
  nombre: 1,
  apellidos: 1,
  email: 1,
  telefono: 1,
  negocio: 2,
  ciudad: 2,
  repartidores_hoy: 2,
  numero_exclusivo: 2,
  quien_despacha: 2,
  password: 3,
  acepta: 3,
  turnstile: 3,
}

const paso = ref<Paso>(1)
const form = reactive({
  nombre: '',
  apellidos: '',
  email: '',
  telefono: '',
  negocio: '',
  ciudad: '',
  repartidores_hoy: '',
  numero_exclusivo: '',
  quien_despacha: '',
  password: '',
  acepta: false,
})
const verPassword = ref(false)
const errores = ref<Record<string, string>>({})
const errorGeneral = ref('')
const enviando = ref(false)

const ciudades = ref<Ciudad[]>([])
const soporte = ref<string | null>(null)
const turnstileSiteKey = ref<string | null>(null)
const turnstileToken = ref('')
const turnstileCaja = ref<HTMLElement | null>(null)
let turnstileWidget: string | null = null

const idVerificacion = ref('')
const codigo = ref('')
const reenviarEn = ref(0)
let reloj: ReturnType<typeof setInterval> | null = null

const espera = ref<DatosEspera | null>(null)
const pasoEspera = ref(0)
const creada = ref(false)
const errorCreacion = ref('')
let animacion: ReturnType<typeof setInterval> | null = null

const PASOS_ESPERA = [
  'Creando tu flotilla…',
  'Preparando tu Panel…',
  'Cargando tus 100 envíos…',
  '¡Listo!',
]

const numeroPaso = computed(() => (paso.value === 'espera' ? 4 : paso.value))
const telefonoVisible = computed(() => {
  const d = form.telefono.replace(/\D/g, '').slice(-10)
  return d.length === 10 ? `${d.slice(0, 3)} ${d.slice(3, 6)} ${d.slice(6)}` : form.telefono
})
const enlaceCompartir = computed(() =>
  espera.value ? `https://wa.me/?text=${encodeURIComponent(espera.value.compartir)}` : '',
)

onMounted(async () => {
  try {
    const { data } = await http.get('/prueba/opciones')
    ciudades.value = data.ciudades ?? []
    soporte.value = data.soporte ?? null
    turnstileSiteKey.value = data.turnstile_site_key ?? null
    if (ciudades.value.length === 1) form.ciudad = ciudades.value[0]!.clave
  } catch {
    errorGeneral.value = 'No pudimos cargar el formulario. Recarga la página.'
  }
})

onBeforeUnmount(() => {
  if (reloj) clearInterval(reloj)
  if (animacion) clearInterval(animacion)
})

// T-01: el freno contra robots se dibuja al llegar al paso 3 y solo pide algo si tiene dudas.
watch(paso, async (nuevo) => {
  if (nuevo === 3 && turnstileSiteKey.value && turnstileWidget === null) {
    await nextTick()
    montarTurnstile()
  }
})

function montarTurnstile() {
  const pintar = () => {
    const ts = (window as unknown as { turnstile?: TurnstileApi }).turnstile
    if (!ts || !turnstileCaja.value) return
    turnstileWidget = ts.render(turnstileCaja.value, {
      sitekey: turnstileSiteKey.value!,
      appearance: 'interaction-only',
      language: 'es',
      callback: (token: string) => (turnstileToken.value = token),
      'expired-callback': () => (turnstileToken.value = ''),
    })
  }

  if ((window as unknown as { turnstile?: TurnstileApi }).turnstile) {
    pintar()
    return
  }
  const script = document.createElement('script')
  script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit'
  script.async = true
  script.onload = pintar
  document.head.appendChild(script)
}

interface TurnstileApi {
  render: (el: HTMLElement, opciones: Record<string, unknown>) => string
  reset: (id?: string) => void
}

function reiniciarTurnstile() {
  const ts = (window as unknown as { turnstile?: TurnstileApi }).turnstile
  if (ts && turnstileWidget !== null) {
    ts.reset(turnstileWidget)
    turnstileToken.value = ''
  }
}

function soloDigitos(valor: string) {
  return valor.replace(/\D/g, '')
}

function validarPaso1(): Record<string, string> {
  const e: Record<string, string> = {}
  if (!form.nombre.trim()) e.nombre = 'Escribe tu nombre.'
  if (!form.apellidos.trim()) e.apellidos = 'Escribe tus apellidos.'
  if (!/^\S+@\S+\.\S+$/.test(form.email.trim())) e.email = 'Escribe un correo válido.'
  if (soloDigitos(form.telefono).slice(-10).length !== 10 || soloDigitos(form.telefono).length > 12)
    e.telefono = 'Escribe un celular de 10 dígitos.'
  return e
}

function validarPaso2(): Record<string, string> {
  const e: Record<string, string> = {}
  if (form.negocio.trim().length < 2) e.negocio = 'Escribe el nombre de tu negocio.'
  if (!form.ciudad) e.ciudad = 'Elige tu ciudad.'
  if (!form.repartidores_hoy) e.repartidores_hoy = 'Elige una opción.'
  if (!form.numero_exclusivo) e.numero_exclusivo = 'Elige una opción.'
  if (!form.quien_despacha) e.quien_despacha = 'Elige una opción.'
  return e
}

function validarPaso3(): Record<string, string> {
  const e: Record<string, string> = {}
  if (form.password.length < 8) e.password = 'La contraseña debe tener al menos 8 caracteres.'
  if (!form.acepta) e.acepta = 'Para seguir, acepta el aviso de privacidad y los términos.'
  return e
}

function siguiente() {
  errorGeneral.value = ''
  const e = paso.value === 1 ? validarPaso1() : validarPaso2()
  errores.value = e
  if (Object.keys(e).length) return
  paso.value = paso.value === 1 ? 2 : 3
}

function atras() {
  errores.value = {}
  errorGeneral.value = ''
  if (paso.value === 2) paso.value = 1
  else if (paso.value === 3) paso.value = 2
  else if (paso.value === 4) paso.value = 3
}

function mostrarErrores(lista: Record<string, string[]>) {
  const e = Object.fromEntries(
    Object.entries(lista).map(([campo, mensajes]) => [campo, mensajes[0] ?? '']),
  )
  errores.value = e
  const primero = Object.keys(e)[0]
  if (primero && PASO_DE_CAMPO[primero]) paso.value = PASO_DE_CAMPO[primero]
}

function arrancarReloj(segundos: number) {
  reenviarEn.value = segundos
  if (reloj) clearInterval(reloj)
  reloj = setInterval(() => {
    reenviarEn.value = Math.max(0, reenviarEn.value - 1)
    if (reenviarEn.value === 0 && reloj) clearInterval(reloj)
  }, 1000)
}

/** Paso 3 → pide el código por WhatsApp (RN-01 a RN-09). */
async function pedirCodigo() {
  errorGeneral.value = ''
  const e = validarPaso3()
  errores.value = e
  if (Object.keys(e).length) return

  enviando.value = true
  try {
    await ensureCsrfCookie()
    const { data } = await http.post('/prueba/codigo', {
      ...form,
      email: form.email.trim(),
      turnstile: turnstileToken.value || null,
      utm_source: (route.query.utm_source as string) || null,
      utm_campaign: (route.query.utm_campaign as string) || null,
      referente: (route.query.ref as string) || document.referrer || null,
    })
    idVerificacion.value = data.id
    codigo.value = ''
    arrancarReloj(data.reenviar_en ?? 60)
    paso.value = 4
  } catch (err) {
    reiniciarTurnstile()
    if (axios.isAxiosError(err) && err.response?.status === 422) {
      mostrarErrores(err.response.data?.errors ?? {})
    } else if (axios.isAxiosError(err) && err.response?.status === 429) {
      errorGeneral.value =
        err.response.data?.message ?? 'Pediste muchos códigos. Intenta más tarde.'
    } else {
      errorGeneral.value = 'No pudimos mandarte el código. Intenta de nuevo.'
    }
  } finally {
    enviando.value = false
  }
}

async function reenviar() {
  if (reenviarEn.value > 0 || enviando.value) return
  errores.value = {}
  errorGeneral.value = ''
  enviando.value = true
  try {
    const { data } = await http.post(`/prueba/codigo/${idVerificacion.value}/reenviar`)
    arrancarReloj(data.reenviar_en ?? 60)
  } catch (err) {
    if (axios.isAxiosError(err) && err.response?.status === 429) {
      errorGeneral.value = err.response.data?.message ?? 'Espera un momento para pedir otro código.'
      if (err.response.data?.reenviar_en) arrancarReloj(err.response.data.reenviar_en)
    } else if (axios.isAxiosError(err) && err.response?.status === 422) {
      errores.value = { codigo: err.response.data?.errors?.codigo?.[0] ?? 'No se pudo reenviar.' }
    } else {
      errorGeneral.value = 'No pudimos reenviar el código. Intenta de nuevo.'
    }
  } finally {
    enviando.value = false
  }
}

/** Paso 4 → confirma el código y arranca la creación (RN-07, RN-10). */
async function confirmar() {
  const limpio = soloDigitos(codigo.value)
  if (limpio.length !== 6) {
    errores.value = { codigo: 'Escribe los 6 dígitos del código.' }
    return
  }
  errores.value = {}
  errorGeneral.value = ''
  enviando.value = true
  try {
    const { data } = await http.post<DatosEspera>(
      `/prueba/codigo/${idVerificacion.value}/confirmar`,
      { codigo: limpio },
    )
    espera.value = data
    paso.value = 'espera'
    void crear()
  } catch (err) {
    if (axios.isAxiosError(err) && err.response?.status === 422) {
      errores.value = { codigo: err.response.data?.errors?.codigo?.[0] ?? 'Revisa el código.' }
    } else {
      errorGeneral.value = 'No pudimos revisar el código. Intenta de nuevo.'
    }
  } finally {
    enviando.value = false
  }
}

/** T-03: los pasos se animan mientras el servidor crea la flotilla; el último espera la respuesta. */
async function crear() {
  errorCreacion.value = ''
  creada.value = false
  pasoEspera.value = 0
  if (animacion) clearInterval(animacion)
  animacion = setInterval(() => {
    if (pasoEspera.value < PASOS_ESPERA.length - 2) pasoEspera.value++
  }, 1400)

  try {
    const { data } = await http.post(`/prueba/${idVerificacion.value}/crear`)
    if (animacion) clearInterval(animacion)
    pasoEspera.value = PASOS_ESPERA.length - 1
    creada.value = true
    await auth.entrarPrueba(data.slug, idVerificacion.value, data.entrada)
    // Un momento para que se vea el "¡Listo!".
    setTimeout(() => router.push({ name: 'tenant-panel', params: { slug: data.slug } }), 1500)
  } catch (err) {
    if (animacion) clearInterval(animacion)
    if (axios.isAxiosError(err) && err.response?.status === 409 && err.response.data?.slug) {
      await router.push({ name: 'tenant-login', params: { slug: err.response.data.slug } })
      return
    }
    errorCreacion.value =
      axios.isAxiosError(err) && err.response?.data?.message
        ? err.response.data.message
        : 'No pudimos crear tu flotilla. Intenta de nuevo.'
  }
}

const campo =
  'w-full rounded-xl border border-gray-200 bg-white px-4 py-3 text-base text-tinta placeholder:text-tinta/35 transition focus:border-panda-500 focus:ring-4 focus:ring-panda-100 focus:outline-none'
const opcion =
  'flex w-full items-center gap-3 rounded-xl border px-4 py-3 text-left text-sm font-medium transition'
</script>

<template>
  <div class="min-h-dvh bg-panda-50/70 text-tinta">
    <header class="bg-gradient-to-br from-panda-950 via-panda-900 to-panda-700 text-white">
      <div class="mx-auto flex max-w-xl items-center justify-between px-4 py-4">
        <RouterLink to="/" aria-label="Volver a vlyyt.mx">
          <img
            src="/landing/logo-vlyyt-blanco-landing.svg"
            width="94"
            height="36"
            alt="Vlyyt"
            class="h-8 w-auto"
          />
        </RouterLink>
        <span class="rounded-full bg-white/10 px-3 py-1 text-xs font-semibold text-sol-400">
          100 envíos gratis
        </span>
      </div>

      <!-- A-08: barra de pasos -->
      <div v-if="paso !== 'espera'" class="mx-auto max-w-xl px-4 pb-5">
        <ol class="flex items-center gap-2" aria-label="Pasos">
          <li v-for="(nombre, i) in PASOS" :key="nombre" class="flex flex-1 flex-col gap-1.5">
            <span
              class="h-1.5 rounded-full transition"
              :class="i + 1 <= numeroPaso ? 'bg-sol-500' : 'bg-white/20'"
            />
            <span
              class="text-[11px] font-semibold"
              :class="[
                i + 1 === numeroPaso ? 'text-white' : 'text-white/50',
                i + 1 === numeroPaso ? '' : 'hidden sm:block',
              ]"
              :aria-current="i + 1 === numeroPaso ? 'step' : undefined"
              >{{ i + 1 }}. {{ nombre }}</span
            >
          </li>
        </ol>
      </div>
    </header>

    <main class="mx-auto max-w-xl px-4 py-6 sm:py-10">
      <div class="rounded-3xl bg-white p-5 shadow-xl shadow-panda-900/5 sm:p-8">
        <!-- Paso 1: tus datos -->
        <form v-if="paso === 1" class="space-y-4" novalidate @submit.prevent="siguiente">
          <div>
            <h1 class="font-heading text-2xl font-extrabold">Prueba Vlyyt gratis</h1>
            <p class="mt-1 text-sm text-tinta/60">
              Tu Panel, hasta 10 repartidores y 100 envíos sin costo.
            </p>
          </div>
          <label class="block">
            <span class="mb-1.5 block text-sm font-semibold">Nombre</span>
            <input
              v-model="form.nombre"
              autocomplete="given-name"
              :class="campo"
              placeholder="Luis"
            />
            <span v-if="errores.nombre" class="mt-1 block text-xs text-red-600">{{
              errores.nombre
            }}</span>
          </label>
          <label class="block">
            <span class="mb-1.5 block text-sm font-semibold">Apellidos</span>
            <input
              v-model="form.apellidos"
              autocomplete="family-name"
              :class="campo"
              placeholder="Pérez García"
            />
            <span v-if="errores.apellidos" class="mt-1 block text-xs text-red-600">{{
              errores.apellidos
            }}</span>
          </label>
          <label class="block">
            <span class="mb-1.5 block text-sm font-semibold">Correo</span>
            <input
              v-model="form.email"
              type="email"
              autocomplete="email"
              inputmode="email"
              :class="campo"
              placeholder="tu@correo.com"
            />
            <span v-if="errores.email" class="mt-1 block text-xs text-red-600">{{
              errores.email
            }}</span>
          </label>
          <label class="block">
            <span class="mb-1.5 block text-sm font-semibold">Celular con WhatsApp</span>
            <div class="flex items-center gap-2">
              <span class="rounded-xl bg-panda-50 px-3 py-3 text-base font-semibold text-tinta/60"
                >+52</span
              >
              <input
                v-model="form.telefono"
                type="tel"
                autocomplete="tel-national"
                inputmode="numeric"
                :class="campo"
                placeholder="461 123 4567"
              />
            </div>
            <span v-if="errores.telefono" class="mt-1 block text-xs text-red-600">{{
              errores.telefono
            }}</span>
          </label>
          <button
            type="submit"
            class="w-full rounded-2xl bg-panda-700 py-4 font-bold text-white transition hover:bg-panda-800"
          >
            Siguiente
          </button>
        </form>

        <!-- Paso 2: tu negocio -->
        <form v-else-if="paso === 2" class="space-y-5" novalidate @submit.prevent="siguiente">
          <h2 class="font-heading text-xl font-extrabold">Tu negocio</h2>
          <label class="block">
            <span class="mb-1.5 block text-sm font-semibold">Nombre del negocio o flotilla</span>
            <input
              v-model="form.negocio"
              autocomplete="organization"
              :class="campo"
              placeholder="Mandados Luis"
            />
            <span v-if="errores.negocio" class="mt-1 block text-xs text-red-600">{{
              errores.negocio
            }}</span>
          </label>
          <label class="block">
            <span class="mb-1.5 block text-sm font-semibold">Ciudad</span>
            <select v-model="form.ciudad" :class="campo">
              <option value="" disabled>Elige tu ciudad</option>
              <option v-for="c in ciudades" :key="c.clave" :value="c.clave">{{ c.nombre }}</option>
            </select>
            <span v-if="errores.ciudad" class="mt-1 block text-xs text-red-600">{{
              errores.ciudad
            }}</span>
          </label>

          <fieldset>
            <legend class="mb-2 text-sm font-semibold">¿Cuántos repartidores tienes hoy?</legend>
            <div class="grid grid-cols-2 gap-2">
              <button
                v-for="o in REPARTIDORES_HOY"
                :key="o.clave"
                type="button"
                :class="[
                  opcion,
                  'justify-center',
                  form.repartidores_hoy === o.clave
                    ? 'border-panda-600 bg-panda-50 text-panda-800'
                    : 'border-gray-200',
                ]"
                :aria-pressed="form.repartidores_hoy === o.clave"
                @click="form.repartidores_hoy = o.clave"
              >
                {{ o.texto }}
              </button>
            </div>
            <span v-if="errores.repartidores_hoy" class="mt-1 block text-xs text-red-600">{{
              errores.repartidores_hoy
            }}</span>
          </fieldset>

          <fieldset>
            <legend class="mb-1 text-sm font-semibold">
              Para que el sistema atienda a tus clientes por WhatsApp necesitas un número que no
              esté en ningún celular. ¿Puedes conseguir uno?
            </legend>
            <div class="mt-2 space-y-2">
              <button
                v-for="o in NUMERO_EXCLUSIVO"
                :key="o.clave"
                type="button"
                :class="[
                  opcion,
                  form.numero_exclusivo === o.clave
                    ? 'border-panda-600 bg-panda-50 text-panda-800'
                    : 'border-gray-200',
                ]"
                :aria-pressed="form.numero_exclusivo === o.clave"
                @click="form.numero_exclusivo = o.clave"
              >
                <Icon
                  :icon="
                    form.numero_exclusivo === o.clave
                      ? 'tabler:circle-check-filled'
                      : 'tabler:circle'
                  "
                  class="size-5 shrink-0 text-panda-600"
                />
                {{ o.texto }}
              </button>
            </div>
            <span v-if="errores.numero_exclusivo" class="mt-1 block text-xs text-red-600">{{
              errores.numero_exclusivo
            }}</span>
          </fieldset>

          <fieldset>
            <legend class="mb-1 text-sm font-semibold">
              Hoy, ¿quién recibe los pedidos y los reparte entre tus repartidores?
            </legend>
            <div class="mt-2 space-y-2">
              <button
                v-for="o in QUIEN_DESPACHA"
                :key="o.clave"
                type="button"
                :class="[
                  opcion,
                  form.quien_despacha === o.clave
                    ? 'border-panda-600 bg-panda-50 text-panda-800'
                    : 'border-gray-200',
                ]"
                :aria-pressed="form.quien_despacha === o.clave"
                @click="form.quien_despacha = o.clave"
              >
                <Icon
                  :icon="
                    form.quien_despacha === o.clave ? 'tabler:circle-check-filled' : 'tabler:circle'
                  "
                  class="size-5 shrink-0 text-panda-600"
                />
                {{ o.texto }}
              </button>
            </div>
            <span v-if="errores.quien_despacha" class="mt-1 block text-xs text-red-600">{{
              errores.quien_despacha
            }}</span>
          </fieldset>

          <div class="flex gap-3">
            <button
              type="button"
              class="rounded-2xl border border-gray-200 px-5 py-4 font-semibold text-tinta/70"
              @click="atras"
            >
              Atrás
            </button>
            <button
              type="submit"
              class="flex-1 rounded-2xl bg-panda-700 py-4 font-bold text-white transition hover:bg-panda-800"
            >
              Siguiente
            </button>
          </div>
        </form>

        <!-- Paso 3: tu acceso -->
        <form v-else-if="paso === 3" class="space-y-5" novalidate @submit.prevent="pedirCodigo">
          <h2 class="font-heading text-xl font-extrabold">Tu acceso</h2>
          <p class="text-sm text-tinta/60">
            Entrarás a tu Panel con <strong>{{ form.email }}</strong> y esta contraseña.
          </p>
          <label class="block">
            <span class="mb-1.5 block text-sm font-semibold">Contraseña</span>
            <div class="relative">
              <input
                v-model="form.password"
                :type="verPassword ? 'text' : 'password'"
                autocomplete="new-password"
                :class="[campo, 'pr-12']"
                placeholder="Al menos 8 caracteres"
              />
              <button
                type="button"
                class="absolute inset-y-0 right-0 px-4 text-tinta/50"
                :aria-label="verPassword ? 'Ocultar contraseña' : 'Ver contraseña'"
                @click="verPassword = !verPassword"
              >
                <Icon :icon="verPassword ? 'tabler:eye-off' : 'tabler:eye'" class="size-5" />
              </button>
            </div>
            <span v-if="errores.password" class="mt-1 block text-xs text-red-600">{{
              errores.password
            }}</span>
          </label>
          <label class="flex items-start gap-3 text-sm">
            <input v-model="form.acepta" type="checkbox" class="mt-0.5 size-5 accent-panda-700" />
            <span>
              Acepto el
              <a
                href="/privacidad/"
                target="_blank"
                rel="noopener"
                class="font-semibold text-panda-700 underline"
                >aviso de privacidad</a
              >
              y los
              <a
                href="/terminos/"
                target="_blank"
                rel="noopener"
                class="font-semibold text-panda-700 underline"
                >términos de la prueba</a
              >.
            </span>
          </label>
          <span v-if="errores.acepta" class="-mt-3 block text-xs text-red-600">{{
            errores.acepta
          }}</span>

          <div ref="turnstileCaja" />
          <span v-if="errores.turnstile" class="block text-xs text-red-600">{{
            errores.turnstile
          }}</span>

          <div class="flex gap-3">
            <button
              type="button"
              class="rounded-2xl border border-gray-200 px-5 py-4 font-semibold text-tinta/70"
              @click="atras"
            >
              Atrás
            </button>
            <button
              type="submit"
              :disabled="enviando"
              class="flex flex-1 items-center justify-center gap-2 rounded-2xl bg-whatsapp py-4 font-bold text-white transition disabled:opacity-60"
            >
              <Icon
                :icon="enviando ? 'tabler:loader-2' : 'tabler:brand-whatsapp'"
                class="size-5"
                :class="{ 'animate-spin': enviando }"
              />
              Recibir código por WhatsApp
            </button>
          </div>
        </form>

        <!-- Paso 4: confirmar el celular -->
        <form v-else-if="paso === 4" class="space-y-5" novalidate @submit.prevent="confirmar">
          <h2 class="font-heading text-xl font-extrabold">Revisa tu WhatsApp</h2>
          <p class="text-sm text-tinta/60">
            Te mandamos un código de 6 dígitos al <strong>{{ telefonoVisible }}</strong
            >.
          </p>
          <input
            v-model="codigo"
            inputmode="numeric"
            autocomplete="one-time-code"
            maxlength="6"
            aria-label="Código de 6 dígitos"
            class="w-full rounded-2xl border border-gray-200 py-4 text-center font-heading text-3xl font-extrabold tracking-[0.5em] focus:border-panda-500 focus:ring-4 focus:ring-panda-100 focus:outline-none"
            placeholder="······"
            @input="codigo = soloDigitos(codigo).slice(0, 6)"
          />
          <span v-if="errores.codigo" class="-mt-3 block text-xs text-red-600">{{
            errores.codigo
          }}</span>
          <button
            type="submit"
            :disabled="enviando"
            class="w-full rounded-2xl bg-panda-700 py-4 font-bold text-white transition hover:bg-panda-800 disabled:opacity-60"
          >
            Confirmar
          </button>
          <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
            <button
              type="button"
              class="font-semibold text-panda-700 disabled:text-tinta/40"
              :disabled="reenviarEn > 0 || enviando"
              @click="reenviar"
            >
              {{ reenviarEn > 0 ? `Reenviar código en ${reenviarEn} s` : 'Reenviar código' }}
            </button>
            <button type="button" class="text-tinta/60 underline" @click="paso = 1">
              ¿No es tu número? Corrígelo
            </button>
          </div>
        </form>

        <!-- T-03: preparando tu panel -->
        <div v-else class="space-y-6" role="status" aria-live="polite">
          <h2 class="font-heading text-xl font-extrabold">Preparando tu Panel</h2>
          <ul class="space-y-3">
            <li v-for="(texto, i) in PASOS_ESPERA" :key="texto" class="flex items-center gap-3">
              <Icon
                v-if="i < pasoEspera || (creada && i === pasoEspera)"
                icon="tabler:circle-check-filled"
                class="size-6 text-emerald-500"
              />
              <Icon
                v-else-if="i === pasoEspera && !errorCreacion"
                icon="tabler:loader-2"
                class="size-6 animate-spin text-panda-600"
              />
              <Icon v-else icon="tabler:circle" class="size-6 text-gray-300" />
              <span :class="i <= pasoEspera ? 'font-semibold' : 'text-tinta/40'">{{ texto }}</span>
            </li>
          </ul>

          <div v-if="espera" class="rounded-2xl bg-panda-50 p-5 text-center">
            <p class="text-sm text-tinta/60">El código de tu flotilla es</p>
            <p class="mt-1 font-heading text-4xl font-extrabold tracking-widest text-panda-700">
              {{ espera.codigo_flotilla }}
            </p>
            <p class="mt-2 text-sm text-tinta/60">
              Tus repartidores lo usan para unirse a {{ espera.nombre_comercial }} desde la app.
            </p>
            <a
              :href="enlaceCompartir"
              target="_blank"
              rel="noopener"
              class="mt-4 inline-flex w-full items-center justify-center gap-2 rounded-2xl bg-whatsapp py-3.5 font-bold text-white"
            >
              <Icon icon="tabler:brand-whatsapp" class="size-5" /> Compartir por WhatsApp
            </a>
          </div>

          <div v-if="errorCreacion" class="space-y-3">
            <p class="text-sm text-red-600">{{ errorCreacion }}</p>
            <button
              type="button"
              class="w-full rounded-2xl bg-panda-700 py-4 font-bold text-white"
              @click="crear"
            >
              Intentar de nuevo
            </button>
          </div>
        </div>

        <p v-if="errorGeneral" class="mt-4 text-sm text-red-600" role="alert">{{ errorGeneral }}</p>
      </div>

      <!-- RN-26: soporte en todos los pasos -->
      <p v-if="soporte" class="mt-6 text-center text-sm text-tinta/60">
        ¿Tienes dudas?
        <a
          :href="soporte"
          target="_blank"
          rel="noopener"
          class="font-semibold text-panda-700 underline"
          >Escríbenos por WhatsApp</a
        >
      </p>
    </main>
  </div>
</template>
