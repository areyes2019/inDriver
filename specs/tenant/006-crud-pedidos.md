# Spec: Alta de pedidos (panel deslizante del Despachador)

> **Versión 2026-12-17:** el panel deslizante "Nueva Entrega" se reemplaza por la **ventana "Nuevo
> envío"**, con mapa y "Calcular envío". Ver la sección [Ventana "Nuevo envío"](#ventana-nuevo-envío-versión-2026-12-17)
> al final: donde contradiga lo de arriba, gana ella.

> **Versión 2026-12-20:** al programar solo se elige **Hoy o Mañana** y una **hora de 15 en 15**; ya no
> se captura "Hora hasta". Las reglas son las mismas en el Panel, la app de clientes y WhatsApp. Ver
> la sección [Horario: hoy o mañana, de 15 en 15](#horario-hoy-o-mañana-de-15-en-15-versión-2026-12-20)
> al final: donde contradiga lo de arriba (incluido el punto 6 de la ventana y RN-NE-04), gana ella.

> **Spec unificada**: consolida `tenant/006-crud-pedidos.md` (autoridad principal) y
> `tenant/011-nueva-entrega.md` (panel deslizante de agendamiento rápido, absorbido aquí). Donde
> ambas entraban en conflicto, gana 006. Spec abierta: va a seguir cambiando (por ejemplo, cuando se
> conecte el motor de asignación). La máquina de estados del pedido vive aquí, en su propia sección.
> No cerrarla ni renumerarla al agregar contenido nuevo.
>
> **Corrección de alcance (posterior a la unificación original)**: no existe un "formulario completo"
> de pedidos como página propia, ni un menú "Pedidos" en el panel del tenant. La creación de pedidos
> es **exclusiva del rol Despachador**, y ocurre **únicamente** desde el Panel de Despachador
> (`/t/{slug}/panel`), a través del botón "Nueva Entrega" que abre el panel deslizante. Esta spec ya
> no cubre listado ni edición de pedidos vía UI propia — ver "Fuera de alcance".
>
> **Ajustes de UX y cálculo (esta ronda)**: se agrega un select de "Cliente frecuente" que
> autocompleta nombre/teléfono del solicitante y, si aplica, la dirección de recogida; nombre y
> teléfono del solicitante pasan a una sola fila; ambos campos de dirección (recogida y entrega)
> muestran un indicador de "ubicación encontrada"; la fecha de servicio deja de ser obligatoria
> cuando "lo antes posible" está marcado; el campo de importe de cobro se oculta según la modalidad
> de pago; y desaparece el campo manual "Importe de envío" — se reemplaza por el "total del viaje",
> calculado con las tarifas ya configurables (spec 015), que ahora sí viaja en el `POST /pedidos` y
> se guarda como `importe_envio`. Sigue sin haber listado ni edición de pedidos vía UI propia.
>
> **Bloqueo por tarifas sin configurar (ronda anterior) y kilómetros incluidos en el banderazo (esta
> ronda)**: crear un pedido requiere que el tenant tenga configuradas **las tres** tarifas
> (`tarifa_banderazo`, `km_incluidos_banderazo` y `tarifa_km_adicional`, spec 015) por el
> `AdminCliente`. Si falta cualquiera, `POST /pedidos` responde `422` y, en el panel, el bloque
> "Total del viaje" no se calcula, se muestra un mensaje explicativo y "Agendar" queda deshabilitado
> — mismo tratamiento que ya recibía la falta de `distanceKm`, pero por una causa distinta. Para
> `tarifa_banderazo` y `tarifa_km_adicional`, un valor de `0` guardado a propósito por el
> `AdminCliente` sí cuenta como "configurada"; solo la ausencia total bloquea. `km_incluidos_banderazo`
> es distinta: no se acepta guardarla en `0` (spec 015), así que basta con comprobar que no sea
> `null` para considerarla configurada. Además, el banderazo deja de cubrir toda la distancia como
> tarifa plana: ahora cubre solo los primeros `km_incluidos_banderazo` kilómetros, y el kilómetro
> adicional se cobra únicamente sobre el exceso (ver "Cálculo del total del viaje").
>
> **Redondeo del total del viaje**: el total nunca lleva centavos. El resultado de la fórmula se
> redondea a un múltiplo de $5: si pasa menos de $1.50 del múltiplo inferior baja, y si pasa $1.50 o
> más sube; con un mínimo de $5 — $68.80 → $70, $63.25 → $65, $65.01 → $65, $66.00 → $65,
> $67.00 → $70. Las tarifas configuradas sí pueden llevar centavos; solo se redondea el total final.
> La misma regla aplica al canal de WhatsApp (spec 031), que calcula en el servidor (ver "Redondeo
> del total a múltiplos de $5").

## Historia de usuario

Como Despachador, quiero un acceso rápido desde el Panel para registrar una nueva entrega —
eligiendo un cliente frecuente cuando aplica, y viendo el total estimado del viaje antes de
confirmar— sin perder de vista el resto de la pantalla, para agendar pedidos con fricción mínima
durante mi turno.

## Objetivo / Alcance

Cubre la tabla 08 (`pedidos`) de `db/02-base-de-datos.md`, la tabla central del sistema operativo,
limitado a la **creación** de un pedido. Depende de `clientes` (06, ya implementada — esta spec sí
expone un select de solo lectura sobre ella, ver más abajo), `despachadores` (02), `conductores`
(03) y `vehiculos` (04), también implementadas, aunque esta spec no expone selects para estas
últimas tres (ver "No incluye").

Deja funcionando:

- En `/t/{slug}/panel`, el menú lateral (`UiSidebar`, dentro de `TenantLayout`, spec 032) muestra
  un botón **+** destacado de "Nueva Entrega" arriba de los destinos, visible **únicamente** en esa
  ruta y **únicamente** para el rol `Despachador`.
- Al entrar a `/t/{slug}/panel` como Despachador, el foco del teclado se posiciona automáticamente
  sobre ese botón.
- Al activarlo (clic, o Enter/Espacio con el foco puesto en él), un panel se **desliza** desde la
  izquierda, a partir del borde derecho del menú lateral (`left: var(--riel-ocupado)`, spec 032),
  hasta cubrir el 45% del ancho del viewport, sobre el mapa. Si "Viajes en turno" (spec
  `tenant/008`) estaba abierto, se cierra al abrir Nueva Entrega, junto con el detalle de envío:
  los dos paneles nunca están abiertos a la vez (spec 032). La animación usa `transform: translateX(...)` con una transición
  de `0.4s ease-in-out` (el panel siempre está en el DOM; lo que cambia es su posición, no su
  visibilidad, para que el deslizamiento se vea).
- El panel ocupa la altura completa del navegador, desde `top: var(--alto-banda)` (debajo de la
  banda de "Modo prueba" en TEST, desde el borde superior en LIVE; spec 032) hasta el borde
  inferior. No hay barra superior que lo tape.
- El mismo botón actúa como interruptor: si el panel está abierto, volver a activarlo lo cierra
  (se desliza de regreso hacia la izquierda, fuera de la pantalla).
- Con el foco en el botón, `ArrowRight`/`ArrowDown` abre el panel y mueve el foco al primer campo
  del formulario. `Escape` con el foco dentro del formulario lo cierra y devuelve el foco al botón.
- El formulario, en este orden, incluye:
  1. **Cliente frecuente** (select, opcional): lista los clientes activos del tenant. Elegir uno
     autocompleta la dirección de recogida si ese cliente tiene una única dirección guardada (ver
     "Selección de cliente frecuente" en Decisión técnica). La dirección autocompletada sigue siendo
     editable.
  2. **Nombre de quien recibe** y **teléfono de quien recibe**, en una misma fila (dos columnas en
     escritorio, una columna en pantallas angostas). Se guardan en `nombre_solicitante` /
     `telefono_solicitante`, pero son los datos del receptor: es lo que el repartidor necesita para
     entregar. El despachador los captura a mano; el cliente frecuente no los autocompleta, porque
     el cliente es quien pide el servicio, no quien recibe.
  3. **Qué se envía** (texto, obligatorio, hasta 150 caracteres): descripción breve del paquete
     ("un pastel", "documentos", "caja con ropa"). Se guarda en `descripcion_paquete` y el
     repartidor la ve antes de aceptar y durante el viaje (spec 013). Es el mismo dato que pide el
     bot de WhatsApp (spec 031, RN-64), para que los pedidos de los dos canales queden iguales.
  4. **Dirección de recogida** y **dirección de entrega**, cada una con un indicador visual (ícono
     de check) que aparece cuando la dirección quedó resuelta contra Google Maps (ver "Indicador de
     dirección resuelta").
  5. **Fecha de servicio** y horario: si "lo antes posible" está marcado (default), la fecha no es
     obligatoria y se entiende que es la fecha de hoy; si no, la fecha es obligatoria y, además,
     ambas horas (desde/hasta) son obligatorias, con "hasta" posterior a "desde" (misma validación
     ya existente).
  6. **Modalidad de pago** (selector de 3 botones, sin cambios en esta ronda).
  7. **Importe de cobro**, visible solo cuando la modalidad de pago es "Receptor paga envío +
     producto" (ver "Importe de cobro condicionado a la modalidad"). Ya no hay un campo manual de
     "Importe de envío": ese monto lo aporta el bloque de "Total del viaje" (punto siguiente).
  8. **Total del viaje / Importe de envío**: bloque calculado a partir de la distancia entre
     recogida y entrega y las tarifas configuradas por el tenant (ver "Cálculo del total del
     viaje"), ya redondeado a múltiplo de $5, visible solo cuando ambas direcciones
     están resueltas **y** el tenant tiene configuradas las tres tarifas. Muestra solo el importe
     redondeado, sin desglose ni el monto previo al redondeo. Es el valor que viaja como
     `importe_envio` en el `POST /pedidos` —
     mientras no haya una distancia calculada (alguna dirección sin resolver) o falte alguna tarifa
     por configurar, no hay `importe_envio` que enviar y "Agendar" queda deshabilitado, con un
     mensaje que distingue cuál de las dos causas aplica.
  9. Botón "Agendar". Queda deshabilitado mientras "Qué se envía" esté vacío.
- Las direcciones se capturan con `UiAddressAutocomplete` y se muestran en un mapa de vista previa
  (`UiVistaPreviaRuta`), pero **las coordenadas nunca se envían ni se guardan** — ver "Por qué se
  elimina latitud/longitud".
- "Agendar" con datos válidos hace `POST /pedidos` contra el backend real: crea el pedido, limpia el
  formulario y cierra el panel. "Cancelar" cierra sin guardar.

**No** incluye (por ahora):

- Ningún menú, listado ni formulario de edición de pedidos — ver "Fuera de alcance".
- Selects de despachador/conductor/vehículo, ni latitud/longitud — quedan fuera de esta primera
  versión (los dos primeros porque dependerían de catálogos vía API que ya no se exponen para esta
  spec; latitud/longitud porque no alimentan ningún cálculo de negocio de asignación todavía — el
  cálculo del total del viaje usa la distancia solo en memoria, no las columnas eliminadas).
- Buscador dentro del select de cliente frecuente: carga la lista completa de clientes activos, sin
  campo de búsqueda ni paginado en el frontend.
- Agregar una columna nueva a `pedidos` para el total del viaje: se guarda usando la columna
  `importe_envio` que ya existía (ver "Cálculo del total del viaje, y por qué reemplaza al campo
  manual de importe de envío").
- Tratamiento específico para pantallas angostas (mobile) en el layout general del panel deslizante
  — mismo límite conocido que el resto del Panel de Despachador (`ServiciosEnTurno` tampoco lo
  tiene). El selector de modalidad de pago y la fila de nombre/teléfono son las únicas piezas de
  esta spec con requisito explícito de verse bien en móvil.

## Decisión técnica

### Por qué ya no hay menú, listado ni formulario de edición de pedidos

La versión anterior de esta spec (fusión de 006 + 011) mantenía dos superficies: un "formulario
completo" en páginas propias (`ListaPedidosView.vue`, `CrearPedidoView.vue`, `EditarPedidoView.vue`,
con un ítem "Pedidos" en el menú lateral, accesible para `AdminCliente` y `Despachador`) y el panel
deslizante del Panel de Despachador. Esa duplicidad queda eliminada: **todos** los pedidos se crean
exclusivamente desde el panel deslizante, y solo el rol `Despachador` puede hacerlo. Las tres vistas
y el ítem de menú se eliminan del alcance de esta spec — no se listan como "fuera de alcance
temporal" sino como decisión de producto: no existen.

Consecuencia directa: el endpoint `GET /pedidos/recursos` (catálogos para poblar los selects de
cliente/despachador/conductor/vehículo que solo usaba el formulario completo) deja de tener
consumidor y se elimina. El select de "Cliente frecuente" que agrega esta ronda **no** revive ese
endpoint: usa `GET /clientes`, que ya existe como parte de la spec de clientes (06) — ver siguiente
sección.

Los endpoints `index`, `show`, `update` y `cambiarEstado` del backend (ver "Backend") se conservan
tal cual —no dejan de ser válidos como capacidad de la tabla central del sistema operativo— pero
esta spec no expone ninguna UI propia para ellos. Cómo y dónde se lista un pedido, se edita, o se
mueve a través de su ciclo de vida después de creado, queda pendiente de una spec futura (candidato
natural: `ServiciosEnTurno`, ya presente en el Panel de Despachador).

### Por qué la creación es exclusiva de `Despachador` (a diferencia del resto de la spec original)

La spec original daba acceso a `AdminCliente` y `Despachador` por igual a todo el CRUD de pedidos.
Ahora que la única superficie de creación es el panel deslizante del Panel de Despachador, crear un
pedido queda limitado a `Despachador`: es quien opera el turno y usa el botón "Nueva Entrega". El
botón no se muestra a `AdminCliente` aunque esté en `/t/{slug}/panel` (evita ofrecer una acción que
el backend rechazaría con `403`), y `POST /pedidos` valida el rol server-side, no solo lo esconde en
el frontend.

### Cliente frecuente: se abre lectura de `/clientes` y `/clientes/{cliente}/direcciones` al Despachador

`GET /clientes` (spec 06) y `GET /clientes/{cliente}/direcciones` (direcciones guardadas de un
cliente) hoy solo son accesibles para `AdminCliente`. Para poblar el select de "Cliente frecuente"
sin duplicar catálogos, se agrega el rol `Despachador` **únicamente** a esos dos `GET`, dejando el
resto de la gestión de clientes (`POST`/`PUT`/cambio de estado, y el CRUD de direcciones) exclusivo
de `AdminCliente` como hasta ahora. El Despachador gana solo lectura, no gestión.

`GET /clientes` se consume una vez al abrir el panel (o al montar `PanelView`), sin `?search=` ni
paginado adicional en el frontend: la spec de clientes ya soporta búsqueda server-side, pero esta
spec no la usa — el select carga la lista completa de clientes con `estado` activo.

### Selección de cliente frecuente: autocompletado condicionado a una única dirección guardada

Al elegir un cliente en el select:

- `nombre_solicitante` y `telefono_solicitante` **no** se autocompletan: guardan los datos de quien
  recibe, no los del cliente que pide el servicio.
- Se pide `GET /clientes/{cliente}/direcciones`. Si la respuesta trae **exactamente una** dirección,
  se arma un texto de dirección legible a partir de sus columnas (`calle`, `numero`, `colonia`,
  `ciudad`) y se autocompleta `direccion_recogida` con ese texto; si además esa dirección tiene
  `latitud`/`longitud` guardadas (son nullable en `direcciones_clientes`), también se marca como
  "resuelta" (dispara el mismo indicador visual de check que dispara `UiAddressAutocomplete` al
  elegir una sugerencia de Google, y alimenta `UiVistaPreviaRuta`). Si la dirección guardada no
  tiene coordenadas, el texto se autocompleta pero sin check — el despachador tendría que
  reseleccionar la dirección en el autocompletado de Google para resolverla antes de que cuente para
  el cálculo del total del viaje.
- Si el cliente tiene **cero o más de una** dirección guardada, no se autocompleta ninguna dirección
  — el despachador la captura a mano, como hoy.
- La dirección de entrega **nunca** se autocompleta desde el cliente.
- La dirección de recogida autocompletada sigue siendo editable; el despachador puede
  sobrescribirla sin que eso desvincule al cliente seleccionado del
  pedido (`id_cliente` viaja igual en el `POST`).
- Cambiar la selección del select (a otro cliente, o de vuelta a "Ninguno / solicitante ocasional")
  no limpia campos que el despachador ya haya editado a mano — solo vuelve a aplicar el
  autocompletado sobre el estado actual del formulario, igual que la primera vez.

### Indicador de dirección resuelta en `UiAddressAutocomplete`

`UiAddressAutocomplete.vue` no tiene hoy ningún estado de "encontrado": solo expone un `<input>` y
la lista de sugerencias. Se le agrega un estado interno booleano que se activa cuando se resuelve
una dirección (mismo momento en que hoy emite `select` con `lat`/`lng` no nulos) y se desactiva si el
usuario vuelve a escribir en el campo después de haber una dirección resuelta. Cuando está activo,
se muestra un ícono de check (mismo set `@iconify/vue` / `flat-color-icons` ya usado en el proyecto)
al costado del input. Aplica a **ambos** campos de dirección de esta spec (recogida y entrega); el
componente es genérico, así que cualquier otro uso futuro del proyecto también puede aprovecharlo,
pero no se modifica ningún otro consumidor existente.

### `numero_pedido` autogenerado

Se genera en el backend al crear (`PED-000001`, correlativo basado en `max(id_pedido) + 1`), no lo
captura el despachador. Es un identificador simple para uso operativo, no una regla de negocio.

### Horario: "lo antes posible" contra horario fijo, y fecha de servicio opcional

Si `lo_antes_posible = true`: `hora_desde`/`hora_hasta` pueden ir vacíos (sin cambios), y ahora
**`fecha_servicio` también es opcional** — se entiende que el servicio es para hoy. El backend, al
guardar, completa `fecha_servicio` con la fecha del servidor si no llegó ninguna. Si
`lo_antes_posible = false`, tanto `fecha_servicio` como ambas horas son obligatorias, y `hora_hasta`
debe ser posterior a `hora_desde`. Toda esta validación se hace a mano en el controlador (no con
`required_if`, para evitar el problema de comparar booleanos JSON contra el string `'false'` que usa
esa regla de Laravel) — mismo patrón que ya existía para las horas, extendido a `fecha_servicio`.

En el frontend, el campo de fecha deja de tener `required` fijo y se oculta cuando "lo antes
posible" está marcado, igual que ya pasa con los campos de hora desde/hasta.

### Por qué se elimina latitud/longitud

Las columnas `latitud_recogida`, `longitud_recogida`, `latitud_entrega` y `longitud_entrega`
(heredadas de la tabla 08 de `db/02-base-de-datos.md`) dejan de capturarse, validarse, exponerse o
guardarse: hoy no alimentan ningún cálculo de negocio persistido (el motor de asignación por radio
que las usaría está fuera de alcance), y mantenerlas como columnas muertas solo agrega superficie de
validación sin beneficio. Las coordenadas que devuelve `UiAddressAutocomplete` al seleccionar una
dirección (o las que trae una dirección guardada de un cliente, ver arriba) se mantienen en un `ref`
local del componente que las usa (no en el objeto que se envía al backend), solo para alimentar
`UiVistaPreviaRuta` y el cálculo en memoria del "total del viaje" (ver más abajo); al enviar el
formulario, ese `ref` no viaja en el payload.

Esta spec ya trae migrada (en una ronda anterior) la eliminación de esas 4 columnas de `pedidos`; no
se agrega ninguna migración nueva en esta ronda — en particular, el "total del viaje" **no** se
guarda como columna nueva (ver "Cálculo del total del viaje").

### Selector de modalidad de pago: botones en vez de `<select>`

`modalidad_pago` sigue fijando los mismos tres valores de negocio
(`RECEPTOR_PAGA_ENVIO`, `REMITENTE_PAGA_ENVIO`, `RECEPTOR_PAGA_ENVIO_PRODUCTOS`) — no cambia la
lógica, solo la interfaz de selección, que pasa de un `<select>` HTML a un grupo de 3 botones
visuales.

- **Componente** `components/ui/UiModalidadPagoSelector.vue`: recibe `modelValue` (uno de los
  tres valores) y emite `update:modelValue`, para usarse con `v-model` igual que un `<select>`.
- Estructura: `role="radiogroup"` con tres `<button type="button" role="radio">`, navegables con
  flechas de teclado igual que un radio group nativo (`ArrowLeft`/`ArrowRight` mueve la selección
  entre los tres).
- Layout responsivo: `grid grid-cols-1 sm:grid-cols-3 gap-3` — se apilan en una columna en pantallas
  angostas y quedan en fila en escritorio.
- Cada botón combina ícono + texto, usando la librería de íconos ya integrada en el proyecto
  (`@iconify/vue`, con el set curado en `assets/icon-data.json` vía
  `scripts/generate-icon-data.mjs`):

  | Valor | Botón | Íconos | Color (tokens ya definidos en el design system) |
  |---|---|---|---|
  | `RECEPTOR_PAGA_ENVIO` | 📦💰 Receptor paga envío | `flat-color-icons:package` + `flat-color-icons:paid` | `bg-info-bg` / `text-info-text` (mismo azul de `UiBadge` `color="blue"`) |
  | `REMITENTE_PAGA_ENVIO` | 💵📦 Remitente paga envío | `flat-color-icons:paid` + `flat-color-icons:package` | `bg-success-bg` / `text-success-text` (mismo verde de `UiBadge` `color="green"`) |
  | `RECEPTOR_PAGA_ENVIO_PRODUCTOS` | 🛍️💰 Receptor paga envío + producto | `flat-color-icons:shop` + `flat-color-icons:paid` | `bg-purple-bg` / `text-purple-text` (mismo morado de `UiBadge` `color="purple"`) |

- Estado de selección: el botón activo usa su color de fondo sólido (de la tabla) más
  `ring-2 ring-offset-1` en su mismo tono y `aria-checked="true"`; los botones no seleccionados se
  muestran en `bg-white` con borde `border-gray-300`, íconos en tono neutro/atenuado y
  `aria-checked="false"`. `:hover` sobre un botón no seleccionado lo resalta (`hover:bg-slate-50`)
  para dejar claro que es interactivo. Transición corta (`transition-colors`) entre estados, en
  línea con el resto del design system.
- Accesible por teclado: `Tab` entra al grupo (foco en el botón seleccionado o el primero),
  `ArrowLeft`/`ArrowRight` cambia la selección sin necesidad de `Enter`/`Espacio` adicional (patrón
  estándar de radiogroup).

### Importe de cobro condicionado a la modalidad de pago

Solo `RECEPTOR_PAGA_ENVIO_PRODUCTOS` involucra un cobro de producto además del envío; las otras dos
modalidades (`RECEPTOR_PAGA_ENVIO`, `REMITENTE_PAGA_ENVIO`) no tienen nada que cobrar aparte del
envío. Por eso:

- En el frontend, el campo "Importe de cobro" solo se muestra (`v-if`) cuando
  `form.modalidad_pago === 'RECEPTOR_PAGA_ENVIO_PRODUCTOS'`. Al cambiar a una modalidad sin
  producto, el campo se oculta y su valor en el formulario se resetea a `'0'`.
- En el backend, `validarDatos` fuerza `importe_cobro = 0` cuando `modalidad_pago` no es
  `RECEPTOR_PAGA_ENVIO_PRODUCTOS`, sin importar qué valor haya llegado en el payload — regla de
  negocio en el servidor, no solo una cuestión de qué campo se muestra en la UI.

### Cálculo del total del viaje, y por qué reemplaza al campo manual de importe de envío

El "total del viaje" ya no es solo informativo: es el valor de `importe_envio` del pedido. Como el
sistema puede calcularlo automáticamente a partir de la distancia real y las tarifas del tenant, ya
no tiene sentido pedirle al despachador que lo teclee a mano — el campo "Importe de envío" (input
libre) desaparece del formulario. Fórmula:

```
total_sin_redondear = tarifa_banderazo + max(0, distancia_km − km_incluidos_banderazo) × tarifa_km_adicional
importe_envio       = redondearTarifa(total_sin_redondear)   // múltiplo de $5 (sube desde x1.50), mínimo $5
```

- `tarifa_banderazo`, `km_incluidos_banderazo` y `tarifa_km_adicional` son las tres tarifas globales
  del tenant, ya configurables desde la spec 015 (`GET /configuracion`, campos `tarifa_banderazo`,
  `km_incluidos_banderazo` y `tarifa_km_adicional`) pero que esa spec explícitamente dejó sin
  aplicar a ningún cálculo — esta es la primera spec que las usa. El banderazo cubre los primeros
  `km_incluidos_banderazo` kilómetros del trayecto; el kilómetro adicional solo se cobra sobre el
  exceso (`distancia_km − km_incluidos_banderazo`), nunca sobre un valor negativo — si la distancia
  del viaje es menor o igual a los kilómetros incluidos, el cliente paga únicamente el banderazo.
- `distancia_km` es la distancia entre la dirección de recogida y la de entrega, calculada por
  Google Maps (Directions API) cuando ambas direcciones están resueltas (tienen coordenadas). Hoy
  `GoogleProvider.drawRoute()` solo devuelve la distancia como texto formateado por Google
  (`leg.distance.text`, p. ej. `"5.2 km"`) — se extiende para exponer también el valor numérico en
  kilómetros (`leg.distance.value`, que Google entrega en metros, dividido entre 1000), sin quitar
  el texto que ya usa `UiVistaPreviaRuta`.
- Igual que `GET /clientes`, `GET /configuracion` hoy solo es accesible para `AdminCliente`: se le
  agrega el rol `Despachador` únicamente al `GET` (lectura), no al `PUT` de edición de tarifas, que
  sigue siendo exclusivo de `AdminCliente`.
- El bloque solo aparece cuando hay una distancia numérica disponible (ambas direcciones
  resueltas). Mientras falte alguna, no hay `importe_envio` calculado que enviar: el botón "Agendar"
  queda deshabilitado hasta que ambas direcciones estén resueltas. Ya no existe un valor manual de
  respaldo para esos casos.
- El total **sí viaja** en el `POST /pedidos` como `importe_envio` y se persiste en la columna que
  ya existía en `pedidos` para ese campo (no se agrega columna nueva). El despachador ya no puede
  sobrescribir manualmente ese monto — queda 100% determinado por la fórmula. El cálculo se hace en
  el frontend; el backend no recalcula la fórmula (no conoce la distancia que obtuvo Google en el
  navegador), pero sí valida que el importe recibido cumpla la regla de redondeo (ver la sección
  siguiente) y, si cumple, lo guarda tal cual.

### Redondeo del total a múltiplos de $5

El total del viaje nunca lleva centavos: siempre es un múltiplo de $5. La regla:

- Se redondea **una sola vez, sobre el total final** de la fórmula — no el banderazo ni el kilómetro
  adicional por separado. Las tarifas configuradas en la spec 015 pueden seguir teniendo centavos
  (por ejemplo `$8.50` por km); la pantalla de Configuración no cambia ni exige múltiplos de 5.
- Puede subir o bajar. Lo que decide es **cuánto pasa el total del múltiplo de 5 inferior**:
  - menos de **$1.50** → **baja** a ese múltiplo;
  - **$1.50 o más** → **sube** al siguiente múltiplo.

  El corte está en `x1.50` y `x6.50`, no a la mitad del tramo: de los $5 de cada tramo, $1.50 bajan
  y $3.50 suben.

  | Total calculado | Pasa del múltiplo inferior | Importe del viaje |
  |---|---|---|
  | $65.00 | 0.00 | $65 (un múltiplo exacto no cambia) |
  | $65.01 | 0.01 | $65 |
  | $66.00 | 1.00 | $65 |
  | $66.49 | 1.49 | $65 |
  | $66.50 | 1.50 | $70 |
  | $67.00 | 2.00 | $70 |
  | $68.80 | 3.80 | $70 |
  | $63.25 | 3.25 | $65 |
  | $32.00 | 2.00 | $35 |
  | $1.20 | 1.20 | $5 (mínimo) |

- **Mínimo $5**: si el total calculado queda por debajo de $1.50, el viaje cuesta $5 y no $0, para
  que el redondeo nunca produzca un viaje gratis.
- Aplica también cuando la distancia no supera `km_incluidos_banderazo`: el total es el banderazo
  redondeado (un banderazo de $31 da $30; uno de $32 da $35).

**Cálculo en centavos enteros.** Con aritmética de punto flotante, un total que debería ser `66.50`
puede llegar como `66.4999999` y bajar a $65 en vez de subir a $70. Para evitarlo, el total se
convierte primero a centavos enteros y el redondeo opera sobre ese entero (sumar 350 centavos lleva
cualquier total que pase $1.50 o más del múltiplo inferior al tramo siguiente):

```
centavos   = round(total_sin_redondear × 100)
redondeado = floor((centavos + 350) / 500) × 5
importe    = max(5, redondeado)
```

**Una función por lado, con la misma operación.** El Panel calcula en el navegador y WhatsApp
(spec 031) en el servidor, así que la regla existe dos veces y debe dar exactamente el mismo
resultado:

- Frontend: `redondearTarifa(total: number): number` en `frontend/src/lib/tarifa.ts`. `totalViaje`
  de `NuevaEntregaPanel.vue` la aplica como último paso.
- Backend: `TarifaService::importe()` aplica el mismo redondeo como último paso, en lugar del
  `round(..., 2)` actual. Como WhatsApp ya cotiza con ese servicio, hereda la regla sin más cambios.

**El backend valida, no recalcula.** `POST /pedidos` rechaza con `422` un `importe_envio` que no sea
múltiplo de 5 o que sea menor a 5 (`required|numeric|min:5|multiple_of:5`). Así ni un frontend
desactualizado ni una llamada directa a la API pueden guardar un importe como $68.80.

En pantalla, el total se sigue mostrando con el formato de moneda actual (`$70.00`): al ser siempre
múltiplo de 5, los centavos siempre son `00`. Se guarda en la misma columna `importe_envio`
(`decimal`), sin migración.

No es retroactivo: los pedidos ya creados conservan su `importe_envio`.

### Por qué se bloquea la creación cuando falta configurar alguna tarifa

En una ronda anterior, `ConfiguracionController@estadoActual` (spec 015) devolvía `"0"` como valor
por defecto de `tarifa_banderazo`/`tarifa_km_adicional` cuando el `AdminCliente` nunca las había
guardado — indistinguible de haberlas configurado en `0` a propósito. Eso permitía crear pedidos con
`importe_envio` calculado en `0` de forma silenciosa, sin que nadie hubiera decidido esa tarifa.

Se eliminó ese default: `ConfiguracionTenant::obtener()` ya devuelve `null` cuando la clave no
existe (su firma ya lo soporta, `obtener(string $clave, ?string $default = null)`), así que basta con
no pasarle `'0'` como segundo argumento para `tarifa_banderazo`/`tarifa_km_adicional`.
`km_incluidos_banderazo` (esta ronda) no necesita ese cuidado especial: como su validación en el
`PUT` ya rechaza `0` (spec 015), cualquier valor guardado es siempre mayor a cero — basta con
comprobar que no sea `null`. `estadoActual()` tiene un campo `tarifas_configuradas: bool` (`true`
solo si **las tres** claves existen), para que el frontend no tenga que inferirlo comparando contra
`null` en cada consumidor.

`PedidoController@store` valida, antes de crear, que las tres tarifas existan (mismo patrón que
`validarPuedeCrearPedido`, un método privado que corre antes de `validarDatos()`): si falta
cualquiera, responde `422` con un mensaje dirigido al `AdminCliente` ("El administrador del tenant
debe configurar las tarifas antes de poder agendar pedidos"). La validación es solo de creación —
`update()` no la aplica, porque un pedido ya creado con su `importe_envio` guardado no depende de que
la configuración de tarifas se mantenga vigente después.

Como el sistema está en fase beta y todavía no tiene tenants operando, este bloqueo aplica de
inmediato para todos, sin backfill ni período de transición: cualquier tenant que llegue a
configurarse deberá guardar las tres tarifas desde el principio.

En el frontend, `NuevaEntregaPanel.vue` deja de calcular `tarifaBanderazo`/`tarifaKmAdicional` con
`Number(data.tarifa_banderazo) || 0` (ese patrón ya era incapaz de distinguir "no configurada" de
"configurada en 0", porque ambas dan `0` con `||`). En su lugar, lee `tarifas_configuradas` de
`GET /configuracion` y lo guarda en un `ref` aparte, junto con `kmIncluidosBanderazo` (numérico,
leído igual que las otras dos tarifas). `totalViaje` devuelve `null` (oculta el bloque, igual que ya
hace cuando falta `distanceKm`) si `tarifasConfiguradas` es `false`, sin importar que ambas
direcciones estén resueltas; cuando sí están configuradas, calcula
`redondearTarifa(tarifaBanderazo + Math.max(0, distanceKm - kmIncluidosBanderazo) * tarifaKmAdicional)`. El mensaje
que reemplaza al bloque distingue las dos causas posibles ("faltan tarifas por configurar" vs.
"resuelve ambas direcciones") para que el Despachador sepa qué hacer — en el primer caso, la
solución no está en su mano: depende de que el `AdminCliente` configure las tarifas en
`/t/{slug}/panel/configuracion` (spec 015).

### Comunicación por props/emits, no por estado compartido en un módulo aparte

El botón vive en `TenantLayout.vue` (slot `acciones` del menú lateral `UiSidebar`, spec 032) y el
formulario vive en `NuevaEntregaPanel.vue`,
montado por `PanelView.vue`. En vez de un composable con estado "global", el estado "¿está abierto?"
vive en `PanelView.vue` — el único lugar que realmente lo necesita — y viaja hacia abajo como prop y
hacia arriba como evento:

- `TenantLayout.vue` no sabe si el panel está abierto; solo emite `toggle-nueva-entrega` cuando
  detecta un clic o una flecha (y solo renderiza el botón si `tenantAuth.usuario?.rol ===
  'Despachador'`), y recibe `nueva-entrega-abierta` como prop (para pintar `aria-expanded`
  correctamente). También expone (`defineExpose`) un método para que quien lo contenga pueda
  devolverle el foco a su botón.
- `PanelView.vue` es dueño del estado (`ref<boolean>`), escucha el evento de `TenantLayout`, y pasa
  el valor como prop `abierto` a `NuevaEntregaPanel.vue`.
- `NuevaEntregaPanel.vue` recibe `abierto` por prop. Al confirmar "Agendar", hace `POST /pedidos`
  directamente (mismo patrón de `http`, `fieldErrors`, `loading` que usaría cualquier formulario del
  panel), y solo tras la respuesta exitosa emite `agendado` (para que `PanelView` cierre el panel y
  devuelva el foco al botón + del menú lateral) y `cerrar` (Cancelar/Escape, sin guardar). Los errores `422`
  del backend se muestran por campo (`fieldErrors`); un `403` (rol distinto de `Despachador`, caso
  ya cubierto por no mostrar el botón, pero posible si la sesión cambia de rol a mitad de uso)
  muestra un mensaje general y cierra el panel. La carga del catálogo de clientes (`GET /clientes`)
  y de la configuración de tarifas (`GET /configuracion`) ocurre dentro de `NuevaEntregaPanel.vue`
  al montarse, sin estado compartido adicional.

### El deslizamiento se hace con `transform`, no con `v-if`

Si el panel se montara/desmontara con `v-if` según el estado, aparecería y desaparecería de golpe,
sin animación. Por eso el panel está siempre en el DOM (dentro de `PanelView.vue`) y lo único que
cambia es su posición horizontal: `translate-x-0` cuando está abierto y
`translateX(calc(-100% - var(--riel-ocupado)))` cuando está cerrado — su propio ancho más la franja
del menú lateral, para que no asome ningún borde entre los márgenes del riel (spec 032) —, con
`transition: transform 0.4s ease-in-out`.

### Por qué cierra a `ServiciosEnTurno` en vez de taparlo

El panel arranca en `left: var(--riel-ocupado)`, en el mismo lugar que `ServiciosEnTurno` (spec
008), con un ancho mayor (`45%` contra `20%`). Antes simplemente lo tapaba; desde que "Viajes en
turno" se abre y cierra desde el menú lateral (spec 032), abrir Nueva Entrega **lo cierra**, junto
con el detalle de envío, y abrir "Viajes en turno" cierra Nueva Entrega. Así nunca hay dos paneles
encimados en la misma franja, y el icono de cada uno en el menú dice la verdad sobre qué está
abierto. La exclusión la aplica `PanelView.vue`, dueño de los tres paneles. Su `z-index` (35) queda
por debajo del menú lateral (40), que siempre queda visible y utilizable.

### Por qué ocupa toda la altura del navegador

Ya no hay barra superior (spec 032): el panel va de `top: var(--alto-banda)` hasta el borde
inferior, igual que `ServiciosEnTurno`. Su encabezado no necesita relleno superior extra.

## Máquina de estados del pedido (fuente única)

> **Acordada el 2026-11-05.** Esta sección es la única definición de los estados de un pedido: las
> demás specs la citan y, si alguna discrepa, gana esta.

### Fases y estados

Los estados internos se conservan porque de ellos dependen los hitos del mapa, la geocerca y la
simulación. Las pantallas muestran solo el nombre de la fase.

| Fase en pantalla | Estados internos | Quién tiene el viaje |
|---|---|---|
| Pendiente | `PENDIENTE` | Nadie; aún sin ofertas |
| Publicado | `PUBLICADO` | Nadie; ofertado a los conductores |
| En recogida | `TOMADO`, `ARRIBADO` | Un conductor, todavía sin el paquete |
| En entrega | `EN_CAMINO`, `ARRIBADO_A_ENTREGA` | Un conductor, con el paquete |
| En regreso | `EN_REGRESO` | Un conductor, que devuelve el paquete al vendedor (SPEC-031) |
| Completado | `ENTREGADO` (final) | — |
| Cancelado | `CANCELADO` (final) | — |
| Incidencia | `INCIDENCIA` (final) | — |
| Devuelto | `DEVUELTO` (final) | — |

`RECHAZADO` se retira: nada lo dispara hoy. Rechazar una **oferta** (`pedido_ofertas`) sigue
existiendo y no cambia el estado del pedido.

### Transiciones

| Desde | Hacia | Quién | Cuándo |
|---|---|---|---|
| `PENDIENTE` | `PUBLICADO` | Sistema | "Lo antes posible": al crearse. Agendado: 15 minutos antes de `hora_desde` (SPEC-024). Rescate de cola: SPEC-026, RN-04 |
| `PUBLICADO` | `PENDIENTE` | Sistema | Tras 3 rondas de oferta sin aceptación, para asignarlo a mano (SPEC-020, RN-04) |
| `PUBLICADO` | `TOMADO` | Conductor | Acepta el viaje |
| `TOMADO` | `ARRIBADO` | Conductor | Llega al punto de recogida |
| `ARRIBADO` | `EN_CAMINO` | Conductor | Confirma que recogió el paquete |
| `EN_CAMINO` | `ARRIBADO_A_ENTREGA` | Conductor | Llega al punto de entrega |
| `ARRIBADO_A_ENTREGA` | `ENTREGADO` | Conductor | Confirma la entrega |
| `TOMADO`, `ARRIBADO` | `PUBLICADO` | Conductor | Cancela el viaje |
| `PENDIENTE`, `PUBLICADO`, `TOMADO`, `ARRIBADO` | `CANCELADO` | Despachador o AdminCliente | Cancela el viaje |
| `ARRIBADO_A_ENTREGA` | `EN_REGRESO` | Conductor | El comprador no pagó un contra entrega (SPEC-031). Fija `tarifa_regreso` |
| `EN_REGRESO` | `DEVUELTO` | Conductor | Entregó el paquete al vendedor y recibió el pago. Genera comisión y consume 1 viaje |
| `EN_CAMINO`, `ARRIBADO_A_ENTREGA`, `EN_REGRESO` | `INCIDENCIA` | Despachador o AdminCliente | Cierra el viaje por una emergencia |

Cualquier otra combinación responde `422`.

### Reglas de cancelación

- **Solo se cancela en Pendiente, Publicado y En recogida.** Con el paquete encima (En entrega) no
  hay cancelación ni compensación.
- **Si cancela el despachador,** el pedido pasa a `CANCELADO` y desaparece del panel. El registro y
  su historial se conservan.
- **Si cancela el conductor,** el pedido regresa a `PUBLICADO` y lo pueden tomar otros conductores:
  - Se limpia la asignación, el conductor queda libre y `veces_ofertado` vuelve a 0.
  - Su oferta queda `RECHAZADA`: no se le vuelve a ofrecer, salvo que sea el único disponible en la
    reoferta final (SPEC-020, RN-05).
  - No se escribe `fecha_cancelacion`. El hecho queda en `auditoria`, con el conductor y el estado
    del que venía.
- **Cierre por incidencia:** es la única salida de En entrega que no es entregar. El motivo es
  obligatorio. Libera al conductor, avisa a su app, saca el viaje del panel, no consume viaje ni
  genera comisión. No agrega columnas: usa `motivo_cancelacion`, `fecha_cancelacion` y `cancelado_por`,
  y el estado `INCIDENCIA` es lo que lo distingue de una cancelación.

## Reglas de negocio

- `descripcion_paquete` (qué se envía) es **obligatorio** al crear un pedido, en el Panel y en
  WhatsApp: texto de 1 a 150 caracteres, sin espacios sobrantes. La columna admite `null` solo para
  los pedidos creados antes de que existiera (2026-12-14); esos se muestran sin la línea.
- `id_cliente` es opcional: pedido de cliente frecuente (con `id_cliente`, seleccionado en el select
  del panel) o solicitante ocasional (`id_cliente = null`, opción "Ninguno" del select), según el
  caso de uso del spec de base de datos.
- `modalidad_pago` fija los tres casos de pago documentados
  (`RECEPTOR_PAGA_ENVIO`, `REMITENTE_PAGA_ENVIO`, `RECEPTOR_PAGA_ENVIO_PRODUCTOS`), capturados con
  el selector de botones descrito arriba.
- `importe_envio` es **obligatorio**, múltiplo de 5 y al menos 5: ya no tiene un default `0` de
  respaldo, porque siempre llega calculado y redondeado desde el frontend (ver "Cálculo del total del
  viaje, y por qué reemplaza al campo manual de importe de envío" y "Redondeo del total a múltiplos
  de $5"). Nunca lleva centavos. `importe_cobro` no se redondea: sigue siendo numérico
  ≥ 0 con default `0`,
  y el backend lo fuerza a `0` cuando `modalidad_pago` no es `RECEPTOR_PAGA_ENVIO_PRODUCTOS` (ver
  "Importe de cobro condicionado a la modalidad").
- `fecha_servicio` es obligatoria solo si `lo_antes_posible = false`; si es `true`, el backend la
  completa con la fecha del día si no llega ninguna.
- `id_despachador`/`id_conductor`/`id_vehiculo` son opcionales en todo momento — no se capturan en
  el panel deslizante (única superficie de creación de esta spec) y siempre viajan `null`. Asignarlos
  queda fuera de esta spec.
- Crear un pedido (`POST /pedidos`) requiere sesión de `Despachador`; `AdminCliente` y `Conductor`
  reciben `403`.
- Crear un pedido requiere que el tenant tenga configuradas **las tres** tarifas
  (`tarifa_banderazo`, `km_incluidos_banderazo` y `tarifa_km_adicional`, spec 015); si falta
  cualquiera, `POST /pedidos` responde `422`. Para `tarifa_banderazo`/`tarifa_km_adicional`, un
  valor de `0` guardado a propósito por el `AdminCliente` cuenta como "configurada" — solo la
  ausencia total bloquea; `km_incluidos_banderazo` no acepta `0` (spec 015), así que cualquier valor
  guardado cuenta como "configurada". Esta validación aplica solo a la creación, no a `update`.

## Backend (Laravel)

- **Qué se envía (2026-12-14)**: migración tenant que agrega `descripcion_paquete`
  (`string(150)`, `nullable`, después de `telefono_solicitante`) a `pedidos`. `PedidoController@store`
  la valida `required|string|max:150` (con `trim`), `CreacionPedidoService` la guarda, y
  `PedidoResource` la expone. El detalle del envío en el Panel la muestra junto a quien recibe.
- **Sin migraciones nuevas en esta ronda**: la eliminación de `latitud_recogida`,
  `longitud_recogida`, `latitud_entrega` y `longitud_entrega` de `pedidos` ya está migrada; el total
  del viaje no agrega columnas.
- **Modelo** `App\Models\Tenant\Pedido`: sin cambios en esta ronda (`$table = 'pedidos'`,
  `$primaryKey = 'id_pedido'`, `casts()` para fechas/horas/booleano/decimales, relaciones
  `belongsTo` a `Cliente`, `Despachador`, `Conductor`, `Vehiculo`).
- **Resource** `App\Http\Resources\Tenant\PedidoResource`: sin cambios (expone las columnas más
  nombres derivados de las relaciones).
- **Controlador** `App\Http\Controllers\Tenant\ConfiguracionController` (spec 015): `estadoActual()`
  no usa `'0'` como default de ninguna de las tres tarifas (responde `null` cuando el `AdminCliente`
  nunca las configuró) y expone el campo `tarifas_configuradas: bool` (`true` solo si
  `tarifa_banderazo`, `km_incluidos_banderazo` y `tarifa_km_adicional` existen las tres en
  `configuraciones_tenant`); `update()` valida `km_incluidos_banderazo` con `gt:0` (rechaza `0`),
  a diferencia de las otras dos tarifas, que siguen aceptando `min:0`.
- **Controlador** `App\Http\Controllers\Tenant\PedidoController`:
  - `store(Request $request)`: antes de `validarDatos()`, un nuevo método privado
    `validarTarifasConfiguradas()` (mismo patrón que `validarPuedeCrearPedido()`) verifica que
    `ConfiguracionTenant::obtener(BANDERAZO)`, `obtener(KM_INCLUIDOS)` y `obtener(KM_ADICIONAL)` no
    sean `null`; si falta cualquiera, lanza `ValidationException` (`422`) con un mensaje dirigido al
    `AdminCliente`. No se aplica a `update()`.
  - `store(Request $request)` / `validarDatos()`: `fecha_servicio` pasa de `required` fijo a
    validación manual (mismo patrón que las horas): obligatoria solo si `lo_antes_posible` es
    `false`; si es `true` y no llega, se completa con `now()->toDateString()` antes de guardar.
    `importe_envio` se valida con `required|numeric|min:5|multiple_of:5`: ya no hay campo manual en
    el frontend que pueda dejarlo vacío, así que si no llega se rechaza con `422` en vez de asumir
    `0`; y como siempre llega redondeado, un importe con centavos, que no sea múltiplo de 5 o menor a
    5 también se rechaza con `422`. `importe_cobro` se fuerza a `0` cuando `modalidad_pago` no es
    `RECEPTOR_PAGA_ENVIO_PRODUCTOS`, sin importar qué llegue en el payload. `id_cliente` sigue
    validándose igual (`nullable|integer|exists:clientes,id_cliente`). Sigue siendo el único método
    consumido por el frontend de esta spec (`NuevaEntregaPanel.vue`).
  - `index(Request $request)`, `show(Pedido $pedido)`, `update(Request $request, Pedido $pedido)`,
    `cambiarEstado(Request $request, Pedido $pedido)`: sin cambios, se conservan como capacidad de
    API sin consumidor propio en esta spec.
  - Todas las mutaciones registran `Auditoria` (`ALTA`/`EDICION`/`CAMBIO_ESTADO`) sobre
    `tabla_afectada = 'pedidos'`.
- **Servicio** `App\Services\TarifaService` (lo usa WhatsApp, spec 031): `importe()` sustituye su
  `round(..., 2)` final por `redondear()`, el redondeo a múltiplo de $5, calculado en centavos enteros
  y con mínimo de 5 (ver "Redondeo del total a múltiplos de $5"). `vigentes()` no cambia.
- **Rutas** (`routes/api.php`): se agrega el rol `Despachador` a las rutas de solo lectura de
  clientes y configuración; el resto de esos módulos sigue exclusivo de `AdminCliente`.

  ```php
  // Bloque exclusivo de AdminCliente: gestión de clientes, direcciones y configuración
  Route::middleware(['throttle:tenant-usuarios', 'rol.tenant:AdminCliente'])->group(function () {
      Route::post('/clientes', [ClienteController::class, 'store']);
      Route::put('/clientes/{cliente}', [ClienteController::class, 'update']);
      Route::patch('/clientes/{cliente}/estado', [ClienteController::class, 'cambiarEstado']);

      Route::post('/clientes/{cliente}/direcciones', [DireccionClienteController::class, 'store']);
      Route::put('/clientes/{cliente}/direcciones/{direccion}', [DireccionClienteController::class, 'update']);
      Route::delete('/clientes/{cliente}/direcciones/{direccion}', [DireccionClienteController::class, 'destroy']);

      Route::put('/configuracion', [ConfiguracionController::class, 'update']);

      // ... resto de rutas exclusivas de AdminCliente sin cambios (usuarios, despachadores,
      // conductores, vehículos, conductor-vehiculo, zonas-cobertura, show/index de clientes y
      // direcciones si ya vivían aquí antes de esta ronda)
  });

  // Lectura de clientes/configuración: ahora también accesible al Despachador (para el select de
  // "Cliente frecuente" y el cálculo del total del viaje)
  Route::middleware(['throttle:tenant-usuarios', 'rol.tenant:AdminCliente,Despachador'])->group(function () {
      Route::get('/clientes', [ClienteController::class, 'index']);
      Route::get('/clientes/{cliente}', [ClienteController::class, 'show']);
      Route::get('/clientes/{cliente}/direcciones', [DireccionClienteController::class, 'index']);
      Route::get('/clientes/{cliente}/direcciones/{direccion}', [DireccionClienteController::class, 'show']);

      Route::get('/configuracion', [ConfiguracionController::class, 'show']);

      Route::get('/pedidos', [PedidoController::class, 'index']);
      Route::get('/pedidos/{pedido}', [PedidoController::class, 'show']);
      Route::put('/pedidos/{pedido}', [PedidoController::class, 'update']);
      Route::patch('/pedidos/{pedido}/estado', [PedidoController::class, 'cambiarEstado']);
  });

  // Creación: exclusiva de Despachador
  Route::middleware(['throttle:tenant-usuarios', 'rol.tenant:Despachador'])->group(function () {
      Route::post('/pedidos', [PedidoController::class, 'store']);
  });
  ```

  `GET /pedidos/recursos` sigue sin existir (eliminado en la ronda anterior, sin consumidor).

## Frontend (Vue 3)

- **`components/ui/UiAddressAutocomplete.vue`**: agrega un estado interno de "dirección resuelta"
  que se activa al emitir `select` con coordenadas no nulas y se desactiva si el usuario vuelve a
  escribir; cuando está activo, muestra un ícono de check junto al input. Se usa en ambos campos de
  dirección del panel (recogida y entrega).
- **`components/ui/UiModalidadPagoSelector.vue`**: sin cambios en esta ronda.
- **`services/maps/types.ts`**: `RouteResult` gana un campo numérico `distanceKm: number` junto al
  `distance`/`duration` de texto ya existentes.
- **`services/maps/BaseProvider.ts`** / **`GoogleProvider.ts`**: `drawRoute()` calcula `distanceKm`
  a partir de `leg.distance.value` (metros, devuelto por Directions API) dividido entre 1000, sin
  quitar los campos de texto que ya usa `UiVistaPreviaRuta`.
- **`lib/tarifa.ts`** (nuevo): exporta `redondearTarifa(total: number): number`, que convierte a
  centavos enteros, redondea a múltiplo de $5 (baja si pasa menos de $1.50 del múltiplo inferior,
  sube desde $1.50) y aplica el mínimo
  de 5. Es la contraparte de `TarifaService::importe()` en el backend y debe dar el mismo resultado
  para el mismo total. Se prueba en `lib/__tests__/tarifa.test.ts` con la tabla de ejemplos de
  "Redondeo del total a múltiplos de $5".
- **`layouts/TenantLayout.vue`**: sin cambios en esta ronda (prop `nuevaEntregaAbierta`, evento
  `toggle-nueva-entrega`, visibilidad condicionada a ruta y rol, foco automático,
  `focusNuevaEntrega()` expuesto).
- **`views/tenant/panel/PanelView.vue`**: sin cambios en esta ronda.
- **`components/panel/NuevaEntregaPanel.vue`**:
  - Nuevo campo `id_cliente` en el formulario (select "Cliente frecuente", opcional, primera opción
    "Ninguno / solicitante ocasional"), poblado con `GET /clientes` (clientes activos) al montar el
    componente.
  - Al cambiar la selección del cliente: autocompleta `nombre_solicitante`/`telefono_solicitante`
    siempre; pide `GET /clientes/{id}/direcciones` y, si hay exactamente una, autocompleta
    `direccion_recogida` (y sus coordenadas si la dirección las tiene) — ver "Selección de cliente
    frecuente" en Decisión técnica.
  - Nombre y teléfono del solicitante pasan de `grid grid-cols-1 gap-4` a
    `grid grid-cols-1 sm:grid-cols-2 gap-4`.
  - `fecha_servicio`: el `<input type="date">` deja el atributo `required` fijo; se envuelve en
    `v-if="!form.lo_antes_posible"`, igual que ya pasa con las horas.
  - Se elimina el `<input>` manual de "Importe de envío": ese campo deja de existir en el
    formulario y en el objeto `form`.
  - `importe_cobro`: se envuelve en
    `v-if="form.modalidad_pago === 'RECEPTOR_PAGA_ENVIO_PRODUCTOS'"`; al ocultarse, su valor vuelve
    a `'0'`.
  - Nuevo bloque "Total del viaje" (reemplaza al antiguo input de importe de envío): se calcula en
    el propio componente (sin store ni composable con estado compartido) a partir de `distanceKm`
    (obtenido de `UiVistaPreviaRuta`/`drawRoute` cuando ambas direcciones están resueltas) y las
    tres tarifas leídas de `GET /configuracion` al montar
    (`redondearTarifa(tarifaBanderazo + Math.max(0, distanceKm - kmIncluidosBanderazo) * tarifaKmAdicional)`,
    con `redondearTarifa` importada de `lib/tarifa.ts`). Muestra solo el importe redondeado. Solo
    se muestra cuando hay `distanceKm` disponible **y** `tarifas_configuradas` es `true`, y su valor
    alimenta directamente `form.importe_envio` (se recalcula cada vez que cambia `distanceKm`).
  - Al leer `GET /configuracion`, guarda `tarifas_configuradas` (booleano de la respuesta) en un
    `ref` aparte de los valores numéricos de tarifa (`tarifaBanderazo`, `kmIncluidosBanderazo`,
    `tarifaKmAdicional`) — ya no se infiere con `Number(data.tarifa_banderazo) || 0` (ese patrón no
    distinguía "no configurada" de "configurada en 0").
  - El botón "Agendar" se deshabilita mientras `distanceKm` no esté disponible **o**
    `tarifas_configuradas` sea `false`, ya que en ambos casos no hay `importe_envio` calculado que
    enviar. El mensaje junto al bloque distingue las dos causas: "Resuelve ambas direcciones..." si
    falta `distanceKm`, o un mensaje indicando que faltan tarifas por configurar (acción que le
    corresponde al `AdminCliente`, no al Despachador) si `tarifas_configuradas` es `false`.
  - Sigue recibiendo `abierto` por prop, haciendo `POST /pedidos` al agendar (el payload ahora sí
    incluye `importe_envio` con el total calculado; las coordenadas siguen sin viajar) y emitiendo
    `agendado`/`cerrar`.
- **No existen** `ListaPedidosView.vue`, `CrearPedidoView.vue` ni `EditarPedidoView.vue`, ni las
  rutas `/t/:slug/panel/pedidos`, `/t/:slug/panel/pedidos/crear`, `/t/:slug/panel/pedidos/:id/editar`,
  ni un ítem "Pedidos" en el menú lateral de `TenantLayout.vue`.

## Fuera de alcance

- Listado, edición y cambio de estado de un pedido ya creado, vía cualquier UI — el backend los
  soporta (`index`/`show`/`update`/`cambiarEstado`), pero ninguna vista de esta spec los expone.
  Dónde vive esa funcionalidad (¿`ServiciosEnTurno`? ¿una spec nueva?) queda pendiente de definir.
- Tablas `pedido_asignaciones` y `pedido_estados` (bitácora e historial de intentos de asignación).
- Motor de asignación automática (radio de búsqueda, expiración, oferta al siguiente conductor).
- Validación de disponibilidad/conflicto de horario al asignar conductor o vehículo.
- Interacción del conductor con el pedido (app móvil).
- Selects de despachador/conductor/vehículo, así como latitud/longitud, en la creación — las
  coordenadas son solo vista previa local y entrada del cálculo del total del viaje, nunca se
  envían ni se guardan.
- Buscador o paginado en el select de "Cliente frecuente" — carga la lista completa de clientes
  activos.
- Elegir manualmente entre varias direcciones guardadas de un cliente cuando tiene más de una — solo
  se autocompleta cuando hay exactamente una.
- Persistir cualquier campo de distancia (`distancia_km`) en el pedido — solo `importe_envio` (el
  resultado del cálculo) se guarda; la distancia en sí sigue siendo solo un valor en memoria del
  frontend.
- Redondear el cargo extra por cambio de destino (`CambioEnvioService`): es otra regla, con su propio
  cálculo sobre la tarifa por km, y sigue llevando centavos. El redondeo a múltiplos de $5 aplica solo
  al total del viaje (`importe_envio`).
- Exigir múltiplos de 5 en las tarifas configuradas (spec 015): se redondea el total, no las tarifas.
- Recalcular el `importe_envio` de pedidos ya creados con la regla de redondeo.
- Gestión de clientes o de sus direcciones desde el panel de Despachador — el nuevo acceso es de
  solo lectura (`GET`), para poblar el select; crear/editar clientes o direcciones sigue siendo
  exclusivo de `AdminCliente` en su propia pantalla.
- Mostrar el botón "Nueva Entrega" en otras páginas del tenant fuera de `/panel`, o para roles
  distintos de `Despachador`.
- Cualquier estado compartido en un módulo aparte o store de Pinia dedicada — el esquema de
  props/emits alcanza.
- Layout específico para mobile en el resto del panel deslizante (fuera del selector de modalidad
  de pago y de la fila de nombre/teléfono, que sí son responsivos por requisito explícito de esta
  spec).

## Criterios de aceptación

1. `POST /api/v1/t/{slug}/pedidos` sin sesión responde `401`; con sesión de `Conductor` o
   `AdminCliente` responde `403`; con `Despachador` responde `201`.
2. `POST` sin campos requeridos responde `422`.
3. `POST` con `lo_antes_posible: false` y sin `hora_desde`/`hora_hasta` responde `422`; también
   responde `422` si `lo_antes_posible: false` y no llega `fecha_servicio`.
4. `POST` con `lo_antes_posible: true` y sin `fecha_servicio` responde `201` y el pedido creado
   queda con `fecha_servicio` igual a la fecha del día.
5. `POST` con `modalidad_pago` distinta de `RECEPTOR_PAGA_ENVIO_PRODUCTOS` y con `importe_cobro`
   distinto de cero en el payload responde `201`, pero el pedido creado queda con
   `importe_cobro = 0`.
6. `POST` con datos válidos crea el pedido con `numero_pedido` autogenerado (`PED-######`),
   `estado: PENDIENTE`, sin columnas de latitud/longitud, `id_despachador`/`id_conductor`/
   `id_vehiculo` en `null`, y registra `Auditoria` con `accion = ALTA`.
7. `GET /pedidos/recursos` no existe (`404`).
8. `GET /clientes`, `GET /clientes/{cliente}` y `GET /clientes/{cliente}/direcciones` responden
   `200` con sesión de `Despachador` (antes solo `AdminCliente`); `POST`/`PUT`/`PATCH` sobre
   clientes o direcciones siguen respondiendo `403` con sesión de `Despachador`.
9. `GET /configuracion` responde `200` con sesión de `Despachador`; `PUT /configuracion` sigue
   respondiendo `403` con sesión de `Despachador`.
10. En `/t/{slug}/panel`, el menú lateral muestra el botón + de "Nueva Entrega" solo cuando la
    sesión activa es de `Despachador`; con sesión de `AdminCliente` en la misma ruta, el botón no
    aparece.
11. Ninguna ruta del frontend expone `/t/:slug/panel/pedidos` (ni `/crear` ni `/:id/editar`); el
    menú lateral no incluye un ítem "Pedidos".
12. Al activar el botón, el panel se desliza desde la izquierda, a partir del borde del menú
    lateral, hasta cubrir el 45% del ancho del viewport, con una transición de 0.4s, y cierra
    "Viajes en turno" y el detalle de envío si estaban abiertos; ocupa toda la altura del navegador
    (debajo de la banda de "Modo prueba" en TEST), con el menú lateral visible por encima.
13. Activar el botón de nuevo, o "Cancelar", o `Escape` con el foco dentro del formulario, desliza el
    panel de regreso fuera de la pantalla, sin que asome ningún borde junto al menú lateral, y
    devuelve el foco al botón +.
14. Con el foco en el botón, `ArrowRight`/`ArrowDown` abre el panel y mueve el foco al primer campo.
15. El formulario muestra un select "Cliente frecuente" poblado con los clientes activos del tenant.
    Elegir uno autocompleta nombre y teléfono del solicitante; si ese cliente tiene exactamente una
    dirección guardada, también autocompleta la dirección de recogida; si tiene cero o varias, la
    dirección de recogida no se toca. Los campos autocompletados siguen siendo editables.
16. Nombre del solicitante y teléfono del solicitante se muestran en una misma fila en escritorio.
17. Al resolver una dirección (recogida o entrega) contra Google Maps, aparece un ícono de check
    junto al campo correspondiente; si el usuario vuelve a editar el texto, el ícono desaparece.
18. Con "lo antes posible" marcado (default), el campo de fecha de servicio no se muestra y no es
    obligatorio; al desmarcarlo, el campo de fecha aparece y vuelve a ser obligatorio, junto con
    ambas horas.
19. En el formulario, `modalidad_pago` se captura con `UiModalidadPagoSelector`: 3 botones con
    ícono, texto y color diferenciado por opción; el botón activo muestra un estado de selección
    claro (`aria-checked="true"`, fondo sólido y anillo); `ArrowLeft`/`ArrowRight` mueve la
    selección entre los tres; el grupo se ve y usa bien tanto en escritorio (fila) como en móvil
    (columna).
20. El campo "Importe de cobro" solo se muestra cuando la modalidad de pago es "Receptor paga envío
    + producto"; al cambiar a cualquiera de las otras dos modalidades, el campo se oculta.
21. Cuando ambas direcciones están resueltas, se muestra un bloque "Total del viaje" con el importe
    calculado (`tarifa_banderazo + max(0, distancia_km − km_incluidos_banderazo) ×
    tarifa_km_adicional`, usando las tarifas configuradas del tenant) y redondeado a múltiplo de $5,
    sin centavos ni desglose, y ese valor es el que viaja
    como `importe_envio` en el `POST /pedidos`; mientras falte alguna dirección, el bloque no se
    muestra y el botón "Agendar" queda deshabilitado, porque no hay `importe_envio` que enviar.
22. El formulario no muestra ni envía campos de latitud/longitud; ya no existe un campo manual de
    "Importe de envío" — `UiVistaPreviaRuta` sigue funcionando con coordenadas obtenidas solo del
    autocompletado o de una dirección guardada del cliente, sin persistirlas.
23. `POST` sin `importe_envio` en el payload responde `422`.
24. `POST` con datos válidos guarda `importe_envio` con el mismo valor numérico que mostraba el
    bloque "Total del viaje" al momento de agendar.
25. "Agendar" con horario fijo y sin ambas horas, o sin fecha, o con "hasta" antes de "desde",
    muestra un error y no cierra el panel; con alguna dirección sin resolver (sin `distanceKm`, y
    por lo tanto sin `importe_envio` calculado), el botón "Agendar" está deshabilitado; con datos
    válidos, crea el pedido vía `POST /pedidos`, limpia el formulario y cierra el panel.
26. Con el tenant sin `tarifa_banderazo`, sin `km_incluidos_banderazo` o sin `tarifa_km_adicional`
    configuradas, `POST /pedidos` (con sesión de `Despachador` y el resto de los datos válidos)
    responde `422`; con las tres configuradas (aunque `tarifa_banderazo`/`tarifa_km_adicional` valgan
    `0` a propósito), responde `201`.
27. `GET /configuracion` responde `tarifa_banderazo`/`km_incluidos_banderazo`/`tarifa_km_adicional`
    en `null` cuando el `AdminCliente` nunca las configuró, y `tarifas_configuradas: false`; al
    configurar las tres, responde con los valores numéricos y `tarifas_configuradas: true`.
28. `PUT /configuracion` (spec 015) con `km_incluidos_banderazo: 0` responde `422`; con un valor
    mayor a cero, responde `200` y persiste el valor.
29. En el panel, con el tenant sin tarifas configuradas, aunque ambas direcciones estén resueltas
    (con `distanceKm` disponible), el bloque "Total del viaje" no se muestra, aparece un mensaje
    indicando que faltan tarifas por configurar, y "Agendar" está deshabilitado.
30. Con `distancia_km` menor o igual a `km_incluidos_banderazo`, el "Total del viaje" es igual a
    `tarifa_banderazo` redondeado a múltiplo de $5 (no se cobra kilómetro adicional).
31. `redondearTarifa()` (frontend) y `TarifaService::redondear()` (backend) dan el mismo resultado
    para cada total de la tabla de ejemplos: $65.00 → $65, $65.01 → $65, $66.00 → $65,
    $66.49 → $65, $66.50 → $70, $67.00 → $70, $68.80 → $70, $63.25 → $65, $32.00 → $35 y
    $1.20 → $5.
32. `POST /pedidos` con `importe_envio` que no es múltiplo de 5 (por ejemplo `68.80` o `67`) o menor
    a 5 responde `422`; con `70` responde `201`.
33. Una cotización por WhatsApp (spec 031) devuelve el mismo importe redondeado que mostraría el
    Panel para la misma distancia y las mismas tarifas.
34. Los pedidos creados antes de este cambio conservan su `importe_envio` sin redondear.
35. `POST /pedidos` sin `descripcion_paquete`, vacío o con más de 150 caracteres responde `422`;
    con "un pastel" responde `201` y el pedido lo guarda. En el panel, "Agendar" no se habilita
    mientras el campo esté vacío.
36. Pint y ESLint/Prettier corren sin errores; `php artisan test` y `npm run test:unit` pasan.

## Supuestos asumidos (registro completo)

1. Alcance limitado a la creación (tabla 08) — listado, edición, cambio de estado, tablas 09/10 y el
   motor de asignación automática quedan para specs futuras.
2. No existe menú "Pedidos", ni `ListaPedidosView.vue`, `CrearPedidoView.vue` ni
   `EditarPedidoView.vue` como páginas propias — decisión de producto, no una omisión temporal.
3. La creación de pedidos es exclusiva del rol `Despachador`; `AdminCliente` pierde el acceso que
   tenía en la versión anterior de esta spec (ya no puede crear pedidos por ningún medio dentro de
   este alcance).
4. `GET /pedidos/recursos` se elimina por no tener consumidor. El select de "Cliente frecuente" de
   esta ronda usa `GET /clientes` (spec 06), no revive `recursos()`.
5. Los endpoints `index`/`show`/`update`/`cambiarEstado` se conservan en el backend tal como estaban
   en la spec original, aunque hoy no los consume ninguna vista — se asume que son la base para una
   funcionalidad futura, no código muerto a eliminar.
6. `numero_pedido` autogenerado por el backend, formato `PED-######`.
7. Sin `DELETE` — un pedido se cancela, no se borra (aunque el cambio de estado en sí queda fuera de
   la UI de esta spec).
8. El botón "Nueva Entrega" es el + del menú lateral (`UiSidebar`, slot `acciones`, spec 032), no
   vive dentro de la página del Panel, y solo se muestra cuando la ruta activa es `/panel` **y** el
   rol de la sesión es `Despachador`. *(2026-12-16, spec 032 v1.1)* Además hay un segundo acceso
   sobre el mapa: el botón verde "🚚 Nuevo envío", arriba a la derecha, que abre este mismo panel con
   las mismas reglas y no se ve mientras el panel está abierto (spec 032, sección 4 ter y RN-11).
9. La comunicación entre el botón (menú lateral) y el formulario se hace con props/emits a través
   del árbol de componentes (`TenantLayout` ⇄ `PanelView` ⇄ `NuevaEntregaPanel`), sin ningún estado
   compartido en un módulo aparte.
10. El panel deslizante (`transform: translateX`, transición `0.4s ease-in-out`) arranca en el borde
    del menú lateral y cubre el 45% del viewport al abrirse, ocupando toda la altura del navegador
    (el menú lateral se mantiene visualmente por encima). Abrirlo cierra `ServiciosEnTurno` y el
    detalle de envío, y abrir `ServiciosEnTurno` lo cierra a él (spec 032).
11. El foco inicial al entrar a `/panel` como Despachador se posiciona sobre el botón + del menú
    lateral; no hay tratamiento especial para pantallas angostas en el resto del panel deslizante.
12. Latitud/longitud se elimina de formulario, validación, modelo, resource, API y tabla; las
    coordenadas que devuelve el autocompletado de direcciones (o una dirección guardada de cliente
    con coordenadas) se mantienen solo como estado local del componente, para alimentar la vista
    previa de ruta y el cálculo en memoria del total del viaje — nunca se envían al backend.
13. `UiModalidadPagoSelector.vue` es un componente reutilizable, usa íconos ya soportados por el
    proyecto (`@iconify/vue` + colección `flat-color-icons`) y los mismos tokens de color que ya usa
    `UiBadge` (`info`/`success`/`purple`), sin introducir una paleta nueva.
14. El requisito de verse bien "en escritorio y en móvil" aplica al selector de modalidad de pago y
    a la fila de nombre/teléfono del solicitante; no implica revisar ni corregir el resto del layout
    mobile del panel deslizante.
15. El select de "Cliente frecuente" solo lista clientes con `estado` activo, carga la lista
    completa (sin buscador ni paginado en el frontend), y es opcional — "Ninguno / solicitante
    ocasional" mantiene `id_cliente = null`.
16. El autocompletado de dirección de recogida a partir de un cliente frecuente solo ocurre cuando
    ese cliente tiene **exactamente una** dirección guardada; con cero o varias, no se autocompleta
    ninguna dirección. La dirección de entrega nunca se autocompleta desde el cliente. Todos los
    campos autocompletados (nombre, teléfono, dirección) siguen siendo editables.
17. El Despachador gana acceso de **solo lectura** a `GET /clientes`, `GET /clientes/{cliente}`,
    `GET /clientes/{cliente}/direcciones(/{direccion})` y `GET /configuracion` — la gestión
    (crear/editar/cambiar estado) de clientes, direcciones y tarifas sigue siendo exclusiva de
    `AdminCliente`.
18. El indicador visual de "dirección resuelta" (ícono de check) aplica tanto a dirección de
    recogida como de entrega, se agrega como estado interno de `UiAddressAutocomplete.vue`
    (reutilizable por otros consumidores futuros), y se desactiva si el usuario vuelve a editar el
    texto del campo.
19. `fecha_servicio` es obligatoria solo si `lo_antes_posible = false`; si es `true` y no llega, el
    backend la completa con la fecha del día del servidor al guardar. El campo se oculta en el
    frontend cuando "lo antes posible" está marcado.
20. `importe_cobro` solo se captura (frontend) y se respeta (backend) cuando `modalidad_pago` es
    `RECEPTOR_PAGA_ENVIO_PRODUCTOS`; en cualquier otro caso queda forzado a `0` tanto en la UI como
    en el servidor, sin importar qué llegue en el payload.
21. El "total del viaje" se calcula como
    `tarifa_banderazo + max(0, distancia_km − km_incluidos_banderazo) × tarifa_km_adicional`,
    usando las tres tarifas configurables de la spec 015 (que esa spec dejó explícitamente sin
    aplicar) y la distancia numérica entre recogida y entrega obtenida de Google Directions API (se
    extiende `RouteResult`/`GoogleProvider` para exponer `distanceKm` además del texto ya existente).
    Ya no es puramente informativo: es el valor que se envía como `importe_envio` en el
    `POST /pedidos` y se persiste en la columna que ya existía para ese campo (no requiere ninguna
    migración nueva). El campo manual de "Importe de envío" desaparece del formulario, y "Agendar"
    queda deshabilitado mientras el cálculo no esté disponible. El resultado de esa fórmula se
    redondea antes de mostrarse y enviarse (supuesto 30).
22. `km_incluidos_banderazo` es el mínimo de kilómetros que ya cubre el banderazo: si la distancia
    del viaje es menor o igual a ese valor, el cliente paga únicamente el banderazo — el kilómetro
    adicional solo se cobra sobre el exceso, nunca sobre un valor negativo.
23. "No hay tarifa configurada" significa que el `AdminCliente` nunca guardó valor para esa clave en
    `configuraciones_tenant` (fila inexistente). Para `tarifa_banderazo`/`tarifa_km_adicional`, un
    `0` explícito cuenta como "configurada" (no se distingue de la ausencia por su valor, sino por la
    existencia de la fila). `km_incluidos_banderazo` no acepta guardarse en `0` (spec 015): cualquier
    valor guardado es mayor a cero, así que ahí basta con comprobar que la fila exista. El bloqueo de
    creación de pedidos aplica si falta **cualquiera** de las tres tarifas.
24. El bloqueo se implementa en ambas capas — `POST /pedidos` responde `422` en el backend, y el
    botón "Agendar" queda deshabilitado con mensaje explicativo en el frontend — sin depender solo
    de la UI para impedir la creación.
25. El frontend detecta la falta de tarifas a partir del mismo `GET /configuracion` que
    `NuevaEntregaPanel.vue` ya consume al montarse (campo `tarifas_configuradas`, que ahora exige las
    tres claves), sin agregar ningún endpoint nuevo.
26. No se agrega ninguna pantalla nueva para resolver el bloqueo: el `AdminCliente` ya cuenta con la
    pestaña "Tarifas" de `/t/{slug}/panel/configuracion` (spec 015).
27. El bloqueo no afecta pedidos ya creados previamente sin tarifas configuradas (sin migración de
    datos retroactiva) ni al `update()` de un pedido existente — solo a la creación (`store()`).
28. El mensaje de error que ve el `AdminCliente`/`Despachador` cuando falta configurar alguna tarifa
    sigue siendo genérico ("el administrador del tenant debe configurar las tarifas antes de poder
    agendar pedidos"), sin nombrar cuál de las tres falta específicamente.
29. Como el sistema está en fase beta y no tiene tenants reales operando todavía, el bloqueo por
    `km_incluidos_banderazo` faltante aplica de inmediato para todos, sin backfill ni período de
    transición.
30. El total del viaje se redondea una sola vez, sobre el resultado final de la fórmula, a un
    múltiplo de $5: si pasa menos de $1.50 del múltiplo inferior baja a él, y si pasa $1.50 o más
    sube al siguiente (corte en `x1.50` y `x6.50`); un múltiplo exacto no cambia; y el mínimo es $5.
    Nunca lleva centavos.
31. Las tarifas configuradas (spec 015) pueden llevar centavos y no se redondean ni se validan como
    múltiplos de 5; tampoco se redondean `importe_cobro` ni el cargo extra por cambio de destino. La
    comisión del conductor (spec 030) se calcula sobre el `importe_envio` ya redondeado y puede
    llevar centavos (25 % de $70 = $17.50).
32. El redondeo se calcula en centavos enteros para evitar errores de punto flotante, con la misma
    operación en `redondearTarifa()` (frontend) y `TarifaService::importe()` (backend), para que el
    Panel y WhatsApp (spec 031) den siempre el mismo importe.
33. El backend no recalcula el total del Panel, pero valida que `importe_envio` sea múltiplo de 5 y
    al menos 5. El redondeo no es retroactivo.
</content>

---

## Cambios por la spec 045 (tarifa nocturna, 2026-12-15)

> Detalle completo en [`045-tarifa-nocturna.md`](045-tarifa-nocturna.md). Esta sección cambia lo
> dicho arriba en "Cálculo del total del viaje" y en el supuesto 33.

- **Fórmula.** Si la flotilla tiene la tarifa nocturna encendida y el momento del envío cae en su
  horario, la fórmula usa `tarifa_nocturna_banderazo` y `tarifa_nocturna_km_adicional` en lugar de
  las de día. `km_incluidos_banderazo` y el redondeo a múltiplos de $5 no cambian. El momento es la
  hora de captura para "lo antes posible" y `fecha_servicio` + `hora_desde` para un programado, en
  la hora del centro de México.
- **El total lo calcula el servidor.** `NuevaEntregaPanel.vue` deja de calcular `totalViaje` con las
  tarifas de `GET /configuracion`: pide el precio a `POST /pedidos/cotizar` con la distancia medida y
  el momento del envío. `POST /pedidos` recibe además `distancia_km`, recalcula el importe y responde
  `422` con el precio nuevo si no coincide con el enviado. Esto reemplaza el supuesto 33 ("el
  backend no recalcula el total del Panel").
- **Marca.** `pedidos.tarifa_nocturna` (booleano, `false` por defecto) se guarda al crear el pedido
  y no cambia después.
- **Etiqueta.** La lista de envíos y `DetalleEnvioPanel.vue` muestran "Nocturna" en los pedidos con
  la marca.
- **Máquina de estados.** Sin cambios. La tarifa de regreso sigue siendo un porcentaje de
  `importe_envio`, que ya es el nocturno cuando aplica.
- **Cargo extra (spec 022).** Usa el kilómetro adicional nocturno si el pedido tiene la marca, sin
  importar la hora del cambio.

## Cambios por la spec 046 (modificar ruta con autorización, 2026-12-16)

> Detalle completo en [`046-modificar-ruta-con-autorizacion.md`](046-modificar-ruta-con-autorizacion.md).
> Esta sección cambia lo dicho arriba sobre editar un pedido.

- **Editar ya no cambia direcciones ni precio.** `PUT /pedidos/{pedido}` responde `422`
  `USA_MODIFICAR_RUTA` si trae dirección o coordenadas de recogida o de entrega, `importe_envio` o
  `tarifa_nocturna` distintos a los guardados, en **cualquier** estado (046, RN-63). Agenda,
  contactos, referencias y qué se envía se siguen editando como hoy. Todo cambio de dirección pasa por
  **Modificar ruta**, que pide la autorización del cliente por WhatsApp.
- **`importe_envio` puede subir después de creado**, solo por un cambio de ruta autorizado, y nunca
  baja (046, RN-17 y RN-18). La comisión y la tarifa de regreso se siguen calculando sobre él.
- **Máquina de estados.** Sin estados nuevos. Mientras hay un cambio de ruta pendiente, el servidor
  bloquea "Recogí el paquete" (`ARRIBADO → EN_CAMINO`) si cambia la recogida, y `→ ENTREGADO` y
  `→ EN_REGRESO` si cambia la entrega (046, RN-49). El bloqueo termina al vencer, rechazarse o
  retirarse la solicitud.
- **Columnas nuevas en `pedidos`:** `version_ruta`, `distancia_ruta_km`, `km_consolidados`,
  `punto_consolidado`, `minutos_estimados`, `nombre_contratante`, `telefono_contratante`,
  `adicional_receptor` y `adicional_acuerdo` (046, §8.2). Solo se agregan; ninguna existente cambia.
- **Solicitante, distinto del receptor.** `nombre_solicitante`/`telefono_solicitante` siguen siendo
  los datos de **quien recibe**, como dice esta spec. Quien contrata el servicio (el "solicitante" de
  la 046, que autoriza los cambios de ruta) es el cliente registrado; con cliente "Ninguno", el
  formulario pide además **Nombre del solicitante** y **WhatsApp del solicitante**, ambos opcionales,
  que se guardan en `nombre_contratante`/`telefono_contratante` sin crear un cliente (046, RN-02 a
  RN-04).
- **Modalidades de pago.** No cambian. Lo que el repartidor cobra al recoger y al entregar lo calcula
  el servidor (`cobro_conductor`, 046, RN-30).

## Ventana "Nuevo envío" (versión 2026-12-17)

> Aprobada por el dueño el 2026-12-17. **Reemplaza** al panel deslizante "Nueva Entrega" descrito
> arriba: donde esta sección contradiga lo anterior, gana esta. Lo que no se menciona aquí (campos,
> obligatoriedad, máquina de estados, publicación, ofertas, avisos) sigue igual. Toca también la spec
> 032 v1.2, la 045 v1.1 y la 016 (sección "Cambios del 2026-12-17").

### Qué cambia, en corto

- El botón verde "🚚 Nuevo envío" del mapa **y** el + del menú abren una **ventana al centro de la
  pantalla**, con el mismo armado que "Modificar ruta" (spec 046, §7.1): mapa a la izquierda y campos
  a la derecha.
- El precio ya no se calcula solo mientras se captura: se calcula al pulsar **"Calcular envío"**, lo
  mide el **servidor** por calles, y la ruta se dibuja en el mapa.
- Se agregan cuatro protecciones que el panel no tenía: zona de cobertura real, precio sellado,
  dirección y ubicación siempre de acuerdo, y programados a futuro.
- El cliente frecuente se busca por nombre o teléfono.

### Decisiones

| # | Decisión |
|---|---|
| NE-01 | Una sola forma de crear envíos en el Panel: la ventana. El botón verde y el + la abren; `NuevaEntregaPanel.vue` se retira. |
| NE-02 | Armado idéntico a Modificar ruta: fondo oscurecido, ventana de 90 % del alto y hasta `max-w-6xl`, esquinas `rounded-2xl`, mapa en 3/5 a la izquierda con leyenda abajo, campos en 2/5 a la derecha con encabezado, cuerpo con desplazamiento y botones fijos abajo. En pantallas angostas (menos de `md`) el mapa se oculta. |
| NE-03 | "Calcular envío" va al final, en los botones de abajo: **Cancelar · Calcular envío · Agendar envío**. |
| NE-04 | El cálculo lo hace el servidor con la misma medición que WhatsApp y la app (`RutaService::medirConTrazo`): mismo viaje, mismo precio en los tres canales. |
| NE-05 | El Panel valida la zona de cobertura real (polígonos), como WhatsApp y la app. |
| NE-06 | El precio viaja **sellado**: el cálculo devuelve un sello firmado y "Agendar" solo guarda ese precio para esos puntos y ese horario. |
| NE-07 | Los marcadores se arrastran; al soltarlos se actualiza el texto de la dirección con Google (Geocoding). |
| NE-08 | Escribir a mano sobre una dirección ya ubicada borra su ubicación hasta elegir otra sugerencia. |
| NE-09 | Un programado empieza al menos 15 minutos después de ahora (la misma regla que ya tenía editar). |
| NE-10 | Cliente frecuente con buscador; si el cliente tiene varias direcciones, se elige cuál es la recogida. |
| NE-12 | *(2026-12-17, tercera versión)* Las búsquedas de direcciones del Panel van en **sesiones de Places**, como en la app de clientes (spec 035, RN-48): las teclas de una búsqueda y la dirección elegida se cobran como una sola sesión. La sesión empieza con la primera búsqueda, termina al elegir una sugerencia y se cierra sola tras 3 minutos sin teclear. Aplica al campo compartido `UiAddressAutocomplete`, así que también a Modificar ruta (spec 046, §7.1). Para quien captura no cambia nada. |
| NE-11 | *(2026-12-17, segunda versión)* El **Teléfono de quien recibe** es un número mexicano de 10 dígitos, como ya lo exigen la app y WhatsApp. Se aceptan espacios, guiones, paréntesis y +52, 52 o 521 delante; se guarda con solo los 10 dígitos. Aplica al crear, no al editar. *Nota (2026-12-17, cuarta versión):* ese teléfono también sirve para avisarle por WhatsApp a quien recibe cuando el envío va en camino, si la flotilla lo enciende (spec 031, D30, RN-81 a RN-89). |

### Ventana

- **Encabezado:** "Nuevo envío", el icono de ayuda del tutorial 04 y una ✕ para cerrar.
- **Campos** (columna derecha, en este orden), con las mismas reglas de obligatoriedad de esta spec y
  de la 046:
  1. **Cliente frecuente** (buscador, ver abajo).
  2. Sin cliente: **Nombre del solicitante** y **WhatsApp del solicitante**, opcionales (046, RN-04).
  3. **Nombre de quien recibe** y **Teléfono de quien recibe**.
  4. **Qué se envía** (obligatorio, máx. 150).
  5. **Dirección de recogida** y **Dirección de entrega**, con las sugerencias de Google limitadas a
     la cobertura (spec 016).
  6. **Lo antes posible** (marcado por defecto). Desmarcado: **Fecha**, **Hora desde** y **Hora
     hasta**, debajo de la casilla. La fecha no deja elegir días pasados.
  7. **Modalidad de pago** (las tres tarjetas) e **Importe de cobro** si es "+ producto".
  8. **Resumen del cálculo** (cuando lo hay).
- **Botones fijos abajo:** Cancelar, "Calcular envío" (oscuro, como "Recalcular ruta") y "Agendar
  envío" (color de acento).
- **Cerrar** (Cancelar, ✕ o `Escape`): lo capturado se conserva mientras no se recargue la página,
  como hacía el panel. Al cerrar, el foco vuelve al botón que la abrió (el verde o el +).
- Abrir la ventana cierra Viajes en turno y el Detalle (spec 032, RN-08).

### Mapa

- Al abrir se centra en la zona de cobertura (el centro de `cobertura_bounds`) o, sin zonas, en el
  centro por defecto del mapa.
- Al elegir cada dirección aparece su marcador: **verde** (`#22C55E`) la recogida, **rojo**
  (`#EF4444`) la entrega, los mismos colores de Modificar ruta, y el mapa se centra en él.
- Los marcadores se **arrastran**. Al soltarlos se pide a Google la dirección de ese punto y se
  escribe en su campo; si Google no devuelve nada, se escribe "Ubicación en el mapa (lat, lng)" y el
  punto sigue valiendo.
- Tras "Calcular envío" se dibuja la ruta en **morado** (`#7C3AED`) con el trazo que devolvió el
  servidor (sin volver a pedirlo a Google) y el mapa se encuadra para mostrarla completa.
- Leyenda abajo a la izquierda: "● Recogida", "● Entrega", "— Ruta del envío" y, mientras no hay
  cálculo, "Arrastra un punto para ajustarlo".

### Dirección y ubicación siempre de acuerdo (NE-08)

- Elegir una sugerencia fija texto y ubicación juntos.
- Escribir sobre el campo después de eso **borra la ubicación** de ese punto: desaparece su
  marcador, la ✓ y el cálculo. Hay que elegir otra sugerencia o arrastrar un marcador.
- Arrastrar un marcador fija la ubicación y reescribe el texto (NE-07).
- Así no se puede agendar un envío cuyo texto diga una calle y cuya ubicación sea otra.

### Cliente frecuente (NE-10)

- Un buscador: al escribir 2 o más letras busca por nombre o teléfono en `GET /clientes?search=…`
  (solo clientes activos) y muestra hasta 15 resultados con nombre y teléfono. Ya no hay lista fija.
- "Ninguno / solicitante ocasional" sigue siendo la opción por defecto y se puede volver a ella con
  una ✕ junto al cliente elegido.
- Al elegir un cliente se piden sus direcciones:
  - **Una:** se pone como recogida, con su ubicación si la tiene.
  - **Varias:** aparece "Recoger en:" con sus direcciones para elegir una; al elegir se pone como
    recogida.
  - **Ninguna**, o sin ubicación guardada: la recogida se captura a mano.
- Volver a "Ninguno" no borra la recogida ya puesta.

### Calcular envío

- Se habilita con las dos ubicaciones y, si es programado, fecha y hora desde.
- Antes de llamar al servidor el navegador revisa el horario: "hora hasta" posterior a "hora desde" y
  el inicio al menos 15 minutos después de ahora.
- Llama a `POST /t/{slug}/pedidos/calcular` (ver Backend). Mientras espera, el botón dice
  "Calculando…".
- **Resumen** con la respuesta: distancia (km, un decimal), tiempo estimado (min), "Incluye tarifa
  nocturna" si aplica, y **Total del viaje** grande.
- **Errores**, en texto bajo el resumen:
  - Fuera de zona: "La recogida está fuera de la zona de servicio." (o "La entrega…").
  - Sin ruta: "No encontramos una ruta por calles entre los dos puntos."
  - Sin tarifas: "El administrador del tenant debe configurar las tarifas antes de poder agendar
    pedidos."
  - Horario: el mensaje del campo.
- **El cálculo se vuelve viejo** si cambia cualquier ubicación, "lo antes posible", la fecha o la
  hora desde: se borran el resumen, el sello y la línea morada, y hay que volver a calcular. Los demás
  campos (nombres, teléfonos, qué se envía, modalidad, importe de cobro) no lo invalidan.

### Agendar envío

- Se habilita con un cálculo vigente, los obligatorios llenos y nada enviándose.
- Manda `POST /t/{slug}/pedidos` con los mismos campos de siempre (los nombres internos no cambian:
  `nombre_solicitante`/`telefono_solicitante` son de quien recibe, `*_contratante` del solicitante),
  más el `sello` del cálculo.
- Si el servidor responde que el precio cambió o que el cálculo venció, se borra el cálculo, se
  muestra el mensaje y hay que volver a calcular.
- Al terminar bien: la ventana se cierra, el formulario se limpia y el envío entra solo a "Viajes en
  turno" por `pedido.creado` (sin cambios).

### Backend (Laravel)

- **`POST /t/{slug}/pedidos/calcular`** (`PedidoController@calcular`), en el bucket de lectura del
  Panel, rol `AdminCliente,Despachador`:
  - Recibe `recogida {lat, lng}`, `entrega {lat, lng}`, `lo_antes_posible`, `fecha_servicio`,
    `hora_desde`, `hora_hasta`.
  - Valida el horario (hasta > desde; inicio ≥ ahora + 15 min) con `422` por campo.
  - Usa `CotizacionPedidoService` con zona (`ZonaServicio::cubrePunto`), tarifas del momento
    (spec 045) y `RutaService::medirConTrazo` para obtener km, minutos y trazo en una sola consulta.
  - Responde `distancia_km`, `minutos`, `importe_envio`, `tarifa_nocturna`, `trazo` (puntos) y
    `sello`; o `422` con `motivo` (`FUERA_DE_ZONA` + `punto`, `SIN_RUTA`, `SIN_TARIFAS`) y su
    mensaje.
- **Sello del Panel** (`SelloCalculoPanel`, nombre propuesto): mismo mecanismo que el de la app
  (`Crypt` con la `APP_KEY`, spec 035 RN-23). Guarda flotilla, puntos (6 decimales),
  `lo_antes_posible`, fecha y hora desde, km, importe, si es nocturna, cuándo se calculó y vence a
  los 10 minutos.
- **`POST /pedidos`** exige `sello`:
  - Sello alterado o de otra flotilla: `422` "Vuelve a calcular el envío." Se liga a la flotilla y
    no al usuario: cualquier persona del rol operativo de la flotilla puede agendar con él.
  - Vencido: `422` "El cálculo venció. Vuelve a calcular el envío."
  - Puntos u horario distintos a los sellados: `422` "Cambiaste la ruta o el horario. Vuelve a
    calcular el envío."
  - Precio respetado 5 minutos (spec 045, RN-12): pasado ese tiempo, si el horario de tarifa (día o
    noche) ya no es el sellado, `422` con el precio nuevo.
  - Con el sello bueno guarda `importe_envio`, `tarifa_nocturna`, `distancia_ruta_km` y
    `minutos_estimados` del sello (no los que mande el navegador).
  - Un programado con inicio a menos de 15 minutos: `422` `hora_desde`.
  - Sin `sello` (una pestaña vieja): `422` "Actualiza la página para usar el nuevo formulario."
- **`GET /clientes`** acepta `estado=Activo` para que el buscador no muestre inactivos.
- **Se retira** `POST /pedidos/cotizar` (spec 045, RN-17): solo lo usaba el panel que se retira. Sus
  pruebas se reemplazan por las de `calcular`.
- Sin migraciones: `distancia_ruta_km` y `minutos_estimados` ya existen (spec 046).

### Frontend (Vue 3)

- **Nuevo `components/panel/NuevoEnvioModal.vue`**: la ventana completa.
- **`MapService`/`GoogleProvider`:** método nuevo `reverseGeocode(lat, lng)` con
  `google.maps.Geocoder`, que devuelve la dirección formateada o `null`.
- **`UiAddressAutocomplete.vue`:** emite `select` con ubicación nula cuando se escribe sobre una
  dirección ya resuelta (NE-08). Lo usa también Modificar ruta, que gana la misma protección.
- **`PanelView.vue`:** monta `NuevoEnvioModal` para el rol operativo y la muestra con `v-show`, para
  que lo capturado no se pierda al cerrarla; el mapa se crea la primera vez que se abre. El botón
  verde y el + la abren; quita `NuevaEntregaPanel`.
- **Se retiran** `NuevaEntregaPanel.vue` y `UiVistaPreviaRuta.vue` (solo los usaba el panel).

### Reglas

- **RN-NE-01.** Solo se agenda con un cálculo del servidor vigente y sellado.
- **RN-NE-02.** Ninguna ubicación fuera de la zona de servicio se agenda desde el Panel.
- **RN-NE-03.** El texto de cada dirección corresponde a su ubicación (NE-07, NE-08).
- **RN-NE-04.** Un programado empieza al menos 15 minutos después de ahora y termina después de
  empezar.
- **RN-NE-06.** *(NE-11)* `POST /pedidos` rechaza un `telefono_solicitante` que no dé 10 dígitos
  (`TelefonoMexicano::diezDigitos`) con "El teléfono de quien recibe debe tener 10 dígitos." y
  guarda los 10 dígitos. La ventana lo revisa también al pulsar "Agendar envío". `PUT /pedidos/{id}`
  no cambia: un envío viejo con un teléfono mal escrito se sigue pudiendo editar. Los envíos que ya
  existen no se tocan. El campo lleva `inputmode="tel"`, máximo 20 caracteres y la indicación "10
  dígitos".
- **RN-NE-07.** *(NE-12)* `UiAddressAutocomplete` pide las sugerencias con `{ sesion: true }`. La
  sesión de `GoogleProvider` termina al resolver la dirección elegida y caduca a los 3 minutos sin
  búsquedas; la siguiente búsqueda abre otra. Con la sesión, la búsqueda se limita además a México
  (`includedRegionCodes`), sin cambio visible porque ya se limita a la zona de la flotilla.
- **RN-NE-05.** Los demás comportamientos del alta (rol operativo, tarifas configuradas, qué se envía
  obligatorio, publicación, ofertas, avisos, `pedido.creado`) no cambian.

### Criterios de aceptación

1. El botón verde y el + abren la misma ventana, al centro, con el mapa a la izquierda y los campos
   a la derecha; Viajes en turno y el Detalle se cierran.
2. Al elegir recogida y entrega aparecen los marcadores verde y rojo.
3. "Calcular envío" dibuja la ruta morada, encuadra el mapa y muestra distancia, tiempo, total y, si
   aplica, "Incluye tarifa nocturna".
4. Cambiar una dirección, arrastrar un marcador, o cambiar "lo antes posible", la fecha o la hora
   desde borra el cálculo y la línea; "Agendar envío" se desactiva hasta volver a calcular.
5. Al arrastrar un marcador, el campo muestra la dirección del nuevo punto.
6. Escribir sobre una dirección ya elegida quita su marcador y su ✓.
7. Una dirección fuera de la zona muestra "… está fuera de la zona de servicio" y no deja agendar.
8. Un programado a menos de 15 minutos, o con "hasta" antes de "desde", no se calcula ni se agenda.
9. El buscador encuentra clientes activos por nombre o teléfono, más allá de los primeros 15; un
   cliente con varias direcciones deja elegir la recogida.
10. "Agendar envío" crea el envío con el precio calculado; un sello alterado, vencido o de otros
    puntos se rechaza.
11. El envío aparece en "Viajes en turno" sin recargar y se publica como antes ("lo antes posible"
    al momento, programados 15 minutos antes).
12. `Escape`, ✕ y Cancelar cierran sin perder lo capturado; el foco vuelve al botón que la abrió.
13. Pint, las pruebas del backend, ESLint, Prettier y la revisión de tipos corren sin errores.
14. *(NE-11)* Un teléfono de quien recibe con menos o más de 10 dígitos muestra "El teléfono de quien
    recibe debe tener 10 dígitos." y no se agenda; `+52 (461) 123-4567` se acepta y se guarda como
    `4611234567`. Editar un envío viejo con un teléfono mal escrito sigue funcionando.
15. *(NE-12)* Las búsquedas de recogida y entrega (y las de Modificar ruta) van con token de sesión;
    la sesión se cierra al elegir y tras 3 minutos sin teclear. Las sugerencias son las mismas que
    antes. En unos días baja en Google Cloud el número de consultas de autocompletado del Panel.

## Cambios por la spec 031 versión 1.9 (indicaciones y notas, 2026-12-18)

Sale del primer pedido real por WhatsApp (PED-000047): las indicaciones del cliente no llegaron al repartidor. Detalle en spec 031, RN-123 a RN-128.

- **RN-IN-01.** `pedidos.referencias_recogida` y `pedidos.referencias_entrega` suben de 255 a 500 caracteres y en pantalla se llaman "Indicaciones": dónde es y qué hacer en ese punto. Los llenan el bot de WhatsApp, la app de clientes y el Panel.
- **RN-IN-02.** La ventana "Nuevo envío" agrega un campo opcional "Indicaciones" debajo de cada dirección (500 caracteres).
- **RN-IN-03.** Tabla nueva `pedido_notas`: `id_nota`, `id_pedido`, `texto` (500), `origen` (`CLIENTE` o `DESPACHADOR`), `id_usuario` (nulo si es del cliente), fechas. Las notas se agregan después de crear el pedido y no se editan ni se borran; se purgan con el pedido.
- **RN-IN-04.** `contacto_recogida_nombre` y `contacto_recogida_telefono` (ya existen) los llena también el bot en "Recibir" (spec 031, RN-105) y se muestran al repartidor y en la ficha del viaje.

### Criterios de aceptación

1. Un envío del Panel con indicaciones de 500 caracteres se guarda completo; uno de 501 se rechaza con mensaje.
2. Una nota agregada a un pedido aparece con su hora y su origen, y las anteriores no cambian.

## Horario: hoy o mañana, de 15 en 15 (versión 2026-12-20)

**Historia de usuario.** Casi ningún cliente pide un envío para dentro de 5, 6, 7 u 8 días. Al
programar basta con **hoy o mañana**, y la hora se elige de **15 en 15 minutos**. Así un restaurante
que tarda 15 minutos en preparar una comida puede pedir el envío ya o "dentro de 15 minutos".

Aplica en **todo el sistema**: la ventana "Nuevo envío" del Panel, la app de clientes (spec 035 v1.9)
y el bot de WhatsApp (spec 031 v1.13). La app del repartidor no programa envíos.

### Decisiones

| ID | Decisión |
|---|---|
| HP-01 | Solo **Hoy** y **Mañana**; desaparece el calendario. |
| HP-02 | La hora sale de una **lista de 15 en 15** (:00, :15, :30, :45). Desaparece "Hora hasta". |
| HP-03 | Anticipación mínima de **15 minutos en todas partes** (antes la app y WhatsApp pedían 30). |
| HP-04 | La lista solo trae horas **dentro del horario de atención** de la flotilla, en todas partes. Sin horario configurado, la flotilla atiende las 24 horas. |
| HP-05 | La hora final es la elegida más la **ventana de la flotilla** (`ventana_programado_min`, 60 por defecto), como ya hacían la app y WhatsApp. Si pasaría de medianoche, se corta en 23:59. |
| HP-06 | Fuera del horario de atención, "Lo antes posible" aparece apagado en el Panel, como en la app (spec 035, RN-29). |
| HP-07 | La publicación no cambia: un programado sale a los repartidores 15 minutos antes de su hora (spec 024). Uno "dentro de 15 minutos" se publica casi al crearse. |
| HP-08 | Los envíos ya agendados para dentro de 3 días o más se respetan como están. Editar un envío (`PUT /pedidos/{id}`) no cambia. |

Adiciones técnicas aprobadas: (1) el servidor revisa las mismas reglas por su cuenta; (2) la hora es la
del servidor en la zona de la flotilla, no la de la computadora; (3) la lista se actualiza sola y una
hora que ya pasó se quita con aviso; (4) cambiar el día o la hora vuelve a pedir el cálculo (tarifa
nocturna, spec 045); (5) WhatsApp redondea hacia adelante (spec 031, RN-160).

### Ventana "Nuevo envío"

El punto 6 de la ventana queda así:

- **Lo antes posible**, marcado por defecto. Fuera del horario de atención está apagado y debajo dice
  "Fuera del horario de atención (horario): solo se puede programar."
- Desmarcado: **Día**, con dos botones **Hoy** y **Mañana** (Hoy elegido), y **Hora**, una lista.
  - Las horas se ven con am y pm: "1:30 pm", "12:00 am" (medianoche). Por dentro se siguen
    mandando y guardando en 24 horas (`13:30`).
  - Con Hoy, cada hora dice cuánto falta: "1:30 pm (en 23 min)". Con Mañana, solo la hora.
  - Sin horas para hoy (ya cerró, o faltan menos de 15 minutos para cerrar), **Hoy** aparece apagado
    y queda elegido **Mañana**.
  - Cambiar de día vacía la hora.
- La lista se pide al abrir la ventana y cada 5 minutos mientras está abierta. Cada 30 segundos se
  quitan las horas que ya no cumplen los 15 minutos; si la elegida desaparece, el campo se vacía y
  dice "Esa hora ya no está disponible, elige otra."
- Cambiar "lo antes posible", el día o la hora borra el cálculo (ya pasaba con la fecha y la hora).

### Reglas

- **RN-NE-08.** `Programacion` (`app/Support/Programacion.php`) es la única fuente de las reglas de un
  programado, para el Panel, la app y WhatsApp: hoy o mañana en `app.timezone_operacion`, minutos en
  :00/:15/:30/:45, al menos `ANTICIPACION_MINUTOS` (15) después de ahora y dentro de
  `HorarioAtencion::abiertoEn`. Reemplaza `PedidoController::MINUTOS_ANTICIPACION_PROGRAMADO` y
  `CotizacionApp::MINUTOS_MINIMOS_PROGRAMADO` / `DIAS_MAXIMOS_PROGRAMADO`.
- **RN-NE-09.** `POST /pedidos/calcular` y `POST /pedidos` rechazan "lo antes posible" fuera del
  horario de atención con `422` en `lo_antes_posible`.
- **RN-NE-10.** `GET /t/{slug}/pedidos/horas-programables` (rol operativo, bucket de lectura del Panel)
  responde `ahora_ms`, `anticipacion_min`, `ventana_min`, `abierto_ahora`, `horario` y `dias`: `hoy` y
  `manana`, cada uno con su `fecha` y sus `horas` (`hora`, `inicio_ms`) ya filtradas por horario y
  anticipación. La pantalla calcula el desfase entre su reloj y `ahora_ms` y filtra con la hora del
  servidor.
- **RN-NE-11.** Al crear, el navegador ya no manda `hora_hasta`; el servidor la pone con
  `Programacion::horaHasta`. Un error de día va en `fecha_servicio` ("Solo se puede programar para hoy
  o mañana."); uno de hora, en `hora_desde` ("Elige una hora de la lista (de 15 en 15 minutos).",
  "Esa hora ya no está disponible, elige otra." o "Elige una hora dentro del horario: …").
- **RN-NE-12.** `PUT /pedidos/{id}` sigue pidiendo `hora_desde` y `hora_hasta` y no aplica estas
  reglas: los envíos que ya existen se respetan.

### Frontend

- `lib/horasProgramables.ts`: lectura de la respuesta, horas vigentes y "en 23 min". Pruebas en
  `lib/__tests__/horasProgramables.test.ts`.
- `composables/useHorasProgramables.ts`: pide la lista, la recarga cada 5 minutos y filtra cada 30
  segundos. Lo usan `NuevoEnvioModal.vue` y `PasoDetalles.vue` de la app.

### Criterios de aceptación

1. Al desmarcar "Lo antes posible" aparecen **Hoy**, **Mañana** y la lista de horas; no hay
   calendario ni "Hora hasta".
2. A las 13:07, con horario de 8:00 a 20:00, la primera hora de hoy es "1:30 pm (en 23 min)" y la
   última "7:45 pm"; mañana va de "8:00 am" a "7:45 pm".
3. Después de las 19:45, Hoy está apagado y queda Mañana.
4. Con la ventana abierta, una hora que ya no cumple los 15 minutos desaparece sola; si era la
   elegida, se vacía con aviso.
5. Fuera del horario, "Lo antes posible" está apagado y el servidor lo rechaza.
6. Un envío programado a las 12:15 guarda `hora_hasta` 13:15 (ventana de 60).
7. El servidor rechaza pasado mañana, una hora como 13:10, una hora con menos de 15 minutos de
   anticipación y una fuera del horario, aunque se manden a mano.
8. Cambiar el día o la hora borra el cálculo y hay que volver a calcular.
9. Editar un envío viejo con fecha lejana sigue funcionando.

## Cambios por la spec 048 (envío de comida por WhatsApp, 2026-12-20)

Implementado el 2026-12-20, sin desplegar. El detalle vive en la spec tenant/048.

- **Forma de pago nueva** `REMITENTE_PAGA_ENVIO_PRODUCTOS` en `pedidos.modalidad_pago` (migración del
  enum en los 4 tenants): quien entrega paga el envío y al que recibe se le cobra un producto. El
  repartidor adelanta `importe_cobro − importe_envio` al recoger (o nada, si el producto vale lo
  mismo o menos que el envío, y quien entrega paga la diferencia) y cobra `importe_cobro` al entregar.
  Ejemplo: comida $250, envío $50 → entrega $200 al recoger y cobra $250.
- **Regreso:** si el que recibe no paga, quien entrega le paga al repartidor lo adelantado, el envío y
  la tarifa de regreso ($200 + $50 + $15 = $265 en el ejemplo). Con promoción de envío gratis no hay
  descuento ni envío en el regreso (spec 048, RN-27).
- En esta versión solo nace por WhatsApp. El Panel (ventana "Nuevo envío" y `UiModalidadPagoSelector`)
  **no** la ofrece para crear; la muestra en la lista y el detalle como "Remitente paga envío ·
  cobrar producto" y la conserva al editar (la validación de `PedidoController` la acepta en una
  edición de un pedido que ya la tiene).
- `importe_envio` sigue siendo la ganancia del viaje y la base de la comisión; `importe_cobro` nunca
  se suma a ella.
- **Programación:** un pedido de comida agendado usa las mismas reglas de "Horario: hoy o mañana, de
  15 en 15", pero su hora sale de la hora en que estará lista la comida redondeada **hacia atrás**
  (spec 048, RN-20).
- `clientes.nombre_negocio` (nuevo, opcional): el Panel muestra al cliente como "Ariana · Pizza Dely"
  cuando lo tiene.
