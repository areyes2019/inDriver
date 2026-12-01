/**
 * A dónde regresar después de iniciar sesión (spec tenant/038, D7 y §11). Solo se acepta una ruta
 * interna de la misma flotilla: un `redirect` manipulado (`//sitio.com`, `https://…`, otra
 * flotilla) se ignora y el login sigue al destino de siempre.
 */
export function redireccionValida(redirect: unknown, slug: string): string | null {
  if (typeof redirect !== 'string') return null
  if (redirect.startsWith('//') || redirect.includes('\\')) return null
  if (!redirect.startsWith(`/${slug}/`)) return null
  return redirect
}
