<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { Icon } from '@iconify/vue'

/**
 * Barra superior morada del tenant (spec tenant/047, D-01 a D-09). De izquierda a derecha: logo,
 * "Panel de Despacho", el control de la flotilla y el saldo (slot `flotilla`), el ícono de WhatsApp
 * con su globo y el usuario con su menú. No hay campana (D-07).
 *
 * Su alto sale de `--alto-barra`, que define `TenantLayout`.
 */
export interface UsuarioBarra {
  nombre: string
  correo: string
  iniciales: string
  /** "Administrador", "Despachador" o "Espectador". */
  rol: string
  /** La ciudad de la flotilla; sin ella no hay segundo renglón (D-08). */
  ciudad: string | null
}

const props = withDefaults(
  defineProps<{
    usuario: UsuarioBarra | null
    /** El espectador solo tiene "Salir" en su menú (D-09). */
    espectador?: boolean
    mostrarWhatsapp?: boolean
    /** Conversaciones que esperan a una persona (spec 031, RN-55). */
    esperando?: number
  }>(),
  { espectador: false, mostrarWhatsapp: false, esperando: 0 },
)

const emit = defineEmits<{
  whatsapp: []
  'cambiar-password': []
  'cerrar-sesion': []
}>()

const menuAbierto = ref(false)
const menuRef = ref<HTMLElement>()

function elegir(evento: 'cambiar-password' | 'cerrar-sesion') {
  menuAbierto.value = false
  if (evento === 'cambiar-password') emit('cambiar-password')
  else emit('cerrar-sesion')
}

function onTecla(event: KeyboardEvent) {
  if (event.key === 'Escape' && menuAbierto.value) menuAbierto.value = false
}

function onPuntero(event: PointerEvent) {
  if (menuAbierto.value && !menuRef.value?.contains(event.target as Node)) menuAbierto.value = false
}

onMounted(() => {
  document.addEventListener('keydown', onTecla)
  document.addEventListener('pointerdown', onPuntero)
})

onBeforeUnmount(() => {
  document.removeEventListener('keydown', onTecla)
  document.removeEventListener('pointerdown', onPuntero)
})

function etiquetaWhatsapp(): string {
  return props.esperando ? `WhatsApp (${props.esperando} conversaciones esperando)` : 'WhatsApp'
}
</script>

<template>
  <header
    class="fixed inset-x-0 top-0 z-[45] flex h-(--alto-barra) items-center gap-3 bg-sidebar px-4 text-white shadow-md"
  >
    <div class="flex shrink-0 items-center gap-2">
      <img
        src="/landing/logo-motopanda-96.webp"
        alt=""
        width="36"
        height="36"
        class="h-9 w-9 rounded-full"
      />
      <span class="hidden font-heading text-[15px] font-extrabold leading-[1.05] sm:block">
        <span class="block text-yellow-300">Moto</span>
        <span class="block">Panda</span>
      </span>
    </div>

    <span class="mx-2 hidden h-8 w-px bg-white/25 md:block" aria-hidden="true" />

    <div class="hidden items-center gap-2 md:flex">
      <Icon icon="tabler:device-desktop" width="22" height="22" aria-hidden="true" />
      <span class="font-heading text-base font-semibold">Panel de Despacho</span>
    </div>

    <div class="ml-auto flex items-center gap-2">
      <!-- Control de la flotilla y saldo de viajes (D-03 a D-05). -->
      <slot name="flotilla" />

      <button
        v-if="mostrarWhatsapp"
        type="button"
        class="relative flex h-10 w-10 items-center justify-center rounded-full transition-colors hover:bg-white/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70"
        :aria-label="etiquetaWhatsapp()"
        title="WhatsApp"
        @click="emit('whatsapp')"
      >
        <Icon icon="tabler:brand-whatsapp" width="26" height="26" aria-hidden="true" />
        <span
          v-if="esperando"
          aria-hidden="true"
          class="absolute right-0.5 top-0.5 inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-semibold leading-none text-white"
          >{{ esperando }}</span
        >
      </button>

      <div v-if="usuario" ref="menuRef" class="relative ml-1">
        <button
          type="button"
          class="flex items-center gap-2 rounded-lg px-1.5 py-1 text-left transition-colors hover:bg-white/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70"
          aria-haspopup="menu"
          :aria-expanded="menuAbierto"
          :aria-label="`Cuenta de ${usuario.nombre}`"
          @click="menuAbierto = !menuAbierto"
        >
          <span
            class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-white text-sm font-semibold text-sidebar"
            >{{ usuario.iniciales }}</span
          >
          <span class="hidden leading-tight sm:block">
            <span class="block text-sm font-semibold">{{ usuario.rol }}</span>
            <span v-if="usuario.ciudad" class="block text-xs text-white/75">{{
              usuario.ciudad
            }}</span>
          </span>
          <Icon icon="tabler:chevron-down" width="16" height="16" aria-hidden="true" />
        </button>

        <div
          v-if="menuAbierto"
          role="menu"
          :aria-label="`Cuenta de ${usuario.nombre}`"
          class="absolute right-0 top-full z-[55] mt-2 w-64 rounded-lg border border-default bg-white p-2 text-heading shadow-xl"
        >
          <div class="flex items-center gap-3 border-b border-default px-2 pb-3 pt-1">
            <span
              class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-accent-soft text-sm font-semibold text-accent"
              >{{ usuario.iniciales }}</span
            >
            <span class="min-w-0">
              <span class="block truncate text-sm font-semibold">{{ usuario.nombre }}</span>
              <span class="block truncate text-xs text-body">{{ usuario.correo }}</span>
            </span>
          </div>
          <button
            v-if="!espectador"
            type="button"
            role="menuitem"
            class="mt-1 flex w-full items-center gap-3 rounded-md px-2 py-2 text-sm hover:bg-black/5"
            @click="elegir('cambiar-password')"
          >
            <Icon icon="tabler:key" width="18" height="18" aria-hidden="true" />
            Cambiar contraseña
          </button>
          <button
            type="button"
            role="menuitem"
            class="flex w-full items-center gap-3 rounded-md px-2 py-2 text-sm hover:bg-black/5"
            :class="espectador ? 'mt-1' : ''"
            @click="elegir('cerrar-sesion')"
          >
            <Icon icon="tabler:logout" width="18" height="18" aria-hidden="true" />
            {{ espectador ? 'Salir' : 'Cerrar sesión' }}
          </button>
        </div>
      </div>
    </div>
  </header>
</template>
