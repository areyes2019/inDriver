# SPEC-049 — Agente de ventas por WhatsApp (bienvenida, precios, cotización y envío de prueba)

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-049 |
| Módulo | WhatsApp / Ventas |
| Versión | 1.2 |
| Estado | Aprobada el 2026-12-20 (decisiones D-01 a D-09 y asunciones A-01 a A-14). Implementada el 2026-12-20 (backend, Panel y pruebas) y desplegada ese día (57f6ed9) con el interruptor apagado; el dueño lo prendió en moto-panda para probarlo. La versión 1.1 ajusta los nombres a lo construido: intención `envio_real`, columnas `paso_comercial` y `ficha_ofrecida`, sin `recogida_lugar` y un solo comando diario. La versión 1.2 (2026-12-21, D-10) hace que el nombre y el negocio se anoten en cuanto la persona los dice (RN-29 bis) |
| Depende de | SPEC tenant/031 (bot de WhatsApp: hoja, frases fijas, una llamada a la IA, resumen, confirmación, saludo de visita, registro del cliente), SPEC tenant/042 (preguntas frecuentes), SPEC tenant/048 (envío de comida), SPEC tenant/035 (motor de cotización compartido, conciliación de teléfonos), SPEC tenant/045 (tarifa nocturna), SPEC tenant/044 (promociones), SPEC tenant/047 (bandeja "WhatsApp IA" y Configuración), SPEC tenant/034 (modo automático) |
| Modifica | SPEC tenant/031 → 1.15 (D38, RN-167 a RN-171), SPEC tenant/042 → 1.7 (D-12, RN-15), SPEC tenant/047 (sección "Cambios por la spec 049") |
| Reemplaza | — |

---

> **Nombres:** las claves, columnas, clases y rutas nuevas son propuestas y pueden cambiar al
> programarlas.

> **Producción:** nada de esta spec se despliega sin autorización expresa del dueño. Sale apagada en
> todas las flotillas (D-09): mientras el interruptor esté apagado, el bot se ve y se comporta
> exactamente como hoy.

> **Origen:** documento del dueño del 2026-12-20, "Implementación del agente de ventas inteligente de
> Moto Panda para WhatsApp" (20 secciones). Esta spec lo adapta a la arquitectura actual del bot
> (031) según las decisiones de §4. Los ejemplos de precio del documento ($55.66) no pueden salir del
> cotizador porque el total se redondea a múltiplos de $5 (spec 006); aquí los ejemplos ya vienen
> redondeados.

## 1. Historia de usuario

Como persona que escribe por primera vez al WhatsApp de la flotilla para saber qué es el servicio,
quiero que me expliquen cómo funciona, me digan cuánto cuesta, me coticen un envío y me dejen
probarlo sin pagar ni mover a nadie, para confiar en el servicio antes de pedir mi primer envío real.

**Ejemplo.** Ana escribe "Buenas noches". El bot le da la bienvenida con tres botones. Toca
**Envío de prueba**, elige **Enviar comida** y, con el mismo flujo que usa un restaurante de verdad
(spec 048), da su negocio (Tacos El Güero), la dirección del local, la de su cliente, el nombre y
teléfono de Rogelio, que hay que cobrarle $250, que su cliente paga el envío y que la comida está
lista en 15 minutos. El bot cotiza con las tarifas reales ($55) y muestra el resumen con
"🧪 Simulación". Al confirmar no se crea ningún pedido, nadie recibe nada y Ana ve cómo se seguiría
su envío. Toca **Quiero comenzar**, confirma sus datos con **Sí, regístrame** y queda registrada
con su negocio y su dirección. Dos días después escribe "quiero un envío" y el bot ya le ofrece
recoger en Tacos El Güero.

## 2. Objetivo

- Convertir en clientes a quienes escriben para pedir información, generando confianza antes de
  pedir el registro.
- Que cualquiera pueda conocer el servicio, ver las tarifas, cotizar, hacer un envío de prueba,
  registrarse o pedir un envío real sin empezar de nuevo la conversación.
- Reutilizar todo lo que ya existe (hoja, IA, direcciones, cotizador, resumen, flujos de enviar,
  recibir y comida, preguntas frecuentes) sin duplicar la lógica de los envíos.
- Garantizar desde el servidor que una prueba nunca tenga efectos reales.
- Medir el embudo de ventas por separado de las estadísticas de viajes.

## 3. Alcance

**Incluye**

- Bienvenida comercial con **¿Cómo funciona?**, **Conocer precios** y **Envío de prueba** para
  quien todavía no es cliente (§6).
- Respuesta de precios con las tarifas de la flotilla (§7).
- Cotización sin pedido, que se puede volver envío real (§8).
- Envío de prueba de enviar, recibir y comida, con la marca de simulación y candado en el servidor
  (§9).
- Las tres salidas después de la prueba y el registro corto (§10).
- Retomar una prueba o cotización durante 7 días (§11).
- Ficha comercial en la conversación y estados comerciales (§12).
- Argumentos según el tipo de cliente, como frases fijas (§13).
- Bitácora de eventos comerciales (§14).
- Interruptor por flotilla "Agente de ventas por WhatsApp" y etiqueta del estado comercial en la
  bandeja del Panel (§17).
- Pruebas automáticas (§18).

**No incluye**

- Pantalla de reporte del embudo en el Panel (siguiente versión; la bitácora guarda los datos desde
  el primer día).
- Mensajes comerciales posteriores, recordatorios o campañas. Solo se guarda si la persona acepta
  recibirlos, y por omisión no.
- Gemini o un agente con herramientas como motor de la conversación (D-01). Gemini sigue solo para
  los audios (031 v1.10).
- Marketplace, catálogo o varios teléfonos por negocio.
- Cambios en la app del repartidor, la app de clientes, tarifas, créditos o comisiones.
- Avisos nuevos al destinatario.

## 4. Decisiones

| # | Decisión |
|---|---|
| D-01 | **Motor.** El bot actual con Claude Haiku: frases fijas, una sola llamada a la IA con salida por esquema y el servidor decide el paso (031 D17, D18, RN-22). La IA reconoce intenciones y extrae datos; no redacta las respuestas de venta. |
| D-02 | **Simulación.** Marca en la hoja (`whatsapp_solicitudes.modo = 'SIMULACION'`). Con la marca, la confirmación no hace ninguno de los siete efectos de una confirmación real (§9, RN-30) y responde con el mensaje de prueba completada. Segundo candado: la creación de pedidos rechaza una hoja que no sea real. El resumen lleva "🧪 Simulación". La prueba usa los mismos pasos que un envío real. |
| D-03 | **Registro.** Registro corto con los datos de la prueba: el bot muestra nombre, negocio y recogida, y pide **Sí, regístrame** o **Corregir**. Crea el cliente con su negocio y guarda la dirección; luego ofrece el primer envío real. Los datos de quien recibió en la prueba no se guardan. "Cliente registrado" quiere decir que existe el cliente en la flotilla. |
| D-04 | **Tarifas.** La respuesta de precio muestra banderazo, km incluidos y km adicional leídos de la configuración de la flotilla, más una línea 🌙 si la tarifa nocturna está encendida y completa. Sin tarifas configuradas, la respuesta de hoy. |
| D-05 | **Cotización.** Hoja con `modo = 'COTIZACION'`: solo pide las dos direcciones y contesta distancia, minutos y precio del cotizador. **Pedir este envío** la vuelve real con las direcciones puestas. No crea cliente ni guarda direcciones. |
| D-06 | **Retomar.** La prueba y la cotización viven 7 días y el bot ofrece retomarlas. Los envíos reales siguen descartándose a las 2 horas (031). |
| D-07 | **Ficha.** En la conversación: 5 estados guardados y 2 calculados, nombre, negocio, tipo de cliente, recogida, contadores, última plática y si acepta mensajes comerciales (no por omisión). Se borra a los 12 meses sin escribir si nunca se registró. |
| D-08 | **Métricas.** Bitácora de eventos comerciales en una tabla aparte, sin datos personales y separada de los pedidos. |
| D-09 | **Alcance y encendido.** Conversación completa en esta versión; reporte del embudo después. Interruptor por flotilla, apagado al subir. Prueba en una flotilla de prueba y luego en moto-panda. Spec nueva 049 con notas de versión en 031, 042 y 047. |
| D-10 | **Versión 1.2 (2026-12-21): nombre y negocio sin preguntar.** En la 1.1 la IA solo anotaba el nombre cuando el bot lo preguntaba y el negocio solo en la comida, así que el bot volvía a preguntar lo que la persona ya había dicho y el registro corto de un vendedor salía sin negocio. Las pruebas se habían ajustado a esa limitación. El dueño eligió arreglarlo **solo en pruebas, cotizaciones y la plática con prospectos**; en los envíos reales el nombre sigue contando solo cuando el bot lo pregunta (031 RN-39). |

## 5. Interruptor y a quién aplica

- **RN-01.** Interruptor `agente_ventas_whatsapp` en la configuración de la flotilla, `No` / `Si`,
  `No` sin fijar. Apagado, el bot se comporta exactamente como antes de esta spec, incluida la
  respuesta de precio de la 042.
- **RN-02.** **Prospecto** es un teléfono sin cliente en la flotilla (la misma búsqueda por los
  últimos 10 dígitos de `clienteDe()`, 031). **Cliente** es un teléfono con cliente (A-01).
- **RN-03.** Encendido, aplica a todas las conversaciones de prospectos, también a las que ya habían
  escrito antes de encenderlo (A-14).
- **RN-04.** Con el bot en pausa (031 RN-58), con un cliente inactivo (031 RN-15) o con un envío
  activo (031 RN-107), manda lo de hoy: nada de esta spec se mete.
- **RN-05.** BAJA / ALTA, códigos de promoción, enlaces de Google Maps, audios, "hablar con una
  persona", "llamada" y compras por encargo funcionan igual que hoy, también dentro de una prueba o
  una cotización. En una prueba, un código de promoción se activa como hoy (es del cliente), pero no
  se aplica en el resumen ni se aparta (A-08).
- *(2026-12-30)* Las respuestas automáticas de un negocio no llegan al agente de ventas (031 v1.21, RN-192).

## 6. Bienvenida y "¿Cómo funciona?"

- **RN-06.** Al empezar una visita (031 RN-100) de un **prospecto**, el saludo que rota y la
  pregunta "¿Qué necesitas hoy?" con **Enviar** / **Recibir** se reemplazan por la bienvenida
  comercial (A-03), en un solo mensaje con tres botones:

  > ¡Buenas noches! 😊 Bienvenido a {nombre_flotilla} 🐼🛵
  >
  > Somos un servicio de motomandados. Te ayudamos a enviar y recibir paquetes, documentos, compras
  > y pedidos de comida directamente desde WhatsApp.
  >
  > Puedes conocer el precio antes de solicitar tu envío y seguir el recorrido de tu repartidor en
  > tiempo real.
  >
  > ¿En qué podemos ayudarte?

  Botones: **¿Cómo funciona?** (`venta_como_funciona`), **Conocer precios** (`venta_precios`),
  **Envío de prueba** (`venta_prueba`). El saludo de la hora es el de `FrasesBot::saludo()`. Se
  agregan una o dos versiones más de la frase, al azar. La mención de "pedidos de comida" solo sale
  si la flotilla tiene encendido el envío de comida (048). No se nombra una ciudad (A-05).
- **RN-07.** Si el primer mensaje del prospecto ya pide un envío real o trae datos de un envío ("quiero
  mandar un paquete a…", una dirección, la intención `pedido_envio` de siempre), no hay bienvenida comercial:
  sigue el flujo de hoy (031 RN-101 a RN-103) (A-02). Si pide información, precios, cotizar o una
  prueba, va directo a esa parte, sin la bienvenida.
- **RN-08.** Un **cliente** que empieza visita recibe el saludo de hoy (031 RN-100 a RN-103). Si pide
  información o precios recibe las respuestas de §6 y §7, sin el botón de prueba; si escribe que
  quiere una prueba, se le hace (A-01).
- **RN-09.** **¿Cómo funciona?** (botón, o la pregunta frecuente `como_funciona` de un prospecto sin
  hoja a medias) responde:

  > ¡Claro! 😊 Con {nombre_flotilla} puedes solicitar un motomandado sin salir de este chat.
  >
  > 📍 Me dices dónde recogemos tu paquete.
  > 🏠 Me indicas dónde debemos entregarlo.
  > 💰 Te doy el precio antes de confirmar.
  > 🛵 Un repartidor recoge tu paquete y lo lleva a su destino.
  > 📲 Puedes seguir su recorrido en tiempo real.
  >
  > No necesitas descargar ninguna aplicación.
  >
  > ¿Te gustaría que hiciéramos una prueba juntos? Podemos simular un envío para que conozcas todo
  > el proceso, sin gastar un solo peso y sin movilizar a ningún repartidor.

  Botones: **Hacer una prueba** (`venta_prueba`), **Conocer precios** (`venta_precios`),
  **Otra pregunta** (`venta_otra_pregunta`) (A-04). Para un cliente, o con una hoja a medias, se
  contesta la respuesta de la 042 (RN-11, RN-12) y se retoma la pregunta pendiente como hoy (042
  RN-04).
- **RN-10.** **Otra pregunta** contesta "¡Claro! ¿Qué te gustaría saber? 😊" sin botones. La
  siguiente duda se contesta con las preguntas frecuentes (042) o, si no está, con
  `sin_informacion` (042 RN-07), y termina con los tres botones de la bienvenida para un prospecto.
- **RN-11.** El texto libre equivale siempre a los botones: "¿cómo funciona?", "inf", "¿cuánto
  cobran?", "quiero cotizar", "quiero una prueba", "quiero probar", "hagamos una demo" llevan al
  mismo lugar que el botón. Los botones nunca son obligatorios.

## 7. Precios

- **RN-12.** Con el interruptor encendido, la pregunta frecuente `precio` (y el botón
  **Conocer precios**) se contesta con las tarifas vigentes ahora (`TarifaService::vigentes()` sin la
  nocturna, para la línea de día):

  > ¡Claro! 😊 En {nombre_flotilla} la tarifa va por distancia:
  >
  > 🛵 Primeros {km_incluidos} km: ${banderazo}
  > ➕ Cada km adicional: ${km_adicional}
  >
  > Siempre te digo el precio exacto antes de confirmar.

  Cifras sin centavos cuando son enteras ("$45", "3 km"); con centavos si los tienen ("$5.50",
  "2.5 km").
- **RN-13.** Si la tarifa nocturna está encendida y completa (045 RN-04), se agrega una línea antes
  de "Siempre te digo…":

  > 🌙 De {desde} a {hasta}: primeros {km_incluidos} km ${banderazo_nocturno}, cada km adicional
  > ${km_adicional_nocturno}

  Horas en el formato con am y pm del bot (031).
- **RN-14.** Si a la flotilla le falta alguna de las tres tarifas de día, se contesta el texto de la
  042 sin cifras.
- **RN-15.** Sin hoja a medias, la respuesta termina con "¿Te gustaría cotizar un envío?" y los
  botones **Cotizar un envío** (`venta_cotizar`), **Pedir un envío** (`venta_pedir`) y
  **Otra pregunta** (`venta_otra_pregunta`). Con una hoja a medias, sin botones y se retoma la
  pregunta pendiente (042 RN-04).
- **RN-16.** Con recogida y entrega ya anotadas, manda el precio real como hoy (042 RN-06).
- **RN-17.** **Pedir un envío** empieza un envío real con "¿Qué necesitas hoy?" y los botones de
  sentido de hoy (031 RN-102, 048 RN-01).

## 8. Cotización

- **RN-18.** **Cotizar un envío**, "quiero cotizar", "¿cuánto me cobras de X a Y?" o la intención
  `cotizar` abren una hoja con `modo = 'COTIZACION'`. Si el mensaje ya trae una o las dos
  direcciones, se anotan y se salta lo que ya está.
- **RN-19.** Preguntas, en orden, una por mensaje:

  | Paso | Pregunta | Botones |
  |---|---|---|
  | recogida | "¿Dónde recogemos? 📍 Puedes escribirme la dirección o compartir tu ubicación." | — |
  | recogida ofrecida | "¿Recogemos en la misma dirección de la vez pasada?\n🏪 {negocio}\n📍 {dirección}" | **Usar esta dirección** / **Otra dirección** |
  | entrega | "¿A qué dirección deseas realizar el envío? 🏠" | — |

  La recogida ofrecida sale si el cliente tiene una dirección guardada (031 RN-40) o si la ficha
  tiene la recogida de una prueba o cotización anterior (§12). La línea 🏪 solo sale si hay
  negocio.
- **RN-20.** Las direcciones pasan por el mismo `UbicadorDirecciones`, la misma cobertura y los mismos
  avisos que un envío real (fuera de zona, negocio cerrado, opciones de sucursal) (031 RN-113 a
  RN-133).
- **RN-21.** Con las dos direcciones, el servidor cotiza con `CotizacionPedidoService` (el mismo de
  031 y 035) y contesta:

  > 🐼 COTIZACIÓN
  >
  > 📍 Recogida: {dirección corta de recogida}
  > 🏠 Entrega: {dirección corta de entrega}
  > 🛵 {km} km · ⏱️ unos {minutos} min de recorrido
  > 💰 {precio}{🌙 si es nocturna}
  >
  > ¿Te gustaría solicitar tu motomandado?

  Botones: **Pedir este envío** (`cotizacion_pedir`), **Otra dirección** (`cotizacion_otra`),
  **Solo cotizaba** (`cotizacion_solo`). Sin minutos del cotizador, la línea queda solo con los km.
  Si no se puede cotizar, la frase `sin_precio` de hoy.
- **RN-22.** **Otra dirección** pregunta "¿A qué dirección la cotizamos ahora? 🏠" y vuelve a cotizar
  con la recogida de antes. "Mejor recoge en …" en texto libre cambia la recogida y vuelve a
  cotizar.
- **RN-23.** **Pedir este envío** cambia la misma hoja a `modo = 'REAL'`, conserva las dos
  direcciones y sigue el flujo de hoy: pregunta el sentido si no se sabe (031 RN-102, 048 RN-01) y
  después solo lo que falta. Si pasaron más de 5 minutos desde la cotización, el resumen vuelve a
  cotizar (045 RN-78).
- **RN-24.** **Solo cotizaba** responde y cierra la hoja sin crear nada:

  > ¡Claro! 😊 Puedes cotizar todos los envíos que necesites, sin costo ni compromiso.
  >
  > Cuando necesites otra cotización, solo escríbeme «Quiero cotizar».
  >
  > ¡Estamos para ayudarte! 🐼🛵

  Si el tipo de cliente es restaurante o vendedor, se agrega la frase de §13 para ese tipo.
- **RN-25.** Una cotización no crea cliente, no guarda direcciones del cliente y no aparta
  promociones. La recogida queda en la ficha (§12) para ofrecerla después.
- **RN-26.** Un cliente también puede cotizar con el mismo flujo.

## 9. Envío de prueba

### Inicio

- **RN-27.** **Envío de prueba**, **Hacer una prueba**, "quiero probar" o la intención
  `iniciar_prueba` abren una hoja con `modo = 'SIMULACION'` y contestan:

  > 🧪 Modo de simulación
  >
  > ¡Excelente! 🐼 Vamos a simular tu primer motomandado.
  >
  > Te voy a guiar paso a paso, como si estuvieras solicitando un envío real. No tendrás que pagar
  > nada ni se movilizará ningún repartidor.
  >
  > ¿Qué te gustaría hacer?

  Botones: **Enviar un paquete**, **Recibir un paquete** y, si la flotilla tiene encendido el envío
  de comida (048), **Enviar comida**. Son los mismos ids de sentido de hoy (`sentido_enviar`,
  `sentido_recibir`, `sentido_comida`); la hoja ya dice que es una prueba.
- **RN-28.** Si se pide una prueba con una prueba a medias, se ofrece retomarla (§11). No hay tope de
  pruebas: después de completar una se puede hacer otra (A-10).

### Pasos

- **RN-29.** Los pasos son los mismos del envío real de cada sentido: enviar y recibir (031 RN-105,
  RN-151 a RN-158) y comida (048 §6), con la IA, las direcciones, la cotización, la programación,
  la corrección y el resumen de hoy. Diferencias:
  1. Cada pregunta del bot empieza con "🧪 " (indicación discreta).
  2. Para la comida, la primera pregunta usa el tono del documento: "¡Perfecto! 🍔🛵 Imaginemos que
     tienes un negocio de comida y acabas de recibir un pedido de uno de tus clientes. ¿Cuál es tu
     nombre y el nombre de tu negocio?".
  3. El nombre del cliente no crea al cliente (031 RN-39): se guarda en la hoja
     (`nombre_contacto`) y en la ficha. El nombre del negocio, en la hoja (`nombre_negocio`) y en
     la ficha.
  4. La recogida ofrecida sale de la ficha si hay (RN-19).
  5. El teléfono de quien recibe se revisa igual (10 dígitos, 031 v1.9), pero nunca se usa (A-06).
  6. Las horas programadas y los tiempos de preparación se validan como en un envío real y salen en
     el resumen, pero no se agenda nada (A-07).
  7. No sale el aviso de "no hay repartidores" (031 RN-139) (A-13).
  8. El resumen empieza con "🐼 TU ENVÍO {NOMBRE_FLOTILLA}" y "🧪 Simulación" en la línea
     siguiente; las promociones no se aplican.
  9. "Hablar con una persona" pasa a una persona como hoy (A-09); la bandeja muestra que es una
     prueba (§17).
- **RN-29 bis.** *(1.2, D-10)* Con el interruptor encendido, la IA anota el nombre de quien escribe
  (`nombre_cliente`) y el de su negocio (`nombre_negocio`) en cualquier mensaje y en cualquier
  sentido, aunque no se le hayan preguntado ("Soy Ana de Tacos El Güero, quiero probar"), y nunca
  el de quien recibe ni el de otra persona o negocio donde se recoge o se entrega. El servidor los
  usa así:
  1. **Prospecto sin envío real a medias** (y sin el registro corto esperando un dato): van a la
     ficha de la conversación. Una prueba que empieza después ya los trae y no los pregunta.
  2. **Prueba o cotización abierta:** van a la hoja en cualquier paso, no solo en "¿cómo te
     llamas?"; en la comida el negocio lo sigue anotando 048 §6. Al terminar pasan a la ficha (RN-50)
     y el registro corto los muestra (RN-36).
  3. **Envío real:** no cambia. El nombre solo cuenta cuando el bot lo pregunta, y entonces registra
     al cliente (031 RN-39).
- **RN-30.** **Cancelar** (botón o texto) en una prueba responde "Listo, cancelamos tu envío de
  prueba. Cuando quieras lo intentamos de nuevo 😊" con los tres botones de la bienvenida, y cierra
  la hoja (evento `prueba_abandonada`, §14).

### Confirmación de la prueba (candado)

- **RN-31.** Al confirmar una hoja con `modo = 'SIMULACION'`, el servidor **no** hace ninguno de los
  siete efectos de una confirmación real (031):
  1. crear o actualizar al cliente;
  2. crear el pedido;
  3. ofrecerlo a los repartidores o publicarlo (tampoco el modo automático, 034);
  4. guardar la dirección del cliente;
  5. apartar una promoción;
  6. avisos y enlace de seguimiento (al cliente, a quien recibe, a la flotilla);
  7. cualquier estadística de pedidos.

  Solo cambia la hoja a `CONFIRMADA`, actualiza la ficha y escribe la bitácora.
- **RN-32.** Segundo candado: el único punto por donde el bot crea pedidos (`confirmar()` →
  `CreacionPedidoService::crear()`) recibe la hoja de origen y, si su `modo` no es `REAL`, lanza una
  excepción y no crea nada. La regla vive en el servidor: no depende de la IA ni de las frases.
- **RN-33.** Doble **Confirmar** (reintento del webhook) en una prueba responde una sola vez, con el
  mismo cerrojo de hoy (031).
- **RN-34.** Respuesta al confirmar:

  > ¡Felicidades{, nombre}! 🎉🐼 Acabas de completar tu primer envío de prueba con {nombre_flotilla}.
  >
  > Así podrías conocer el estado de tus envíos:
  >
  > ✅ Solicitud recibida.
  > 🔎 Buscando repartidor.
  > 📦 Recogida del paquete.
  > 🛵 En camino.
  > 🏠 Entregado.
  >
  > En un envío real, podrás seguir el recorrido del repartidor y compartir el seguimiento con
  > {quien recibe | tu cliente}.
  >
  > {beneficios del tipo de cliente, §13}
  >
  > ¿Qué te pareció? ¿Te gustaría comenzar a utilizar {nombre_flotilla}{ en tu negocio}?

  Botones: **Quiero comenzar** (`venta_comenzar`), **Tengo algunas dudas** (`venta_dudas`),
  **Solo información** (`venta_solo_info`). Con sentido comida, "paquete" dice "pedido". La ficha
  pasa a `demo_completada`.
- **RN-35.** Al completar la prueba se borran de la hoja el nombre y el teléfono de quien recibe y su
  dirección; se conservan en la ficha solo el nombre, el negocio, el tipo y la recogida (D-06, §12).

## 10. Después de la prueba

- **RN-36.** **Quiero comenzar** (o "quiero registrarme", "sí me interesa", intención `registrarse`):
  - Si ya es cliente, salta al primer envío real (RN-38).
  - Si no, muestra el registro corto con lo que hay en la ficha (solo las líneas con dato):

    > ¡Qué gusto! 😊 ¿Te registro con estos datos?
    >
    > 👤 {nombre}
    > 🏪 {negocio}
    > 📍 {recogida}

    Botones: **Sí, regístrame** (`registro_si`) y **Corregir** (`registro_corregir`). Sin nombre en
    la ficha, antes pregunta "¿A nombre de quién te registro?".
- **RN-37.** **Corregir** pregunta "Claro, ¿qué cambiamos? Dímelo con tus palabras." La IA extrae
  nombre, negocio o dirección; la dirección pasa por el ubicador. Después vuelve a mostrar el
  registro corto.
- **RN-38.** **Sí, regístrame** crea el cliente con `registrarCliente()` (031: `origen = WHATSAPP`,
  teléfono de su WhatsApp, conciliación si el teléfono ya lo tiene otro cliente, 035 RN-19), con
  `nombre_negocio` si hay (048 D-02), y guarda la recogida en `direcciones_clientes` (con el negocio
  como `alias`). Contesta "¡Listo, ya quedaste registrado! 🎉 ¿Hacemos tu primer envío real?" con
  **Sí, hagamos uno** (`venta_primer_envio`) y **Más tarde** (`venta_mas_tarde`).
- **RN-39.** **Sí, hagamos uno** abre una hoja real con el sentido de la prueba (si la hubo) y sigue el
  flujo de hoy; la recogida guardada se ofrece como hoy (031 RN-40, 048 RN-08). El envío de prueba
  **nunca** se convierte en real. **Más tarde** contesta "¡Perfecto! Cuando lo necesites, escríbeme
  «Quiero un envío» 😊".
- **RN-40.** **Tengo algunas dudas** contesta "¡Claro! Pregúntame lo que quieras 😊". Cada duda se
  contesta con las preguntas frecuentes (042) o `sin_informacion` (042 RN-07) y termina con
  "¿Te gustaría comenzar?" y **Quiero comenzar** / **Otra pregunta** / **Solo información**. La
  ficha pasa a `interesado`.
- **RN-41.** **Solo información** contesta y no vuelve a escribir:

  > ¡Por supuesto{, nombre}! 😊 Muchas gracias por conocer {nombre_flotilla}.
  >
  > Cuando necesites {enviar un pedido de {negocio} | hacer un envío}, solo tienes que regresar a este
  > chat y escribir «Quiero un envío».
  >
  > Guarda nuestro número para tenernos a la mano.
  >
  > {despedida del tipo de cliente, §13}

  La ficha se queda como está (A-12).

## 11. Retomar otro día

- **RN-42.** Las hojas `SIMULACION` y `COTIZACION` se descartan a los **7 días** sin mensajes; las
  `REAL` siguen a las 2 horas (031, `HORAS_DE_VIDA`).
- **RN-43.** Si un prospecto o cliente empieza una visita (más de 2 horas sin escribir) con una prueba
  o cotización abierta, el bot contesta primero:

  > ¡Qué gusto verte de nuevo{, nombre}! 😊 La última vez íbamos en tu {envío de prueba de {negocio} |
  > envío de prueba | cotización}. ¿Lo terminamos?

  Botones: **Sí, seguimos** (`retomar_si`), **Empezar otro** (`retomar_otro`), **Ahora no**
  (`retomar_no`).
- **RN-44.** **Sí, seguimos** repite la pregunta pendiente (o el resumen, con la cotización renovada si
  pasaron más de 5 minutos). **Empezar otro** cierra la hoja (evento de abandono) y abre una nueva del
  mismo modo desde el principio. **Ahora no** contesta la despedida corta y deja la hoja hasta que
  venza.
- **RN-45.** Si en lugar de eso escribe que quiere un envío real o da datos de uno (RN-07), no se ofrece
  retomar: la hoja de prueba o cotización se cierra (evento de abandono) y se atiende lo real. Si
  hace una pregunta, se contesta y después se ofrece retomar.
- **RN-46.** Una tarea diaria cierra las hojas `SIMULACION` y `COTIZACION` vencidas, escribe el evento
  de abandono con el paso donde se quedaron y borra de ellas los datos de quien recibe.

## 12. Ficha comercial y estados

- **RN-47.** La ficha vive en `whatsapp_conversaciones` (una por teléfono en cada flotilla), en la
  base de la flotilla.
- **RN-48.** Estados que se guardan en `estado_comercial`:

  | Estado | Cuándo |
  |---|---|
  | `nuevo_contacto` | primera visita de un prospecto con el interruptor encendido |
  | `informado` | pidió información, precios o una cotización |
  | `demo_en_curso` | empezó una prueba |
  | `demo_completada` | confirmó una prueba |
  | `interesado` | tocó **Quiero comenzar** o **Tengo algunas dudas** |

  El estado solo avanza en ese orden, salvo `demo_en_curso`, que regresa al anterior si la prueba se
  abandona sin completar. Una conversación con estado vacío (anterior a esta spec) se trata como
  `nuevo_contacto`.
- **RN-49.** Estados que se calculan, no se guardan: **cliente registrado** (existe el cliente) y
  **cliente activo** (tiene al menos un pedido en estado `ENTREGADO`). Una prueba nunca vuelve a
  nadie cliente.
- **RN-50.** Lo que recuerda la ficha:

  | Dato | Origen |
  |---|---|
  | `nombre_contacto` | lo que diga en una prueba, cotización o registro |
  | `nombre_negocio` | ídem |
  | `tipo_cliente` | `restaurante`, `vendedor`, `particular` o vacío (§13) |
  | `recogida_direccion`, `recogida_lat`, `recogida_lng` | la última recogida de una prueba o cotización |
  | `pruebas_completadas`, `cotizaciones` | contadores |
  | `ultimo_mensaje_en` | ya existe |
  | `acepta_comerciales` | `false` por omisión; esta versión no lo cambia ni lo usa |

- **RN-51.** Las dudas comerciales no se copian aparte: quedan en los mensajes, que se borran a los
  90 días (031 RN-56 y RN-98).
- **RN-52.** Si una conversación sin cliente no escribe en **12 meses**, una tarea diaria vacía su
  ficha (deja el estado en vacío y borra los datos de RN-50). Con cliente, la ficha no se borra por
  tiempo.
- **RN-53.** Todo queda en la base de cada flotilla; ninguna ficha, hoja o evento se ve desde otra.

## 13. Tipo de cliente y argumentos

- **RN-54.** La IA deduce el tipo de la plática y lo devuelve en `tipo_cliente`: `restaurante`
  ("tengo una taquería", sentido comida), `vendedor` ("vendo ropa por Face", "tengo una tienda en
  línea"), `particular` ("es para mi mamá") o `no_dicho`. El servidor solo lo cambia si viene un
  valor distinto de `no_dicho`.
- **RN-55.** Cada tipo tiene frases fijas en `FrasesBot`, con una o dos versiones al azar. Se usan en el
  mensaje de prueba completada (RN-34), en **Solo información** (RN-41) y en **Solo cotizaba**
  (RN-24). Se elige solo el bloque del tipo, nunca todos:

  | Tipo | Beneficios (RN-34) | Despedida (RN-41) |
  |---|---|---|
  | `restaurante` | "Lo mejor es que puedes dedicarte a preparar y vender sin preocuparte por las entregas:\n• No necesitas repartidores propios.\n• Conoces el precio antes de confirmar.\n• Pides tus envíos desde WhatsApp.\n• El repartidor puede cobrarle el pedido a tu cliente." | "¡Mucho éxito con tu negocio! 🌮🛵" |
  | `vendedor` | "Ideal para tus ventas por redes:\n• Cotizas antes de cerrar la venta.\n• Entregas locales el mismo día.\n• El repartidor puede cobrarle el producto a tu cliente.\n• Todo desde WhatsApp." | "¡Que vendas mucho! 🛍️🛵" |
  | `particular` o vacío | "Así de fácil:\n• Envías y recibes paquetes y documentos.\n• Conoces el precio antes de confirmar.\n• Todo desde WhatsApp, sin descargar nada." | "¡Aquí estamos cuando lo necesites! 🐼🛵" |

  Ninguna frase promete algo que el servicio no haga: el cobro del producto existe (031 §4, 048 §7).

## 14. Bitácora de eventos comerciales

- **RN-56.** Tabla nueva `whatsapp_eventos_comerciales` en la base de cada flotilla, separada de los
  pedidos. Cada línea: conversación, tipo de evento, paso (opcional), sentido (opcional) y fecha. Sin
  nombres, teléfonos ni direcciones.
- **RN-57.** Eventos:

  | Evento | Cuándo |
  |---|---|
  | `prospecto_nuevo` | primera visita de un prospecto con el interruptor encendido (una vez por conversación) |
  | `pidio_informacion` | botón o pregunta `como_funciona` |
  | `pidio_precios` | botón o pregunta `precio` (RN-12) |
  | `cotizo` | cada cotización contestada (RN-21) |
  | `prueba_iniciada` | RN-27, con el sentido cuando se elige |
  | `prueba_completada` | RN-31 |
  | `prueba_abandonada` | RN-30, RN-44, RN-45, RN-46, con el paso donde se quedó |
  | `registro_tras_prueba` | RN-38, si la conversación tiene una prueba completada |
  | `primer_envio_real` | el primer pedido real confirmado de una conversación que tuvo `prospecto_nuevo` |

- **RN-58.** Los eventos no se borran con los mensajes ni con la ficha. El reporte en el Panel queda
  para la siguiente versión.

## 15. La IA

Una sola llamada, como hoy (031 RN-22). Cambios en `ExtractorPedidoIA` y `ExtraccionPedido`, solo
con el interruptor encendido:

- **Esquema:** intenciones nuevas `iniciar_prueba`, `cotizar`, `registrarse` y `envio_real`; campo
  nuevo `tipo_cliente` (`restaurante` / `vendedor` / `particular` / `no_dicho`). `<modo>prueba</modo>`
  o `<modo>cotizacion</modo>` en el mensaje cuando la hoja lo es.
- **Equivalencias con el documento del dueño:**

  | Documento | Proyecto |
  |---|---|
  | `greeting` | `saludo_o_charla` (031) |
  | `request_information`, `how_it_works` | pregunta frecuente `como_funciona` (042) |
  | `request_prices` | pregunta frecuente `precio` (042) |
  | `request_quote` | `cotizar` (nueva) |
  | `start_demo` | `iniciar_prueba` (nueva) |
  | `continue_demo`, `resume_conversation` | lo decide el servidor con la hoja (§11) |
  | `cancel_demo` | `cancelar` (031) con hoja de prueba |
  | `complete_demo` | `confirmar` (031) con hoja de prueba |
  | `request_registration` | `registrarse` (nueva) |
  | `commercial_question` | preguntas frecuentes o `pregunta_no_frecuente` (042) |
  | `request_real_delivery` | `envio_real` (nueva, solo con `<modo>`) o `pedido_envio` / sentido con datos |
  | `modify_data` | `Corregir` y datos sueltos (031) |
  | `decline_service`, `end_conversation` | `despedida` (031 RN-77) |

- **Instrucciones que se agregan** (texto propuesto):

```
- Si el cliente quiere probar el servicio, hacer una prueba, una demostración o un envío de
  prueba, la intención es iniciar_prueba.
- Si quiere saber cuánto costaría un envío entre dos lugares sin pedirlo todavía ("quiero
  cotizar", "¿cuánto me cobras de X a Y?"), la intención es cotizar y anota las direcciones que
  diga. Si solo pregunta cuánto cobran en general, es la pregunta frecuente precio.
- Si dice que quiere registrarse, empezar a usar el servicio o darse de alta, la intención es
  registrarse.
- Si pide un envío real ("quiero mandar un paquete", "necesito una moto"), la intención es
  envio_real. Con <modo>prueba</modo>, un mensaje que siga la prueba no es envio_real.
- En tipo_cliente pon restaurante si tiene un negocio de comida, vendedor si vende productos
  (tienda, redes sociales, catálogo) y particular si el envío es personal. Si no queda claro,
  no_dicho.
- (1.2) Si la persona que escribe dice su nombre o el de su negocio en cualquier mensaje ("soy Ana de
  Tacos El Güero, quiero probar"), anótalos en nombre_cliente y nombre_negocio aunque no se le
  hayan preguntado y en cualquier sentido. No pongas ahí el nombre de quien recibe ("mándalo a
  Rogelio") ni el de otra persona o negocio donde se recoge o se entrega.
```

- *(1.2)* Con el interruptor encendido, las descripciones de `nombre_cliente` y `nombre_negocio` en
  el esquema dicen lo mismo (RN-29 bis).

- La reacción corta sigue las reglas de hoy (031 RN-61, RN-134, RN-135).

## 16. Datos

### Hoja (`whatsapp_solicitudes`)

| Columna | Tipo | Uso |
|---|---|---|
| `modo` | string 12, default `REAL` | `REAL`, `SIMULACION`, `COTIZACION` |
| `nombre_contacto` | string 120, nullable | nombre en una prueba, sin crear cliente |
| `nombre_negocio` | (existente, 048) | negocio en una prueba |
| `ficha_ofrecida` | boolean, default false | la recogida de la ficha se ofreció en esta hoja (RN-19) |

### Conversación (`whatsapp_conversaciones`)

| Columna | Tipo |
|---|---|
| `estado_comercial` | string 20, nullable |
| `paso_comercial` | string 20, nullable: el registro corto espera el nombre (`registro_nombre`) o una corrección (`registro_corregir`) |
| `nombre_contacto`, `nombre_negocio` | string 120, nullable |
| `tipo_cliente` | string 12, nullable |
| `recogida_direccion` | string 255, nullable |
| `recogida_lat`, `recogida_lng` | decimal(10,7), nullable |
| `pruebas_completadas`, `cotizaciones` | unsignedSmallInteger, default 0 |
| `acepta_comerciales` | boolean, default false |

### Bitácora (`whatsapp_eventos_comerciales`)

| Columna | Tipo |
|---|---|
| `id_evento` | id |
| `id_conversacion` | foreignId |
| `evento` | string 30 |
| `paso` | string 40, nullable |
| `sentido` | string 10, nullable |
| `created_at` | timestamp |

Índice por `(evento, created_at)`.

### Configuración (`ConfiguracionTenant`)

- `agente_ventas_whatsapp`: `No` / `Si`. Sin fijar, `No`.

### Tareas programadas

- `whatsapp:limpiar-ventas` (diaria): cierra las hojas de RN-46 y vacía las fichas de RN-52.

Migraciones en las 4 flotillas.

## 17. Panel

- **RN-59.** En Configuración, junto a "Pasar audios a texto" y "Envío de comida por WhatsApp", el
  interruptor **Agente de ventas por WhatsApp**, apagado por defecto. Solo el AdminCliente lo cambia y
  el cambio queda en la auditoría (como 031 v1.10).
- **RN-60.** En la bandeja "WhatsApp IA" (047), una conversación de prospecto muestra una etiqueta con su
  estado: "Nuevo", "Informado", "🧪 En prueba", "🧪 Prueba completada" o "Interesado". Con cliente,
  no hay etiqueta nueva. Una hoja de prueba se ve con "🧪 Simulación" y una de cotización con
  "Cotización", nunca como un pedido.

## 18. Pruebas automáticas

En `tests/Feature/WhatsappVentasTest.php`, con los ayudantes de `tests/Feature/WhatsappBotAyudantes.php`
(IA, Google y Meta falsos). Los números entre paréntesis son los escenarios del documento (§19).

1. Interruptor apagado: un prospecto recibe el saludo de hoy y la respuesta de precio sin cifras.
2. Prospecto que solo saluda: bienvenida con los tres botones (1).
3. Prospecto que pide información: respuesta de RN-09 con sus botones (2).
4. Prospecto que pregunta precios: tarifas de la configuración; con la nocturna encendida, la línea
   🌙; sin tarifas, el texto de hoy (3).
5. Cambiar la tarifa en la configuración cambia la respuesta sin tocar código.
6. Prueba completa de enviar, de recibir y de comida (con el envío de comida encendido) hasta
   **Quiero comenzar** (4).
7. **Candado:** al confirmar una prueba no se crea pedido, cliente, dirección, oferta, aviso, enlace ni
   promoción apartada, y no se llama a Meta para nadie más que a quien escribe (17).
8. **Candado:** `CreacionPedidoService` con una hoja `SIMULACION` o `COTIZACION` lanza excepción y no
   crea nada.
9. Doble **Confirmar** en una prueba contesta una vez.
10. Prueba abandonada: **Cancelar** escribe `prueba_abandonada` con el paso (5).
11. Prospecto que regresa al tercer día: se le ofrece retomar; **Sí, seguimos** repite la pregunta
    pendiente; a los 8 días la tarea la cierra y escribe el abandono (6).
12. Prueba completada y **Solo información**: despedida sin botones y nada más (7).
13. Cotización sin registro: dos direcciones → km, minutos y precio; no crea cliente ni dirección (8).
14. Cotización que reutiliza la recogida de la prueba anterior con **Usar esta dirección** (9).
15. **Otra dirección** y "mejor recoge en …" vuelven a cotizar (10).
16. **Pedir este envío** vuelve real la hoja con las direcciones y pregunta solo lo que falta.
17. Prospecto que pide un envío real directo: sin bienvenida comercial, flujo de hoy (11).
18. Cliente registrado que pide información: respuesta sin botón de prueba (12).
19. Cambio de intención: a media prueba pregunta el precio, se contesta y sigue la prueba; a media
    prueba pide un envío real, la prueba se cierra y empieza el real (13).
20. Varios datos en un mensaje dentro de la prueba se anotan juntos, el nombre también, y el bot no lo vuelve a preguntar (14). *(1.2)* Un vendedor que da nombre y negocio al pedir la prueba llega al registro corto con los dos sin que se le pregunten; en un envío real, un nombre que el bot no preguntó no registra al cliente (RN-29 bis).
21. Audio transcrito dentro de la prueba cuenta como texto, con el interruptor de audios encendido (15).
22. Aislamiento: la ficha, la hoja y los eventos de una flotilla no se ven desde otra (16).
23. Un envío real solo se crea con **Confirmar** en una hoja `REAL` (18).
24. **Sí, regístrame** crea el cliente con negocio y dirección guardada; con teléfono repetido queda en
    conciliación; **Corregir** cambia el dato y vuelve a mostrar el registro.
25. Al completar la prueba no queda el teléfono de quien recibe en la hoja.
26. La ficha de un prospecto sin mensajes en 12 meses se vacía; la de un cliente no.
27. Eventos: cada evento de RN-57 se escribe una vez donde corresponde, sin datos personales.
28. `tipo_cliente`: restaurante, vendedor y particular eligen su bloque de beneficios.

## 19. Etapas

1. **Datos y candado:** migraciones, interruptor, `modo` en la hoja, candado en la confirmación y en la
   creación de pedidos, pruebas 7, 8, 23.
2. **Bienvenida, información, precios y cotización:** §6 a §8, intenciones nuevas de la IA, frases.
3. **Prueba y después de la prueba:** §9, §10, frases por tipo (§13).
4. **Retomar, ficha, bitácora y tareas:** §11, §12, §14, comandos diarios.
5. **Panel:** interruptor y etiquetas (§17).
6. **Despliegue** con el interruptor apagado en todas las flotillas (con autorización del dueño).
7. **Prueba:** encender en una flotilla de prueba, recorrer los 18 escenarios del documento con
   teléfonos reales; luego encender en moto-panda.

## 20. Criterios de aceptación

1. Con el interruptor apagado, el bot se comporta como antes de esta spec.
2. Un prospecto recibe la bienvenida comercial; un cliente, el saludo de hoy; quien pide un envío
   directo, el flujo de hoy.
3. Las tarifas que dice el bot son las de la configuración de la flotilla y cambian al cambiarla.
4. Una cotización da distancia, minutos y precio del cotizador, y se puede volver envío real sin
   repetir las direcciones.
5. Una prueba completa no crea pedidos, clientes, direcciones, ofertas, avisos ni promociones
   apartadas, y la creación de pedidos rechaza una hoja que no sea real.
6. Después de la prueba, **Quiero comenzar** registra con los datos confirmados y ofrece el primer envío
   real; **Solo información** se despide sin insistir.
7. Quien regresa dentro de 7 días puede retomar su prueba o cotización.
8. Cada etapa del embudo deja su evento en la bitácora, sin datos personales.
9. Ninguna flotilla ve datos de otra.
10. Las 28 pruebas de §18 pasan.

## 21. Riesgos

- **Confundir la prueba con un envío real.** El prospecto podría creer que pidió un repartidor. Se
  mitiga con "🧪" en cada pregunta, "🧪 Simulación" en el resumen y el texto de RN-27.
- **Costo de Google.** Cada prueba o cotización usa Places y Routes como un envío real. Al volumen
  actual es poco; si alguien abusa (muchas pruebas seguidas), se revisa un tope (A-10).
- **Más ramas en el bot.** `ConversacionWhatsappService` ya tiene más de 3,000 líneas. Lo comercial va
  en una clase aparte (propuesta: `VentasWhatsappService`) que `responder()` consulta antes del flujo
  de hoy, para no mezclar reglas.
- **Aviso de privacidad.** La ficha guarda datos de prospectos 12 meses. Conviene revisar el aviso de
  privacidad (spec 013) antes de encender en moto-panda.

## 22. Asunciones

| # | Asunción |
|---|---|
| A-01 | "No es cliente" es un teléfono sin cliente en la flotilla. Un cliente que pide información recibe la explicación y los precios sin el botón de prueba; si pide una prueba por texto, se le hace. |
| A-02 | Si el primer mensaje ya pide un envío real, se salta la bienvenida comercial. |
| A-03 | Para prospectos, la bienvenida reemplaza al saludo de hoy con Enviar/Recibir. Los títulos de botón caben en 20 caracteres. |
| A-04 | "¿Cómo funciona?" usa el texto del documento, invita a la prueba y trae **Hacer una prueba** / **Conocer precios** / **Otra pregunta**. |
| A-05 | Los textos usan el nombre de la flotilla y no nombran una ciudad. |
| A-06 | En la prueba, el teléfono de quien recibe se revisa pero nunca se usa. |
| A-07 | En la prueba se aceptan horas y preparación y salen en el resumen, sin agendar nada. |
| A-08 | Un código de promoción en una prueba se activa como hoy, pero no se aplica ni se aparta. |
| A-09 | "Hablar con una persona" en una prueba pasa a una persona como hoy; la bandeja muestra 🧪. |
| A-10 | Sin tope de pruebas. |
| A-11 | El mensaje de prueba completada elige los beneficios por tipo de cliente; sin negocio, la versión para particulares. |
| A-12 | "Solo información" se despide; la ficha se queda y no se le vuelve a escribir. |
| A-13 | En la prueba no sale el aviso de "no hay repartidores". |
| A-14 | El interruptor aplica también a los prospectos que ya habían escrito antes de encenderlo. |

## 23. Pendientes del dueño

- Aprobar esta spec y decir "ejecuta".
- Revisar el aviso de privacidad (spec 013) por la ficha comercial antes de encender en moto-panda.
- Autorizar el despliegue y la prueba en la flotilla de prueba.
