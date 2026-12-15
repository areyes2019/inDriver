/**
 * Partes de la dirección de la página y enlaces de contacto (spec tenant/043, §6 y RN-07).
 */

export interface DireccionEnvio {
  slug: string
  clave: string
  /** `/envio/{slug}/{clave}/avisar`: "Avísale a quien recibe" (§7). */
  avisar: boolean
}

/** `/envio/{slug}/{clave}` o `/envio/{slug}/{clave}/avisar`; cualquier otra cosa es nula. */
export function leerDireccion(ruta: string): DireccionEnvio | null {
  const partes = /^\/envio\/([a-z0-9-]+)\/([A-Za-z0-9]{24})(\/avisar)?\/?$/.exec(ruta)
  if (!partes) return null
  return { slug: partes[1] as string, clave: partes[2] as string, avisar: Boolean(partes[3]) }
}

/**
 * Chat de WhatsApp con el repartidor y el texto ya escrito. Lleva la lada 52 cuando son 10 dígitos,
 * con la misma regla de la app del repartidor (spec tenant/041, D-54).
 */
export function enlaceWhatsapp(telefono: string, folio: string): string | null {
  let digitos = telefono.replace(/\D/g, '')
  if (digitos.length === 10) digitos = `52${digitos}`
  if (digitos.length < 12) return null
  const texto = `Hola, soy el cliente del envío #${folio}`
  return `https://wa.me/${digitos}?text=${encodeURIComponent(texto)}`
}
