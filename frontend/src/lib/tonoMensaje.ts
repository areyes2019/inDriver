import { ref } from 'vue'

/**
 * El tono corto del Panel cuando un repartidor escribe primero (spec tenant/047 v1.12, D-70 y
 * RN-MD-53). Se genera con Web Audio, sin archivo de sonido.
 *
 * Los navegadores no dejan sonar una página hasta que la persona la toca. Si el tono no puede sonar,
 * `sonidoBloqueado` se prende para enseñar el aviso discreto "Toca para activar el sonido"; el primer
 * toque en la página lo desbloquea y suena el tono que se quedó pendiente.
 */
export const sonidoBloqueado = ref(false)

/** Cuánto se espera a que el navegador deje reanudar el audio antes de darlo por bloqueado. */
const ESPERA_REANUDAR_MS = 300

let contexto: AudioContext | null = null
let esperandoToque = false

function obtenerContexto(): AudioContext | null {
  if (contexto) return contexto
  const Constructor =
    typeof window !== 'undefined'
      ? (window.AudioContext ??
        (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext)
      : undefined
  if (!Constructor) return null
  try {
    contexto = new Constructor()
  } catch {
    return null
  }
  return contexto
}

/** Dos notas cortas y suaves, ~0.3 s en total. */
function sonar(audio: AudioContext) {
  const inicio = audio.currentTime
  ;[880, 1320].forEach((frecuencia, i) => {
    const oscilador = audio.createOscillator()
    const volumen = audio.createGain()
    const desde = inicio + i * 0.15
    oscilador.type = 'sine'
    oscilador.frequency.value = frecuencia
    volumen.gain.setValueAtTime(0.0001, desde)
    volumen.gain.exponentialRampToValueAtTime(0.2, desde + 0.02)
    volumen.gain.exponentialRampToValueAtTime(0.0001, desde + 0.14)
    oscilador.connect(volumen).connect(audio.destination)
    oscilador.start(desde)
    oscilador.stop(desde + 0.15)
  })
}

async function reanudar(audio: AudioContext): Promise<boolean> {
  if (audio.state === 'running') return true
  // Sin un toque previo, Chrome deja la promesa pendiente en lugar de rechazarla.
  await Promise.race([
    audio.resume().catch(() => undefined),
    new Promise((resolver) => setTimeout(resolver, ESPERA_REANUDAR_MS)),
  ])
  return (audio.state as AudioContextState) === 'running'
}

function esperarToque() {
  if (esperandoToque || typeof document === 'undefined') return
  esperandoToque = true
  const alTocar = () => {
    document.removeEventListener('pointerdown', alTocar, true)
    document.removeEventListener('keydown', alTocar, true)
    esperandoToque = false
    void activarSonido(true)
  }
  document.addEventListener('pointerdown', alTocar, true)
  document.addEventListener('keydown', alTocar, true)
}

/** Toca el tono una vez. Si el navegador lo bloquea, prende el aviso y espera el primer toque. */
export async function tocarTono(): Promise<void> {
  const audio = obtenerContexto()
  if (!audio) return
  if (await reanudar(audio)) {
    sonidoBloqueado.value = false
    sonar(audio)
    return
  }
  sonidoBloqueado.value = true
  esperarToque()
}

/** El toque en el aviso (o en cualquier parte de la página) desbloquea el audio. */
export async function activarSonido(conTono = false): Promise<void> {
  if (!sonidoBloqueado.value) return
  const audio = obtenerContexto()
  if (!audio) return
  if (await reanudar(audio)) {
    sonidoBloqueado.value = false
    if (conTono) sonar(audio)
  }
}
