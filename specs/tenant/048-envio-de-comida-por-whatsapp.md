# SPEC-048 — Envío de comida por WhatsApp (restaurantes)

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-048 |
| Módulo | WhatsApp / Pedidos / App del repartidor |
| Versión | 1.2 |
| Estado | Aprobada el 2026-12-20 (decisiones D-01 a D-08 y asunciones A-01 a A-08). Implementada el 2026-12-20 (backend, Panel y app 1.8.0 vc15) y desplegada ese día (29374bd) con el interruptor apagado. 1.1 del 2026-12-21: RN-30 vuelve a lo decidido en D-07, sin repartidores con la app nueva la combinación 3 pasa a un despachador (D-09). 1.2 del 2026-12-21 (sin implementar): RN-02 se cumple también con el agente de logística encendido (spec 050; 031 RN-177) |
| Depende de | SPEC tenant/031 (bot de WhatsApp: hoja, frases fijas, una llamada a la IA, resumen, confirmación, duplicados), SPEC tenant/006 (alta de pedidos, formas de pago, programación de 15 en 15), SPEC tenant/020 (oferta y aceptación), SPEC tenant/031 §4 (reglas del dinero, adelanto y regreso), SPEC tenant/043 (enlace de seguimiento), SPEC tenant/044 (promociones), SPEC tenant/045 (tarifa nocturna), SPEC tenant/046 (oferta solo a la app con la versión mínima), SPEC tenant/047 (Panel de despacho) |
| Modifica | SPEC tenant/031 → 1.14 (D37), SPEC tenant/006 (sección "Cambios por la spec 048"), SPEC tenant/020 (sección "Cambios por la spec 048"), SPEC tenant/047 (sección "Cambios por la spec 048") |
| Reemplaza | — |

---

> **Nombres:** las claves, columnas, clases y rutas nuevas son propuestas y pueden cambiar al
> programarlas.

> **Producción:** nada de esta spec se despliega sin autorización expresa del dueño. Sale apagada en
> todas las flotillas (D-07): mientras el interruptor esté apagado, el bot se ve y se comporta
> exactamente como hoy, con dos botones.

## 1. Historia de usuario

Como restaurante que ya recibió un pedido por sus propios medios (teléfono, redes, mostrador),
quiero pedirle a Moto Panda un repartidor por WhatsApp en pocos mensajes, para que le lleve la
comida a mi cliente y, si hace falta, se la cobre.

**Ejemplo.** Ariana, de Pizza Dely, toca **🍔 Enviar comida**. Da su negocio, la dirección del
local, la del cliente, el nombre y teléfono del cliente, dice que hay que cobrarle $250 de comida,
que el envío lo paga el restaurante y que la pizza está lista en 40 minutos. El bot cotiza $50,
muestra el resumen y, al confirmar, agenda el viaje para que se publique 15 minutos antes de que la
comida esté lista. Al recoger, el repartidor le entrega a Ariana $200 ($250 de la comida menos $50
del envío) y al entregar le cobra $250 al cliente.

## 2. Objetivo

- Que un restaurante pida un repartidor por el mismo WhatsApp de la flotilla, con un flujo propio
  y corto, sin tocar las dos modalidades que ya existen.
- Reutilizar todo lo que ya existe: hoja de la conversación, IA, direcciones, cotización, resumen,
  confirmación sin duplicados, creación de pedidos, publicación, Panel, app del repartidor y
  seguimiento.
- Manejar el dinero de la comida separado del envío, en las cuatro combinaciones, sin que el
  importe de la comida se confunda con lo que gana el repartidor.

## 3. Alcance

**Incluye**

- Tercer botón **🍔 Enviar comida** al inicio de cada visita y su sentido `COMIDA` en la hoja.
- Las preguntas de la modalidad (§6), el resumen (§8) y la confirmación (§9).
- Nombre del negocio en el cliente y dirección del local recordada desde el segundo pedido (D-02).
- Las cuatro combinaciones de dinero, con una forma de pago nueva para la combinación 3 (D-03).
- Tiempo de preparación con publicación inmediata o agendada (D-04).
- Indicaciones repartidas entre recogida y entrega (D-05).
- Cambios en la app del repartidor para la forma de pago nueva y la oferta de la combinación 3 solo
  a la app nueva (D-07).
- Interruptor por flotilla, apagado al subir.
- Pruebas automáticas (§13).

**No incluye**

- Catálogo, menú, carrito, inventario, varios empleados o teléfonos por negocio (marketplace).
- Forma de pago de la comida o del envío (efectivo o transferencia).
- Avisos nuevos al restaurante o al cliente final (el aviso a quien recibe de la 031 v1.7 sigue
  siendo una decisión aparte).
- Etiqueta 🍕 aparte en la app o en el Panel (D-05).
- Crear envíos de comida desde el Panel o la app de clientes: la forma de pago nueva solo nace por
  WhatsApp en esta versión.
- Gemini como motor de la conversación (D-01). Gemini sigue solo para los audios (031 v1.10).
- Cambios en tarifas, créditos, comisiones, cancelaciones ni cambios de ruta.

## 4. Decisiones

| # | Decisión |
|---|---|
| D-01 | **Motor.** La modalidad usa el bot actual con Claude Haiku: frases fijas, una sola llamada a la IA con salida por esquema y el servidor decide la siguiente pregunta (031 D17, D18, RN-22). Si más adelante se adopta un agente, la comida se muda con las otras dos modalidades. |
| D-02 | **El restaurante vive en el cliente.** Campo nuevo opcional `clientes.nombre_negocio`. La dirección del local se guarda en `direcciones_clientes` con el negocio como `alias`. Desde el segundo pedido el bot ofrece "¿Lo recogemos en Pizza Dely, …?" con **Sí, ahí** y **Otra dirección**. Límite aceptado: dos teléfonos del mismo negocio son dos clientes. |
| D-03 | **Adelanto como hoy y las cuatro combinaciones.** El repartidor adelanta la comida al recoger (031 D9) y, si el cliente no paga, aplica el regreso (031 D10). En la combinación 3 (comida por cobrar, el restaurante paga el envío) el restaurante descuenta el envío del adelanto: el repartidor le entrega la comida menos el envío y al entregar cobra solo la comida. Forma de pago nueva `REMITENTE_PAGA_ENVIO_PRODUCTOS`. |
| D-04 | **Preparación.** Ya está lista, o la hora en que estará lista queda a menos de 15 minutos: se publica al confirmar. Si no, se agenda a la hora en que estará lista, **redondeada hacia atrás** al cuarto de hora (solo comida; lo demás sigue hacia adelante, 031 D36), y la publica `pedidos:publicar-agendados` 15 minutos antes. Tope de 3 horas. |
| D-05 | **Indicaciones.** Una sola pregunta; la IA reparte cada indicación entre recogida y entrega con el mecanismo de la 031 v1.9. Si no se sabe a qué punto va, va a la entrega. El pedido se reconoce por "🍕 Pedido de comida · {negocio}" en qué se envía. |
| D-06 | **Enlace de seguimiento.** La confirmación promete el enlace; llega con el aviso de repartidor asignado que ya existe (031 D25). La spec 043 no cambia. |
| D-07 | **Encendido.** Interruptor por flotilla, apagado al subir. La combinación 3 se ofrece solo a repartidores con la versión nueva de la app, como la spec 046. |
| D-08 | **Documento.** Spec nueva 048 con notas de versión en 031, 006, 020 y 047. |
| D-09 | **Versión 1.1 (2026-12-21).** Al programar la 1.0, RN-30 se apartó de D-07: el bot explicaba que no se podía y volvía a preguntar quién paga, y la spec se ajustó al código sin preguntarle al dueño. El dueño confirmó lo que había elegido: sin ningún repartidor con la app nueva, la combinación 3 **pasa a un despachador**, que acuerda con el restaurante otra forma de pago (el cliente paga el envío junto con la comida, o la comida ya va pagada). A-06 no cambia: el Panel no crea la forma de pago nueva. |

## 5. Inicio de la visita y menú

- **RN-01.** Con el interruptor encendido, la pregunta "¿Qué necesitas hoy?" (031 RN-102) lleva tres
  botones: **📦 Enviar algo** (`sentido_enviar`), **🛵 Recibir algo** (`sentido_recibir`) y
  **🍔 Enviar comida** (`sentido_comida`). Los títulos caben en los 20 caracteres de Meta. Con el
  interruptor apagado salen solo los dos de hoy.
- **RN-02.** Escribir "envío comida", "mando un pedido de comida", "soy de un restaurante", "tengo
  un pedido de mi negocio" o algo igual vale como tocar **🍔 Enviar comida**, y la IA lo marca como
  sentido `comida` (031 RN-103). Si el primer mensaje ya trae datos, se anotan igual.
  (1.2) Con el agente de logística encendido (spec 050), el agente reconoce estos mensajes y se los
  pasa tal cual al bot, que sigue esta spec (031 RN-177).
- **RN-03.** El sentido se guarda en `whatsapp_solicitudes.sentido = 'COMIDA'`. Con el interruptor
  apagado, la IA no recibe la opción `comida` en su esquema y un mensaje así sigue como `ENVIAR`.
- **RN-04.** El saludo de la visita (031 RN-101), el envío activo (031 RN-107), las preguntas
  frecuentes, los audios, "hablar con una persona", la despedida y la pausa del bot no cambian.
- **RN-05.** Si a media conversación el restaurante cambia de modalidad ("no, mejor es un paquete"),
  se conserva lo que sirve en las dos (direcciones, quien recibe) y se pregunta lo que falte de la
  modalidad nueva, igual que hoy al cambiar entre enviar y recibir.

## 6. Preguntas, en orden

Una pregunta por mensaje; lo que el restaurante ya dijo se salta, aunque lo diga todo en un mensaje
(031 RN-105). Cualquier dato se puede corregir antes de confirmar. Las frases son versiones de
`FrasesBot` (031 D17): la primera es la del documento del dueño; se agregan una o dos más al azar.

| Paso | Clave de la frase | Pregunta | Botones | Se salta si |
|---|---|---|---|---|
| 1 | `comida_negocio` | "¡Perfecto! 🍔🛵 ¿Cuál es el nombre de tu restaurante o negocio?" | — | el cliente ya tiene `nombre_negocio` (RN-07) |
| 2 | `comida_recogida` | "¡Mucho gusto, {nombre}! 😊 ¿En qué dirección se encuentra {negocio}? Puedes escribirme la dirección o compartirme la ubicación. 📍" | — (o **Sí, ahí** / **Otra dirección** con la dirección guardada, RN-08) | ya hay recogida |
| 3 | `comida_entrega` | "¿En qué dirección vamos a entregar el pedido? Puedes escribirme la dirección o compartir la ubicación de tu cliente." | — | ya hay entrega |
| 4 | `comida_destinatario` | "¿Cuál es el nombre y número de teléfono del cliente que recibirá el pedido?" | — | ya están los dos |
| 4b | `comida_destinatario_nombre` / `comida_destinatario_telefono` | Solo el dato que falte | — | — |
| 5 | `comida_pagada` | "¿El pedido ya está pagado o necesitamos cobrarle al cliente al momento de la entrega?" | **Ya está pagado** / **Cobrar al cliente** | ya se sabe |
| 6 | `comida_importe` | "¿Cuál es el importe total de la comida que debemos cobrarle al cliente, sin incluir el costo del envío? 💵" | — | comida pagada, o ya hay importe |
| 7 | `comida_quien_paga` | "¿Quién pagará el costo del envío? 🛵" | **El restaurante** / **El cliente** | ya se sabe |
| 8 | `comida_preparacion` | "¿En cuánto tiempo estará listo el pedido para recogerlo? 🍕" | **Ya está listo** / **En 15 minutos** / **Otro tiempo** | ya se sabe |
| 8b | `comida_minutos` | "¿En cuántos minutos estará listo tu pedido? ⏱️" | — | — |
| 9 | `comida_indicaciones` | "¿Tienes alguna indicación especial para el repartidor?" | **Agregar indicaciones** / **Sin indicaciones** | ya dio indicaciones en algún mensaje |
| 9b | `comida_indicaciones_texto` | "📝 Escribe las indicaciones que debe tener en cuenta el repartidor al recoger o entregar el pedido." | — | — |
| 10 | — | Resumen (§8) y "¿Confirmamos tu envío?" | **Confirmar envío** / **Modificar datos** / **Cancelar** | — |

### Paso 1: negocio y persona

- **RN-06.** De "Ariana de Pizza Dely" la IA saca la persona (`nombre_cliente` = Ariana) y el negocio
  (`nombre_negocio` = Pizza Dely). Si solo dice el negocio, no se pide el nombre de la persona: el
  cliente nuevo se registra con el nombre del negocio (el sistema necesita un nombre, 031 RN-39) y
  la frase del paso 2 saluda sin nombre ("¡Mucho gusto! 😊 …").
- **RN-07.** Con un cliente que ya tiene `nombre_negocio`, el paso 1 se salta y el bot lo usa. Si el
  restaurante dice otro negocio, se usa el nuevo en este pedido y se guarda al confirmar.
- **RN-08.** Con la dirección guardada del negocio (la más reciente con `alias` = el negocio, o la más
  reciente del cliente si no hay), el paso 2 es: "¿Lo recogemos en {negocio}, {dirección}?" con
  **Sí, ahí** y **Otra dirección** (031 RN-40). Al confirmar, la recogida se guarda con
  `alias` = negocio (D-02).
- **RN-09.** El teléfono del restaurante es el de su WhatsApp (031 RN-156) y no se pregunta.

### Pasos 2 a 4: direcciones y quien recibe

- **RN-10.** Las direcciones usan el mismo ubicador de hoy: texto, ubicación compartida, enlace de
  Google Maps, negocio por su nombre, calles de cruce e indicaciones separadas (031 RN-38, RN-113 a
  RN-122, RN-129 a RN-133). Si hay varias opciones, el bot las ofrece como hoy.
- **RN-11.** El teléfono de quien recibe se valida como hoy en el bot (10 dígitos de México). Si el
  restaurante da solo el nombre o solo el teléfono, se pregunta solo lo que falta (pasos 4b).

### Pasos 5 a 7: dinero

- **RN-12.** **Ya está pagado** → `cobro_producto = no`, `importe_producto = 0`, y se salta el
  paso 6. **Cobrar al cliente** → `cobro_producto = si` y paso 6. "Ya pagó", "pagó por
  transferencia", "es contra entrega", "cóbrale" valen igual que los botones.
- **RN-13.** El importe se entiende en "250", "$250", "250 pesos", "$250.00" o "doscientos
  cincuenta". El servidor lo guarda con dos decimales (`decimal(10,2)`), lo exige mayor que cero y
  menor que el tope que ya usa el bot para productos. Si no es claro, vuelve a preguntar. La IA
  nunca calcula totales.
- **RN-14.** **El restaurante** → `quien_paga = remitente`; **El cliente** → `quien_paga =
  destinatario`. Elegir quién paga no registra nada como pagado.
- **RN-15.** En esta modalidad no aplica 031 RN-06: la combinación comida por cobrar + el restaurante
  paga el envío se admite (D-03, §7), salvo en el caso de RN-30.

### Paso 8: preparación

- **RN-16.** **Ya está listo** → 0 minutos. **En 15 minutos** → 15. **Otro tiempo** → paso 8b. La IA
  entiende también "20 min", "media hora", "una hora", "hora y media" o "a las 3" y devuelve
  minutos o una hora exacta.
- **RN-17.** El servidor guarda `minutos_preparacion` y `lista_en` (= ahora + minutos, o la hora
  dicha) en la hoja.
- **RN-18.** Tope de 3 horas. Si pasa del tope, el bot dice "Para más de 3 horas, dime a qué hora
  quieres que lo recojamos" y la respuesta sigue la regla de programados de la 031 (RN-65 a RN-67,
  RN-160 a RN-162), pero redondeada hacia atrás (RN-20).
- **RN-19.** Si `lista_en` cae fuera del horario de atención, el bot lo explica con la frase de hoy
  (031 RN-67) y pregunta otra vez.
- **RN-20.** **Publicación (D-04).** `lista_en` se lleva al cuarto de hora **anterior** (o se queda
  si ya cae en uno): 13:47 queda 13:45. Si esa hora queda a menos de 15 minutos de ahora
  (`Programacion::ANTICIPACION_MINUTOS`), el pedido es "lo antes posible" y se publica al confirmar.
  Si no, se agenda con `fecha_servicio` y `hora_desde` = la hora redondeada, `hora_hasta` =
  `Programacion::horaHasta` y `lo_antes_posible = false`, y lo publica `pedidos:publicar-agendados`
  15 minutos antes. Ejemplos a las 13:07: listo ya o en 15 → al confirmar; en 20 (13:27 → 13:15) →
  al confirmar; en 40 (13:47 → 13:45) → se publica a las 13:30. El resto de los programados sigue
  redondeando hacia adelante (031 RN-160).

### Paso 9: indicaciones

- **RN-21.** Lo que el restaurante escribe se reparte entre `recogida_referencias` y
  `entrega_referencias` con la extracción de la 031 v1.9 (`*_indicaciones`). Si no queda claro a qué
  punto va, va a `entrega_referencias` (D-05). Tope de 500 caracteres por punto, como hoy.
- **RN-21 bis.** Si en cualquier mensaje anterior ya dio indicaciones, el paso 9 se salta.

## 7. Dinero

### Las cuatro combinaciones

Ejemplo: comida de $250, envío de $50, tarifa de regreso del 30% del envío = $15.

| # | Comida | Envío lo paga | `modalidad_pago` | `importe_cobro` | Al recoger | Al entregar | Si el cliente no paga |
|---|---|---|---|---|---|---|---|
| 1 | Pagada | Restaurante | `REMITENTE_PAGA_ENVIO` | 0 | Nada | Nada que cobrar | — |
| 2 | Pagada | Cliente | `RECEPTOR_PAGA_ENVIO` | 0 | Nada | Cobra $50 | — |
| 3 | Por cobrar | Restaurante | **`REMITENTE_PAGA_ENVIO_PRODUCTOS`** (nueva) | 250 | Entrega **$200** al restaurante | Cobra **$250** | El restaurante paga **$265** |
| 4 | Por cobrar | Cliente | `RECEPTOR_PAGA_ENVIO_PRODUCTOS` | 250 | Adelanta $250 | Cobra $300 | El restaurante paga $315 |

### Reglas

- **RN-22.** `importe_envio` lo calcula siempre el servidor (031 RN-01, RN-02; tarifa nocturna
  045). La IA nunca fija ni menciona precios.
- **RN-23.** `importe_cobro` es solo la comida. La ganancia del repartidor sigue siendo
  `importe_envio`; las comisiones (030) y el monedero no cambian.
- **RN-24.** **Combinación 3.** Al recoger, el repartidor entrega `importe_cobro − importe_envio`
  ($200). Al entregar, cobra `importe_cobro` ($250). Le queda el envío ($50). No hay dinero que
  devolver después.
- **RN-25.** Si en la combinación 3 la comida vale menos que el envío o lo mismo (por ejemplo $40 de
  comida y $50 de envío), no hay adelanto: el repartidor no entrega nada al recoger, cobra la comida
  al entregar y el restaurante le paga la diferencia al recoger. *(Asunción A-03.)*
- **RN-26.** **Regreso en la combinación 3.** Si el cliente no paga, el viaje pasa a `EN_REGRESO`
  como hoy (031 §4) y el restaurante le paga al repartidor lo que adelantó, el envío y la tarifa de
  regreso: $200 + $50 + $15 = **$265**. El repartidor termina con $65 (envío + regreso), igual que
  en la combinación 4. La tarifa de regreso se calcula y se guarda igual que hoy (031 RN-07).
- **RN-27.** **Con una promoción de envío gratis** (044) el envío no lo paga el restaurante: en la
  combinación 3 el descuento es $0, el repartidor adelanta la comida completa y cobra la comida. En
  el regreso, el restaurante devuelve el adelanto y la tarifa de regreso, sin el envío (031 v1.4).
  *(Asunción A-04.)*
- **RN-28.** **Total que se cobra al cliente final:** combinación 1 = $0; 2 = envío; 3 = comida;
  4 = comida + envío (sin envío si hay promoción).
- **RN-29.** Un cambio de ruta después de recoger (046) cobra el cargo extra como hoy; el descuento
  de la combinación 3 ya quedó fijo al recoger. *(Asunción A-05.)*
- **RN-30.** *(1.1, D-09)* La combinación 3 solo se ofrece a repartidores con la app nueva (§10).
  Si en la flotilla no hay **ningún** repartidor activo con esa versión, al elegir **El
  restaurante** con comida por cobrar el bot **pasa la conversación a un despachador**, con el mismo
  mecanismo de "hablar con una persona" (031 RN-59): "Para cobrar la comida cuando tú pagas el envío,
  te comunico con alguien de la flotilla. En un momento te escribe por aquí 🛵", más el teléfono de
  la flotilla si es urgente. La conversación queda en "Pide persona" y el bot se calla hasta "Volver
  al bot". La hoja se queda abierta con lo que ya dio el restaurante, sin quién paga el envío. El
  despachador acuerda otra forma de pago (combinación 1, 2 o 4) y crea el envío en el Panel, o toca
  "Volver al bot" para que el bot lo termine preguntando otra vez quién paga. Con el modo automático
  (spec 034, RN-12) no hay quien conteste: el bot no se calla, deja el teléfono de la flotilla y lo
  anota en la bitácora. En una prueba del agente de ventas (049, RN-29) no aplica.

## 8. Resumen

- **RN-31.** El resumen se arma en el servidor con las líneas de la 031 (RN-42, RN-69, RN-125) y
  estas propias de la comida:

```
🍕 Pedido de comida · Pizza Dely
⏱️ Listo a las 13:47 · buscamos la moto a las 13:30      (o: "Listo ya")
📦 Recoger en: Av. Tecnológico 52, Celaya
📝 Al recoger: Preguntar por Luis en caja
📍 Entregar en: Calle Clavel 15, Col. del Bosque
📝 Al entregar: Tocar el timbre del 2
👤 Recibe: Juan Pérez, 461 123 4567
💵 Comida: por cobrar $250                               (o: "ya pagada")
🛵 Envío: $50 (3.2 km), lo paga Pizza Dely
💰 Juan paga al recibir: $250
Al recoger, el repartidor te entrega $200 ($250 de la comida menos $50 del envío). Si Juan no paga,
te regresa la comida y tú le pagas $265: los $200, el envío y $15 por el regreso.
```

- **RN-32.** La última línea cambia por combinación: la 4 usa el texto de hoy ("te adelanta $250…
  le devuelves $315…"), la 1 y la 2 no llevan línea de adelanto, y con promoción se usa RN-27.
  Cabe en los 900 caracteres de hoy; si no cabe, se recortan primero las indicaciones.
- **RN-33.** Botones: **Confirmar envío** (`confirmar`), **Modificar datos** (`corregir`) y
  **Cancelar** (`cancelar`), los mismos ids de hoy con otro título.
- **RN-34.** **Modificar datos** pregunta "¿Qué dato deseas modificar?" y sigue como la corrección de
  hoy: se cambia el dato en lenguaje natural y se conserva lo demás. Un cambio de dirección vuelve a
  cotizar; un cambio de importe, de quién paga o de preparación rehace el resumen.
- **RN-35.** Si pasan más de 5 minutos y cambió el horario de tarifa, se vuelve a cotizar como hoy
  (045 RN-80).

## 9. Confirmación y cancelación

- **RN-36.** El pedido se crea solo con **Confirmar envío**, por `CreacionPedidoService`, con el
  mismo bloqueo de hoy contra duplicados (031 RN-20: `CONFIRMANDO` → `CONFIRMADA` atómico, un
  pedido por hoja) y en la flotilla de la conversación. La IA nunca crea registros.
- **RN-37.** Al confirmar, si `lista_en` ya quedó a menos de 15 minutos (por la tardanza al
  confirmar), se publica de inmediato en lugar de rechazar la hora (a diferencia de 031 RN-67).
- **RN-38.** Frase `comida_confirmado` (inmediato): "✅ ¡Envío confirmado, {nombre}! Tu folio es
  {folio}. 🐼 Gracias por confiar en Moto Panda. Ya estamos buscando una moto 🛵. En cuanto un
  repartidor lo tome te mando el enlace para seguirlo en tiempo real." Frase
  `comida_confirmado_agendado`: "… Buscamos la moto a las {hora}, unos minutos antes de que esté
  lista. En cuanto un repartidor lo tome te mando el enlace…". Las dos van seguidas del resumen.
  Si no se sabe el nombre de la persona (RN-06), la frase va sin él: "✅ ¡Envío confirmado!".
- **RN-39.** El enlace llega con el aviso de repartidor asignado de hoy (031 D25, 043). No se
  promete un repartidor si el viaje no está publicado (RN-38 dice la hora en que se busca).
- **RN-40.** **Cancelar** antes de confirmar descarta la hoja y el bot vuelve a "¿Qué necesitas
  hoy?" con los tres botones. Después de confirmar aplican las reglas de cancelación de hoy.
- **RN-41.** Al confirmar se guarda `clientes.nombre_negocio` (RN-07) y la recogida con `alias` =
  negocio (RN-08). El permiso de avisos sigue 031 RN-50.

## 10. Lo que ve el repartidor

- **RN-42.** Campos del pedido, sin pregunta extra (D-05):
  - `descripcion_paquete` = "🍕 Pedido de comida · {negocio}" (150 caracteres).
  - `contacto_recogida_nombre` = negocio; `contacto_recogida_telefono` = WhatsApp del restaurante.
  - `referencias_recogida` empieza con "🍕 Listo a las 13:47" (hora exacta, no la redondeada) o
    "🍕 Ya está listo", seguida de las indicaciones de recogida.
  - `nombre_solicitante`, `telefono_solicitante` = quien recibe; `referencias_entrega`.
- **RN-43.** La app nueva (`panda_expess/src/utils/dineroViaje.js` y sus pantallas) muestra la
  combinación 3:

| Momento | Texto |
|---|---|
| Oferta | "Envío $50 · Entregas $200 al recoger" |
| Recogida | "Entrega $200 al restaurante ($250 de comida menos $50 del envío)" |
| Entrega | "Cobrar $250" |
| Regreso | "El restaurante te paga $265" (desglose: adelanto $200, envío $50, regreso $15) |

  Las combinaciones 1, 2 y 4 se ven como hoy. "Pago estimado" sigue mostrando `importe_envio`.
- **RN-44.** `OfertaPedidoService` ofrece un pedido `REMITENTE_PAGA_ENVIO_PRODUCTOS` solo a
  repartidores con `version_app ≥ VERSION_MINIMA_COMIDA` (el código de versión de la primera APK que
  lo soporte), con el mismo filtro que la spec 046. Las demás combinaciones se ofrecen a todos.
- **RN-45.** El reporte de "el cliente no pagó" y el regreso (`PedidoEstadoService`) aceptan las dos
  formas de pago con producto.

## 11. Datos

### Hoja (`whatsapp_solicitudes`)

| Columna | Tipo | Uso |
|---|---|---|
| `sentido` | (existente, string 10) | nuevo valor `COMIDA` |
| `nombre_negocio` | string 120, nullable | paso 1 |
| `minutos_preparacion` | unsignedSmallInteger, nullable | paso 8 |
| `lista_en` | dateTime, nullable | hora en que estará lista (zona de la flotilla al mostrarla) |
| `cobro_producto`, `importe_producto`, `quien_paga` | (existentes) | pasos 5 a 7 |
| `fecha_servicio`, `hora_desde` | (existentes) | solo si se agenda (D-04) |
| `indicaciones_preguntadas` | (existente) | paso 9 |

### Cliente (`clientes`)

| Columna | Tipo | Uso |
|---|---|---|
| `nombre_negocio` | string 120, nullable | D-02 |

### Pedido (`pedidos`)

- `modalidad_pago`: se agrega `REMITENTE_PAGA_ENVIO_PRODUCTOS` al enum (migración en los 4 tenants).
- Sin columnas nuevas: la preparación va en `referencias_recogida` y, si se agenda, en
  `fecha_servicio`, `hora_desde`, `hora_hasta` y `lo_antes_posible = false`.

### Configuración (`ConfiguracionTenant`)

- `envio_comida_whatsapp`: `No` / `Si`. Sin fijar, `No`. Lo cambia el administrador de la flotilla
  en Configuración, junto a "Pasar audios a texto".

### Mapeo de datos

| Dato del flujo | Hoja | Pedido |
|---|---|---|
| Persona que escribe | — | `clientes.nombre` (si es nuevo) |
| Negocio | `nombre_negocio` | `clientes.nombre_negocio`, `contacto_recogida_nombre`, `descripcion_paquete` |
| Teléfono del restaurante | (WhatsApp) | `contacto_recogida_telefono`, `clientes.telefono` |
| Dirección de recogida | `recogida_*` | `direccion_recogida`, `latitud_recogida`, `longitud_recogida` |
| Dirección de entrega | `entrega_*` | `direccion_entrega`, `latitud_entrega`, `longitud_entrega` |
| Quien recibe | `destinatario_nombre`, `destinatario_telefono` | `nombre_solicitante`, `telefono_solicitante` |
| Comida pagada / por cobrar | `cobro_producto`, `importe_producto` | `importe_cobro` |
| Quién paga el envío | `quien_paga` | `modalidad_pago` (tabla de §7) |
| Costo del envío | `importe_envio`, `km`, `tarifa_nocturna` | `importe_envio`, `tarifa_nocturna` |
| Preparación | `minutos_preparacion`, `lista_en` | `referencias_recogida`; agenda si aplica |
| Indicaciones | `recogida_referencias`, `entrega_referencias` | `referencias_recogida`, `referencias_entrega` |
| Origen | — | `origen = WHATSAPP` |

## 12. La IA

Una sola llamada, como hoy (031 RN-22). Cambios en `ExtractorPedidoIA` y `ExtraccionPedido`:

- **Esquema:** `sentido` admite `comida` (solo con el interruptor encendido); campos nuevos
  `nombre_negocio` (string), `comida_pagada` (`si` / `no` / `no_dicho`), `minutos_preparacion`
  (entero o vacío) y `hora_lista` (HH:MM o vacío). El importe de la comida usa `importe_producto` y
  quién paga usa `quien_paga_envio`, que ya existen.
- **Instrucciones que se agregan** (texto propuesto, en el mismo estilo que las de hoy):

```
- Si <sentido> es comida, quien escribe es un restaurante o negocio de alimentos que manda un pedido
  a su cliente. El restaurante es quien entrega en la recogida (remitente) y "destinatario" es su
  cliente. El nombre del negocio va en nombre_negocio y el de la persona que escribe en
  nombre_cliente: en "Ariana de Pizza Dely", nombre_cliente es Ariana y nombre_negocio es Pizza Dely.
  Si solo dice el negocio, deja nombre_cliente vacío.
- Con sentido comida, "ya está pagado", "ya pagó", "pagó por transferencia" es comida_pagada = si;
  "cóbrale", "es contra entrega", "hay que cobrar" es comida_pagada = no. El importe de la comida va
  en importe_producto, como número sin signo ni texto ("$250.00", "250 pesos" y "doscientos
  cincuenta" son 250). No sumes el envío.
- Con sentido comida, "el restaurante", "nosotros", "yo" a la pregunta de quién paga el envío es
  remitente; "el cliente", "él", "ella" es destinatario.
- Con sentido comida, el tiempo de preparación va en minutos_preparacion: "ya está listo" es 0,
  "en 15" es 15, "20 min" es 20, "media hora" es 30, "una hora" es 60, "hora y media" es 90. Si dice
  una hora exacta ("a las 3"), va en hora_lista calculada con <ahora> y minutos_preparacion vacío.
  No confundas la preparación con la hora de un envío programado.
- Con sentido comida, las indicaciones para el repartidor van en recogida_indicaciones si son para
  el restaurante ("pregunta por Luis en caja") y en entrega_indicaciones si son para el cliente
  ("toca el timbre del 2"). Si no queda claro, van en entrega_indicaciones.
- Con sentido comida, no preguntes ni anotes qué se envía: lo pone el sistema.
```

- **Hoja que recibe la IA:** se agregan "Negocio", "Comida" (pagada / por cobrar $X) y
  "Preparación" en palabras, para que entienda respuestas cortas.
- La reacción corta sigue las reglas de hoy (031 RN-61, RN-134): sin nombres, cifras ni promesas.

## 13. Pruebas automáticas

En `tests/Feature/WhatsappComidaTest.php`, con el mismo arnés que `WhatsappAsistenteTest`
(IA, Google y Meta falsos):

1. Interruptor apagado: el menú tiene dos botones y "envío comida" sigue como Enviar.
2. Interruptor encendido: el menú tiene tres botones; tocar **🍔 Enviar comida** guarda `COMIDA` y
   pregunta el negocio.
3. "Ariana de Pizza Dely" separa persona y negocio; solo "Pizza Dely" no pide la persona.
4. Segundo pedido del mismo teléfono: salta el negocio y ofrece la dirección guardada con
   **Sí, ahí** / **Otra dirección**.
5. Un mensaje con varios datos los anota todos y salta sus preguntas.
6. Solo el nombre de quien recibe → pregunta solo el teléfono, y al revés.
7. Importe en "250", "$250", "250 pesos", "$250.00" → 250.00; "0" o texto sin número → vuelve a
   preguntar.
8. Las cuatro combinaciones crean el pedido con la `modalidad_pago` y el `importe_cobro` de §7.
9. El resumen de cada combinación dice el total correcto y la línea de adelanto correcta ($200 /
   $265 en la 3, $250 / $315 en la 4).
10. Combinación 3 con la comida menor o igual que el envío (RN-25).
11. Combinación 3 con promoción de envío gratis (RN-27).
12. *(1.1)* Combinación 3 sin ningún repartidor con la app nueva → pasa a una persona: "Pide persona", bot pausado, hoja abierta sin quién paga y sin pedido; en modo automático, teléfono de la flotilla sin pausar el bot (RN-30, D-09).
13. Preparación: "ya está listo" y "en 15" → se publica al confirmar; 40 minutos a las 13:07 →
    agendado 13:45 y se publica a las 13:30; 20 minutos a las 13:07 → se publica al confirmar.
14. "Media hora", "una hora", "a las 3" se entienden; más de 3 horas pide la hora; fuera de horario
    se explica.
15. La confirmación inmediata dice "ya estamos buscando"; la agendada dice la hora de búsqueda y no
    promete repartidor.
16. **Modificar datos**: cambiar la dirección de entrega vuelve a cotizar; cambiar el importe o quién
    paga rehace el total; los demás datos se conservan.
17. **Cancelar** antes de confirmar descarta la hoja y vuelve al menú de tres botones.
18. Doble **Confirmar envío** (reintento del webhook) crea un solo pedido.
19. Aislamiento: la hoja y el cliente de una flotilla no se ven desde otra.
20. Indicaciones: "pregunta por Luis en caja; toca el timbre del 2" se reparten en recogida y
    entrega; una sin punto claro va a la entrega.
21. `OfertaPedidoService` no ofrece la combinación 3 a la versión vieja y sí a la nueva.
22. Regreso en la combinación 3: el reporte de no pago se admite y la tarifa se guarda.
23. App (`panda_expess`, pruebas de `dineroViaje.js`): oferta, recogida, entrega y regreso de la
    combinación 3.

## 14. Etapas

1. **Backend:** migraciones (hoja, cliente, enum de pedidos, configuración), sentido `COMIDA`,
   pasos, frases, IA, resumen, confirmación, preparación, filtro de oferta, regreso, pruebas.
2. **Panel:** nombre del negocio en el cliente y etiqueta de la forma de pago nueva (047); interruptor
   en Configuración.
3. **App del repartidor:** combinación 3 en `dineroViaje.js` y sus pantallas; versión nueva a Alpha.
4. **Despliegue** con el interruptor apagado en todas las flotillas (con autorización del dueño).
5. **Prueba:** encender en una flotilla de prueba y hacer un pedido de cada combinación con la app
   nueva; luego encender en moto-panda.

## 15. Criterios de aceptación

1. Con el interruptor apagado, el bot se comporta como antes de esta spec.
2. Con el interruptor encendido, el menú tiene tres botones y la modalidad de comida llega al resumen
   preguntando solo lo que falta.
3. Un restaurante que vuelve no repite negocio ni dirección.
4. Las cuatro combinaciones crean el pedido con el dinero de §7 y el resumen lo dice antes de
   confirmar.
5. La combinación 3 solo llega a repartidores con la app nueva, y la app muestra $200 al recoger y
   $250 al entregar en el ejemplo.
6. Un pedido con preparación larga se publica 15 minutos antes de la hora lista redondeada hacia
   atrás; uno corto, al confirmar.
7. La confirmación no promete repartidor si el viaje no está publicado y promete el enlace.
8. Ningún envío se duplica por reintentos y ninguna flotilla ve datos de otra.
9. Las 23 pruebas de §13 pasan.

## 16. Asunciones

| # | Asunción |
|---|---|
| A-01 | El botón se llama **🍔 Enviar comida** (el nombre del documento no cabe en 20 caracteres). Los otros dos conservan sus títulos de hoy. |
| A-02 | Los ids de botón del documento (`send_package`, etc.) se adaptan a los de hoy (`sentido_enviar`, `sentido_recibir`) y el nuevo es `sentido_comida`. |
| A-03 | Combinación 3 con comida menor o igual que el envío: sin adelanto, el restaurante paga la diferencia al recoger (RN-25). |
| A-04 | Con promoción, en la combinación 3 no hay descuento del envío (RN-27). |
| A-05 | Un cambio de ruta después de recoger no cambia el descuento ya entregado (RN-29). |
| A-06 | La forma de pago nueva no se puede elegir en el Panel ni en la app de clientes en esta versión; el Panel solo la muestra y la conserva al editar. |
| A-07 | `VERSION_MINIMA_COMIDA` es el código de versión de la primera APK con la combinación 3 (hoy la última es 1.7.3 vc14; propuesta vc15). |
| A-08 | El tope de 3 horas de preparación y la regla de RN-37 (publicar si la hora quedó cerca al confirmar). |

## 17. Pendientes del dueño

- Aprobadas la spec y las asunciones el 2026-12-20; "ejecuta" dado ese día.
- Autorizar el despliegue y subir la APK nueva a Alpha.
