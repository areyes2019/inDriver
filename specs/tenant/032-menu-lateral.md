# SPEC-032 — Menú lateral y mapa de borde a borde

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-032 |
| Módulo | Layout del tenant |
| Versión | 1.3 |
| Estado | Aprobada el 2026-11-10; versión 1.1 aprobada el 2026-12-16; versión 1.2 aprobada el 2026-12-17; versión 1.3 aprobada el 2026-12-17 (rediseño de la spec 047) |
| Depende de | SPEC-003 (guía de diseño), SPEC-006 (Nueva Entrega), SPEC-008 (Viajes en turno), SPEC-023 (Flotilla y mapa), SPEC-025 (TEST/LIVE), SPEC-031 (bandeja de WhatsApp) |

---

> **Spec abierta, por pasos.** Este es el primer paso de un cambio de aspecto del tenant. Los pasos
> siguientes se escriben aquí mismo, reescribiendo esta spec, no en specs nuevas.

**Historial**

| Versión | Fecha | Cambio |
|---|---|---|
| 1.0 | 2026-11-10 | Menú lateral, mapa de borde a borde, Viajes en turno desde el menú y pestañas de la derecha (pasos 1 a 3) |
| 1.1 | 2026-12-16 | Botón verde "🚚 Nuevo envío" arriba a la derecha del mapa, que abre Nueva Entrega (D-18, sección 4 ter, RN-11) |
| 1.2 | 2026-12-17 | El botón verde y el + abren la ventana "Nuevo envío" (spec 006, versión 2026-12-17) en lugar del panel deslizante, que se retira (D-19, secciones 4 y 4 ter, capas, RN-12, criterios 39-42) |
| 1.3 | 2026-12-17 | Rediseño "Panel de Despacho" (spec 047): vuelve la barra superior, el riel queda de solo íconos y sin abrir, salen el +, Viajes en turno, Automático, Conversaciones y el pie, el mapa va en recuadro, se quitan el botón verde y las pestañas de la derecha (D-20 a D-27, sección 12) |

> **Versión 1.3:** buena parte de esta spec queda reemplazada por la spec 047. Lo que cambia está en
> la [sección 12](#12-versión-13--rediseño-panel-de-despacho-spec-047); lo que no se menciona ahí
> sigue valiendo.

## 1. Objetivo

Cambiar el aspecto del tenant tomando como referencia un menú lateral de solo iconos que se
despliega hacia la derecha. La barra superior desaparece y todo lo que tenía pasa a ese menú. En el
Panel, el mapa ocupa toda la ventana de borde a borde y todos los demás elementos flotan encima.

## 2. Alcance

**Incluye:**

- **Paso 1.** Un menú lateral nuevo (`UiSidebar`) en todas las pantallas del tenant, en lugar de
  `UiNavbar`; la eliminación de la barra superior; y el mapa del Panel a pantalla completa, con los
  paneles flotantes reubicados para no quedar debajo del menú.
- **Paso 2.** Viajes en turno deja de ser una columna fija y se abre y cierra desde un icono del
  menú, como Nueva Entrega.
- **Paso 3.** En el lado derecho del Panel, una pila de pestañas: la de la Flotilla (con icono de
  flotilla en lugar de la flecha) y, debajo, la de WhatsApp, que abre un panel con el chat de
  WhatsApp. Objetivo: que el despachador tenga el chat a la vista sin dejar el mapa.

**No incluye:**

- Cambiar el aspecto interno de los paneles flotantes (Viajes en turno, Detalle, Nueva Entrega,
  Flotilla, Saldo): solo se mueven, y Viajes en turno además se abre y cierra. Su rediseño
  corresponde a los pasos siguientes.
- Cambiar el funcionamiento de la bandeja de WhatsApp (spec 031): el panel de chat muestra la misma
  bandeja, solo que en una columna.
- El layout de ADMIN_CENTRAL: `AdminLayout` sigue usando `UiNavbar`, que se conserva sin cambios.
- Un tratamiento específico para móvil.
- Recordar si el menú quedó abierto entre recargas.

## 3. Decisiones acordadas

| # | Decisión |
|---|---|
| D-01 | El menú tiene dos estados. **Cerrado**: un riel angosto con solo iconos. **Abierto**: se despliega hacia la derecha y muestra el icono con su nombre al lado. |
| D-02 | Arranca **cerrado** siempre, al entrar y al recargar. |
| D-03 | Al abrirse **flota por encima** del mapa y de los paneles. No empuja ni encoge nada. |
| D-04 | Es una tarjeta flotante con margen y esquinas redondeadas, en `#192a56`, de arriba abajo en el lado izquierdo. Iconos y textos en blanco o claro. El destino activo lleva un fondo más claro. |
| D-05 | Cerrado, al pasar el mouse o el foco del teclado por un icono aparece su nombre en un globo. |
| D-06 | **Sin grupos**: una sola lista de destinos, sin separadores ni títulos de sección. |
| D-07 | Iconos de línea y de un solo color (set `tabler` de Iconify). Los iconos a color actuales chocan con el fondo oscuro. |
| D-08 | La barra superior desaparece en **todas** las pantallas del tenant, no solo en el Panel. |
| D-09 | "Nueva Entrega" pasa a ser un botón **+** destacado arriba del menú, solo en el Panel y solo para el rol operativo. |
| D-13 | "Viajes en turno" deja de ser una columna fija y pasa a ser un panel que se abre y cierra desde un icono del menú, justo debajo del +, igual que Nueva Entrega. Arranca cerrado. |
| D-14 | Viajes en turno y Nueva Entrega son excluyentes: abrir uno cierra el otro. |
| D-10 | La campana de notificaciones se elimina, porque no hacía nada. |
| D-11 | En el Panel, el mapa ocupa toda la ventana, también por detrás del menú. |
| D-12 | Conversaciones se queda en el menú con su icono de chat (`tabler:messages`) y su pantalla a pantalla completa: es el único acceso para un Despachador no operativo, que no tiene Panel. Dentro del Panel, el chat vive en el panel de la pestaña de WhatsApp (D-15). |
| D-15 | A la derecha del Panel hay una pila de dos pestañas: Flotilla (`tabler:car`) arriba y WhatsApp (`tabler:brand-whatsapp`, en verde) debajo. La de WhatsApp abre un panel con la bandeja de WhatsApp. |
| D-16 | Flotilla y chat son excluyentes: abrir uno cierra el otro, porque ocupan el mismo lado. La Flotilla arranca abierta, como hoy; el chat arranca cerrado. |
| D-17 | El panel de chat mide 26rem, más que el 20 % de la Flotilla, para que los mensajes se lean. |
| D-18 | *(Versión 1.1)* Sobre el mapa, en la esquina superior derecha, un botón verde y grande que dice "🚚 Nuevo envío", con el emoji a color. Abre el mismo panel de Nueva Entrega que el + del menú, que se queda como está. Va a la izquierda de las pestañas de la derecha y se mueve con ellas. Mientras Nueva Entrega está abierto, el botón no se ve. Detalle en la sección 4 ter. |
| D-19 | *(Versión 1.2)* El botón verde **y** el + abren la **ventana "Nuevo envío"** (spec 006, versión 2026-12-17): una ventana al centro con mapa y campos, igual de armada que Modificar ruta. El panel deslizante Nueva Entrega se retira. Mientras la ventana está abierta, el fondo oscurecido tapa el mapa, el menú y el botón verde. |

## 4. Menú lateral

### Destinos

En este orden, con las mismas reglas de visibilidad por rol que ya tenía el menú superior:

| # | Destino | Icono | Visible para |
|---|---|---|---|
| 1 | Panel | `tabler:map` | rol operativo |
| 2 | Conversaciones | `tabler:messages` | AdminCliente y Despachador |
| 3 | Clientes | `tabler:user` | AdminCliente |
| 4 | Usuarios | `tabler:users` | AdminCliente |
| 5 | Despachadores | `tabler:headset` | AdminCliente, solo si el tenant usa despachadores |
| 6 | Conductores | `tabler:steering-wheel` | AdminCliente |

- Un Despachador ve Panel (si es operativo) y Conversaciones, igual que hoy.
- Panel se marca como activo solo en `/{slug}/panel` exacto. Sin esto, quedaría marcado también en
  `/{slug}/panel/clientes` y en cualquier otra ruta que empiece igual.
- Conversaciones conserva su contador de conversaciones esperando (spec 031, RN-55 y RN-60). Cerrado,
  es un número rojo sobre la esquina del icono. Abierto, va al final de la fila. Con 0 no se ve.

### Partes del riel, de arriba abajo

1. **Logo**: un cuadro con `tabler:bolt` en el color de acento. Abierto, muestra además el texto
   "inDriver" al lado.
2. **Botón de abrir/cerrar**, debajo del logo: `tabler:layout-sidebar-left-expand` cerrado y
   `tabler:layout-sidebar-left-collapse` abierto, con `aria-expanded` y `aria-label`.
3. **Acciones del Panel** (solo en el Panel y para el rol operativo). No cambian de pantalla: abren y
   cierran un panel sobre el mapa, y llevan `aria-expanded`.
   - **Nueva Entrega**: un botón **+** (`tabler:plus`) con fondo de acento, el único botón
     destacado del menú. Abierto, dice "Nueva Entrega".
   - **Viajes en turno**: `tabler:truck-delivery`, justo debajo del +, sin fondo de acento. Mientras
     su panel está abierto lleva el fondo de "activo". Abierto, dice "Viajes en turno". Lleva dos
     marcas en la esquina del icono:
     - un **contador rojo** con los viajes pendientes (`PENDIENTE` o `PUBLICADO`, el mismo criterio
       de la sección "Viajes pendientes" de la spec 008). Con 0 no se ve;
     - un **punto de conexión** ámbar (reconectando) o rojo (caído) cuando el Panel no está en
       vivo (spec 027, RN-20). En vivo no se ve. Así el despachador se entera de una desconexión
       aunque la lista esté cerrada.
4. **Destinos** (tabla de arriba).
5. **Pie**, pegado al borde inferior:
   - **Configuración** (`tabler:settings`), con el mismo destino que el engranaje actual:
     `tenant-configuracion` para AdminCliente y `tenant-cambiar-password` para los demás roles.
   - **Interruptor TEST/LIVE** (spec 025). Cerrado, se ve compacto: una píldora con el texto "TEST"
     o "LIVE" del color del ambiente. Abierto, se ve completo, como hoy. Sigue siendo editable solo
     para AdminCliente.
   - **Usuario**: un círculo con sus iniciales (nombre y apellido paterno), porque el sistema no
     guarda fotos. Abierto, muestra además su nombre y correo.

### Menú del usuario

Al hacer clic en el usuario se abre un menú flotante junto al riel con:

- Nombre y correo.
- **Cambiar contraseña** (`tabler:key`), que lleva a `tenant-cambiar-password`.
- **Cerrar sesión** (`tabler:logout`), con el mismo comportamiento que el botón actual.

Se cierra con `Escape`, con un clic fuera o al elegir una opción.

### Interacción

- Abrir o cerrar con el botón de la parte superior. La transición dura 300 ms.
- Con el menú abierto, lo cierran: `Escape`, un clic fuera del menú o elegir un destino.
- Cerrado, cada icono tiene `aria-label` con su nombre y muestra el globo con el nombre al recibir
  el mouse o el foco.

### Nueva Entrega (spec 006)

El botón + conserva el comportamiento que tenía en la barra superior:

- Recibe el foco al entrar al Panel con el rol operativo.
- `ArrowRight` o `ArrowDown` con el foco en el botón abre el panel de Nueva Entrega.
- Al cerrar el panel (Cancelar o `Escape`), el foco vuelve a este botón.
- *(Versión 1.2)* El + abre la **ventana "Nuevo envío"** (D-19) en lugar del panel. El foco al
  entrar y el atajo con flechas siguen igual; al cerrar la ventana, el foco vuelve al botón que la
  abrió (el + o el botón verde).
- `TenantLayout` sigue exponiendo `focusNuevaEntrega()` y emitiendo `toggle-nueva-entrega`.

### Viajes en turno (spec 008)

- El icono abre y cierra el panel de Viajes en turno. Arranca cerrado en cada carga.
- `Escape` con el foco dentro del panel lo cierra y devuelve el foco a este icono. No tiene atajo
  con flechas, y el foco al entrar al Panel sigue yendo al +.
- Abrir Viajes en turno cierra Nueva Entrega, y abrir Nueva Entrega cierra Viajes en turno y el
  Detalle.
- `TenantLayout` recibe `viajesEnTurnoAbierto`, `viajesPendientes` y el estado de conexión del Panel,
  emite `toggle-viajes-en-turno` y expone `focusViajesEnTurno()`. El estado lo tiene `PanelView`,
  con el mismo esquema de props y eventos que Nueva Entrega: `TenantLayout` no depende del store
  del Panel.

## 4 bis. Pestañas de la derecha y panel de chat (paso 3)

### Pestañas

- Una pila vertical de dos pestañas, pegada al borde izquierdo del panel derecho que esté abierto o,
  si no hay ninguno abierto, al borde derecho de la ventana. Se desliza con el panel, en 0.4 s.
- Se ven como la pestaña actual de la Flotilla: cuadros blancos de 2.25rem, redondeados del lado
  izquierdo, con sombra.
- **Flotilla**, arriba: `tabler:car`, en lugar de la flecha que tenía. Abre y cierra la Flotilla
  (spec 023).
- **WhatsApp**, debajo: `tabler:brand-whatsapp` en verde WhatsApp (`#25D366`). Abre y cierra el
  panel de chat. Lleva el contador rojo de conversaciones esperando (spec 031, RN-55), el mismo
  número que el menú lateral; con 0 no se ve. Solo aparece para AdminCliente y Despachador (spec
  031, RN-54).
- La pestaña cuyo panel está abierto se marca como activa, con fondo `accent-soft`.
- Cada pestaña lleva `aria-expanded`, `aria-label` y anillo de foco visible.

### Panel de chat

- Fijo a la derecha, de `top: var(--alto-banda)` al borde inferior, con 26rem de ancho y `z-30`, como
  la Flotilla.
- Cerrado se esconde con `translate-x-full` e `inert`.
- Contiene la bandeja de WhatsApp (spec 031) en **una sola columna**: primero la lista de
  conversaciones; al tocar una se abre el chat con un botón "← Volver". Todo lo demás funciona como
  en la pantalla de Conversaciones: responder dentro de las 24 horas, "Devolver al bot", los pedidos
  ligados y la actualización en vivo.
- Monta la bandeja **la primera vez que se abre** y la conserva después, para no pedir la lista ni
  abrir la suscripción a quien nunca abre el chat.
- `Escape` no lo cierra, para que nadie lo cierre sin querer mientras escribe. Se cierra con su
  pestaña.

### Estado

- `PanelView` es dueño de cuál panel derecho está abierto: `'flotilla' | 'chat' | null`, que empieza
  en `'flotilla'`. Abrir uno cierra el otro; volver a tocar la pestaña del abierto lo cierra.
- `PanelView` pone la variable `--ancho-panel-derecho` con el ancho del panel abierto (`20%`,
  `26rem` o `0px`). La usan la pila de pestañas, los avisos flotantes de la Flotilla y *(versión
  1.1)* el botón "Nuevo envío" para colocarse.

## 4 ter. Botón "Nuevo envío" sobre el mapa *(versión 1.1)*

### Qué es

Un segundo acceso a Nueva Entrega (spec 006), a la vista sobre el mapa, para quien no se fija en el +
del menú. No es un formulario nuevo: abre exactamente el mismo panel, con el mismo estado y las
mismas reglas.

### Aspecto

- Texto: **"🚚 Nuevo envío"**, con acento. El 🚚 es el emoji del sistema (a color), no un icono de
  Iconify, y va dentro de un `<span aria-hidden="true">` para que el lector de pantalla diga solo
  "Nuevo envío".
- Verde: fondo `green-700` (`#15803d`) y `green-800` al pasar el mouse, texto blanco. Se usa el 700 y
  no el 600 porque el blanco sobre el 600 no llega al contraste mínimo (4.5:1) para texto de 16 px.
- Tamaño grande: alto mínimo de 3rem (48 px), `px-5`, letra `text-base` en `font-semibold`, emoji un
  poco más grande que el texto (`text-xl`).
- Esquinas `rounded-xl`, sombra `shadow-lg`, anillo de foco visible (`focus-visible:ring-2` blanco
  con `ring-offset` verde) y una transición corta de color.

### Lugar

- Fijo arriba a la derecha del mapa, **a la izquierda de la pila de pestañas** de la sección 4 bis,
  alineado con la primera pestaña:
  - `top: 0.75rem` (`top-3`), la misma altura que la pila. (La `--alto-banda` de la sección 5 ya no existe: se fue con el modo TEST.)
  - `right: calc(var(--ancho-panel-derecho) + 2.25rem + 0.75rem)`: el ancho del panel derecho
    abierto, más el ancho de una pestaña, más una separación.
- Se desliza junto con la pila cuando se abre o se cierra la Flotilla o el chat (`transition-[right]`
  de 0.4 s, `ease-in-out`), así nunca queda debajo del panel derecho ni encima de las pestañas.
- Capa `z-30`, la misma de la Flotilla, el Saldo y las pestañas: Nueva Entrega y el Detalle (`z-35`)
  lo tapan si llegan a esa zona, y el riel (`z-40`) también.

### Comportamiento

- Al hacer clic (o con Enter o Espacio) emite `abrir`; `PanelView` llama a la misma
  `alternarNuevaEntrega()` del +, que además cierra Viajes en turno y el Detalle (RN-08).
- Mientras Nueva Entrega está abierto, el botón **no se ve** (`v-if`), porque el formulario ya está a
  la vista. Al cerrarlo vuelve a aparecer.
- Al cerrar Nueva Entrega, el foco vuelve al + del menú, como hoy (sección 4), aunque se haya abierto
  desde este botón. Así hay una sola regla de foco.
- El + del menú, su foco al entrar al Panel y su atajo con flechas no cambian.
- Solo existe en el Panel y para el rol operativo: el mismo que ve el + (RN-05, RN-11).

### Cambios de la versión 1.2

- El botón abre la **ventana "Nuevo envío"** (D-19), no el panel deslizante. Lo mismo hace el +.
- La ventana es una capa propia (`z-[60]`, como Modificar ruta) con fondo oscurecido: mientras está
  abierta tapa el botón, que sigue con su `v-if` (no se ve con la ventana abierta).
- Al cerrarla, el foco vuelve al botón que la abrió: a este si se abrió desde aquí, al + si se abrió
  desde el menú. Reemplaza la regla de foco de arriba.

## 5. Medidas y capas

### Medidas

Las medidas del riel viven en variables CSS en la raíz de `TenantLayout`, para que los pasos
siguientes cambien un número y no cada componente:

| Variable | Valor | Qué es |
|---|---|---|
| `--riel-ancho` | `4rem` | Ancho del riel cerrado |
| `--riel-ancho-abierto` | `15rem` | Ancho del menú abierto |
| `--riel-margen` | `0.75rem` | Separación del riel con los bordes de la ventana |
| `--riel-ocupado` | `calc(var(--riel-ancho) + 2 * var(--riel-margen))` | Franja izquierda que ocupa el riel cerrado (`5.5rem`) |
| `--alto-banda` | `1.25rem` en TEST, `0` en LIVE | Alto de la banda amarilla de "Modo prueba" |

- El riel va en `top: calc(var(--alto-banda) + var(--riel-margen))`, `left: var(--riel-margen)` y
  `bottom: var(--riel-margen)`.
- La banda de "Modo prueba" (spec 025) sigue arriba, a todo lo ancho, por encima de todo. Lo que
  antes se medía desde el alto de la barra (`4.25rem`) ahora se mide desde `--alto-banda`.

### Capas (`z-index`)

| Capa | `z-index` |
|---|---|
| Mapa | sin `z-index` (fondo) |
| Viajes en turno, Flotilla, chat de WhatsApp, pestañas de la derecha, Saldo, botón "Nuevo envío" *(v1.1)* | `30` |
| Detalle y Nueva Entrega | `35` (sin cambio). *(v1.2)* Nueva Entrega se retira |
| Ventana "Nuevo envío" y Modificar ruta *(v1.2)* | `60`, con fondo oscurecido sobre todo lo demás |
| Riel, cerrado y abierto | `40` (el lugar que tenía la barra) |
| Menú del usuario | `45` |
| Banda de "Modo prueba" | `50` (sin cambio) |

## 6. Panel: mapa y paneles flotantes

- El mapa ocupa `h-screen w-screen`, de borde a borde, también por detrás del riel.
- Los paneles se reubican sin cambiar su aspecto:

| Panel | Antes | Ahora |
|---|---|---|
| Viajes en turno (`ServiciosEnTurno`) | columna fija, `left-0 top-[4.25rem]`, alto `100vh − 4.25rem` | panel que se abre y cierra desde el menú; `left: var(--riel-ocupado)`, `top: var(--alto-banda)`, alto `100vh − --alto-banda` |
| Detalle (`DetalleEnvioPanel`) | igual que Viajes en turno | igual que Viajes en turno |
| Nueva Entrega (`NuevaEntregaPanel`) | `left-0 top-0 h-screen`, encabezado con `pt-[4.25rem]` | `left: var(--riel-ocupado)`, `top: var(--alto-banda)`, alto `100vh − --alto-banda`; el encabezado pierde el `pt-[4.25rem]` |
| Flotilla (`ConductoresActivos`) | `right-0 top-[4.25rem]`, alto `100vh − 4.25rem`, con su propia flecha | `right-0`, `top: var(--alto-banda)`, alto `100vh − --alto-banda`; su pestaña pasa a la pila de la derecha (sección 4 bis) |
| Chat de WhatsApp (`ChatWhatsappPanel`) | no existía | `right-0`, `top: var(--alto-banda)`, alto `100vh − --alto-banda`, 26rem |
| Saldo (`SaldoViajesTenant`) | `top-[4.75rem]` | `top: calc(var(--alto-banda) + 0.5rem)` |
| Botón "Nuevo envío" (`BotonNuevoEnvio`) *(v1.1)* | no existía | `top: 0.75rem`, `right: calc(var(--ancho-panel-derecho) + 2.25rem + 0.75rem)`, se desliza con la pila de pestañas (sección 4 ter) |

- Los anchos (20 % y 45 %) no cambian. El chat, nuevo, mide 26rem.
- Viajes en turno, Detalle y Nueva Entrega se ocultan deslizándose a la izquierda, en 0.4 s. Como
  arrancan después del riel, su posición oculta es `translateX(calc(-100% - var(--riel-ocupado)))`,
  para que no asome un borde entre los márgenes del riel. Se quedan siempre montados (para que el
  deslizamiento se vea y la lista no pierda su estado), y cerrados llevan `inert`, para que el
  tabulador no pueda entrar a un panel escondido fuera de la pantalla.

## 7. Las demás pantallas del tenant

- No tienen mapa: el contenido conserva su carril centrado y su fondo actual.
- `<main>` deja el relleno superior que reservaba la barra y gana un relleno izquierdo de
  `var(--riel-ocupado)`, para no quedar debajo del riel cerrado.
- El menú abierto flota encima del contenido, igual que en el Panel.

## 8. Reglas

- **RN-01.** Ninguna pantalla del tenant muestra barra superior.
- **RN-02.** El menú arranca cerrado en cada carga.
- **RN-03.** Abrir el menú nunca mueve ni redimensiona el mapa ni los paneles.
- **RN-04.** Cada destino del menú respeta las mismas reglas de rol que tenía en la barra superior.
- **RN-05.** Los botones de Nueva Entrega y de Viajes en turno solo existen en el Panel y para el
  rol operativo.
- **RN-08.** Viajes en turno y Nueva Entrega nunca están abiertos a la vez. El Detalle solo está
  abierto junto con Viajes en turno.
- **RN-09.** La Flotilla y el chat de WhatsApp nunca están abiertos a la vez. La Flotilla arranca
  abierta y el chat cerrado.
- **RN-10.** La pestaña de WhatsApp solo existe para quien puede ver la bandeja (AdminCliente y
  Despachador).
- **RN-11.** *(Versión 1.1)* El botón "Nuevo envío" del mapa solo existe en el Panel y para el rol
  operativo, con la misma condición que el +. Abre el mismo Nueva Entrega y respeta RN-08. No se ve
  mientras Nueva Entrega está abierto, y nunca queda tapado por el panel derecho ni encima de las
  pestañas.
- **RN-12.** *(Versión 1.2)* El botón verde y el + abren la misma ventana "Nuevo envío"; abrirla
  cierra Viajes en turno y el Detalle (RN-08). Al cerrarla, el foco vuelve a quien la abrió.
- **RN-06.** El cambio de ambiente (TEST/LIVE) sigue siendo exclusivo de AdminCliente.
- **RN-07.** Los colores del menú salen de tokens de `@theme`, no de valores sueltos en el componente.

## 9. Componentes

### Nuevos

- **`components/ui/UiSidebar.vue`**: el riel y el menú abierto. Recibe:
  - `items`: `Array<{ label: string; to: string; icon: string; badge?: number; exacto?: boolean }>`.
    `exacto` activa la comparación exacta de ruta (la usa Panel).
  - `acciones`: `Array<{ id: string; label: string; icon: string; expandida: boolean;
    destacada?: boolean; badge?: number; conexion?: 'conectando' | 'vivo' | 'caido' }>`, los
    botones de la sección 4 que abren y cierran paneles. Emite `accion(id)` y
    `accion-teclado(id, event)`, y expone `focusAccion(id)`.
  - Slot `pie`: TEST/LIVE. Configuración y el usuario los pinta el propio componente.
  - Expone `abierto` como estado interno. No usa un store: nadie fuera del menú necesita saberlo.
- **`components/whatsapp/BandejaWhatsapp.vue`**: la bandeja de WhatsApp que hoy está dentro de
  `ConversacionesView` (lista, chat, respuesta, "Devolver al bot", suscripción en vivo), sacada a un
  componente. Prop `compacta: boolean` que fuerza una sola columna: sin ella la bandeja decide sus
  columnas por el ancho de la ventana (`md:`), y en un panel angosto dentro de una pantalla ancha
  mostraría dos columnas apretadas.
- **`components/panel/ChatWhatsappPanel.vue`**: el panel de chat de la sección 4 bis. Recibe
  `abierto` y monta `<BandejaWhatsapp compacta>` la primera vez que se abre.
- **`components/panel/PestanasPanelDerecho.vue`**: la pila de pestañas de la sección 4 bis. Recibe
  qué panel está abierto y el número de conversaciones esperando, y emite `alternar('flotilla' |
  'chat')`.
- **`components/panel/BotonNuevoEnvio.vue`** *(versión 1.1)*: el botón de la sección 4 ter. Sin props;
  emite `abrir`. Se coloca con `--ancho-panel-derecho`, que ya pone `PanelView`.
- **`stores/bandejaWhatsapp.ts`**: el contador de conversaciones esperando y su suscripción al canal
  del Panel (`whatsapp.conversacion`), que hoy viven en `TenantLayout`. Lo leen el menú lateral y la
  pestaña de WhatsApp, con una sola petición y un solo listener.

### A modificar

- **`assets/main.css`**: token `--color-sidebar: #192a56` en `@theme`, más los tonos derivados que
  necesite el menú (activo, separador, texto atenuado), también como tokens.
- **`scripts/generate-icon-data.mjs`** y **`assets/icon-data.json`**: se agrega la colección
  `tabler` con solo los iconos de esta spec: `map`, `messages`, `user`, `users`, `headset`,
  `steering-wheel`, `settings`, `plus`, `truck-delivery`, `car`, `brand-whatsapp`, `key`,
  `logout`, `bolt`, `layout-sidebar-left-expand` y `layout-sidebar-left-collapse`. Los iconos se
  siguen empaquetando localmente, sin pedirlos a la API de Iconify.
- **`package.json`**: `@iconify-json/tabler` como dependencia de desarrollo, igual que las dos
  colecciones actuales.
- **`layouts/TenantLayout.vue`**:
  - Reemplaza `UiNavbar` por `UiSidebar`.
  - Agrega `icon` (y `exacto` en Panel) a cada destino de `items`.
  - Define las variables CSS de la sección 5.
  - `<main>` cambia su relleno (sección 7). Con `anchoCompleto` no lleva relleno.
  - El contador de Conversaciones lo lee del store `bandejaWhatsapp` en vez de pedirlo y escucharlo
    por su cuenta.
- **`views/tenant/conversaciones/ConversacionesView.vue`**: queda como `TenantLayout` más
  `<BandejaWhatsapp>`, sin cambio visible.
- **`components/panel/ConductoresActivos.vue`**: recibe `abierto` en vez de manejar su propio
  estado, pierde su botón de flecha (la pestaña pasa a `PestanasPanelDerecho`) y coloca sus avisos
  flotantes con `--ancho-panel-derecho` (spec 023).
- **`components/ui/UiAmbienteSwitch.vue`**: una prop `compacto` para la píldora del riel cerrado.
- **`views/tenant/panel/PanelView.vue`**: el contenedor del mapa pasa a `h-screen w-screen`. Es
  dueño de qué panel está abierto (Viajes en turno, Nueva Entrega, Detalle) y aplica la exclusión
  de RN-08. Calcula los viajes pendientes desde `usePanelStore` y se los pasa a `TenantLayout` junto
  con el estado de conexión. También es dueño de cuál panel derecho está abierto (Flotilla, chat o
  ninguno), aplica RN-09 y pone `--ancho-panel-derecho`. *(Versión 1.1)* Monta `BotonNuevoEnvio`
  cuando Nueva Entrega está cerrado y el rol es operativo (la misma condición con la que
  `TenantLayout` muestra el +), y conecta su `abrir` con `alternarNuevaEntrega()`.
- **`components/panel/ServiciosEnTurno.vue`**: recibe `abierto` y emite `cerrar` (con `Escape`).
- **`components/panel/ServiciosEnTurno.vue`**, **`DetalleEnvioPanel.vue`**,
  **`NuevaEntregaPanel.vue`**, **`ConductoresActivos.vue`** y **`SaldoViajesTenant.vue`**: posiciones
  según la sección 6.

### Sin cambios

- **`components/ui/UiNavbar.vue`**: lo sigue usando `AdminLayout`.

## 10. Pendientes

- **Pasos siguientes** del cambio de aspecto, empezando por el rediseño interno de los paneles
  flotantes.

## 11. Criterios de aceptación

1. Ninguna pantalla del tenant muestra barra superior. ADMIN_CENTRAL sigue con la suya.
2. Al entrar o recargar, el menú aparece cerrado: un riel de solo iconos en `#192a56`, flotando a la
   izquierda con margen y esquinas redondeadas.
3. El botón de abrir/cerrar despliega el menú hacia la derecha con los nombres al lado de cada
   icono, sin mover el mapa ni los paneles. `Escape`, un clic fuera o elegir un destino lo cierran.
4. Cerrado, cada icono muestra su nombre en un globo al recibir el mouse o el foco del teclado.
5. Los destinos aparecen sin grupos, en el orden de la sección 4 y con sus iconos: mapa, chat,
   persona, grupo de personas, audífonos y volante.
6. Cada rol ve exactamente los destinos que veía antes: AdminCliente con y sin despachadores,
   Despachador operativo y no operativo.
7. Panel solo se marca activo en `/{slug}/panel`, no en las demás pantallas.
8. El contador de Conversaciones se ve sobre su icono cuando hay conversaciones esperando y
   desaparece con 0.
9. En el Panel, para el rol operativo, el botón + recibe el foco al entrar; `ArrowRight` o
   `ArrowDown` abre Nueva Entrega; al cerrarla, el foco vuelve al +. En otras pantallas o roles, el
   + no existe.
10. El engranaje lleva a Configuración (AdminCliente) o a Cambiar contraseña (los demás roles).
11. El usuario se ve como un círculo con sus iniciales. Al hacer clic abre un menú con nombre,
    correo, Cambiar contraseña y Cerrar sesión, y Cerrar sesión lleva al login del tenant.
12. El interruptor TEST/LIVE se ve en el pie del menú (compacto cerrado, completo abierto), y solo
    AdminCliente puede cambiarlo.
13. En TEST, la banda amarilla sigue arriba a todo lo ancho, y el riel y los paneles empiezan debajo
    de ella.
14. En el Panel, el mapa llega a los cuatro bordes de la ventana, también por detrás del riel.
15. Viajes en turno, Detalle y Nueva Entrega empiezan a la derecha del riel y ocupan todo el alto; al
    ocultarse, no asoma ningún borde entre los márgenes del riel, y el tabulador no entra en ellos.
    La Flotilla ocupa todo el alto a la derecha y Saldo queda centrado arriba.
16. En las demás pantallas, el contenido no queda debajo del riel cerrado.
17. La campana de notificaciones ya no existe.
18. Los iconos del menú se cargan sin pedir nada a la API de Iconify.
19. Al entrar al Panel, Viajes en turno está cerrado y el mapa se ve completo entre el riel y la
    Flotilla. El icono de camioneta, debajo del +, lo abre y lo cierra deslizándose desde el riel;
    abierto, el icono se marca como activo.
20. El icono de Viajes en turno muestra en rojo los viajes pendientes y se actualiza en vivo; con 0
    no se ve. Con el Panel reconectando o caído muestra un punto ámbar o rojo.
21. Abrir Viajes en turno cierra Nueva Entrega; abrir Nueva Entrega cierra Viajes en turno y el
    Detalle; cerrar Viajes en turno con un Detalle abierto cierra los dos.
22. `Escape` con el foco dentro de Viajes en turno lo cierra y devuelve el foco a su icono.
23. A la derecha del Panel se ven dos pestañas apiladas: la de Flotilla, con icono de auto en lugar
    de la flecha, y debajo la de WhatsApp, con el logo en verde.
24. Al entrar al Panel, la Flotilla está abierta y el chat cerrado; la pestaña de Flotilla se ve
    activa.
25. La pestaña de WhatsApp abre el panel de chat (26rem) y cierra la Flotilla; la de Flotilla la
    vuelve a abrir y cierra el chat. Tocar la pestaña del panel abierto lo cierra, y con los dos
    cerrados las pestañas quedan pegadas al borde derecho de la ventana.
26. Las pestañas se deslizan junto con el panel abierto y nunca quedan tapadas.
27. El panel de chat muestra la bandeja en una columna: lista, y al tocar una conversación el chat
    con "← Volver". Se puede responder dentro de las 24 horas y "Devolver al bot", y los mensajes
    nuevos aparecen sin recargar.
28. La pestaña de WhatsApp muestra en rojo las conversaciones esperando, el mismo número que el menú
    lateral, y se actualiza en vivo; con 0 no se ve. No aparece para roles que no ven la bandeja.
29. La pantalla de Conversaciones sigue funcionando igual, con lista y chat lado a lado.
30. Antes de abrir el chat por primera vez no se pide la lista de conversaciones.
31. Los avisos flotantes de la Flotilla no quedan tapados por el panel derecho abierto.
32. ESLint, Prettier y la revisión de tipos corren sin errores.

**Versión 1.1**

33. En el Panel, con el rol operativo, arriba a la derecha del mapa se ve un botón verde y grande que
    dice "🚚 Nuevo envío", con el emoji a color, a la izquierda de las pestañas de Flotilla y WhatsApp.
34. Al pulsarlo se abre Nueva Entrega, el mismo panel que abre el +, y se cierran Viajes en turno y
    el Detalle si estaban abiertos.
35. Con Nueva Entrega abierto el botón no se ve. Al cerrarlo (Cancelar, `Escape` o al agendar) vuelve
    a aparecer y el foco queda en el + del menú.
36. Al abrir o cerrar la Flotilla o el chat, el botón se desliza junto con las pestañas: nunca queda
    debajo del panel derecho ni encima de las pestañas.
37. En otras pantallas o para roles no operativos el botón no existe.
38. Se puede activar con el teclado (Tab y Enter o Espacio), muestra el anillo de foco, y el lector
    de pantalla lo anuncia como "Nuevo envío", sin leer el emoji.

**Versión 1.2**

39. El botón verde y el + abren la ventana "Nuevo envío" al centro de la pantalla, con fondo
    oscurecido; el panel deslizante ya no existe.
40. Abrir la ventana cierra Viajes en turno y el Detalle.
41. Al cerrarla (Cancelar, ✕, `Escape` o al agendar), el foco vuelve al botón que la abrió.
42. `ArrowRight` o `ArrowDown` sobre el + abre la ventana.

## 12. Versión 1.3 — rediseño "Panel de Despacho" (spec 047)

Aprobada el 2026-12-17. El detalle completo del rediseño está en la spec 047; aquí solo queda qué
partes de esta spec dejan de valer.

### Decisiones

| # | Decisión | Reemplaza |
|---|---|---|
| D-20 | Vuelve una barra superior morada en todas las pantallas del tenant (spec 047, D-01) | D-08, RN-01 |
| D-21 | El riel es de solo íconos y **no se abre**: sin botón de abrir y cerrar ni nombres al lado. El nombre sale en un globo con el mouse o el foco. Es fijo, debajo de la barra y a todo lo alto, del mismo morado que la barra, sin logo | D-01, D-02, D-03, D-04, RN-02, RN-03 |
| D-22 | Salen del riel el + de Nueva Entrega y el ícono de Viajes en turno. "Nuevo envío" vive en la tarjeta de Viajes en turno, que ya no se abre ni se cierra (spec 047, D-20 a D-22) | D-09, D-13, D-14, RN-05, RN-08, secciones 4 "Nueva Entrega" y "Viajes en turno" |
| D-23 | **Conversaciones sale del riel** y su pantalla se borra. El único acceso a WhatsApp es el ícono de la barra, que abre el chat desde cualquier pantalla, también para el Despachador no operativo | D-12 |
| D-24 | Sale el pie del riel: el modo automático pasa a la barra (spec 034 v1.2) y el usuario con su menú también (spec 047, D-08). Configuración se queda en el riel, fija abajo | Sección 4 "Pie" y "Menú del usuario" |
| D-25 | El mapa ya no va de borde a borde: va en un recuadro entre las tarjetas (spec 047, D-15) | D-11, sección 6 |
| D-26 | Se quitan la pila de pestañas de la derecha y la pestaña de WhatsApp. La Flotilla se muda dentro del recuadro del mapa, con su pestaña en el borde derecho del recuadro; arranca abierta y convive con el chat (spec 047, D-17) | D-15, D-16, D-17, RN-09, RN-10, sección 4 bis |
| D-27 | Se quita el botón verde "🚚 Nuevo envío" de sobre el mapa (spec 047, D-16) | D-18, D-19 (en lo que toca al botón), RN-11, RN-12, sección 4 ter |

### Destinos del riel (reemplaza la tabla de la sección 4)

En este orden, con las reglas de rol de hoy: Panel, Clientes, Usuarios, Despachadores (si la flotilla
usa despachadores), Conductores, Solicitudes de registro, Promociones (si Moto Panda las habilitó),
Pendientes por cambios de ruta (si la flotilla tiene la spec 046 encendida), Tutoriales y, separada y
fija abajo, Configuración. Solicitudes de registro y Pendientes por cambios de ruta conservan su
contador rojo en la esquina del ícono. Si no caben a lo alto, la lista tiene scroll propio.

### Lo que sigue valiendo

- D-05 (globo con el nombre), D-06 (sin grupos), D-07 (íconos `tabler`), D-10 (sin campana).
- RN-04 (reglas de rol), RN-06 y RN-07.
- Panel se marca activo solo en `/{slug}/panel` exacto.
- La ventana "Nuevo envío" (D-19) sigue igual; solo cambia quién la abre.
