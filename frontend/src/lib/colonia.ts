/**
 * La colonia de una dirección escrita en texto (spec tenant/047, D-26). Las direcciones del Panel y
 * de WhatsApp vienen del autocompletado de Google con la forma
 * "Calle 122, Colonia, 38024 Ciudad, Gto., México", y no se guarda la colonia aparte.
 *
 * Regla: si algún tramo empieza con "Col." o "Colonia", es ese. Si no, el segundo tramo, siempre que
 * haya al menos tres y no sea un código postal ni un número. Si no se encuentra, `null`: quien la
 * muestra cae a la dirección recortada.
 */
const PREFIJO_COLONIA = /^(col\.?|colonia)\s+/i

export function coloniaDe(direccion: string | null | undefined): string | null {
  if (!direccion) return null

  const tramos = direccion
    .split(',')
    .map((tramo) => tramo.trim())
    .filter((tramo) => tramo !== '')

  const conPrefijo = tramos.find((tramo) => PREFIJO_COLONIA.test(tramo))
  if (conPrefijo) {
    const colonia = conPrefijo.replace(PREFIJO_COLONIA, '').trim()
    return colonia === '' ? null : colonia
  }

  if (tramos.length < 3) return null

  const candidato = tramos[1] ?? ''
  if (/^\d/.test(candidato) || !/\p{L}/u.test(candidato)) return null

  return candidato
}

/** Lo que se pinta: la colonia o, si no se encontró, el primer tramo de la dirección. */
export function coloniaOTramo(direccion: string | null | undefined): string {
  return coloniaDe(direccion) ?? (direccion ?? '').split(',')[0]?.trim() ?? ''
}
