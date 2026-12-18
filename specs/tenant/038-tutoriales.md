# SPEC-038 — Sección de Tutoriales en el Panel

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-038 |
| Módulo | Panel de la flotilla (tenant) — menú lateral, sección nueva "Tutoriales", botones de ayuda en pantallas existentes, login |
| Versión | 1.0 |
| Estado | Aprobada el 2026-11-30 (14 asunciones y 4 adiciones técnicas aprobadas sin cambios). Implementada en local el 2026-11-30, sin desplegar |
| Depende de | SPEC tenant/032 (Menú lateral), tenant/001 (Login y rutas `/{slug}`), tenant/007 (Rol operativo), tenant/011 (Despachadores), tenant/034 (Modo automático), tenant/037 (Solicitudes de registro), 013 (Aviso de privacidad) |
| Reemplaza | — |

---

## 1. Historia de usuario

Como usuario del Panel de una flotilla (dueño o despachador) quiero una sección de tutoriales en
video, ordenada y fácil de recorrer, para aprender a usar el sistema sin pedir ayuda. Y si me atoro en
una pantalla, quiero abrir ahí mismo el video que la explica.

## 2. Objetivo

Hay 10 tutoriales publicados en YouTube que cubren el Panel de principio a fin y la app de
repartidores. Con esta spec se ven desde el Panel: una sección "Tutoriales" con una cuadrícula de
tarjetas y un reproductor en ventana emergente. Cada video tiene su propio enlace para mandarlo por
WhatsApp, y las pantallas principales tienen un botón que abre su tutorial.

Todo es del lado del frontend. No se agregan tablas, endpoints ni configuración.

## 3. Alcance

**Incluye:**

- Una ruta nueva, `/:slug/panel/tutoriales`, y su variante con video, `/:slug/panel/tutoriales/:numero`.
- Un destino "Tutoriales" en el menú lateral, visible para todos los roles del Panel.
- La cuadrícula de 10 tarjetas y el reproductor en ventana emergente con Anterior y Siguiente.
- El catálogo de videos como un archivo de datos en el frontend.
- Un botón "¿Necesitas ayuda?" en 8 pantallas, que abre su tutorial en la misma ventana emergente.
- Que el login regrese al usuario a la dirección que intentó abrir antes de iniciar sesión.

**No incluye:**

- Guardar qué videos vio cada usuario, marcas de "visto" o porcentajes de avance (asunción 8).
- Buscador, filtros, categorías o etiquetas (asunciones 5 y 9).
- Administrar los videos desde el Admin central o desde el Panel (asunción 10).
- Tutoriales distintos por flotilla (asunción 11).
- Mostrar los tutoriales dentro de la app de repartidores, la app de clientes o la página pública.
- Subtítulos, traducciones o textos en otro idioma (asunción 14).
- Cambiar el Aviso de Privacidad.
- Cambios en el backend: el login ya devuelve lo necesario.

## 4. Decisiones

| # | Decisión | Por qué |
|---|---|---|
| D1 | El catálogo vive en un archivo, `src/data/tutoriales.ts`, con un arreglo ordenado del 01 al 10. Cada video tiene: `numero` (`'01'`…`'10'`), `titulo`, `descripcion`, `youtubeId`, `duracion` (texto `m:ss`) y `pantallas` (en qué botones de ayuda aparece, D8). | Son 10 videos que cambian poco. Un archivo es lo más simple de mantener; cambiar un video es editarlo y desplegar (asunción 10). |
| D2 | El reproductor usa el dominio `https://www.youtube-nocookie.com/embed/{youtubeId}` (adición 1). | En ese modo YouTube no deja cookies hasta que el usuario reproduce. El video se ve igual. |
| D3 | La miniatura de cada tarjeta es la imagen pública de YouTube: `https://i.ytimg.com/vi/{youtubeId}/hqdefault.jpg`, con `loading="lazy"`. | Ya existe y no hay que subir imágenes. Pedir una imagen no deja cookies. |
| D4 | El reproductor (`iframe`) solo existe mientras la ventana emergente está abierta. Al cerrarla se destruye, así el video deja de sonar. | Evita audio "fantasma" y que se carguen 10 reproductores a la vez. |
| D5 | La ruta de Tutoriales se carga de forma diferida (`component: () => import(...)`), como todas las rutas del router (adición 2). La ventana emergente del reproductor también se importa de forma diferida (`defineAsyncComponent`), porque los botones de ayuda la usan en otras pantallas. | Quien no abre un tutorial no descarga ese código. |
| D6 | El video abierto forma parte de la dirección: `/:slug/panel/tutoriales/04` (adición 3). Abrir una tarjeta, Anterior y Siguiente cambian la dirección con `router.replace`. Cerrar la ventana regresa a `/:slug/panel/tutoriales`. | El link copiado de la barra siempre apunta al video que se ve. Con `replace`, el botón "Atrás" del navegador sale de Tutoriales en vez de recorrer video por video. |
| D7 | El login regresa a la dirección pedida. El guard de `requiresTenantAuth` manda al login con `query: { redirect: to.fullPath }`. Después de iniciar sesión, `LoginView` usa `redirect` si es una ruta interna de la misma flotilla (empieza con `/{slug}/`). Si no lo es, sigue al destino de hoy. | Hoy el login siempre lleva al destino por rol (Panel o Clientes) y el enlace directo se perdería. Validar el prefijo evita que un link manipulado mande al usuario a otro sitio o a otra flotilla. Esto beneficia a todas las rutas del Panel, no solo a Tutoriales. |
| D8 | Los botones de ayuda (adición 4) son un componente, `UiAyudaTutorial`, que recibe el número del video. Abre la misma ventana emergente sobre la pantalla actual, **sin** cambiar de ruta y **sin** Anterior ni Siguiente. | El usuario está trabajando: el video se abre, lo ve y vuelve a donde estaba sin perder lo que llevaba capturado. Recorrer los demás videos es trabajo de la sección. |
| D9 | "Tutoriales" va al final de la lista de destinos del menú lateral, con el icono `tabler:school`. Configuración y Cambiar contraseña siguen en el menú del usuario, como hoy. | Es la posición "cerca del final" de la asunción 1, sin mover nada que ya existe. |

## 5. Actores y permisos

| Actor | Qué hace |
|---|---|
| AdminCliente | Ve la sección, reproduce los 10 videos y ve los botones de ayuda de las pantallas a las que ya tiene acceso. |
| Despachador (operativo o no) | Igual que el AdminCliente: ve la sección completa con los 10 videos, incluso los temas que son del dueño (asunción 2). Solo ve los botones de ayuda de las pantallas a las que tiene acceso. |
| Espectador (Admin central dentro de un Panel) | Ve la sección igual que el rol con el que entra. |

La ruta de Tutoriales no agrega reglas al guard: basta con `requiresTenantAuth`.

## 6. Catálogo de videos

Las duraciones salen de los archivos finales en la carpeta *Panda Tutorial*. **Hay que revisarlas en
YouTube al implementar**, por si la versión subida es distinta.

| # | Título | Descripción (tarjeta) | YouTube ID | Duración |
|---|---|---|---|---|
| 01 | Primer ingreso al Panel | Entra por primera vez, conoce el menú y cambia tu contraseña. | `RVY3HKVL07g` | 2:31 |
| 02 | Configuración de la flotilla | Deja listas tus tarifas, la forma de cobrar a tus repartidores y tu zona de servicio. | `uwuhYzMp3o4` | 2:34 |
| 03 | Registro de conductores | Da de alta repartidores, compárteles tu código y autoriza sus solicitudes. | `Wl5iwmyIy6k` | 2:39 |
| 04 | Creación de una entrega | Captura un envío y sigue lo que pasa hasta que un repartidor lo acepta. | `ZwIsATf8q-c` | 2:10 |
| 05 | Seguimiento de repartidores en tiempo real | Lee el mapa, la lista de tu flotilla y el detalle de cada envío en camino. | `TM1rUah5utc` | 2:08 |
| 06 | Administración de despachadores | Decide si trabajas con despachadores, dalos de alta y repárteles conductores. | `U59zqLF0TWY` | 2:07 |
| 07 | Pedidos por WhatsApp con IA | Cómo piden tus clientes por WhatsApp, qué hace el bot y cuándo contestar tú. | `aBz9l1oUG9M` | 2:24 |
| 08 | Modo automático | Cuándo prenderlo, qué hace solo y dónde revisar lo que pasó. | `L363Cs4Ofrw` | 1:53 |
| 09 | Compra y administración de viajes | Tu saldo de viajes, la venta a repartidores y el pago de comisiones. | `sAy5dPQuBoA` | 1:59 |
| 10 | Aplicación para repartidores | Entrar o registrarse, conectarse, aceptar un viaje y llevarlo hasta el final. | `NGZD-NurdoY` | 2:19 |

## 7. Pantalla "Tutoriales"

**Ruta:** una sola, `/:slug/panel/tutoriales/:numero?` (nombre `tenant-tutoriales`), con el número
opcional. Así el menú la marca activa también con un video abierto. Pinta la vista
`views/tenant/tutoriales/TutorialesView.vue`, dentro de `TenantLayout`.

**Encabezado:** título "Tutoriales" y una línea: "Aprende a usar tu Panel paso a paso. Cada video dura
menos de 3 minutos."

**Cuadrícula** (asunciones 3 a 5):

- 1 columna en celular, 2 en tableta (`md`) y 3 en computadora (`lg`).
- Orden fijo del 01 al 10, sin grupos.
- Cada tarjeta es un solo botón (todo es clicable) con:
  - la miniatura en proporción 16:9, con un ícono de reproducir al centro y la duración en una
    etiqueta en la esquina inferior derecha (asunción 13);
  - el número (`01`) en pequeño, arriba del título;
  - el título en negritas;
  - la descripción, recortada a 2 líneas.
- Al pasar el mouse o el foco del teclado, la tarjeta se eleva un poco y el ícono de reproducir se
  resalta.
- Si la miniatura no carga, se muestra un fondo con el color de la marca y el número grande. La
  tarjeta sigue funcionando.
- Usa los componentes y colores existentes (`UiCard`, tokens de la guía de diseño). No se agregan
  colores nuevos.

## 8. Ventana emergente del reproductor

Componente `components/tutoriales/ReproductorTutorial.vue`, usado por la sección y por los botones de
ayuda.

- Fondo oscuro semitransparente que cubre la pantalla, y al centro el video en 16:9 con el ancho
  máximo que quepa (hasta ~960 px). En celular ocupa todo el ancho.
- Arriba del video: número y título. A la derecha, el botón de cerrar (×).
- Debajo del video (solo en la sección, D8): "← Anterior" y "Siguiente →", cada uno con el título del
  video al que lleva. En el 01 no se muestra Anterior y en el 10 no se muestra Siguiente; no da la
  vuelta.
- El video **arranca solo** al abrir la ventana (`autoplay=1`), porque el usuario ya dio clic para
  verlo. Parámetros del `iframe`: `autoplay=1&rel=0`, con
  `allow="autoplay; encrypted-media; picture-in-picture; fullscreen"` y `allowfullscreen`.
- Se cierra con ×, con la tecla Esc y con un clic en el fondo oscuro.
- Teclado: el foco entra a la ventana al abrirla, no sale de ella mientras está abierta y vuelve a la
  tarjeta o al botón que la abrió al cerrarla. Las flechas ← y → funcionan como Anterior y Siguiente
  cuando el foco no está dentro del video.
- Mientras está abierta, la página de fondo no se desplaza.

## 9. Botones "¿Necesitas ayuda?"

Componente `components/ui/UiAyudaTutorial.vue`: un botón redondo pequeño con el ícono
`tabler:player-play` y un globo "Ver tutorial: {título}" al pasar el mouse o el foco. Va junto al
título de la pantalla o del panel. Abre el reproductor sin Anterior ni Siguiente (D8).

| Pantalla | Dónde va el botón | Video |
|---|---|---|
| Configuración (`ConfiguracionView`) | Junto al título "Configuración" | 02 |
| Conductores (`ListaConductoresView`) | Junto al título "Conductores" | 03 |
| Solicitudes de registro (`SolicitudesRegistroView`) | Junto al título | 03 |
| Nueva Entrega (`NuevaEntregaPanel`) | En el encabezado del panel | 04 |
| Seguimiento: Flotilla (`ConductoresActivos`) | En el encabezado del panel de la Flotilla | 05 |
| Despachadores (`ListaDespachadoresView`) | Junto al título "Despachadores" | 06 |
| Conversaciones (`ConversacionesView`) y chat del Panel (`ChatWhatsappPanel`) | Junto al título | 07 |
| Modo automático (`ModoAutomaticoControl`) | Junto al título de la ventana de Modo automático (la que abre el control del menú lateral) | 08 |
| Compra de viajes: Saldo (`SaldoViajesTenant`) y Comisiones (`ComisionesView`) | Junto al título del saldo y de Comisiones | 09 |

Notas:

- Solicitudes de registro no estaba en la lista original de 8 pantallas, pero el video 03 explica
  cómo autorizar solicitudes y la pantalla existe desde SPEC-037. Se agrega ahí también.
- El botón hereda la visibilidad de su pantalla: si un rol no ve la pantalla, tampoco ve el botón. No
  hay reglas nuevas.
- Los videos 01 y 10 no tienen botón: el 01 explica el Panel en general y el 10 es la app de
  repartidores. Se ven desde la sección.
- El botón de Modo automático va dentro de su ventana y no en el menú lateral: así funciona igual
  con el riel cerrado o abierto, y aparece justo cuando el usuario está revisando el modo.
- Abrir el video no cierra ni reinicia el panel o formulario de fondo (por ejemplo, una Nueva Entrega
  a medio capturar).

## 10. Menú lateral

`TenantLayout` agrega al final de `items`, para **todos** los roles y en las dos ramas (despachador y
dueño):

```ts
{ label: 'Tutoriales', to: `/${slug.value}/panel/tutoriales`, icon: 'tabler:school' }
```

No lleva contador. Se marca activo también en `/tutoriales/:numero`, porque la coincidencia no es
exacta.

> **Nota 2026-12-17 (spec 047):** con el rediseño "Panel de Despacho" el riel queda de solo íconos y
> Tutoriales sigue siendo el último destino, justo antes de Configuración, que va fija abajo. El
> botón de ayuda "08" del modo automático se conserva: se muda junto con el control a la barra
> superior (spec 034 v1.2). Nada más cambia en esta spec.

## 11. Login con regreso (D7)

1. En `router.beforeEach`, cuando una ruta con `requiresTenantAuth` no tiene sesión, el login se
   abre con `query: { redirect: to.fullPath }`.
2. `views/tenant/LoginView.vue`, después de un login correcto:
   - Lee `route.query.redirect`.
   - Lo usa solo si es texto, empieza con `/{slug}/` del login actual y no empieza con `//`.
   - Si es válido: `router.replace(redirect)`. Si no: el destino de hoy (Panel o Clientes según el
     rol).
3. Las reglas de rol del guard se siguen aplicando después del regreso. Por ejemplo, un despachador
   que abre un link a Configuración termina en Clientes, como hoy.
4. "Olvidé mi contraseña" y restablecer contraseña no conservan el `redirect`. Al terminar llevan al
   login sin él.

## 12. Reglas de negocio

| # | Regla |
|---|---|
| RN-01 | La sección muestra siempre los 10 videos, en orden del 01 al 10, para cualquier rol y cualquier flotilla. |
| RN-02 | `/:slug/panel/tutoriales/:numero` con un número que no existe en el catálogo (`/tutoriales/99`, `/tutoriales/abc`) muestra la sección sin abrir ningún video y corrige la dirección a `/tutoriales` con `replace`. No muestra error. |
| RN-03 | El número de la dirección acepta un dígito sin cero (`/tutoriales/4`) y lo normaliza a `04` con `replace`. |
| RN-04 | Solo se carga un `iframe` de YouTube a la vez y solo con la ventana abierta (D4). |
| RN-05 | Todo `iframe` de tutorial usa `youtube-nocookie.com` (D2). Ningún componente usa `youtube.com/embed`. |
| RN-06 | El regreso después del login solo acepta rutas internas de la misma flotilla (D7). |
| RN-07 | No se guarda nada sobre lo que ve el usuario: ni en el servidor ni en `localStorage`. |
| RN-08 | Si YouTube no responde (sin internet, bloqueado en la red de la oficina), la ventana muestra el mensaje de error del propio reproductor y un enlace "Ver en YouTube" (`https://youtu.be/{youtubeId}`) que abre una pestaña nueva. Ese enlace se muestra siempre, en pequeño, debajo del video. |

## 13. Archivos

**Nuevos:**

- `frontend/src/data/tutoriales.ts` — catálogo y tipo `Tutorial` (§6).
- `frontend/src/views/tenant/tutoriales/TutorialesView.vue` — la sección (§7).
- `frontend/src/components/tutoriales/ReproductorTutorial.vue` — la ventana emergente (§8).
- `frontend/src/components/ui/UiAyudaTutorial.vue` — el botón de ayuda (§9).

**Cambian:**

- `frontend/src/router/index.ts` — 2 rutas nuevas y el `redirect` en el guard (§11).
- `frontend/src/views/tenant/LoginView.vue` — usar el `redirect` (§11).
- `frontend/src/layouts/TenantLayout.vue` — destino del menú (§10).
- Las pantallas de §9 — agregar `UiAyudaTutorial`.

## 14. Criterios de aceptación

1. Un AdminCliente y un Despachador ven "Tutoriales" como último destino del menú lateral, y la sección muestra las 10 tarjetas en orden con miniatura, número, título, descripción y duración.
2. La cuadrícula tiene 3 columnas en computadora, 2 en tableta y 1 en celular, sin desplazamiento horizontal.
3. Al dar clic en la tarjeta 04, se abre la ventana, el video arranca y la dirección cambia a `/{slug}/panel/tutoriales/04`.
4. Siguiente lleva al 05 y cambia la dirección. En el 10 no hay Siguiente; en el 01 no hay Anterior.
5. Cerrar con ×, Esc o clic en el fondo detiene el video, regresa la dirección a `/tutoriales` y devuelve el foco a la tarjeta.
6. Después de ver varios videos, "Atrás" del navegador sale de la sección (no recorre video por video).
7. Pegar `/{slug}/panel/tutoriales/07` con sesión abre el 07 directamente.
8. Pegar el mismo link sin sesión muestra el login y, al entrar, abre el 07.
9. Un `redirect` manipulado (`//sitio.com`, `https://…`, `/otra-flotilla/panel`) se ignora y el login lleva al destino de siempre.
10. `/tutoriales/99` muestra la sección sin video y corrige la dirección; `/tutoriales/4` abre el 04.
11. En las herramientas del navegador, ningún `iframe` usa `youtube.com/embed`; todos usan `youtube-nocookie.com`.
12. Al entrar al Panel sin abrir Tutoriales, el navegador no descarga el código de la sección.
13. El botón de ayuda aparece en cada pantalla de §9, abre su video sin Anterior ni Siguiente y sin cambiar la dirección, y al cerrar todo sigue como estaba (una Nueva Entrega a medio capturar conserva sus datos).
14. Un Despachador no ve los botones de ayuda de Configuración, Conductores, Comisiones ni Despachadores, porque no ve esas pantallas.
15. Los textos de la sección y de los botones están en español.

## 15. Adiciones técnicas aprobadas

| # | Adición | Resultado |
|---|---|---|
| 1 | Modo de privacidad de YouTube | Incluida (D2, RN-05) |
| 2 | Carga diferida | Incluida (D5) |
| 3 | Enlace directo a cada video | Incluida, con el regreso después del login (D6, D7, §11) |
| 4 | Botón "¿Necesitas ayuda?" en otras pantallas | Incluida en todas las pantallas de la lista, más Solicitudes de registro (§9) |
