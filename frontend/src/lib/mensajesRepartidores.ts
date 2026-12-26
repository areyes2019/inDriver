/**
 * La lista del botón 💬 de la barra (spec tenant/047 v1.11, RN-MD-40 a RN-MD-47): un renglón por
 * repartidor con mensajes de hoy en su chat (el único desde la v1.12), el más reciente arriba.
 *
 * Funciones puras para que el store solo tenga que guardar lo que devuelven.
 */

/** El último mensaje de un renglón. */
export interface UltimoMensajeRepartidor {
  id_mensaje: number
  texto: string
  origen: 'DESPACHADOR' | 'REPARTIDOR'
  created_at: string | null
  /** spec 047 v1.12, RN-MD-50: "ENV-000123" junto a la hora si llevaba ese viaje. */
  numero_pedido?: string | null
}

/** Un renglón, tal como lo da `GET /conductores/conversaciones`. */
export interface ConversacionRepartidor {
  id_conductor: number
  nombre: string
  color: string
  conectado: boolean
  /** Respuestas del repartidor de hoy que nadie del Panel ha abierto. */
  sin_leer: number
  ultimo: UltimoMensajeRepartidor
}

/** Lo que trae el aviso `conductor.mensaje` del canal del Panel. */
export interface MensajeEntrante extends UltimoMensajeRepartidor {
  id_conductor: number
  /** spec 047 v1.12, RN-MD-52: el repartidor escribió primero. */
  escribe_primero?: boolean
}

/**
 * spec 047 v1.12, RN-MD-53 y D-70: suena cuando el repartidor escribe primero, una vez por mensaje,
 * en las pestañas del dueño y los despachadores; nunca para el espectador ni por sus respuestas.
 */
export function debeSonar(
  mensaje: MensajeEntrante,
  esEspectador: boolean,
  yaSonaron: ReadonlySet<number>,
): boolean {
  return (
    !esEspectador &&
    mensaje.origen === 'REPARTIDOR' &&
    mensaje.escribe_primero === true &&
    !yaSonaron.has(mensaje.id_mensaje)
  )
}

/**
 * Un mensaje nuevo sube el renglón de su repartidor al principio y, si es del repartidor, le suma una
 * respuesta sin abrir. Devuelve `null` si el repartidor no está en la lista: el nombre y el color no
 * vienen en el aviso, así que hay que volver a pedirla. Un aviso repetido (o más viejo que el último)
 * deja la lista igual.
 */
export function aplicarMensaje(
  lista: ConversacionRepartidor[],
  mensaje: MensajeEntrante,
): ConversacionRepartidor[] | null {
  const actual = lista.find((c) => c.id_conductor === mensaje.id_conductor)
  if (!actual) return null
  if (mensaje.id_mensaje <= actual.ultimo.id_mensaje) return lista

  const nuevo: ConversacionRepartidor = {
    ...actual,
    sin_leer: actual.sin_leer + (mensaje.origen === 'REPARTIDOR' ? 1 : 0),
    ultimo: {
      id_mensaje: mensaje.id_mensaje,
      texto: mensaje.texto,
      origen: mensaje.origen,
      created_at: mensaje.created_at,
      numero_pedido: mensaje.numero_pedido ?? null,
    },
  }

  return [nuevo, ...lista.filter((c) => c.id_conductor !== mensaje.id_conductor)]
}

/** RN-MD-25: alguien abrió la conversación; sus respuestas quedan leídas. */
export function marcarLeidas(
  lista: ConversacionRepartidor[],
  idConductor: number,
): ConversacionRepartidor[] {
  return lista.some((c) => c.id_conductor === idConductor && c.sin_leer > 0)
    ? lista.map((c) => (c.id_conductor === idConductor ? { ...c, sin_leer: 0 } : c))
    : lista
}

/** El número del botón y de la pestaña. */
export function totalSinLeer(lista: ConversacionRepartidor[]): number {
  return lista.reduce((suma, c) => suma + c.sin_leer, 0)
}

const PREFIJO_CONTADOR = /^\(\d+\) /

/** RN-MD-45: "(3) Vlyyt" con respuestas sin abrir; el título tal cual sin ellas. */
export function tituloConContador(titulo: string, sinLeer: number): string {
  const base = titulo.replace(PREFIJO_CONTADOR, '')
  return sinLeer > 0 ? `(${sinLeer}) ${base}` : base
}
