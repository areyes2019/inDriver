import { computed, onScopeDispose, ref } from 'vue'
import {
  horasVigentes,
  leerHorasProgramables,
  type DiaProgramable,
  type HorasProgramables,
  type HorasProgramablesApi,
} from '@/lib/horasProgramables'

/** Cada cuánto se quitan de la lista las horas que ya no cumplen la anticipación. */
const RELOJ_MS = 30_000

/** Cada cuánto se vuelven a pedir al servidor (cambio de día, horario o "abierto ahora"). */
const RECARGA_MS = 5 * 60_000

/**
 * La lista de horas para programar (spec tenant/006 versión 2026-12-20, RN-NE-10; spec 035 v1.9):
 * se pide al servidor al empezar y cada 5 minutos, y cada 30 segundos se quitan las horas que ya
 * pasaron. La usan la ventana "Nuevo envío" del Panel y el asistente de la app de clientes.
 */
export function useHorasProgramables(pedir: () => Promise<HorasProgramablesApi>) {
  const datos = ref<HorasProgramables | null>(null)
  const ahoraLocalMs = ref(Date.now())
  const cargando = ref(false)
  const fallo = ref(false)
  let reloj: ReturnType<typeof setInterval> | undefined
  let recarga: ReturnType<typeof setInterval> | undefined

  async function cargar(): Promise<void> {
    cargando.value = true
    try {
      const respuesta = await pedir()
      const recibidoEn = Date.now()
      datos.value = leerHorasProgramables(respuesta, recibidoEn)
      ahoraLocalMs.value = recibidoEn
      fallo.value = false
    } catch {
      fallo.value = true
    } finally {
      cargando.value = false
    }
  }

  function iniciar(): void {
    detener()
    void cargar()
    reloj = setInterval(() => (ahoraLocalMs.value = Date.now()), RELOJ_MS)
    recarga = setInterval(() => void cargar(), RECARGA_MS)
  }

  function detener(): void {
    clearInterval(reloj)
    clearInterval(recarga)
    reloj = undefined
    recarga = undefined
  }

  onScopeDispose(detener)

  /** La hora del servidor, en milisegundos. */
  const ahoraMs = computed(() => ahoraLocalMs.value + (datos.value?.desfaseMs ?? 0))

  const dias = computed<DiaProgramable[]>(() => {
    const d = datos.value
    if (!d) return []
    return d.dias.map((dia) => ({
      ...dia,
      horas: horasVigentes(dia.horas, ahoraMs.value, d.anticipacionMin),
    }))
  })

  function dia(clave: DiaProgramable['clave']): DiaProgramable | undefined {
    return dias.value.find((d) => d.clave === clave)
  }

  return { datos, dias, dia, ahoraMs, cargando, fallo, cargar, iniciar, detener }
}
