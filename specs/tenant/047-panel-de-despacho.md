# SPEC-047 — Panel de Despacho (rediseño total de la interfaz del tenant)

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-047 |
| Módulo | Layout del tenant, Panel, bandeja de WhatsApp |
| Versión | 1.2 (2026-12-18: mensajes del despachador al repartidor por la app, sección 14; 2026-12-19: audios del cliente en la bandeja, por la spec 031 v1.10) · 1.3 (2026-12-19: indicaciones y conversación solo en el Detalle del envío) · 1.4 (2026-12-21: agente de logística en Configuración y en la bandeja, por la spec 050; implementada) · 1.5 (2026-12-21: teléfonos de prueba del agente, por la spec 031 v1.17; desplegada 603043c) · 1.6 (2026-12-21: el motivo "Envío de comida: lo atiende el bot" en Ver detalle, por la spec 031 v1.18; sin implementar) · 1.7 (2026-12-22: avisos del agente por eventos, por la spec 050 §5.8; implementada, sin desplegar) · 1.8 (2026-12-22: primeros pasos y sin saldo, por la spec 051; sin implementar) · 1.9 (2026-12-23: Viajes en turno más angosta y "+" redondo; implementada) · 1.10 (2026-12-23: mensajes al repartidor desde su globo, sin envío; implementada) · 1.11 (2026-12-26: botón 💬 con contador y lista de mensajes de repartidores; implementada en la misión M3, sin desplegar) · 1.12 (2026-12-26: un solo chat entre despacho y cada repartidor; implementada en la misión M5, sin desplegar) |
| Estado | Aprobada el 2026-12-17 (5 partes descritas por imagen, con sus asunciones y adiciones aprobadas; 2 pendientes y 5 puntos abiertos decididos en la Fase 0). Sin implementar |
| Depende de | SPEC-006 (pedidos y máquina de estados, ventana "Nuevo envío"), SPEC-008 (Viajes en turno y detalle), SPEC-023 (Flotilla), SPEC-027 (Panel reactivo), SPEC-031 (bandeja de WhatsApp), SPEC-032 (menú lateral), SPEC-033 (colores e iniciales del conductor), SPEC-034 (modo automático), SPEC-039 (bitácora de estados), SPEC-044 (promociones), SPEC-045 (tarifa nocturna), SPEC-046 (cambios de ruta) |
| Versiona | SPEC-032 → 1.3, SPEC-008 (versión 2026-12-17), SPEC-027 → 1.3, SPEC-034 → 1.2, SPEC-031 → 1.8 (D31). SPEC-038: solo nota |

---

## 1. Historia de usuario

Como despachador (o administrador de flotilla en el papel de despachador), quiero una sola pantalla
de despacho donde vea a la vez los viajes que nadie ha tomado, el mapa, los viajes que ya van en
camino con sus etapas y el chat de WhatsApp, para atender la operación sin abrir y cerrar paneles.

## 2. Objetivo

Cambiar por completo el aspecto del tenant tomando como referencia la imagen general "Panel de
Despacho": barra superior morada, menú lateral de solo íconos y, en el Panel, cuatro piezas
acomodadas sin taparse: **Viajes en turno** arriba a la izquierda, el **mapa en un recuadro** al
centro, el **chat "WhatsApp IA"** a la derecha y **Viajes tomados** abajo.

## 3. Alcance

**Incluye:**

1. Barra superior morada (parte 1).
2. Menú lateral de solo íconos (parte 2).
3. Tarjeta "Viajes en turno" (parte 3).
4. Sección "Viajes tomados" con ficha e hitos (parte 4).
5. Panel de chat "WhatsApp IA" con archivos e imágenes (parte 5).
6. El acomodo del Panel (sección 6) y la versión para celular de todo lo anterior.

**No incluye:**

- **La Flotilla** (spec 023): queda fuera del rediseño. Solo se muda dentro del recuadro del mapa
  (D-17); por dentro no cambia.
- **El mapa por dentro**: motos, globos, rutas, controles y comportamiento siguen como están (spec
  009, 023, 026, 033). Solo cambia su contenedor (D-15).
- La ventana "Nuevo envío" y la ventana "Modificar ruta": no cambian.
- El layout de ADMIN_CENTRAL.
- El bot de WhatsApp: "WhatsApp IA" es solo el nombre del panel; el bot sigue igual (el análisis
  con Gemini sigue en pausa).
- Fotos de repartidores: no existen; se usan iniciales (D-29).

## 4. Decisiones

### Barra superior (parte 1)

| # | Decisión |
|---|---|
| D-01 | Vuelve una barra superior, morada oscura, a todo lo ancho, en **todas** las pantallas del tenant. Reemplaza la D-08 de la spec 032 ("sin barra superior") |
| D-02 | De izquierda a derecha: logo Moto Panda, línea divisoria, ícono de monitor con "Panel de Despacho", control de la flotilla (D-03), saldo de viajes (D-05), ícono de WhatsApp (D-06) y usuario (D-08) |
| D-03 | El control de la flotilla es un punto de color + "Flotilla: {nombre}" + el modo escrito ("· Automático", "· Manual", "· Pausado") + una flechita. Punto verde = automático, gris = manual, rojo = pausado solo. Reemplaza al botón "Automático" del pie del menú (spec 034 v1.2) |
| D-04 | "Flotilla: {nombre}" es solo el nombre de la flotilla en la que estás, no un selector. La flechita abre un menú colgado de la barra con el interruptor y la bitácora del modo automático (el contenido del diálogo de hoy, con su botón de ayuda de tutorial "08"). Solo el AdminCliente mueve el interruptor |
| D-05 | El **saldo de viajes** de la flotilla (spec 007 y 027 v1.2) sube de la píldora del mapa a la barra, junto al control de la flotilla: "37 viajes", con el mismo cambio de color y "Sin viajes disponibles" en cero o negativo. Sigue sin bloquear nada |
| D-06 | El ícono de WhatsApp lleva un globo rojo con las conversaciones que esperan a una persona (spec 031, RN-55). Con 0 no se ve. Abre el panel de chat desde cualquier pantalla (D-35). Es el **único** acceso a WhatsApp: no hay menú "Conversaciones" |
| D-07 | **No hay campana** ni centro de avisos |
| D-08 | El usuario se ve como un círculo con iniciales (no hay fotos), su rol ("Administrador", "Despachador") y debajo la **ciudad de la flotilla** (`tenants.ciudad`). Si la flotilla no tiene ciudad, el segundo renglón no aparece. Su flechita abre un menú con nombre, correo, **Cambiar contraseña** y **Cerrar sesión** |
| D-09 | **Espectador** (ADMIN_CENTRAL dentro de una flotilla): ve la barra igual, con el control de la flotilla de solo lectura (la bitácora se abre, el interruptor sale deshabilitado), el chat de solo lectura (sin caja de escribir, sin clip y sin pegar), y en el usuario dice **"Espectador / {ciudad}"** con un menú que solo tiene **Salir** (lo mismo que el Salir de hoy). El aviso "Modo espectador — solo lectura" de abajo al centro se queda como está |

### Menú lateral (parte 2)

| # | Decisión |
|---|---|
| D-10 | El riel es **solo de íconos** y **no se abre**: sin botón de abrir y cerrar, sin nombres al lado. Reemplaza D-01, D-02 y D-03 de la spec 032 |
| D-11 | Al pasar el mouse o el foco del teclado por un ícono aparece su nombre en un globo (tooltip) a la derecha |
| D-12 | El riel es fijo (sticky): pegado a la izquierda, debajo de la barra y a todo lo alto; no se mueve con el scroll |
| D-13 | Fondo del mismo morado oscuro que la barra, íconos blancos, el activo resaltado en morado, como la moto de la imagen. Sin logo: el logo ya está en la barra |
| D-14 | Salen del riel: Cerrar menú, Nueva Entrega (+), Viajes en turno, el botón Automático, **Conversaciones** y todo el pie del usuario. Quedan, en este orden y con los íconos y reglas de rol de hoy: Panel, Clientes, Usuarios, Despachadores (si la flotilla usa despachadores), Conductores, Solicitudes de registro, Promociones (si Moto Panda las habilitó), Pendientes por cambios de ruta (si la flotilla tiene la spec 046 encendida), Tutoriales y, separada y fija abajo, **Configuración** (AdminCliente → Configuración; los demás → Cambiar contraseña) |

### Acomodo del Panel

| # | Decisión |
|---|---|
| D-15 | El mapa ya no va de borde a borde: va en un **recuadro** con esquinas redondeadas entre las tarjetas, como la imagen general. Reemplaza la D-11 de la spec 032. Por dentro no cambia |
| D-16 | Se quita el **botón verde "🚚 Nuevo envío"** de sobre el mapa (spec 032 v1.1, D-18 y D-19). El único acceso a la ventana "Nuevo envío" es "+ Nuevo envío" de la tarjeta Viajes en turno |
| D-17 | Se quita la pila de pestañas de la derecha (spec 032, D-15 a D-17). La **pestaña de WhatsApp desaparece**. La **Flotilla se muda dentro del recuadro del mapa**: su pestaña queda pegada al borde derecho del recuadro y al abrirse se desliza sobre el mapa, como hoy. Arranca abierta, como hoy. Convive con el chat: pueden estar abiertos los dos |
| D-18 | La tarjeta "Flotilla y WhatsApp" de la imagen general **no existe**: su lugar lo ocupa el chat |
| D-19 | El **Detalle del envío** se abre en una **ventana al centro** con fondo oscurecido y ✕, como "Nuevo envío" y "Modificar ruta". Deja de ser un panel deslizante. Por dentro conserva todo: datos, Cancelar viaje, Cerrar por incidencia, Modificar ruta / Ver cambio de ruta |

### Viajes en turno (parte 3)

| # | Decisión |
|---|---|
| D-20 | Es una tarjeta fija arriba a la izquierda del Panel, ya no un panel que se abre desde el menú |
| D-21 | Solo muestra los viajes que **nadie ha tomado** (`PENDIENTE` y `PUBLICADO`). El número del título los cuenta. Los tomados se van a Viajes tomados. Se acaban las dos secciones "Viajes pendientes" / "Viajes en curso" de la spec 027 v1.1 |
| D-22 | "+ Nuevo envío" en el encabezado abre la ventana "Nuevo envío" que ya existe (spec 006, versión 2026-12-17). El espectador no lo ve |
| D-23 | Cada tarjeta: a la izquierda un ícono en círculo (por ahora **siempre la cajita**; los demás íconos llegarán después); renglón 1 el folio (#V-3487) y, a la derecha, el precio en una etiqueta amarilla; renglón 2 el nombre de quien envía (cliente o solicitante); renglón 3 "→ {colonia de entrega}"; a la derecha "Hace X min" |
| D-24 | Precio: el importe del envío. Con promoción dice **"Gratis"**. Con tarifa nocturna lleva una luna 🌙 como marquita junto al folio |
| D-25 | "Hace X min" se cuenta desde que se creó el envío y se refresca cada minuto. Un envío **programado** muestra en su lugar la fecha y hora programada ("mañana 10:00", "hoy 17:30") |
| D-26 | La colonia se saca del texto de la dirección de entrega con una regla sencilla. Si no se encuentra, se muestra la dirección recortada. No se toca la base de datos |
| D-27 | Tocar una tarjeta la **selecciona** (fondo amarillo y borde) y el mapa la enfoca. La tarjeta seleccionada muestra un botón "Ver detalle" que abre la ventana del Detalle (D-19) |
| D-28 | Se conserva: orden congelado mientras el mouse está encima, animaciones de entrada y salida, esqueleto en la primera carga e indicador de conexión |

### Viajes tomados (parte 4)

| # | Decisión |
|---|---|
| D-29 | Sección abajo, con título "Viajes tomados ({n})", filtros a la derecha y dos lados: lista a la izquierda y ficha a la derecha |
| D-30 | **Un renglón por viaje**, no por repartidor. Entra todo lo que tomó un repartidor: `TOMADO`, `ARRIBADO`, `EN_CAMINO`, `ARRIBADO_A_ENTREGA`, `EN_REGRESO`, y los que terminaron **hoy** (`ENTREGADO`, y los `CANCELADO`, `DEVUELTO` e `INCIDENCIA` que llegaron a tener repartidor) |
| D-31 | Renglón: avatar con iniciales del repartidor en su color fijo (spec 033), folio, nombre del repartidor y estado con un punto: **azul** en recogida, **verde** en entrega, **gris** completado, **rojo** cancelado, devuelto o incidencia |
| D-32 | Filtros: **Todos**, **En recogida** (`TOMADO` + `ARRIBADO`), **En entrega** (`EN_CAMINO` + `ARRIBADO_A_ENTREGA` + `EN_REGRESO`), **Completados** (`ENTREGADO` de hoy). El número del título cuenta lo que se ve con "Todos" |
| D-33 | Al entrar se selecciona solo el primero de la lista. Al hacer clic en otro, la ficha cambia y el **mapa enfoca a ese repartidor**. Todo se actualiza en tiempo real |
| D-34 | Ficha: cajita + folio, etiqueta del estado ("En recogida", "En entrega"…), repartidor, su celular y **"Ver detalle"** (ventana del Detalle, D-19). Debajo: origen (nombre de quien envía y colonia, ciudad) → destino (colonia y ciudad), precio (con "Gratis" o 🌙 como en D-24) y **ETA**. Al final, **Hitos del viaje** |
| D-35 | Hitos: **5**: Tomado → Arribado → Recogido → Llegado → Completado, cada uno con su hora. Con regreso se agrega **En regreso** entre Llegado y Completado. El hito actual va en morado con su ícono; los pasados en verde con palomita; los que faltan en gris con "—". Un viaje cancelado, devuelto o con incidencia muestra la línea cortada donde se quedó, con la etiqueta del motivo en rojo |
| D-36 | El ETA se calcula en el servidor con la última posición del repartidor y la API de rutas de Google, solo para el viaje seleccionado y como máximo una vez por minuto. Sin posición reciente se muestra "—" |

### Chat "WhatsApp IA" (parte 5)

| # | Decisión |
|---|---|
| D-37 | El chat es un panel a la derecha. En el Panel ocupa la columna derecha y **arranca abierto**. En las demás pantallas flota sobre el contenido a la derecha y **arranca cerrado**; lo abre el ícono de WhatsApp de la barra. La pantalla `/panel/conversaciones` **se borra** |
| D-38 | Encabezado morado: logo de WhatsApp, "WhatsApp IA", "Conversaciones ({n} nuevas)" con globo rojo (las que esperan a una persona), botón **agrandar** y botón **minimizar** |
| D-39 | **Minimizar** deja solo el encabezado, pegado arriba a la derecha; en el Panel la columna del chat desaparece y el recuadro del mapa y Viajes tomados se estiran. Tocar el encabezado minimizado lo vuelve a abrir |
| D-40 | **Agrandar** lo convierte en una ventana grande al centro con la lista a la izquierda y la conversación a la derecha, como WhatsApp Web. La misma flecha lo regresa a su tamaño |
| D-41 | Pestañas: **Activos** (ventana de 24 horas abierta), **En espera** (piden una persona) y **Cerradas** (ventana vencida). Cada una muestra su número |
| D-42 | Cada conversación: avatar (tiendita morada si el número es de un cliente registrado; círculo con iniciales si no), nombre, último mensaje recortado, hora y globo rojo con los mensajes del cliente que **nadie del Panel ha leído** |
| D-43 | Encabezado de la conversación: avatar, nombre y, en lugar de "En línea" (Meta no lo informa), **"Ventana abierta · vence HH:MM"** o **"Ventana cerrada"**. Botón ⓘ: datos del cliente, sus pedidos (folio y estado) y "Devolver al bot". Botón 📞: copia el número; en celular abre la llamada. *Nota del 2026-12-18:* además, con el bot en pausa o con el cliente pidiendo una persona, una franja delgada justo debajo del encabezado muestra "Bot en pausa hasta las HH:MM" y un botón visible **"Volver al bot"** (en franja y no dentro del encabezado porque en la columna del Panel no cabe). Hace lo mismo que "Devolver al bot" de ⓘ, que se queda. El espectador no lo ve |
| D-44 | **Enter envía y el cursor regresa de inmediato al campo de texto**, que no se bloquea mientras el mensaje anterior se termina de mandar. Shift+Enter hace salto de línea |
| D-45 | **Ctrl+V** con una imagen copiada la pone como vista previa arriba del campo, con ✕ para quitarla; el texto escrito va como pie. Enter o el botón la envía |
| D-46 | **Clip**: abre el selector de archivos para imágenes (JPG, PNG) y documentos (PDF, Word, Excel, PowerPoint, TXT). También se puede **arrastrar y soltar** un archivo sobre el chat. Topes: 5 MB las imágenes y 20 MB los documentos (decisión del 2026-12-18: el servidor se sube a 20 MB en lugar del tope de 100 MB de Meta). Solo con la ventana de 24 horas abierta, igual que el texto |
| D-47 | Las **imágenes que manda el cliente** se descargan de Meta, se guardan y se ven en miniatura; al tocarlas se agrandan. Los documentos se ven como un renglón con nombre y botón de descarga |
| D-48 | Se conserva lo de hoy: pausa del bot de 2 horas al contestar, "Devolver al bot", aviso de ventana cerrada, palomitas de enviado / entregado / leído, folios de los pedidos y actualización en vivo |

## 5. Actores y permisos

| Actor | Qué ve y qué hace |
|---|---|
| AdminCliente | Todo. Es el único que mueve el interruptor del modo automático |
| Despachador | Todo, menos mover el interruptor (ve el estado y la bitácora). Menús del riel según las reglas de hoy |
| Espectador (ADMIN_CENTRAL) | Todo en solo lectura (D-09). No ve "+ Nuevo envío" ni la caja de escribir del chat |
| Conductor, cliente | Sin cambios |

## 6. Acomodo del Panel

```
┌───────────────────────── barra morada ─────────────────────────┐
├──┬──────────────┬───────────────────────────────┬──────────────┤
│  │ Viajes en    │                               │              │
│r │ turno (12)   │     mapa (recuadro)      [Flo]│  WhatsApp IA │
│i │ + Nuevo envío│                               │              │
│e ├──────────────┴───────────────────────────────┤  (columna    │
│l │ Viajes tomados (18)   [Todos][Recogida]...   │   derecha,   │
│  │ lista        │ ficha + hitos                 │   a todo lo  │
│  │              │                               │   alto)      │
└──┴──────────────┴───────────────────────────────┴──────────────┘
```

- La columna del chat va a todo lo alto, de la barra al borde inferior. Minimizada, desaparece y el
  mapa y Viajes tomados ganan su ancho (D-39).
- Viajes en turno y el mapa comparten la fila de arriba; Viajes tomados va abajo, bajo los dos.
- Las tarjetas van separadas por un margen sobre un fondo gris claro, con esquinas redondeadas y
  sombra suave, como la imagen.
- La tarjeta de Viajes en turno y la lista de Viajes tomados tienen scroll propio; sus encabezados
  (título, "+ Nuevo envío", filtros) quedan siempre visibles.
- La Flotilla vive dentro del recuadro del mapa, con su pestaña en el borde derecho del recuadro
  (D-17).

## 7. Reglas de negocio

### Barra y menú

- **RN-01.** La barra superior está en todas las pantallas del tenant; la de ADMIN_CENTRAL no cambia.
- **RN-02.** El interruptor del modo automático solo lo mueve el AdminCliente; el endpoint ya
  responde 403 a los demás (spec 034).
- **RN-03.** El globo de WhatsApp es el mismo número para la barra y para el encabezado del chat, con
  una sola suscripción (`stores/bandejaWhatsapp.ts`).
- **RN-04.** Cada ícono del riel respeta las reglas de rol que tiene hoy. Solicitudes de registro y
  Pendientes por cambios de ruta conservan su contador como globo rojo en la esquina del ícono.
- **RN-05.** Si los íconos no caben a lo alto, la lista del riel tiene scroll propio y Configuración
  se queda fija abajo.

### Viajes en turno y Viajes tomados

- **RN-06.** Un viaje está en uno solo de los dos lados, y el lado se deriva del estado cada vez que
  se pinta: `PENDIENTE`/`PUBLICADO` → Viajes en turno; cualquier otro → Viajes tomados. Cuando un
  repartidor toma un viaje, sale de Viajes en turno y aparece en Viajes tomados sin recargar.
- **RN-07.** Los viajes terminados solo se ven en Viajes tomados el mismo día (hora de la Ciudad de
  México). Al día siguiente ya no se cargan.
- **RN-08.** Las horas de los hitos salen de la bitácora de estados (`pedido_estados`): la **primera**
  vez que el viaje llegó a cada estado. Recogido es la hora de `EN_CAMINO`; Llegado, la de
  `ARRIBADO_A_ENTREGA`; Completado, la de `ENTREGADO`.
  *Precisión de la Fase 3 (2026-12-18):* la toma no pasa por la bitácora, así que Tomado es
  `fecha_asignacion`. Solo cuentan las filas desde la última asignación: si un repartidor devolvió el
  viaje en la recogida, su "Arribado" no es del que lo lleva ahora. Si la bitácora no tiene la
  entrega, Completado cae a `fecha_entrega`. El avance de la línea se toma del estado, no de las horas
  (un cambio hecho desde el Panel no deja hora); las horas solo se pintan.
- **RN-09.** El ETA se pide solo para el viaje seleccionado, como máximo una vez por minuto por viaje
  (el servidor lo guarda 60 segundos), y va al siguiente punto: a la recogida en `TOMADO` y
  `ARRIBADO`; a la entrega en `EN_CAMINO` y `ARRIBADO_A_ENTREGA`; al origen en `EN_REGRESO`. Una
  posición de más de 2 minutos no cuenta como reciente. Con el viaje terminado no hay ETA.
  *Precisión de la Fase 3 (2026-12-18):* la posición es la última de `conductor_estado`
  (`ultima_posicion_en`), y la consulta es la misma de Directions que ya usa el cálculo del envío
  (`RutaService::medirPorCalle`). El guardado es por flotilla, viaje y estado.
- **RN-10.** Seleccionar un viaje en cualquiera de los dos lados hace que el mapa lo enfoque; solo hay
  un viaje seleccionado a la vez en cada lado.

### Chat

- **RN-11.** Un mensaje leído es uno que estuvo a la vista en la conversación abierta de alguien del
  Panel. Lo que lee un usuario cuenta para todos (la flotilla atiende como equipo).
  *Precisión de la Fase 4 (2026-12-18):* al crear la columna, las conversaciones que ya existían
  se dan por leídas, para que no amanezcan con todo su historial como "no leído". La marca nunca
  retrocede y el espectador no la mueve. Con el chat minimizado en el Panel, la Flotilla empieza
  debajo del encabezado del chat para que no se tapen. Fuera del Panel, el ícono de la barra abre el
  chat y, si ya está abierto, lo cierra. La ventana agrandada se regresa con Escape o tocando fuera.
- **RN-12.** Solo se mandan archivos con la ventana de 24 horas abierta. Fuera de ella, el clip, el
  pegar y el arrastrar se deshabilitan con la misma explicación que el texto.
- **RN-13.** Un archivo que Meta rechaza (tipo o tamaño) se avisa en el chat y no se pierde el texto
  escrito.
- **RN-14.** Los archivos (enviados y recibidos) se borran a los 90 días, igual que los textos (spec
  031, RN-56). El mensaje queda como "(archivo borrado)". *(1.2: los audios del cliente también; quedan
  como "(audio borrado)", spec 031 RN-148.)*
- **RN-15.** Los archivos se sirven solo a usuarios con sesión de esa flotilla; nunca por una URL
  pública.
- **RN-16.** El espectador lee el chat, pero no puede escribir, adjuntar, pegar ni devolver al bot.

## 8. Datos y servidor

### Base de datos

- **`whatsapp_conversaciones`**: columna nueva `id_ultimo_mensaje_leido` (nulable). Los no leídos son
  los mensajes del cliente con id mayor.
- **`whatsapp_mensajes`**: columnas nuevas para archivos: `archivo_ruta`, `archivo_nombre`,
  `archivo_mime`, `archivo_bytes` (todas nulables). El tipo (`image`, `document`) ya existe en
  `tipo`.

### Endpoints

| Método y ruta | Qué hace |
|---|---|
| `GET /t/{slug}/pedidos/en-turno` *(cambia)* | Cada viaje trae además `created_at`, `hitos` (`{ TOMADO, ARRIBADO, EN_CAMINO, ARRIBADO_A_ENTREGA, EN_REGRESO, ENTREGADO }` con hora o `null`) y el celular del repartidor. Incluye los terminados de hoy que tuvieron repartidor (RN-07) |
| `GET /t/{slug}/pedidos/{pedido}/eta` *(nuevo)* | `{ minutos, calculado_en }` o `{ minutos: null }`. Guardado 60 s (RN-09) |
| `GET /t/{slug}/whatsapp/conversaciones` *(cambia)* | Cada conversación trae `no_leidos`, `ventana_vence_en` y si es cliente registrado. Filtro `pestana=activos|espera|cerradas` |
| `POST /t/{slug}/whatsapp/conversaciones/{id}/leida` *(nuevo)* | Marca como leído hasta el último mensaje a la vista |
| `POST /t/{slug}/whatsapp/conversaciones/{id}/mensajes` *(cambia)* | Acepta un archivo (multipart) además del texto; lo sube a Meta y lo manda como imagen o documento con el texto como pie |
| `GET /t/{slug}/whatsapp/archivos/{mensaje}` *(nuevo)* | Entrega el archivo guardado, con sesión de la flotilla (RN-15) |

### Procesos

- **Recibir archivos**: cuando llega un mensaje con imagen o documento, un trabajo en la cola
  `whatsapp` lo descarga de Meta con el id del archivo y lo guarda en el almacenamiento privado de la
  flotilla. Mientras se descarga, el chat muestra "Descargando imagen…".
- **Purga**: `whatsapp:purgar-mensajes`, que hoy borra los textos de más de 90 días, borra también los archivos.
- **Tiempo real**: los cambios de estado ya llegan al Panel (spec 027); el evento lleva además la
  hora del hito nuevo, para que la ficha se actualice sin pedir nada.

## 9. Celular

- La barra deja el logo, el punto de la flotilla y los íconos; esconde "Panel de Despacho" y los
  textos.
- El riel pasa a una barra de íconos abajo, con desplazamiento horizontal. El nombre se ve con
  pulsación larga.
- En el Panel las piezas se apilan: Viajes en turno, mapa, Viajes tomados (lista y luego ficha, con
  los hitos en vertical).
- El chat ocupa toda la pantalla, con flecha para regresar a la lista.
- En tableta el riel queda como en computadora.
- *Precisión de la Fase 6 (2026-12-18):* el corte es a los 768 px (por debajo, teléfono). En el
  teléfono el chat y la Flotilla arrancan cerrados, también en el Panel: abiertos taparían la
  pantalla. El chat minimizado no deja encabezado flotante; lo sustituye el ícono de WhatsApp de la
  barra con su globo. No hay botón de agrandar. El saldo de viajes y el nombre de la flotilla se
  esconden de la barra; el punto del modo se queda. El mapa mide el 60 % del alto de la pantalla.

## 10. Componentes

### Nuevos

- `components/ui/UiBarraSuperior.vue` — la barra (D-01 a D-09).
- `components/panel/ViajesEnTurnoTarjeta.vue` — la tarjeta de la parte 3 (sustituye a
  `ServiciosEnTurno.vue`).
- `components/panel/ViajesTomados.vue` y `components/panel/FichaViaje.vue` — la parte 4, con
  `HitosViaje.vue`.
- `components/whatsapp/ChatWhatsappIa.vue` — el panel de la parte 5, con sus estados abierto,
  minimizado y agrandado; reutiliza lo que sirva de `BandejaWhatsapp.vue`.
- `components/whatsapp/CajaMensaje.vue` — campo de texto, clip, pegar, arrastrar y vista previa.
- `lib/colonia.ts` — la regla para sacar la colonia de una dirección (D-26), con pruebas.

### A modificar

- `layouts/TenantLayout.vue` — barra, riel sin pie ni acciones, chat flotante en todas las pantallas.
- `components/ui/UiSidebar.vue` — solo íconos, sin abrir, tooltips, Configuración fija abajo.
- `views/tenant/panel/PanelView.vue` — acomodo de la sección 6; quita el botón verde y las pestañas.
- `components/panel/DetalleEnvioPanel.vue` — pasa a ventana al centro (D-19).
- `components/panel/ConductoresActivos.vue` — se coloca dentro del recuadro del mapa (D-17).
- `components/tenant/ModoAutomaticoControl.vue` — se muestra en la barra (D-03, D-04).
- `components/panel/SaldoViajesTenant.vue` — se muestra en la barra (D-05).
- Backend: `PedidoController::enTurno`, `WhatsappBandejaController`, el procesador del webhook de
  WhatsApp y el comando de purga.

### Se borran

- `views/tenant/conversaciones/ConversacionesView.vue` y su ruta.
- `components/panel/BotonNuevoEnvio.vue`, `components/panel/PestanasPanelDerecho.vue`,
  `components/panel/ChatWhatsappPanel.vue`.
- `components/panel/ServiciosEnTurno.vue`, una vez que la tarjeta nueva lo sustituye.

## 11. Fases

Cada fase se despliega por separado y se prueba con una flotilla de prueba antes de seguir (no hay
staging).

| Fase | Contenido | Servidor |
|---|---|---|
| 0 | Esta spec y las versiones de 032, 008, 027, 034 y 031 | — |
| 1 | Barra superior y riel (partes 1 y 2). El ícono de WhatsApp abre por ahora el chat actual; la pantalla de Conversaciones se borra hasta la Fase 4 | No |
| 2 | Acomodo del Panel (sección 6), tarjeta Viajes en turno, Detalle como ventana, Flotilla dentro del recuadro, sin botón verde. Mientras llega la Fase 3, los tomados se ven en una lista sencilla abajo | `created_at` |
| 3 | Viajes tomados: lista, filtros, ficha, hitos y ETA | Hitos, terminados de hoy, ETA |
| 4 | Chat "WhatsApp IA" sin archivos: panel, minimizar, agrandar, pestañas, no leídos, foco tras Enter, ⓘ y 📞. Se borra Conversaciones | No leídos, pestañas |
| 5 | Archivos: enviar (clip, Ctrl+V, arrastrar) y recibir imágenes y documentos | Meta media, almacenamiento, purga |
| 6 | Celular, accesibilidad y teclado, revisión contra la imagen y limpieza | — |

## 12. Criterios de aceptación

### Barra y menú (Fase 1)

1. Todas las pantallas del tenant muestran la barra morada; ADMIN_CENTRAL no cambia.
2. El control de la flotilla muestra el punto y el modo escrito correctos en automático, manual y
   pausado; la flechita abre interruptor y bitácora; solo el AdminCliente puede mover el interruptor.
3. El saldo de viajes se ve en la barra, se actualiza en vivo y cambia de color en cero.
4. El globo de WhatsApp muestra las conversaciones que esperan y desaparece con 0.
5. El usuario muestra iniciales, rol y la ciudad de la flotilla; sin ciudad no hay segundo renglón;
   su menú tiene Cambiar contraseña y Cerrar sesión.
6. El espectador ve "Espectador / {ciudad}", su menú solo tiene Salir, y el interruptor sale
   deshabilitado.
7. No hay campana.
8. El riel muestra solo íconos, no se abre, cada ícono muestra su nombre con el mouse y con el
   teclado, y no se mueve con el scroll.
9. El riel no tiene Nueva Entrega, Viajes en turno, Automático, Conversaciones ni el pie del usuario;
   cada rol ve los mismos destinos que hoy; Configuración está fija abajo.

### Panel (Fases 2 y 3)

10. El mapa está en un recuadro; a su izquierda arriba Viajes en turno, abajo Viajes tomados y a la
    derecha el chat. No hay botón verde ni pestañas de la derecha.
11. La Flotilla se abre y cierra con su pestaña dentro del recuadro del mapa y convive con el chat.
12. Viajes en turno solo muestra pendientes y publicados; cuando un repartidor toma uno, pasa a
    Viajes tomados sin recargar.
13. Cada tarjeta muestra la cajita, folio, precio (o "Gratis"), luna si es nocturna, quien envía,
    colonia de entrega y "Hace X min" (o la fecha programada), que avanza solo.
14. Tocar una tarjeta la pone amarilla y enfoca el mapa; "Ver detalle" abre la ventana del Detalle
    con todas sus acciones.
15. "+ Nuevo envío" abre la ventana "Nuevo envío"; el espectador no lo ve.
16. Viajes tomados muestra un renglón por viaje con iniciales, folio, repartidor y estado con su
    color; los filtros funcionan y los terminados de ayer no aparecen.
17. Al entrar está seleccionado el primero; clic en otro cambia la ficha y enfoca al repartidor.
18. La ficha muestra los 5 hitos con sus horas (más En regreso si aplica) y se actualiza sola cuando
    el repartidor avanza.
19. El ETA aparece para el viaje seleccionado, se refresca cada minuto y muestra "—" sin posición
    reciente.

### Chat (Fases 4 y 5)

20. El chat arranca abierto en el Panel y cerrado en las demás pantallas; el ícono de la barra lo abre
    desde cualquier pantalla.
21. Minimizar deja solo el encabezado y el mapa se estira; agrandar muestra lista y conversación lado
    a lado.
22. Las pestañas Activos, En espera y Cerradas separan bien las conversaciones y muestran su número.
23. Cada conversación muestra su globo de no leídos, que se borra al abrirla, para todos los usuarios.
24. El encabezado dice "Ventana abierta · vence HH:MM" o "Ventana cerrada"; ⓘ muestra cliente,
    pedidos y "Devolver al bot"; 📞 copia el número.
25. Escribir, dar Enter y seguir escribiendo sin tocar el mouse; Shift+Enter hace salto de línea.
26. Ctrl+V con una imagen copiada muestra la vista previa; Enter la manda con el texto como pie.
27. El clip y arrastrar y soltar mandan imágenes y documentos; un archivo demasiado grande se avisa sin
    perder el texto.
28. Una imagen que manda el cliente se ve en miniatura y se agranda al tocarla.
29. Fuera de la ventana de 24 horas no se puede mandar texto ni archivos.
30. La URL de un archivo no abre sin sesión de la flotilla.
31. La pantalla `/panel/conversaciones` ya no existe.

### Celular (Fase 6)

32. En un teléfono el riel es una barra de íconos abajo, el Panel se ve apilado y el chat ocupa la
    pantalla completa.
33. ESLint, Prettier, la revisión de tipos y las pruebas del backend pasan sin errores.

## Cambios por la spec 031 versión 1.9 (2026-12-18)

- La ficha del viaje (Viajes en turno y Viajes tomados) muestra, debajo de cada punto, sus **Indicaciones** y, en la recogida, quién entrega (nombre y teléfono). Abajo, las **Notas** del pedido con su hora y origen (cliente o despachador), en tiempo real por el canal `tenant.{slug}.panel`.
- Un pedido con una nota del cliente que nadie ha visto se marca en la lista de viajes hasta que se abre su ficha.

## 14. Mensajes del despachador al repartidor (versión 1.1, 2026-12-18)

El despachador le escribe al repartidor de un envío desde la ficha del viaje, y el repartidor contesta desde la app. Va por la app y no por WhatsApp (decisión del dueño del 2026-12-18): no cuesta por mensaje, no tiene ventana de 24 horas y queda ligado al envío. El cliente nunca ve estos mensajes.

### Decisiones

| # | Decisión |
|---|---|
| D-49 | El canal es la app del repartidor. Se descartó escribirle por el WhatsApp del bot: necesitaba plantillas con costo fuera de la ventana de 24 horas y mezclaba repartidores con clientes en la bandeja. |
| D-50 | El repartidor contesta con respuestas de un toque y también con texto libre (decisión del dueño). |

### Reglas

- **RN-MD-01.** La ficha del viaje (Viajes en turno y Viajes tomados) tiene al final una caja "Escribir al repartidor" de hasta 500 caracteres. Enter envía y Shift+Enter hace salto de línea. El espectador no la ve.
- **RN-MD-02.** Solo se escribe con el envío vivo. Sin repartidor todavía, el mensaje queda en el envío y lo ve quien lo tome. En un envío terminado o cancelado la caja no aparece y el servidor lo rechaza.
- **RN-MD-03.** El mensaje se guarda en `pedido_notas` con origen `DESPACHADOR` y el usuario que lo escribió (spec 006, RN-IN-03). Si el envío tiene repartidor, le llega con push "Mensaje de despacho".
- **RN-MD-04.** La ficha muestra todas las notas del envío en orden, como conversación, con su hora y quién la escribió: "Cliente", "Despacho · {nombre}" o "Repartidor".
- **RN-MD-05.** Una respuesta del repartidor marca el viaje con 📝 en las listas, igual que una nota del cliente (sección "Cambios por la spec 031 versión 1.9"), hasta que alguien abre su ficha.

### Criterios de aceptación

1. El despachador escribe en la ficha de un viaje en camino; el repartidor recibe el push "Mensaje de despacho" y lo ve en el viaje.
2. En un envío entregado la caja no aparece, y una petición directa al servidor se rechaza.
3. La respuesta "Voy para allá" del repartidor aparece en la ficha en tiempo real como "Repartidor" y marca el viaje en la lista.
4. El cliente no recibe nada por WhatsApp.

### Versión 2026-12-19: franja "Responder" en la app

En la prueba del dueño, el repartidor navegando solo veía el aviso: la conversación quedaba en el panel cerrado. La app 1.7.3 suma una franja con botón **Responder** en la parte siempre visible del panel (spec 020, versión 2026-12-19, RN-MD-14 a RN-MD-16). El Panel de despacho no cambia.

## Cambios por la spec 031 versión 1.10 (2026-12-19)

- Un audio del cliente se ve en la bandeja con un reproductor y debajo "Dijo: …" con el texto que sacó Gemini. Mientras baja dice "Descargando audio…". Si no se pasó a texto explica por qué: "Dura más de 2 minutos", "No se escuchó a nadie hablar" o "No se pudo pasar a texto" (spec 031, RN-147).
- Cuando el texto del audio está listo, la conversación se actualiza en las pantallas abiertas, igual que cuando termina de bajar una imagen.
- En la lista de conversaciones, un audio aparece como "🎤" seguido de su texto, o "🎤 Audio".
- Configuración → WhatsApp suma el interruptor "Entender los audios de los clientes", debajo del aviso a quien recibe (spec 031, RN-149).

## Versión 1.3 (2026-12-19): indicaciones y conversación solo en el Detalle

Decisión del dueño del 2026-12-19: la ficha de Viajes tomados quedaba larga con las indicaciones y la conversación. Ahora esa parte se ve **solo en la ventana "Ver detalle"** (spec 008, Detalle del envío), que ya la mostraba.

### Decisiones

| # | Decisión |
|---|---|
| D-51 | La ficha del viaje (D-34) ya no muestra "Al recoger", "Al entregar" ni "Notas y mensajes". Se queda con el encabezado (folio, estado, repartidor, celular y "Ver detalle"), la fila de origen, destino, precio y ETA, y los Hitos del viaje. |
| D-52 | Las indicaciones de cada punto, quién entrega, la conversación y la caja "Escribir al repartidor" van solo en el Detalle del envío. |
| D-53 | Si el envío tiene notas sin ver, el botón "Ver detalle" de la ficha muestra **📝 N**, igual que la lista. |

### Reglas que cambian

- **Cambios por la spec 031 v1.9:** lo que decía "la ficha del viaje" se lee como "el Detalle del envío". El 📝 de las listas se quita **al abrir el Detalle**, ya no al seleccionar el viaje.
- **RN-MD-01 y RN-MD-04:** la caja "Escribir al repartidor" y la conversación están en el Detalle del envío, no en la ficha.
- **RN-MD-05:** la marca 📝 se queda hasta que alguien abre el Detalle de ese envío.
- **RN-MD-06 (nueva).** Mientras el envío tenga notas sin ver, el botón "Ver detalle" de la ficha muestra 📝 con el número. Se quita al abrir el Detalle.

### Criterios de aceptación

1. Al seleccionar un viaje en Viajes tomados, la ficha no muestra indicaciones ni notas, y el 📝 de la lista sigue ahí.
2. Al abrir "Ver detalle" se ven las indicaciones, quién entrega y la conversación, y se puede escribir al repartidor. El 📝 desaparece de la lista y del botón.
3. Una respuesta nueva del repartidor con la ficha seleccionada hace aparecer 📝 1 en "Ver detalle" en tiempo real.
4. Los criterios 1 y 3 de la sección 14 se cumplen desde el Detalle del envío.

## Cambios por la spec 048 (envío de comida por WhatsApp, 2026-12-20)

Implementado el 2026-12-20, sin desplegar. El detalle vive en la spec tenant/048.

- La forma de pago nueva `REMITENTE_PAGA_ENVIO_PRODUCTOS` se muestra en la lista y en el Detalle del
  envío como "Remitente paga envío · cobrar producto", con el importe a cobrar y lo que el repartidor
  entrega al recoger.
- El cliente con `nombre_negocio` se muestra como "Ariana · Pizza Dely" en el Detalle y en la bandeja
  "WhatsApp IA".
- Un pedido de comida se reconoce por "🍕 Pedido de comida · {negocio}" en qué se envía, y la hora en
  que estará lista ("🍕 Listo a las 13:47") en las indicaciones de recogida. Sin etiqueta 🍕 aparte.
- El interruptor "Envío de comida por WhatsApp" va en Configuración, junto a "Pasar audios a texto",
  apagado por defecto.

## Cambios por la spec 049 (agente de ventas por WhatsApp, 2026-12-20)

Sin implementar. El detalle vive en la spec tenant/049 §17.

- El interruptor **Agente de ventas por WhatsApp** va en Configuración, junto a "Pasar audios a texto"
  y "Envío de comida por WhatsApp", apagado por defecto. Solo el AdminCliente lo cambia y queda en la
  auditoría.
- En la bandeja "WhatsApp IA", una conversación de un teléfono sin cliente muestra una etiqueta con su
  estado comercial: "Nuevo", "Informado", "🧪 En prueba", "🧪 Prueba completada" o "Interesado". Con
  cliente no hay etiqueta nueva.
- Una hoja de envío de prueba se ve con "🧪 Simulación" y una de cotización con "Cotización"; nunca
  aparecen como pedidos en la lista, el mapa ni las estadísticas, porque no crean pedidos.

## Versión 1.4 (2026-12-21): agente de logística en el Panel

Por la spec tenant/050 (parte 3b de §5.6) y la spec 031 v1.16 (D39). Sin implementar.

### Configuración → WhatsApp

- Tarjeta **Agente de logística** debajo de "Agente de ventas por WhatsApp", con el mismo estilo.
  Interruptor apagado por defecto; lo cambia el AdminCliente (el espectador lo ve sin poder
  cambiarlo) y queda en la auditoría.
- En la misma tarjeta, el **tope de gasto del día** en dólares (C-03), editable, 2 por defecto, y la
  línea **"Hoy: USD x de y"** con lo gastado en el día de la flotilla.
- El texto explica que el agente atiende el texto libre de los clientes registrados, que apagado el
  bot queda como siempre y que al llegar al tope del día contesta el bot de siempre hasta el día
  siguiente.

### Bandeja "WhatsApp IA"

- Una respuesta que mandó el agente dice **"🤖 Agente"** donde hoy dice "Bot".
- Si el agente no pudo contestar y contestó el bot de siempre, la respuesta sigue diciendo "Bot" con
  la nota chica **"respaldo del agente"**.
- Debajo de cada respuesta del agente o de cada respaldo, **Ver detalle** abre un recuadro con: las
  herramientas que usó, con nombre sencillo y si salieron bien o con error; los objetivos que tocó y
  su estado; cuánto tardó y cuánto costó; y en un respaldo, el motivo en palabras sencillas. No
  muestra lo que el agente le mandó a cada herramienta (direcciones, teléfonos): eso ya está en el
  chat.

### Criterios de aceptación

1. Con el interruptor apagado, la bandeja y la configuración se ven como hoy salvo la tarjeta nueva.
2. El AdminCliente enciende y apaga el agente y cambia el tope; el espectador no; los dos cambios
   quedan en la auditoría.
3. Una respuesta del agente sale con "🤖 Agente" y su Ver detalle; un respaldo, con "Bot", la nota y
   el motivo.
4. Ver detalle no muestra la entrada de las herramientas.

## Versión 1.5 (2026-12-21): teléfonos de prueba del agente

Por la spec 031 v1.17 (D40, RN-176). Sin implementar.

- En la tarjeta **Agente de logística**, el campo **Teléfonos de prueba**: uno o varios números de 10
  dígitos separados por coma, hasta 10, con su botón para guardar. Lo cambia el AdminCliente y queda
  en la auditoría.
- Con teléfonos en la lista, la tarjeta dice **"Solo para: …"** con los números, para que se note que
  el agente no atiende a todos. Con la lista vacía no dice nada nuevo.

Criterios de aceptación:

1. Un número que no tiene 10 dígitos o más de 10 números se rechazan con un mensaje claro.
2. Con la lista llena y el interruptor prendido, solo esos teléfonos reciben al agente; con la lista
   vacía, todos los clientes registrados; apagado, nadie.

## Versión 1.6 (2026-12-21): la comida pasa al bot

Por la spec 031 v1.18 (D41, RN-177). Sin implementar.

- Cuando el agente le pasa un envío de comida al bot de siempre, la respuesta sale en la bandeja
  como **"Bot"** con la nota **"respaldo del agente"**, y en **Ver detalle** el motivo dice
  **"Envío de comida: lo atiende el bot"**.

Criterio de aceptación: un mensaje de comida de un restaurante con el agente prendido sale con la
pregunta de comida del bot y ese motivo en Ver detalle.

## Versión 1.7 (2026-12-22): avisos del agente por eventos

Por la spec 050 §5.8 (E5-01..E5-07). Implementada, sin desplegar.

- **Menú lateral:** "Avisos del agente" (ícono de campana) con el número de avisos abiertos, en vivo
  por el canal del Panel (`agente.aviso`). Lo ven AdminCliente y Despachador, solo si la flotilla
  tiene los avisos prendidos. Va justo después de Panel.
- **Pantalla "Avisos del agente":** los abiertos primero por prioridad (alta, media, baja) y los
  cerrados de las últimas 24 horas al final. Cada aviso muestra prioridad, título, folio, estado
  (Investigando, En seguimiento, Necesita una persona, Resuelto, Ya no pasaba, Atendido, Vencido),
  la hora, lo que pasa y lo que revisó el agente, las opciones y "Marcar como atendido". El
  espectador no puede marcar.
- **Ver detalle del envío:** sección "Avisos del agente" con los avisos de ese envío, solo si tiene
  alguno.
- **Configuración → WhatsApp:** tarjeta "Avisos del agente" con su interruptor (aparte del agente de
  WhatsApp), los tiempos de cada evento, cada cuánto se revisa, tras cuántas revisiones pasa a una
  persona y el tope diario con lo gastado hoy. Solo AdminCliente.
- El repartidor nunca recibe estos avisos: no se escriben como notas del envío.

Criterio de aceptación: con los avisos prendidos, un envío que pasa 10 minutos sin repartidor
aparece en "Avisos del agente" con el contador del menú, sus opciones y su estado, y se cierra solo
como "Resuelto" cuando un repartidor lo toma.

## 13. Pendientes

- Los íconos por tipo de envío de Viajes en turno (cubiertos, bolsa, documento) llegarán después
  (D-23).
- Medir en Google Cloud el costo del ETA después de desplegar la Fase 3.
- La Flotilla (spec 023) tendrá su propio rediseño aparte, con su propia imagen.
- Aviso automático de "repartidor parado" (conectado, sin viaje, sin moverse ni aceptar envíos por
  un tiempo): pospuesto en la versión 1.10 (D-63).

## Versión 1.8 (2026-12-22): prueba gratis (spec 051)

Sin implementar.

- **Primeros pasos** (spec 051 §8.4, T-05): tarjeta con 3 renglones que se palomean solos, solo para
  el AdminCliente de una flotilla de prueba. En celular va arriba de Viajes en turno; en computadora,
  dentro de esa tarjeta, sobre la lista. Desaparece al completar los 3.
- **Sin saldo** (spec 051 §8.5, D-04): "+ Nuevo envío" se ve deshabilitado con "Sin envíos
  disponibles"; al tocarlo explica y ofrece "Comprar envíos", que abre el WhatsApp de soporte
  del dueño (spec 051, D-07). Se habilita solo al acreditar un
  paquete (evento de saldo en vivo).
- Bandeja: motivo nuevo "Sin saldo de envíos" cuando WhatsApp pasa a una persona por falta de saldo
  (tenant/031 RN-178).

## Versión 1.9 (2026-12-23): Viajes en turno más angosta

Implementada el 2026-12-23. Cambia la sección 6 y agrega criterios a la sección 12.

| # | Decisión |
|---|---|
| D-54 | En computadora, la tarjeta Viajes en turno baja de 22rem (352 px) a **17rem (272 px)**. El ancho que libera se lo queda el mapa. En celular no cambia: sigue a todo lo ancho, arriba del mapa (sección 9) |
| D-55 | "+ Nuevo envío" del encabezado se vuelve un **botón redondo solo con "+"**, morado. Al pasar el mouse dice "Nuevo envío" (tooltip y `aria-label`). Sin saldo (versión 1.8) es el mismo círculo, gris, con el ícono de prohibido; tooltip "Sin envíos disponibles" y al tocarlo abre el mismo aviso con "Comprar envíos". Reemplaza el texto del botón de D-22 y de la versión 1.8 |
| D-56 | En cada renglón, la dirección de destino va en **una sola línea y se corta con "…"** si no cabe; la dirección completa aparece al pasar el mouse. El precio y "Hace X min" siguen a la derecha |
| D-57 | La maqueta del Panel de la página de inicio (landing) **no cambia** |

- **Sección 6:** Viajes en turno mide 17rem de ancho fijo; el mapa ocupa el resto de la fila.
- **Primeros pasos** y el aviso "Se acabaron tus envíos" se quedan dentro de la tarjeta; con menos
  ancho pueden ocupar más líneas.
- El centrado del mapa con los paneles (`enfoqueConPaneles`) mide el ancho real de la tarjeta; no
  necesita cambios.

**Criterios de aceptación (agregados a la sección 12):**

- En computadora, la tarjeta Viajes en turno mide 17rem y el mapa es 5rem más ancho que antes.
- El encabezado (ícono, "Viajes en turno (N)", punto de conexión y "+") cabe en una sola línea, con
  saldo y sin saldo, con N de hasta 3 cifras.
- El "+" muestra "Nuevo envío" al pasar el mouse y lo anuncia el lector de pantalla; el espectador
  sigue sin verlo (D-22).
- Una dirección larga se corta con "…" sin empujar el precio ni la hora fuera de la tarjeta.
- En celular la tarjeta se ve igual que antes, salvo el botón "+".

## Versión 1.10 (2026-12-23): mensajes al repartidor desde su globo, sin envío

Decisión del dueño del 2026-12-23. Hasta la versión 1.9 solo se le podía escribir al repartidor
durante un envío (sección 14). Si un repartidor lleva minutos parado sin aceptar envíos, el
despachador no tenía cómo preguntarle si todo está bien. Ahora, con un clic en el globo del
repartidor en el mapa (spec 033 v1.1), se abre su tarjeta y se le puede escribir en todo momento.
La app cambia por la spec 020, versión 2026-12-23. Implementada el 2026-12-23.

### Decisiones

| # | Decisión |
|---|---|
| D-58 | Clic en el globo de un repartidor abre su **tarjeta**, colgada del globo. Pasar el mouse sigue mostrando solo el nombre (spec 033, D-10 en su versión 1.1) |
| D-59 | Lo que se escribe desde la tarjeta va a una **conversación general por repartidor**, aparte de la del envío. Se guarda en una libreta nueva por repartidor, no en `pedido_notas` (adición técnica 1, opción A). Aunque el repartidor lleve un envío, lo escrito en la tarjeta no va al envío; lo del envío se sigue escribiendo en "Ver detalle" (versión 1.3) |
| D-60 | La tarjeta muestra solo los mensajes **de hoy**. Los anteriores se guardan pero no se muestran |
| D-61 | Cada mensaje de despacho muestra **✓✓ "visto"** cuando el repartidor lo vio. No hay ✓ de "llegó" (adición técnica 3). Solo en la conversación general; la del envío no cambia |
| D-62 | El repartidor **solo contesta**: no puede iniciar la conversación general |
| D-63 | El aviso automático de "repartidor parado" queda **pospuesto** (adición técnica 2). Por ahora el despachador lo nota viendo el mapa |

### Reglas

- **RN-MD-20.** La tarjeta muestra el nombre completo del repartidor, su estado ("Libre" o
  "En viaje · {folio}" de su viaje activo), los mensajes de hoy (desde las 00:00 de la hora de la
  flotilla) entre despacho y él, en orden, con su hora y quién escribió ("Despacho · {nombre}" o
  "Repartidor"), y al final la caja "Escribir al repartidor".
- **RN-MD-21.** Se abre con clic en el globo y se queda abierta hasta cerrarla con ✕, clic fuera o
  Esc. Solo hay una tarjeta abierta a la vez: abrir otra cierra la anterior. Si el repartidor se
  desconecta, su globo desaparece y la tarjeta se cierra.
- **RN-MD-22.** Solo se escribe a repartidores con globo en el mapa (conectados). El servidor
  rechaza el mensaje si el repartidor no está conectado o es de otra flotilla.
- **RN-MD-23.** Escriben el dueño y los despachadores. El espectador ve el nombre, el estado y los
  mensajes, sin la caja. Hasta 500 caracteres; Enter envía y Shift+Enter hace salto de línea, igual
  que RN-MD-01.
- **RN-MD-24.** Cada mensaje se guarda en la libreta del repartidor (tabla nueva, ligada al
  repartidor y sin envío) con su origen (`DESPACHADOR` o `REPARTIDOR`), el usuario que lo escribió si
  es de despacho, su hora y la hora en que el repartidor lo vio. Al repartidor le llega con push
  "Mensaje de despacho" (spec 020, RN-MD-30).
- **RN-MD-25.** La respuesta del repartidor llega en tiempo real por el canal
  `tenant.{slug}.panel`. Si la tarjeta está abierta aparece en ella; si no, el globo del repartidor
  muestra una marca 📝 (spec 033, D-21) hasta que alguien abre su tarjeta.
- **RN-MD-26.** Junto a cada mensaje de despacho aparece ✓✓ cuando el repartidor lo vio (spec 020,
  RN-MD-35). Mientras no lo ha visto, el mensaje no lleva marca. El ✓✓ también llega en tiempo real.
- **RN-MD-27.** La conversación general no aparece en el Detalle del envío ni la del envío en la
  tarjeta. RN-MD-01 a RN-MD-06 no cambian.
- **RN-MD-28.** Funciona igual en modo automático y en manual (spec 034).
- **RN-MD-29.** La tarjeta reemplaza al menú de la gotita de la spec 046 (§12): sus botones
  "Modificar ruta" (o "Modificar ruta #{folio}" con varios envíos) quedan dentro de la tarjeta, debajo
  del nombre, con las mismas condiciones de permiso.

**Nota técnica.** El aviso por socket al Panel (`conductor.mensaje`) sí lleva el texto, porque el
canal del Panel solo lo escuchan el dueño y los despachadores. El de la app no lo lleva: su canal lo
escucha toda la flotilla, así que la app de ese repartidor pide los mensajes a `/conductor/mensajes`
(spec 020, RN-MD-30).

### Criterios de aceptación

1. Clic en el globo de un repartidor libre: se abre su tarjeta con su nombre, "Libre" y la caja.
   Pasar el mouse sobre otro globo solo muestra el nombre.
2. El despachador escribe "¿Todo bien?": el repartidor recibe el push "Mensaje de despacho" sin
   tener envío.
3. El repartidor abre la app y ve el mensaje: en la tarjeta aparece ✓✓ en tiempo real.
4. El repartidor contesta "Todo bien 👍" con la tarjeta cerrada: su globo muestra 📝; al abrir la
   tarjeta se ve la respuesta como "Repartidor" y el 📝 desaparece.
5. A un repartidor en viaje se le escribe desde su globo: la tarjeta dice "En viaje · PED-…" y el
   mensaje no aparece en el Detalle de ese envío.
6. Un mensaje a un repartidor desconectado o de otra flotilla, enviado directo al servidor, se
   rechaza.
7. El espectador abre la tarjeta y no ve la caja.
8. Los mensajes de ayer no aparecen en la tarjeta, pero siguen guardados.

## Versión 1.11 (2026-12-26): botón 💬 con los mensajes de repartidores

Decisión del dueño del 2026-12-26 (misión M3, opción A de tres). Con la versión 1.10, la única
señal de que un repartidor contestó en la conversación general era un 📝 en su globo: sin número,
sin contador y sin aviso en la pestaña. El despachador no lo notaba si el globo quedaba fuera de la
vista, tapado por Viajes en turno o si estaba en otra pantalla. Además, si el repartidor contestaba
y se desconectaba, su globo desaparecía y ya no había cómo leer la respuesta. Implementada el
2026-12-26, sin desplegar. La app no cambia.

En la auditoría también apareció una falla de la versión 1.10: el Panel escuchaba los avisos
`conductor.mensaje` y `conductor.mensajes-actualizados` en el canal de conductores, pero el servidor
los manda por `tenant.{slug}.panel`. La respuesta, el 📝 y el ✓✓ solo aparecían al reconciliar el
Panel (al volver a la pestaña o al reconectarse). Se corrige aquí (RN-MD-47).

### Decisiones

| # | Decisión |
|---|---|
| D-64 | La barra superior suma un **botón 💬 "Mensajes de repartidores"**, entre el control de la flotilla y el ícono de WhatsApp, con un globo rojo con el número de respuestas sin abrir. Se ve en todas las pantallas del tenant, no solo en el Panel. Es una excepción acotada a D-07 (no hay campana general) |
| D-65 | **Sin sonido** ni push, igual que el contador de WhatsApp (spec 031, RN-55) |
| D-66 | Solo la **conversación general**. Las respuestas del chat de un envío siguen con su 📝 en Viajes en turno, Viajes tomados y "Ver detalle" (RN-MD-05 y RN-MD-06), y no suman en el botón |

### Reglas

- **RN-MD-40.** El número del botón es la suma de las respuestas de repartidores **de hoy** que
  nadie del Panel ha abierto (las mismas del 📝 de cada globo). Sin respuestas sin abrir, el botón
  queda sin globo rojo. Se actualiza en tiempo real por el canal `tenant.{slug}.panel`.
- **RN-MD-41.** Al tocarlo se abre "Mensajes de repartidores · hoy": un renglón por repartidor con
  mensajes de hoy en su conversación general, conectado o no, el más reciente arriba. Cada renglón
  lleva el color del repartidor, su nombre (en negritas si tiene respuestas sin abrir), "desconectado"
  si ya no tiene globo, la hora del último mensaje, el texto de ese mensaje en una línea (con
  "Despacho: " delante si fue de despacho) y un globo rojo con sus respuestas sin abrir. Sin mensajes
  hoy dice "Hoy no hay mensajes con repartidores". Se cierra con Esc o con un clic fuera.
- **RN-MD-42.** Clic en un repartidor **conectado**: en el Panel, el mapa centra su globo y se abre su
  tarjeta (RN-MD-20), con lo que sus respuestas quedan leídas (RN-MD-25). Desde otra pantalla lleva
  al Panel y hace lo mismo en cuanto carga; si para entonces ya se desconectó, solo abre el Panel.
- **RN-MD-43.** Clic en un repartidor **desconectado**: su conversación de hoy se abre dentro del
  mismo menú, con "←" para volver a la lista, solo para leer, y la nota "Está desconectado: no se le
  puede escribir hasta que vuelva a conectarse". Abrirla deja sus respuestas leídas. RN-MD-22 no cambia.
- **RN-MD-44.** El botón lo ven el dueño y los despachadores. El espectador también lo ve y puede
  leer, pero no deja nada como leído (RN-MD-23). El servidor no le da la lista a ningún otro rol.
- **RN-MD-45.** Con respuestas sin abrir, el título de la pestaña del navegador empieza con el número
  entre paréntesis: "(2) …". Sin ellas, vuelve a su título normal.
- **RN-MD-46.** El 📝 del globo cuenta solo respuestas **de hoy**, las mismas que la tarjeta puede
  mostrar (D-60). Una respuesta de ayer que nadie abrió ya no deja el 📝 puesto sin nada que leer;
  sigue guardada.
- **RN-MD-47.** El Panel escucha la conversación general en `tenant.{slug}.panel`. Si la tarjeta de
  ese repartidor está abierta cuando llega su respuesta, el Panel la marca leída también en el
  servidor (antes solo se quitaba en pantalla y el 📝 volvía al reconciliar).

### Datos y servidor

- `GET /api/v1/t/{slug}/conductores/conversaciones` (AdminCliente y Despachador, bucket
  `tenant-panel-lectura`): `data` con `id_conductor`, `nombre`, `color`, `conectado`, `sin_leer` y
  `ultimo` (`id_mensaje`, `texto`, `origen`, `created_at`), ordenada por el último mensaje, el más
  reciente primero. Sin tabla nueva ni migración: sale de `conductor_mensajes`.
- `GET /conductores/{conductor}/mensajes` y `POST /conductores/{conductor}/mensajes/leidos` ya
  servían para un repartidor desconectado; ahora el botón los usa (RN-MD-43).

### Componentes

- Nuevos: `MensajesRepartidoresBoton.vue` (botón y menú), `MensajesGeneralesLista.vue` (la lista de
  mensajes que comparten la tarjeta y el menú), el store `mensajesRepartidores` y
  `lib/mensajesRepartidores.ts` (con sus pruebas).
- A modificar: `UiBarraSuperior.vue` (slot `mensajes`), `TenantLayout.vue`, `PanelView.vue`
  (`?repartidor=`), `TarjetaConductorMapa.vue`, el store `panel` (canal y marca de leídos),
  `ConductorMensajeController`, `ConductorMensaje` y `Conductor`.

### Criterios de aceptación

1. Un repartidor contesta "Todo bien 👍" con su tarjeta cerrada: el botón 💬 muestra 1 y la pestaña
   empieza con "(1)" sin recargar, y el globo muestra 📝 en tiempo real.
2. El despachador está en Clientes: el botón 💬 muestra el mismo número; al tocar al repartidor
   conectado lo lleva al Panel con su tarjeta abierta, y el número baja a 0 en todas las pantallas.
3. Un repartidor contesta y se desconecta: en la lista aparece "desconectado"; al tocarlo se lee su
   conversación en el menú, sin caja, y el número baja.
4. Con la tarjeta del repartidor abierta llega su respuesta: aparece en la tarjeta, el botón no la
   suma y al recargar la página tampoco hay 📝.
5. Una respuesta del chat de un envío no cambia el número del botón; sigue marcando 📝 en las listas.
6. Una respuesta de ayer sin abrir no suma en el botón ni pone 📝.
7. El espectador ve el botón y lee, pero el número no baja por él.
8. No hay ningún sonido.

## Versión 1.12 (2026-12-26): un solo chat entre despacho y cada repartidor

Decisión del dueño del 2026-12-26 (asunciones, preguntas, adiciones técnicas y spec aprobadas en la
misión "Eliminar chat conductor"). Con la versión 1.10 había dos chats con el mismo repartidor: el
del envío (sección 14, en "Ver detalle") y la conversación general de su globo. Despacho no sabía
dónde escribir, el repartidor veía mensajes en dos lugares y no podía escribir primero. Ahora hay un
solo canal en todo momento: la conversación general de `conductor_mensajes`. La app cambia por la
spec 020, versión 2026-12-26 (1.8.2, versionCode 17). Implementada el 2026-12-26 en la misión M5,
sin desplegar.

### Decisiones

| # | Decisión |
|---|---|
| D-67 | **Un solo chat despacho–repartidor**: la conversación general de `conductor_mensajes` (versión 1.10). Se quita el chat del envío entre despacho y repartidor (sección 14 y versión 1.3). Reemplaza la parte de D-59 "aparte de la del envío" |
| D-68 | "Ver detalle" del envío ya **no tiene la caja "Escribir al repartidor"** ni mensajes de despacho o del repartidor, sin reemplazo. Conserva las indicaciones, quién entrega y las notas del cliente |
| D-69 | El repartidor **puede escribir primero** en todo momento. Reemplaza D-62 |
| D-70 | Cuando el repartidor escribe primero, el Panel hace un **tono corto**. Sus respuestas siguen sin sonido. Excepción acotada a D-65 |
| D-71 | Se puede escribir a un repartidor **desconectado**; le llega por push |
| D-72 | Los mensajes viejos `DESPACHADOR` y `REPARTIDOR` de `pedido_notas` se **conservan guardados y ocultos** en todas las pantallas y respuestas de la API. No se borran ni se mueven |

### Reglas

- **RN-MD-50.** Etiqueta del viaje: si el repartidor tiene un viaje activo al guardarse un mensaje
  (de despacho o suyo), el mensaje guarda ese `id_pedido` y se muestra "ENV-…" junto a la hora (en la
  tarjeta y en la lista del botón 💬). Con varios envíos activos, el último que tomó. La etiqueta es
  el folio del envío con "ENV-" en lugar de "PED-" ("PED-000047" → "ENV-000047"), solo en el chat
  (decisión del dueño del 2026-12-26); el folio sigue siendo "PED-…" en el resto del sistema y en
  WhatsApp. La pone el servidor en `numero_pedido` de los mensajes, así el Panel y la app la
  muestran igual.
- **RN-MD-51.** "Ver detalle" sin caja ni mensajes `DESPACHADOR`/`REPARTIDOR`. El servidor rechaza
  `POST /pedidos/{pedido}/notas` de despacho (410, "Ya no se escribe al repartidor desde el envío").
- **RN-MD-52.** "Escribe primero" = el repartidor manda un mensaje sin que haya un mensaje de
  despacho de hoy sin contestar (posterior a su última respuesta). Suma en el botón 💬, pone el 📝 en
  su globo y dispara el tono.
- **RN-MD-53.** Tono: una vez por mensaje, en las pestañas del dueño y de los despachadores; el
  espectador no. Si el navegador bloquea el audio, aviso discreto "Toca para activar el sonido" bajo
  el botón 💬; el primer toque en la página lo activa.
- **RN-MD-54.** Desconectado: desde el botón 💬, la conversación de un repartidor desconectado **sí**
  tiene caja. Reemplaza la nota de RN-MD-43 y la parte "conectado" de RN-MD-22. Otra flotilla sigue
  rechazada.
- **RN-MD-55.** El 📝 de Viajes en turno, Viajes tomados y "Ver detalle 📝 N" cuenta **solo notas
  `CLIENTE`** (cambia RN-MD-05 y RN-MD-06). Las respuestas del repartidor cuentan en el botón 💬.
- **RN-MD-56.** Apps viejas: `POST /conductor/pedidos/{pedido}/notas` se sigue aceptando, pero se
  guarda en `conductor_mensajes` con el `id_pedido` de ese envío (no en `pedido_notas`), con su aviso
  al Panel. Responde igual que antes (el viaje, 201).
- **RN-MD-57.** Freno: el repartidor manda como mucho **10 mensajes por minuto** (por las dos
  rutas); después, 429 con el mensaje "Espera un momento antes de escribir otra vez".
- **RN-MD-58.** Reemplaza RN-MD-27: el chat único es el único chat con el repartidor.

### Datos y servidor

- `conductor_mensajes` suma `id_pedido` (nullable, con índice `id_pedido, origen`; migración de
  tenant `2026_12_30_100000`). Nada se borra de `pedido_notas`.
- `Pedido::notas()` devuelve solo las notas `CLIENTE` (D-72): así quedan fuera del Panel
  (`PedidoResource`, lista y "Ver detalle"), de la app (`Conductor\PedidoResource`, todas las
  versiones) y de "trae indicaciones" de la oferta.
- El aviso `conductor.mensaje` del Panel y los mensajes de `GET /conductores/{conductor}/mensajes` y
  `GET /conductores/conversaciones` (`ultimo`) suman `numero_pedido` (texto o nulo). El aviso suma
  además `escribe_primero` cuando el mensaje es del repartidor.
- Contrato con la app 1.8.2: `GET /conductor/mensajes` → `{ mensajes: [{ id_mensaje, texto, origen,
  created_at, numero_pedido }], respuestas_rapidas }`, con las respuestas del viaje si lleva uno y
  las de sin viaje si no (spec 020, RN-MD-61). `POST /conductor/mensajes { texto }` (máx. 300) → 201
  con la misma forma; ya no exige un mensaje previo de despacho (antes 409).
- Un mensaje de despacho ya no genera push de "nota del envío": solo el "Mensaje de despacho" de la
  conversación general (spec 020, RN-MD-30).

### Componentes

- Nuevos: `CajaMensajeRepartidor.vue` (la caja que comparten la tarjeta y el botón 💬) y
  `lib/tonoMensaje.ts` (el tono con Web Audio y el aviso de audio bloqueado).
- A modificar: `IndicacionesViaje.vue` (sin caja ni mensajes), `TarjetaConductorMapa.vue`,
  `MensajesGeneralesLista.vue` (folio), `MensajesRepartidoresBoton.vue` (caja para desconectados,
  folio y aviso de sonido), los stores `panel` (sin `escribirAlRepartidor`; el 📝 de las listas solo
  con notas del cliente) y `mensajesRepartidores` (tono y escribir), `lib/mensajesRepartidores.ts`
  (`debeSonar`); en el servidor `ConductorMensajeService`, `ConductorMensaje`, `Pedido`, los dos
  `PedidoController`, `MensajeController` de la app, `ConductorMensajeController`, los dos
  `PedidoResource`, y en el agente `DetectorDeEventos` y `VerEnvioOperativo` (spec 050, §5.8).

### Criterios de aceptación

1. "Ver detalle" de un envío en camino: sin caja ni mensajes del repartidor; las notas del cliente sí.
2. A un repartidor en viaje se le escribe desde su globo: el mensaje sale con "ENV-…" (su folio
   "PED-…" con ENV).
3. El repartidor escribe primero "Problema con la moto": suena el tono, el botón 💬 sube a 1 y su
   globo muestra 📝. Una respuesta suya a despacho no suena.
4. A un desconectado se le escribe desde el botón 💬: le llega push; el ✓✓ sale hasta que abre la app.
5. Con la app 1.8.1, "Voy para allá" por `POST /conductor/pedidos/{id}/notas` aparece en el chat
   único con el folio.
6. El mensaje 11 del mismo minuto se rechaza con 429.
7. Los mensajes viejos del chat del envío siguen en la base y no salen en ninguna pantalla ni API.
8. El agente sigue detectando "No contesta el cliente" escrito en el chat único durante un viaje.
