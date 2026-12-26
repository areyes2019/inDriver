# Spec - Oferta y aceptacion de envios

Depende de	SPEC-018 (Protocolo realtime), SPEC-019 (Disponibilidad)
Habilita a	SPEC-021 (Tracking), SPEC-022 (Cambios sobre envío activo)

# Objetivo
Ofrecer un envío nuevo a los repartidores en línea y asignarlo al primero que lo acepte, garantizando que dos repartidores nunca se queden con el mismo envío. Hereda el protocolo de SPEC-018.

# Alcance

Incluye: emisión de la oferta, ventana de aceptación, resolución de la carrera entre repartidores, rechazo explícito, expiración.

No incluye: creación del envío por parte del cliente, asignación manual desde el Panel, cálculo de tarifa, algoritmo de ordenamiento por cercanía.

# Actores y permisos
repartidor	    Recibe ofertas si está en línea y sin envío activo; acepta o rechaza
admin_cliente	Ve el estado de la oferta en tiempo real
despachador     Ve el estado de la oferta en timepo real

# Modelo de datos

Se agrega a deliveries:

courier_id — FK a couriers, nullable, indexado
offered_at — timestamp, nullable
accepted_at — timestamp, nullable

Estados relevantes del pedido: `PENDIENTE` → `PUBLICADO` → `TOMADO`. Si nadie acepta tras las rondas de RN-04, vuelve a `PENDIENTE`. La máquina completa está en `tenant/006-crud-pedidos.md`.

Tabla nueva delivery_offers, para saber a quién ya se le ofreció y no repetírselo:

id — ulid, PK
delivery_id — FK a deliveries, indexado
courier_id — FK a couriers, indexado
outcome — enum: PENDING, ACCEPTED, REJECTED, EXPIRED, LOST
expires_at — timestamp
created_at — timestamp

Único: (delivery_id, courier_id). Índice: (outcome, expires_at) para el job de expiración.

LOST es para los que no alcanzaron: recibieron la oferta pero otro aceptó primero. Se distingue de REJECTED porque no es culpa del repartidor y no debería contar en su historial.

# Endpoints
POST	/api/v1/{id}/accept	El repartidor toma el envío	200
POST	/api/v1/{id}/reject	El repartidor lo rechaza	204
GET	    /api/v1/me/offers	Ofertas vigentes para el repartidor	200

Evento hacia private-courier.{courier_id} — la oferta:
{
  "event": "NEW_DELIVERY_AVAILABLE",
  "event_id": "01JB2N5TY9",
  "emitted_at": "2026-09-04T10:02:00Z",
  "payload": {
    "delivery_id": "01JB2K3F9A",
    "expires_at": "2026-09-04T10:02:45Z",
    "pickup": { "label": "Farmacia San Juan", "lat": 20.5231, "lng": -100.8154 },
    "dropoff": { "label": "Col. Alameda", "lat": 20.5310, "lng": -100.8091 },
    "distance_km": 3.4,
    "payout": 48.00
  }
}

Evento a los que perdieron la tarea 

{
  "event": "DELIVERY_OFFER_CLOSED",
  "event_id": "01JB2N6BQ2",
  "emitted_at": "2026-09-04T10:02:12Z",
  "payload": { "delivery_id": "01JB2K3F9A", "outcome": "LOST" }
}

Respuesta de acepatcion exitosa 
// POST /api/v1/01JB2K3F9A/accept → 200
{
  "data": {
    "delivery_id": "01JB2K3F9A",
    "status": "TOMADO",
    "accepted_at": "2026-09-04T10:02:12Z",
    "customer": { "name": "Marta Ochoa", "phone": "+52 461 123 4567" },
    "pickup": { "label": "Farmacia San Juan", "address": "Av. Tecnológico 210" },
    "dropoff": { "label": "Col. Alameda", "address": "Calle Olmo 45" }
  }
}

El teléfono y la dirección exacta solo aparecen después de aceptar. En la oferta van la etiqueta y las coordenadas aproximadas, para que el repartidor decida sin exponer datos del cliente a quien no va a llevar el envío.

# Reglas del negocio

RN-01: La oferta se emite en paralelo a todos los repartidores en línea y sin envío activo del tenant. El primero que llegue al servidor gana.
RN-02: La aceptación se resuelve por HTTP, dentro de una transacción con lockForUpdate sobre la fila del envío. El socket solo difunde el resultado.
RN-03: La ventana de aceptación es de 45 segundos. Al vencer, las ofertas PENDING pasan a EXPIRED y el envío sigue `PUBLICADO` mientras queden rondas (RN-04).
RN-04: Si un envío expira sin aceptación, se reofrece hasta 3 veces. A la tercera queda en `PENDIENTE` y se notifica al admin_cliente para asignación manual.
RN-05: Un repartidor no recibe dos veces la misma oferta si ya la rechazó o la perdió, salvo que sea el único disponible en la reoferta final.
RN-06: Un repartidor con envío activo no recibe ofertas. Un solo envío a la vez.
RN-07: Rechazar es explícito y no penaliza. Dejar expirar sin responder tres veces seguidas apaga el modo en línea con reason: TIMEOUT (SPEC-019, RN-05).
> Nota (2026-12-08, spec tenant/041 D-40): desde la 1.6, con el mapa de fondo, la App muestra las ofertas de una en una en una ficha flotante. Deslizar la ficha hacia la izquierda manda este rechazo explícito y entra la siguiente oferta. El servidor no cambia: sigue ofreciendo a todos los libres a la vez (RN-01).
RN-08: Aceptar un envío ya asignado devuelve 409 con el motivo, no un error genérico. La App cierra la tarjeta de oferta sin mostrar error rojo: perder una carrera es normal, no es una falla.
RN-09: Si el repartidor cancela en En recogida, el envío regresa a `PUBLICADO` y se reoferta a los demás repartidores elegibles, con `veces_ofertado` en 0. Su oferta queda `RECHAZADA`: no se le vuelve a ofrecer, salvo que sea el único disponible en la reoferta final (RN-05).

# Errores 
DELIVERY_ALREADY_TAKEN	409	Otro repartidor aceptó primero
OFFER_EXPIRED	409	Venció la ventana de 45 segundos
OFFER_NOT_FOUND	404	No se le ofreció ese envío, o es de otro tenant
COURIER_NOT_AVAILABLE	409	Está fuera de línea o ya tiene envío activo

# Criterios de aceptación
- Dos repartidores aceptan el mismo envío con 50 ms de diferencia: uno recibe 200, el otro 409 con DELIVERY_ALREADY_TAKEN, y deliveries.courier_id queda con un solo valor.
- El que pierde recibe DELIVERY_OFFER_CLOSED y la tarjeta desaparece de su pantalla sin mensaje de error.
- Un repartidor fuera de línea no recibe NEW_DELIVERY_AVAILABLE.
- Un repartidor con envío en En recogida o En entrega no recibe ofertas nuevas.
- Aceptar a los 46 segundos devuelve 409 con OFFER_EXPIRED.
- Un envío que expira tres veces queda en `PENDIENTE` y aparece en el Panel para asignación manual.
- Si el repartidor cancela en En recogida, otro repartidor elegible recibe la oferta y quien canceló no.
- El payload de NEW_DELIVERY_AVAILABLE no contiene teléfono ni dirección exacta del cliente.
- Con la app cerrada, la oferta llega como push (SPEC-018, RN-04) y al abrir la app la tarjeta sigue vigente si no ha expirado.
- Desde la 1.6 (spec tenant/041, D-49): el push sale en el canal "Ofertas de viaje" (flota, suena, se ve con la pantalla bloqueada), dice "Nuevo viaje" con el pago y la distancia a la recogida, nunca llega después de los 45 s y hay uno solo a la vez (SPEC-018, RN-04b). Al tocarlo, la app abre Inicio con esa oferta primero en la ficha si sigue vigente; si ya expiró o la ganó otro, abre sin error con la siguiente oferta o sin ficha. Al abrir la app se quitan los avisos de ofertas que queden en la barra. Con la app en pantalla el aviso no se muestra: avisa la ficha.
- Un repartidor del tenant A recibe 404 al aceptar un envío del tenant B.

# Versión 2026-12-18 (b): mensajes de despacho en el viaje activo

Por la spec 047 versión 1.1, sección 14.

- **RN-MD-10.** El viaje activo muestra los mensajes de despacho resaltados y separados de las notas del cliente, con la etiqueta "Despacho". Al llegar uno, suena el push "Mensaje de despacho" y, con la app abierta, sale un aviso en pantalla.
- **RN-MD-11.** Debajo del último mensaje de despacho, el repartidor tiene seis respuestas de un toque: "Enterado 👍", "Voy para allá", "Ya llegué", "No contesta el cliente", "No encuentro la dirección" y "Voy tarde por tráfico". También puede escribir un texto libre de hasta 300 caracteres.
- **RN-MD-12.** Las respuestas se guardan en `pedido_notas` con origen `REPARTIDOR`, solo en su viaje activo, y llegan al Panel en tiempo real. Un repartidor no puede escribir en un envío que no lleva.
- **RN-MD-13.** La app 1.7.1 y anteriores muestran todas las notas bajo "Notas del cliente". Para que un mensaje de despacho no salga mal etiquetado, a esas versiones el servidor les manda su texto con el prefijo "Despacho: ". Con la 1.7.2 (versionCode 13) va sin prefijo, con su etiqueta.

## Criterios de aceptación (versión 2026-12-18 b)

1. Un repartidor con la 1.7.2 ve el mensaje de despacho con su etiqueta y contesta "Enterado 👍" de un toque.
2. Un repartidor con la 1.7.1 ve "Despacho: …" en sus notas.
3. Un texto de más de 300 caracteres, o una respuesta en un envío que no es suyo, se rechaza.

# Versión 2026-12-19: franja "Responder" mientras navega

Con la 1.7.2, al navegar con el mapa de fondo, el panel de abajo queda cerrado y solo muestra su cabeza; la conversación con despacho vive en el cuerpo, así que el repartidor veía el aviso pero no dónde contestar (prueba del dueño del 2026-12-19). Decisión del dueño: una franja en la cabeza del panel con botón **Responder**. Solo cambia la app (1.7.3, versionCode 14); servidor y Panel no cambian.

- **RN-MD-14.** Hay mensaje de despacho sin contestar cuando la última nota de despacho o del repartidor en el viaje activo es de origen `DESPACHADOR`. Mientras lo haya y la conversación no esté a la vista (panel cerrado), la cabeza del panel muestra la franja "💬 Despacho: {texto}" con el último mensaje en hasta dos líneas (cortado con "…"); si hay más de uno seguido sin contestar, "💬 Despacho ({n}): {texto}". Se calcula con las notas del viaje, así que también aparece al abrir la app si el mensaje llegó con la app cerrada.
- **RN-MD-15.** **Responder** abre el panel y lo deja en la conversación con despacho. No abre el teclado: el repartidor elige una respuesta de un toque o toca la caja para escribir.
- **RN-MD-16.** La franja se quita al contestar (respuesta de un toque o texto) o con su ✕; tras la ✕ vuelve si llega otro mensaje de despacho o al reabrir la app si sigue sin contestar. Al aparecer o quitarse, la app vuelve a medir la cabeza del panel para que el mapa (ruta y controles de Google) no quede tapado (D-35).

## Criterios de aceptación (versión 2026-12-19)

1. Navegando con el mapa de fondo y el panel cerrado, llega un mensaje de despacho: aparece la franja en la cabeza; al tocar **Responder** el panel sube a la conversación, el repartidor toca "Voy para allá" y la franja desaparece.
2. Con la franja visible, la ✕ la quita; un segundo mensaje de despacho la vuelve a mostrar con "(2)" si el primero seguía sin contestar.
3. Con el panel abierto y la conversación a la vista no aparece la franja.

# Cambios por la spec 031 versión 1.9 (2026-12-18)

- La oferta (`NEW_DELIVERY_AVAILABLE` y su push) agrega solo `trae_indicaciones` (sí o no). No lleva el texto de las indicaciones ni el teléfono de quien entrega, para respetar que la oferta no trae datos del cliente.
- Al aceptar, el viaje activo de la app (respuesta del pedido del conductor) agrega `referencias_recogida`, `referencias_entrega`, `contacto_recogida_nombre`, `contacto_recogida_telefono` y `notas` (lista con texto y hora). La app los muestra en la tarjeta del viaje activo, con botón para llamar a quien entrega.
- Una nota nueva (spec 031, RN-126) con el viaje asignado manda un push al repartidor ("Nota nueva de tu envío PED-…") y actualiza el viaje activo en tiempo real.
- Requiere versión nueva de la app del repartidor en Google Play; las versiones anteriores ignoran los campos nuevos sin fallar.

## Cambios por la spec 048 (envío de comida por WhatsApp, 2026-12-20)

Implementado el 2026-12-20, sin desplegar. El detalle vive en la spec tenant/048.

- Un envío con `modalidad_pago = REMITENTE_PAGA_ENVIO_PRODUCTOS` se ofrece solo a repartidores con
  `version_app ≥ VERSION_MINIMA_COMIDA` (código de versión de la primera APK que lo soporta), con el
  mismo filtro que ya usa la spec 046 en `OfertaPedidoService`. Las demás formas de pago se ofrecen a
  todos, como hoy.
- La oferta ya lleva `modalidad_pago`, `importe_envio` e `importe_cobro`; con la forma nueva la app
  muestra "Envío $50 · Entregas $200 al recoger". En el viaje: recogida "Entrega $200 al restaurante
  ($250 de comida menos $50 del envío)", entrega "Cobrar $250", regreso "El restaurante te paga $265".
  La regla vive en `panda_expess/src/utils/dineroViaje.js`.
- "Pago estimado" sigue mostrando `importe_envio`.
- Un pedido de comida se reconoce por `descripcion_paquete` ("🍕 Pedido de comida · {negocio}"); la
  hora en que estará lista va al inicio de `referencias_recogida`. No hay campos nuevos en la oferta.
- Requiere versión nueva de la app del repartidor en Google Play.

# Versión 2026-12-23: mensajes de despacho sin viaje

Por la spec 047 versión 1.10. Despacho puede escribirle al repartidor en todo momento desde su globo en el mapa, aunque no lleve envío. Es una conversación general, aparte de la del viaje. Requiere versión nueva de la app en Google Play: 1.8.1 (versionCode 16). Implementada el 2026-12-23.

- **RN-MD-30.** Un mensaje general de despacho llega con el push "Mensaje de despacho" aunque el repartidor no tenga viaje. Con la app abierta sale además un aviso en pantalla, igual que RN-MD-10. El canal de la app es de toda la flotilla, así que el aviso por socket no lleva el texto: la app pide la conversación al servidor. Tocar el push abre la conversación general.
- **RN-MD-31.** Sin viaje activo (o con el panel del viaje abierto), la pantalla muestra arriba, flotando, la franja "💬 Despacho: {texto}" con **Responder**, con las mismas reglas de RN-MD-14 y RN-MD-16 aplicadas a la conversación general: dos líneas cortadas con "…", "(n)" con varios sin contestar, ✕ para quitarla, y vuelve con otro mensaje o al reabrir la app si sigue sin contestar.
- **RN-MD-32.** Con viaje activo, la franja de la cabeza del panel (RN-MD-14) muestra el mensaje sin contestar más reciente, sea del viaje o general. **Responder** abre la conversación a la que pertenece ese mensaje.
- **RN-MD-33.** **Responder** abre la conversación general con los mensajes de hoy y, debajo del último de despacho, seis respuestas de un toque: "Todo bien 👍", "Estoy en descanso", "Problema con la moto", "Sin señal / GPS", "Ya me conecto" y "Llámame". También puede escribir texto libre de hasta 300 caracteres. No abre el teclado (como RN-MD-15).
- **RN-MD-34.** El repartidor solo contesta: la caja y las respuestas aparecen únicamente si hay al menos un mensaje general de despacho de hoy, y el servidor rechaza una respuesta sin él. Se guardan en la libreta del repartidor con origen `REPARTIDOR`, no en `pedido_notas`, y llegan al Panel en tiempo real.
- **RN-MD-35.** Cuando un mensaje general de despacho se muestra en pantalla con la app abierta (en la franja o en la conversación), la app avisa al servidor que fue **visto** y el Panel marca ✓✓ (spec 047, RN-MD-26). Que el push llegue a la barra de avisos no cuenta como visto.
- **RN-MD-36.** Las apps anteriores a la 1.8.1 (versionCode 16) reciben el push, pero no pueden ver la conversación general ni contestarla, y no marcan visto. Los mensajes del viaje (RN-MD-10 a RN-MD-16) no cambian.

## Criterios de aceptación (versión 2026-12-23)

1. Un repartidor conectado sin viaje recibe "¿Todo bien?": suena el push y, al abrir la app, ve la franja; **Responder** abre la conversación y toca "Todo bien 👍"; la franja desaparece y el Panel recibe la respuesta.
2. Al aparecer la franja con la app abierta, el Panel muestra ✓✓ en ese mensaje.
3. Un repartidor en viaje recibe un mensaje general: la franja lo muestra y **Responder** abre la conversación general, no la del viaje.
4. Sin mensaje general de despacho hoy, la app no muestra caja para escribirle a despacho y una petición directa al servidor se rechaza.
5. Un texto de más de 300 caracteres se rechaza.

# Versión 2026-12-26: un solo chat en la app (1.8.2, versionCode 17)

Por la spec 047 versión 1.12 (D-67 a D-72). Entre despacho y el repartidor hay un solo chat en todo momento: la conversación general. El viaje ya no tiene su propio chat con despacho. Requiere versión nueva de la app en Google Play: 1.8.2 (versionCode 17). El servidor se implementó el 2026-12-26 en la misión M5; la app la programa otra sesión contra el contrato de abajo.

- **RN-MD-60.** Botón 💬 **siempre visible** (en la pantalla principal y en la cabeza del panel con viaje) que abre el chat único. Reemplaza RN-MD-34: el repartidor puede escribir primero, sin esperar un mensaje de despacho (spec 047, D-69).
- **RN-MD-61.** Las respuestas de un toque se ven **siempre**, según el viaje, y las manda el servidor en `respuestas_rapidas`. Con viaje: "Enterado 👍", "Voy para allá", "Ya llegué", "No contesta el cliente", "No encuentro la dirección" y "Voy tarde por tráfico". Sin viaje: "Todo bien 👍", "Estoy en descanso", "Problema con la moto", "Sin señal / GPS", "Ya me conecto" y "Llámame".
- **RN-MD-62.** El viaje ya no tiene la sección "Despacho", solo las notas del cliente. Reemplaza RN-MD-10 a RN-MD-12. El servidor manda en `notas` del viaje solo las del cliente, a todas las versiones (spec 047, D-72).
- **RN-MD-63.** La franja "💬 Despacho" sale con un mensaje sin contestar del chat único y **Responder** abre el chat único. Reemplaza el cálculo de RN-MD-14 y RN-MD-32.
- **RN-MD-64.** El push siempre abre el chat único; los mensajes con viaje muestran "ENV-…" (`numero_pedido`: el folio del envío con "ENV-" en lugar de "PED-", solo en el chat; spec 047, RN-MD-50). Visto igual que RN-MD-35.
- **RN-MD-65.** Al pasar el freno (10 por minuto, spec 047 RN-MD-57) la app muestra "Espera un momento antes de escribir otra vez" (el `message` del 429).
- **RN-MD-66.** La 1.8.1 ve el chat único pero no puede iniciarlo; sus respuestas del viaje van al chat único (spec 047, RN-MD-56). Las anteriores a la 1.8.1 solo reciben el push.

## Contrato con el servidor (app 1.8.2)

- `GET /conductor/mensajes` → `{ mensajes: [{ id_mensaje, texto, origen, created_at, numero_pedido }], respuestas_rapidas: [...] }`. `numero_pedido` es texto o `null`.
- `POST /conductor/mensajes { texto }` (máx. 300) → 201 con la misma forma. Ya no exige un mensaje previo de despacho. 429 con `message` al pasar el freno.
- `POST /conductor/mensajes/vistos { hasta_id }` sin cambios.
- El viaje activo (`Conductor\PedidoResource`, campo `notas`) trae solo notas del cliente; `respuestas_rapidas` del viaje se queda por compatibilidad.
- El aviso por socket y el push "Mensaje de despacho" son los de la conversación general (RN-MD-30; sin texto en el socket de la app). Un mensaje de despacho ya no genera push de "nota del envío".

## Criterios de aceptación (versión 2026-12-26)

1. Sin mensaje de despacho, el repartidor toca 💬, elige "Problema con la moto" y el Panel lo recibe con tono.
2. Con viaje, los mensajes del chat muestran "ENV-…" y las respuestas de un toque son las del viaje.
3. El viaje muestra solo las notas del cliente; los mensajes viejos de despacho del envío no aparecen.
4. Con la 1.8.1, "Voy para allá" desde el viaje aparece en el chat único con el folio.
5. El mensaje 11 del mismo minuto muestra "Espera un momento antes de escribir otra vez".
