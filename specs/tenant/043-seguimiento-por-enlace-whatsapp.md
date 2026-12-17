# SPEC-043 — Seguimiento por enlace para pedidos de WhatsApp

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-043 |
| Módulo | Pedidos / Canal WhatsApp: seguimiento en el navegador |
| Versión | 1.4 |
| Estado | Aprobada el 2026-12-14. Implementada el 2026-12-15 (ver §18). 1.1 del 2026-12-15: RN-20 contesta los pedidos programados (spec 031, D26). 1.2 del 2026-12-15: la ruta se redibuja antes cuando el repartidor cambia de camino (D-14, RN-13). 1.3 del 2026-12-15: leyenda de envío gratis con promoción (spec 044, RN-09a). 1.4 del 2026-12-17: nota en D-07 por el aviso a quien recibe (spec 031, D30) |
| Depende de | SPEC tenant/031 (pedidos por WhatsApp; D19, RN-11, RN-47, RN-48, RN-51, RN-52), SPEC tenant/035 (app de clientes; RN-40, RN-42, RN-43), SPEC tenant/042 (preguntas frecuentes), SPEC tenant/026 (`SeguimientoEnvio`), SPEC tenant/028 (microservicio GPS), SPEC tenant/033 (globo con iniciales), SPEC tenant/041 (D-52 términos de Google, D-54 lada 52 en `wa.me`) |
| Reemplaza | — |

---

> **Nombres:** las clases, tablas, columnas y rutas nuevas son propuestas y pueden cambiar al programarlas.

> **Orden con la 035:** el reenvío de la posición del repartidor a los clientes (035, RN-42) todavía
> no está programado: la Fase 6 de la 035 sigue pendiente. La pieza que reenvía la posición se
> construye una sola vez y la usan las dos specs; la programa la que se implemente primero (D-09).

## 1. Historia de usuario

Como cliente que pidió un envío por WhatsApp quiero recibir un enlace para seguir mi envío en un
mapa, sin instalar ninguna app, y desde ahí poder llamar o escribirle al repartidor.

## 2. Objetivo

Hoy quien pide por WhatsApp solo recibe avisos de texto (031, RN-47). Con esta spec, el aviso de
"repartidor asignado" trae un enlace a una página que muestra la moto en vivo, la ruta, el tiempo
aproximado, la línea de progreso y los botones para llamar o escribirle al repartidor. El mismo
aviso trae un segundo enlace para mandarle los datos del envío a quien recibe.

## 3. Alcance

**Incluye**

- Un enlace por pedido, solo para pedidos con `origen = WHATSAPP`.
- Una página pública, ligera y aparte de la app de clientes.
- Mapa con la moto en vivo, ruta por las calles y tiempo aproximado, también durante el regreso de
  contra entrega (sin tiempo).
- Botones **Llamar** y **WhatsApp** al repartidor dentro de la página.
- El aviso "repartidor asignado" con el botón **Ver mi envío**, el enlace escrito y el enlace
  **"Avísale a quien recibe"**.
- La pregunta frecuente "¿dónde va mi envío?", que contesta con el enlace.

**No incluye**

- El enlace para pedidos del Panel o de la app de clientes.
- Avisos con plantilla cuando la ventana de 24 horas está cerrada (D-08).
- Que el bot le escriba directo a quien recibe.
- Cambios en la app del repartidor (`panda_expess`) o en `gps-service/`.

## 4. Decisiones

| # | Decisión |
|---|---|
| D-01 | El enlace sale en el aviso de "repartidor asignado" (031, RN-47). Antes no hay enlace, porque no hay nada que seguir |
| D-02 | El enlace lleva una clave larga al azar, no el folio. Quien tenga el enlace ve el seguimiento sin registrarse; si lo reenvía, el otro también lo ve |
| D-03 | Solo pedidos de WhatsApp. Los del Panel y de la app de clientes no tienen enlace |
| D-04 | El enlace funciona hasta **30 minutos** después de que el pedido termina (`ENTREGADO`, `CANCELADO`, `DEVUELTO` o cerrado por incidencia). Durante esos 30 minutos solo muestra el mensaje final, sin mapa. Después muestra "Este seguimiento ya no está disponible" |
| D-05 | En el regreso de contra entrega se ve la moto y la ruta **por las calles** de vuelta a la recogida, **sin tiempo aproximado**, con Llamar y WhatsApp. Quien pidió es casi siempre el vendedor (031, RN-11), así que lo sigue desde el mismo enlace |
| D-06 | El aviso de WhatsApp **no** lleva el número del repartidor. Lleva su nombre, un texto que dice que desde el mapa puede llamarle o escribirle, el botón **Ver mi envío**, el enlace escrito y el enlace **"Avísale a quien recibe"**. El número solo está en la página |
| D-07 | "Avísale a quien recibe" abre, desde el WhatsApp del cliente, el chat con el teléfono de quien recibe y un mensaje ya escrito (folio, repartidor y enlace). Lo manda el cliente con su nombre: la flotilla no le escribe a nadie que no le escribió. Se eligió sobre que el bot le escriba (plantilla con costo y permiso de Meta), sobre un segundo mensaje para reenviar y sobre compartir solo desde la página. *Nota 1.4 (2026-12-17):* la spec 031 (D30, RN-81 a RN-89) agrega que la flotilla, si enciende el interruptor, sí le escriba a quien recibe cuando el envío va en camino, con plantilla de utilidad. Ese aviso no lleva el enlace de seguimiento; "Avísale a quien recibe" sigue igual |
| D-08 | Si la ventana de 24 horas ya cerró, el aviso no sale (031, D19) y tampoco el enlace. El cliente lo pide con "¿dónde va mi envío?" (RN-20). No se usa plantilla |
| D-09 | La posición del repartidor se reenvía con la misma pieza de la 035 (RN-42), ampliada a pedidos de WhatsApp y al regreso. La construye la spec que se programe primero |
| D-10 | La ruta la pide el **servidor**, la guarda y la comparte con todos los que abren el enlace. Así cuesta lo mismo si lo abre una persona o diez. Se aparta de la 035 (D21, ruta pedida por el teléfono) porque aquí un mismo pedido lo pueden ver varias personas |
| D-11 | Página aparte y pequeña, no la app de clientes. No pide registro ni muestra "Instalar". Funciona aunque la app de clientes de la flotilla esté apagada |
| D-12 | La tarjeta del repartidor nunca tapa el logotipo ni el enlace de condiciones de Google del mapa (como D-52 en la 041) |
| D-13 | Si el cliente escribió BAJA, el aviso no sale y tampoco el enlace. "¿Dónde va mi envío?" sí lo contesta, porque el cliente lo pidió |
| D-14 | *(1.2)* Cuando el repartidor toma otro camino, la línea de la ruta cambia pronto al camino nuevo. Se ajusta el recálculo del servidor (RN-13): 80 m en vez de 200, 30 s en vez de 1 minuto, hasta 20 por pedido en vez de 10, y dos posiciones seguidas fuera de la ruta. Se eligió sobre mandar la ruta del Navigation SDK desde la app del repartidor (041): esa sería exacta y sin costo con Google, pero pide versión nueva en Play y solo sirve a quien tiene el mapa integrado. Queda como mejora posible |

## 5. Actores y permisos

| Actor | Qué hace |
|---|---|
| Cliente de WhatsApp | Recibe el aviso, abre el enlace, llama o escribe al repartidor, avisa a quien recibe |
| Quien tenga el enlace | Ve el mismo seguimiento, sin registrarse |
| Repartidor | No cambia nada para él; su posición alimenta la página |

## 6. Pantalla de seguimiento

Dirección propuesta: `motopanda.mx/envio/{flotilla}/{clave}`.

- **Encabezado:** logo y colores de la flotilla, y el folio.
- **Mapa:** moto (repartidor), marcador verde (recogida), marcador rojo (entrega), línea punteada
  hacia la recogida mientras va por el paquete, línea continua hacia la entrega, y en el regreso
  línea continua hacia la recogida. Los mismos dibujos y colores que la 035, §6.5.
- **Tarjeta inferior:** globo con las iniciales del repartidor (033), nombre, tiempo aproximado
  ("~8 min"; en el regreso no se muestra) y los botones **Llamar** y **WhatsApp**.
- **Línea de progreso:** los mensajes de la 035, RN-40, con sus 5 puntos.
- **Aviso "Reconectando..."** si la conexión en tiempo real se corta.
- **Pedido terminado:** sin mapa ni tarjeta, solo el mensaje final de RN-40 ("Entregado", "Pedido
  cancelado", "Tu paquete fue devuelto", o el de incidencia).
- **Enlace vencido o inexistente:** "Este seguimiento ya no está disponible", con el nombre de la
  flotilla. Mismo texto en los dos casos, para no confirmar que un enlace existió.

## 7. Mensaje de WhatsApp

El aviso `aviso_asignado` de `FrasesBot` deja de ir como texto simple y pasa a ser un mensaje
interactivo con un botón que abre un enlace (`cta_url` de Meta; solo admite uno por mensaje).
Ejemplo:

> 🏍️ ¡Ya tenemos moto! **Juan** va por el paquete de tu envío **#1520**.
> Síguelo en el mapa; desde ahí puedes llamarle o escribirle.
> motopanda.mx/envio/moto-panda/k7Qm2xPa9Lr4
>
> 📲 Avísale a María: motopanda.mx/envio/moto-panda/k7Qm2xPa9Lr4/avisar
>
> [ Ver mi envío ]

- El enlace "Avísale a..." es corto en nuestro dominio y redirige a
  `https://wa.me/52XXXXXXXXXX?text=...` con el teléfono de quien recibe (`telefono_solicitante`,
  regla de lada de la 041, D-54). Así el chat no muestra un enlace largo lleno de símbolos.
- El mensaje ya escrito para quien recibe: "Hola, te mandé un envío con {nombre_flotilla}, folio
  {folio}. Lo lleva {repartidor}. Puedes seguirlo aquí: {enlace}".
- Las frases mantienen varias versiones al azar (031, D17).

## 8. Modelo de datos

### Tabla nueva `pedido_seguimientos` (por tenant)

| Columna | Tipo | Uso |
|---|---|---|
| `id_pedido` | FK única | Un enlace por pedido |
| `clave` | char(24), única | Parte al azar del enlace (RN-02) |
| `tramo` | varchar nulo | `RECOGIDA`, `ENTREGA` o `REGRESO`: a qué tramo corresponde la ruta guardada |
| `ruta_puntos` | json nulo | Puntos de la ruta del tramo actual |
| `ruta_segundos` | int nulo | Duración que dio Google para el tramo (para el tiempo aproximado) |
| `ruta_calculada_en` | datetime nulo | Para el mínimo de 1 minuto entre recálculos |
| `recalculos` | tinyint | Cuántas rutas se han pedido para el pedido (tope de RN-12) |
| `vence_en` | datetime nulo | Fin del pedido + 30 minutos (D-04) |
| `created_at`, `updated_at` | | |

## 9. Endpoints (públicos, sin sesión)

- `GET /t/{slug}/envio/{clave}` — estado, mensaje de RN-40, repartidor (nombre, iniciales,
  teléfono solo si el pedido está activo), recogida, entrega, ruta guardada y última posición.
- `POST /t/{slug}/envio/{clave}/recalcular` — la página avisa que la moto se salió de la ruta; el
  servidor decide si recalcula (RN-12).
- `GET /t/{slug}/envio/{clave}/avisar` — redirección a `wa.me` (§7). El enlace corto del mensaje
  (`motopanda.mx/envio/{flotilla}/{clave}/avisar`) abre la página, que manda aquí.

Todos con límite de peticiones por IP (`envio-publico`, 60 por minuto; `envio-recalcular`, 6 por
minuto).

**Tiempo real**, en el canal público `envio.{slug}.{clave}`:

- `posicion` — `{lat, lng}` de la moto (RN-10).
- `actualizado` — sin datos: cambió el estado o hay ruta nueva; la página vuelve a pedir el envío.

## 10. Reglas de negocio

### Enlace

- **RN-01.** El enlace se crea al pasar el pedido a `TOMADO` por primera vez, solo si
  `origen = WHATSAPP`. Si el repartidor cambia, el enlace sigue siendo el mismo.
- **RN-02.** La clave sale de un generador seguro, de al menos 24 caracteres. El folio no aparece
  en la dirección.
- **RN-03.** Al terminar el pedido se anota `vence_en = ahora + 30 minutos`. Una clave vencida o que
  no existe responde lo mismo (§6). Un pedido de otro origen nunca tiene clave.
- **RN-04.** La página no pide sesión, no muestra "Instalar app" y no depende de que la app de
  clientes esté encendida en la flotilla.

### Lo que muestra

- **RN-05.** Los mensajes de estado y la línea de progreso son los de la 035, RN-40.
- **RN-06.** El teléfono del repartidor y su posición solo se entregan entre `TOMADO` y
  `ARRIBADO_A_ENTREGA`, y en `EN_REGRESO`. En cualquier otro estado la respuesta no los trae.
- **RN-07.** **Llamar** abre la marcación (`tel:`) al teléfono del repartidor. **WhatsApp** abre
  `wa.me` con la lada 52 (041, D-54) y el texto "Hola, soy el cliente del envío #{folio}". Los dos
  solo aparecen mientras RN-06 permite el teléfono.
- **RN-08.** El tiempo aproximado es la duración de la ruta guardada, proporcional a la distancia
  que falta, siempre con "~". En el regreso no se muestra.
- **RN-09.** Ningún dato del cliente que pidió (teléfono, dirección guardada, otros pedidos) aparece
  en la página, salvo la recogida y la entrega de ese envío.
- **RN-09a.** *(1.3)* Si el envío tiene una promoción apartada o confirmada (spec 044), la respuesta
  trae `promocion_codigo` y la página muestra "🎁 Envío gratis con {código}" bajo los datos del
  envío. Sin promoción, nada cambia. La página sigue sin mostrar precios.

### Posición en vivo

- **RN-10.** La posición del repartidor se reenvía por un canal público con la clave del enlace
  (`envio.{slug}.{clave}`). Es público porque la página no tiene sesión; nadie lo encuentra sin la
  clave. Solo se emite mientras RN-06 lo permite.
- **RN-11.** Se usa la misma pieza que la 035, RN-42 (caché de 60 s de conductor → pedido, nada de
  consultas por cada posición, mínimo 3 s entre envíos, sin duplicados), ampliada a
  `origen = WHATSAPP` y a `EN_REGRESO`. Si Reverb falla, la página consulta el endpoint cada 15
  segundos y muestra "Reconectando...", como la 035, RN-47.

### Ruta y costo de Google

- **RN-12.** El servidor pide la ruta a Google (con `RutaService`) al pasar a `TOMADO` (hacia la
  recogida), a `EN_CAMINO` (hacia la entrega) y a `EN_REGRESO` (de vuelta a la recogida), y la
  guarda en `pedido_seguimientos`. Todos los que abren el enlace reciben esa misma ruta.
- **RN-13.** *(1.2, D-14)* Solo se vuelve a pedir si la moto está a más de **80 metros** de la ruta
  guardada, pasaron al menos **30 segundos** desde la última y el pedido lleva menos de **20**. La
  página avisa (`recalcular`) solo cuando **dos posiciones seguidas** quedan fuera de la ruta (un
  salto del GPS no basta), pero quien decide es el servidor, con la última posición que él tiene.
  Con la ruta nueva se recalcula también el tiempo aproximado (RN-08).
  - *Versión 1.0:* más de 200 metros, 1 minuto entre recálculos, tope de 10 por pedido y un solo
    aviso de la página.
- **RN-14.** Si Google no responde, se dibuja una línea recta y no se muestra el tiempo; se
  reintenta con el siguiente cambio de tramo o desvío.
- **RN-15.** Las posiciones nuevas solo mueven el marcador; el mapa no se vuelve a cargar.
- **RN-16.** La tarjeta y los controles dejan visibles el logotipo y el enlace de condiciones de
  Google (D-12).

### Aviso de WhatsApp

- **RN-17.** El aviso de "repartidor asignado" de un pedido de WhatsApp lleva lo de §7. Sigue las
  reglas de la 031: solo con la ventana de 24 horas abierta (RN-48), no sale si el cliente escribió
  BAJA (RN-51), sale desde la cola `whatsapp` (RN-52) y no se repite.
- **RN-18.** Si el pedido no tiene teléfono de quien recibe, o es el mismo teléfono del cliente, el
  aviso va sin la línea "Avísale a...".
- **RN-19.** Los demás avisos de la 031, RN-47 (en camino, entregado, regreso, etc.) no cambian.

### "¿Dónde va mi envío?"

- **RN-20.** Es una pregunta frecuente de la 042 (`donde_va_mi_envio`), pero su respuesta la arma
  el servidor:
  - Con un pedido de WhatsApp activo y con enlace: el enlace y el botón **Ver mi envío**.
  - Con un pedido que todavía busca repartidor: "Todavía estamos buscando repartidor; te mando el
    enlace en cuanto lo tengamos".
  - Sin pedidos activos: que no tiene envíos en curso y la pregunta de en qué puede ayudar.
  - Con varios pedidos activos: un enlace por pedido, con su folio.
  - Funciona aunque el cliente haya escrito BAJA (D-13).
  - *Versión 1.1 (031, D26):* con un pedido programado que todavía no busca repartidor (aún no se
    publica): "Tu envío #{folio} está programado para hoy a las 11:00 (o mañana a las 16:00). Te
    mando el enlace en cuanto un repartidor lo tome". Con varios pedidos, cada uno lleva su línea.
    El enlace sigue naciendo en `TOMADO` (RN-01); nada cambia en la página.

## 11. Cambios en archivos

| Archivo | Cambio |
|---|---|
| Migración tenant `pedido_seguimientos` (nueva) | Tabla de §8 |
| `App\Services\Seguimiento\SeguimientoEnlaceService` (nuevo) | Crear clave, vencer, guardar y recalcular la ruta (RN-01 a RN-03, RN-12 a RN-14) |
| `PedidoObserver` | Crear el enlace en `TOMADO`, pedir ruta en cada tramo, anotar `vence_en` |
| Pieza de reenvío de posición (035, RN-42) | Ampliar a WhatsApp y `EN_REGRESO`; canal `envio.{slug}.{clave}` (RN-10, RN-11) |
| `routes/channels.php` | Canal público del enlace |
| `SeguimientoPublicoController` (nuevo) | Endpoints de §9 |
| `WhatsappClient` | Método nuevo `enviarEnlace` (mensaje interactivo `cta_url`) |
| `AvisarEstadoPedido` | El aviso de asignado usa `enviarEnlace` y el texto de §7 |
| `FrasesBot` | `aviso_asignado` con enlace, `avisale_a`, respuestas de RN-20 |
| `PreguntasFrecuentes` y `preguntas-frecuentes.json` | `donde_va_mi_envio` con respuesta del servidor |
| Página de seguimiento (frontend, nueva y aparte de la PWA) | §6 |
| `specs/tenant/031`, `035`, `042` | Versiones que apuntan aquí |

## 12. Criterios de aceptación

1. Un pedido de WhatsApp que pasa a `TOMADO` recibe un aviso con el nombre del repartidor, el texto
   de contacto en el mapa, el botón Ver mi envío, el enlace escrito y "Avísale a {destinatario}". El
   aviso no trae el teléfono del repartidor.
2. Un pedido del Panel o de la app de clientes no tiene enlace.
3. El enlace abre en un navegador sin sesión, sin "Instalar" y con la app de clientes apagada.
4. La moto se mueve en la página sin recargar, de `TOMADO` a `ARRIBADO_A_ENTREGA` y en `EN_REGRESO`.
5. En `EN_REGRESO` se ve la ruta por calles hacia la recogida, sin tiempo aproximado, con Llamar y
   WhatsApp.
6. Llamar marca al repartidor; WhatsApp abre su chat con lada 52 y el texto del folio.
7. Al entregarse, la página muestra solo "Entregado"; a los 30 minutos, "Este seguimiento ya no
   está disponible". Una clave inventada muestra lo mismo.
8. Diez personas abriendo el mismo enlace no generan más rutas a Google que una.
9. *(1.2)* Si el repartidor se sale más de 80 m de la ruta en dos posiciones seguidas, la línea se
   redibuja por el camino nuevo, con el tiempo aproximado al día; como máximo una vez cada 30
   segundos y 20 veces por pedido. Una sola posición fuera (salto del GPS) no la cambia.
10. "Avísale a..." abre el chat con quien recibe y el mensaje ya escrito con folio, repartidor y
    enlace.
11. Con BAJA, el aviso no sale; "¿dónde va mi envío?" sí devuelve el enlace.
12. Con la ventana de 24 horas cerrada no sale nada; "¿dónde va mi envío?" lo devuelve.
13. *(1.1)* Con un pedido programado para más tarde, "¿dónde va mi envío?" contesta la hora programada y que el enlace llega cuando lo tome un repartidor.
13. El logotipo y las condiciones de Google se ven en el mapa en un teléfono pequeño.

## 13. Pruebas automáticas

- `SeguimientoEnlaceTest`: creación solo en WhatsApp, clave única, vencimiento a los 30 minutos,
  clave vencida e inexistente responden igual, teléfono y posición solo en estados permitidos.
- `SeguimientoRutaTest`: una ruta por tramo, reglas de recálculo y tope, línea recta si Google
  falla (Google simulado). *(1.2)* 80 m, 30 s y tope de 20.
- *(1.2)* En la página: una posición fuera de la ruta no avisa; dos seguidas sí; volver a la ruta
  reinicia la cuenta.
- En `WhatsappAvisosTest`: el aviso de asignado con `cta_url`, sin teléfono del repartidor, con y
  sin "Avísale a...", respetando BAJA y la ventana de 24 horas.
- En `WhatsappAsistenteTest`: los cuatro casos de RN-20.

## 14. Plan de implementación

1. Tabla, servicio del enlace y endpoints, con pruebas.
2. Ruta en el servidor por tramo y recálculo.
3. Reenvío de la posición (compartido con la 035, D-09) y canal público.
4. Página de seguimiento.
5. Aviso con `cta_url` y "Avísale a...".
6. Pregunta frecuente `donde_va_mi_envio`.
7. Prueba con una flotilla de prueba en producción (sin staging) y despliegue.

## 15. Riesgos

- **Enlace reenviado de más.** Quien lo tenga ve el nombre y el teléfono del repartidor mientras
  dura el envío. Es aceptado (D-02); se limita a los estados activos y vence a los 30 minutos.
- **Costo de Google.** Cada apertura carga un mapa. Las rutas quedan acotadas por RN-12 y RN-13,
  pero las cargas de mapa crecen con las aperturas. *(1.2)* Con el tope de 20, un pedido puede
  pedir hasta 3 rutas de tramo más 20 recálculos; en la práctica muchos menos.
- **WhatsApp no muestra el botón** en versiones muy viejas de la app. Por eso el enlace va también
  escrito en el texto.

## 16. Adiciones técnicas aprobadas

1. Límite de un botón de enlace por mensaje: botón Ver mi envío, más el enlace escrito y "Avísale
   a..." como texto (§7).
2. Enlace con clave al azar (RN-02).
3. Reenvío de la posición también para WhatsApp y el regreso (RN-10, RN-11).
4. Ruta pedida y guardada por el servidor, con límites de recálculo; el regreso también por calles
   (RN-12 a RN-15).
5. Página ligera aparte de la app de clientes (D-11).
6. Logotipo y condiciones de Google siempre visibles (RN-16).
7. Ventana de 24 horas cerrada: sin plantilla; el cliente lo pide (D-08, RN-20).

## 17. Asunciones aprobadas

1. El enlace llega con el aviso de repartidor asignado.
2. Un enlace por pedido.
3. Sin registro ni contraseña; se puede reenviar.
4. Solo pedidos de WhatsApp.
5. Se abre en el navegador, sin instalar nada.
6. Moto en vivo, recogida, entrega, ruta y tiempo aproximado.
7. Tarjeta con iniciales, nombre, folio, Llamar y WhatsApp.
8. Línea de progreso como en la app.
9. La moto solo se ve con el pedido activo.
10. Al terminar, solo el mensaje final.
11. El enlace vence 30 minutos después de terminar.
12. El regreso también se ve en el mapa, con ruta por calles y sin tiempo aproximado.
13. Nombre y colores de la flotilla.
14. El aviso dice que desde el mapa se contacta al repartidor; lleva botón, enlace escrito y
    "Avísale a quien recibe".
15. El botón WhatsApp de la página lleva el texto "Hola, soy el cliente del envío #folio".
16. El número del repartidor solo está en la página.
17. Con BAJA no llega el enlace; se puede pedir con "¿dónde va mi envío?".

## 18. Cómo quedó (2026-12-15)

- La ruta de cada tramo la pide el job `CalcularRutaSeguimiento` (cola por defecto), no el cambio de
  estado: el repartidor no espera a Google. `RutaService::trazoPorCalle` usa el trazo general
  (`overview_polyline`) de Google.
- Hacia la recogida, la ruta sale de la última posición conocida del repartidor; si todavía no hay
  posición, la página dibuja la recta y el primer aviso de desvío pide la ruta (RN-13, RN-14).
- La caché conductor → clave de RN-11 usa la caché por defecto de Laravel, con el slug en la llave.
- La pregunta frecuente `seguimiento` de la 042 ("¿me avisan cómo va mi envío?") dejó su ejemplo
  "¿dónde viene mi paquete?" a `donde_va_mi_envio`, para que la IA no dude entre las dos, y su
  respuesta dice que llega un enlace para seguir el envío en el mapa.
- La página es la entrada `frontend/envio.html` (`src/envio/`). Reutiliza de la app de clientes la
  línea de progreso, el mapa y la tarjeta del repartidor, a la que se agregó el botón WhatsApp.
  nginx sirve `/envio/` con `envio.html` (`deploy/vps/nginx-motopanda.mx.conf`).
- Pruebas: `tests/Feature/SeguimientoEnlaceTest.php`, `WhatsappAvisosTest` (aviso con enlace),
  `WhatsappAsistenteTest` (RN-20) y `frontend/src/envio/lib/__tests__/enlaces.test.ts`.
- *(1.2)* RN-13: constantes de `SeguimientoEnlaceService` (80 m, 30 s, 20). La cuenta de posiciones
  seguidas fuera de la ruta está en `frontend/src/envio/lib/desvio.ts` y se reinicia cada vez que
  se dibuja una ruta nueva; la página avisa a lo más cada 30 s. Pruebas: `SeguimientoEnlaceTest`
  y `frontend/src/envio/lib/__tests__/desvio.test.ts`.
