/**
 * Catálogo de tutoriales del Panel (spec tenant/038, §6). Es el mismo para todas las flotillas y
 * todos los roles; cambiar un video es editar este archivo y desplegar (D1).
 */
export interface Tutorial {
  /** Dos dígitos, del '01' al '10'. Es lo que va en la dirección `/tutoriales/{numero}`. */
  numero: string
  titulo: string
  descripcion: string
  youtubeId: string
  /** Texto `m:ss` para la etiqueta de la miniatura. */
  duracion: string
}

export const TUTORIALES: readonly Tutorial[] = [
  {
    numero: '01',
    titulo: 'Primer ingreso al Panel',
    descripcion: 'Entra por primera vez, conoce el menú y cambia tu contraseña.',
    youtubeId: 'RVY3HKVL07g',
    duracion: '2:31',
  },
  {
    numero: '02',
    titulo: 'Configuración de la flotilla',
    descripcion:
      'Deja listas tus tarifas, la forma de cobrar a tus repartidores y tu zona de servicio.',
    youtubeId: 'uwuhYzMp3o4',
    duracion: '2:34',
  },
  {
    numero: '03',
    titulo: 'Registro de conductores',
    descripcion: 'Da de alta repartidores, compárteles tu código y autoriza sus solicitudes.',
    youtubeId: 'Wl5iwmyIy6k',
    duracion: '2:39',
  },
  {
    numero: '04',
    titulo: 'Creación de una entrega',
    descripcion: 'Captura un envío y sigue lo que pasa hasta que un repartidor lo acepta.',
    youtubeId: 'ZwIsATf8q-c',
    duracion: '2:10',
  },
  {
    numero: '05',
    titulo: 'Seguimiento de repartidores en tiempo real',
    descripcion: 'Lee el mapa, la lista de tu flotilla y el detalle de cada envío en camino.',
    youtubeId: 'TM1rUah5utc',
    duracion: '2:08',
  },
  {
    numero: '06',
    titulo: 'Administración de despachadores',
    descripcion: 'Decide si trabajas con despachadores, dalos de alta y repárteles conductores.',
    youtubeId: 'U59zqLF0TWY',
    duracion: '2:07',
  },
  {
    numero: '07',
    titulo: 'Pedidos por WhatsApp con IA',
    descripcion: 'Cómo piden tus clientes por WhatsApp, qué hace el bot y cuándo contestar tú.',
    youtubeId: 'aBz9l1oUG9M',
    duracion: '2:24',
  },
  {
    numero: '08',
    titulo: 'Modo automático',
    descripcion: 'Cuándo prenderlo, qué hace solo y dónde revisar lo que pasó.',
    youtubeId: 'L363Cs4Ofrw',
    duracion: '1:53',
  },
  {
    numero: '09',
    titulo: 'Compra y administración de viajes',
    descripcion: 'Tu saldo de viajes, la venta a repartidores y el pago de comisiones.',
    youtubeId: 'sAy5dPQuBoA',
    duracion: '1:59',
  },
  {
    numero: '10',
    titulo: 'Aplicación para repartidores',
    descripcion: 'Entrar o registrarse, conectarse, aceptar un viaje y llevarlo hasta el final.',
    youtubeId: 'NGZD-NurdoY',
    duracion: '2:19',
  },
]

export function buscarTutorial(numero: string): Tutorial | undefined {
  return TUTORIALES.find((t) => t.numero === numero)
}

/**
 * Lo que venga en la dirección, llevado a un número del catálogo (RN-02, RN-03): `'4'` → `'04'`,
 * `'04'` → `'04'`. Devuelve `null` si no corresponde a ningún video (`'99'`, `'abc'`, `'4.0'`).
 */
export function normalizarNumeroTutorial(valor: unknown): string | null {
  if (typeof valor !== 'string' || !/^\d{1,2}$/.test(valor)) return null
  const numero = valor.padStart(2, '0')
  return buscarTutorial(numero) ? numero : null
}

/** Reproductor en modo de privacidad mejorada de YouTube (D2, RN-05). */
export function urlReproductor(t: Tutorial): string {
  return `https://www.youtube-nocookie.com/embed/${t.youtubeId}?autoplay=1&rel=0`
}

export function urlMiniatura(t: Tutorial): string {
  return `https://i.ytimg.com/vi/${t.youtubeId}/hqdefault.jpg`
}

export function urlYoutube(t: Tutorial): string {
  return `https://youtu.be/${t.youtubeId}`
}
