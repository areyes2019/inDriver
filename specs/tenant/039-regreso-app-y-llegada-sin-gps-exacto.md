# SPEC-039 — Regreso a Moto Panda y llegada sin GPS exacto

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-039 |
| Módulo | App de repartidores (`panda_expess`): apertura de Waze y Google Maps, botones de llegada. Backend: cambio de estado del conductor, versión mínima |
| Versión | 1.0 |
| Estado | Aprobada el 2026-12-01 (17 asunciones y 3 adiciones técnicas). Sin implementar |
| Depende de | SPEC tenant/006 (máquina de estados), tenant/013 (conexión con la app), tenant/021 (live tracking), tenant/028 (microservicio GPS), tenant/036 (APK única en Google Play) |
| Reemplaza | — |

---

## 1. Historia de usuario

Como repartidor quiero volver a Moto Panda en cualquier momento mientras navego con Waze o Google
Maps, y poder marcar que llegué aunque el GPS no me ubique en el punto exacto, para no tener que
cancelar un viaje que sí puedo hacer.

## 2. Objetivo

El 29 de noviembre de 2026 un repartidor de prueba tuvo que cancelar el pedido **PED-000061** por dos
fallas que se suman:

1. **Waze se quedó dentro de Moto Panda.** La app abre Waze o Maps sin indicarle a Android que lo
   abra por separado, y Android lo metió en la ventana de Moto Panda. Al tocar el ícono de la app o
   elegirla en "apps recientes", aparecía la pantalla de carga de Waze (su logo sobre fondo azul) y
   no había forma de volver.
2. **El botón "Ya llegué a la recogida" nunca apareció.** Solo se muestra a 15 m del punto, y la
   recogida estaba dentro de un centro comercial. El GPS funcionó bien (precisión de 1–2 m,
   reportando cada 4 s), pero lo más cerca que se pudo llegar fueron **91 m**:

| Hora (Celaya) | Distancia a la recogida |
|---|---|
| 17:07 | 810 m (acepta y sale con Waze) |
| 17:13 | 115 m |
| 17:14–17:15 | sube a 259 m (rodea el centro comercial) |
| 17:16–17:17 | 91–99 m (espera unos 2 minutos) |
| 17:18 | 124 m (cancela) |

Con esta spec, Waze y Maps se abren siempre como apps aparte, y el repartidor puede marcar la
llegada a la recogida o a la entrega a cualquier distancia, con un aviso de a cuántos metros está.
La llegada queda registrada con su ubicación y distancia, para revisar casos así sin cruzar tablas a
mano.

## 3. Alcance

**Incluye:**

- Abrir Waze y Google Maps en su propia tarea de Android (asunciones 1–4).
- El botón "Ya llegué a la recogida" visible siempre en `TOMADO`, con confirmación que avisa la
  distancia (asunciones 5–9).
- Un botón nuevo, "Ya llegué a la entrega", en `EN_CAMINO`, con la misma confirmación (asunciones 10–12).
- Guardar cada cambio de estado del conductor en `pedido_estados`, con ubicación y distancia (adición 1).
- Una prueba automática de Android que vigila la apertura por separado (adición 2).
- El mecanismo de "versión mínima": la app informa su versión y el servidor puede pedirle que se
  actualice (adición 3). Se entrega **apagado**.
- La versión `versionCode 5` / `1.4`, por la prueba interna de Google Play.
- Corregir los textos de otras specs y del tutorial que quedan desactualizados (asunción 17).

**No incluye:**

- Avisos con botones encima de Waze o Maps, burbuja flotante o ventana mini. Quedan para otra spec.
- Mostrar la distancia de llegada en el Panel (adición 1, opción elegida: solo guardarla).
- Validar la distancia en el servidor: no bloquea ninguna llegada (asunción 15).
- Cambiar la llegada automática a 20 m de la entrega (asunción 10). El radio de la confirmación sí
  cambió después: 30 m en los dos puntos desde la 1.6 (D3, spec tenant/041 D-45).
- Cambiar "Completar entrega", "El comprador no pagó" o "Entregué al vendedor" (asunción 12).
- Bloquear las APKs viejas. Se hará cuando Moto Panda esté abierta en Google Play (adición 3).
- Cambios en el Panel o en la app de clientes.

## 4. Decisiones

| # | Decisión | Por qué |
|---|---|---|
| D1 | `NavAppsPlugin` agrega `Intent.FLAG_ACTIVITY_NEW_TASK` a los intents de Waze y Maps. | Sin esa bandera, Android pone la actividad de Waze en la tarea de Moto Panda. Con ella, Waze vive en su propia tarea, y el ícono de Moto Panda y "apps recientes" regresan siempre a Moto Panda. |
| D2 | La distancia la calcula la app con la última lectura del GPS, y solo si esa lectura tiene **60 segundos o menos**. Si es más vieja, o no hay lectura, o el pedido no trae coordenadas, la confirmación no menciona distancia. | Una lectura vieja puede mentir: el repartidor ya pudo haberse movido. Es mejor no decir nada que decir "estás a 800 m" cuando ya está en la puerta. |
| D3 | Dos radios distintos. **La confirmación:** a **30 m** o menos del punto, en la recogida y en la entrega, no menciona distancia (y desde la 1.6, al deslizar, no pregunta); hasta la 1.5 eran 15 m en la recogida y 20 m en la entrega. **La llegada automática a la entrega:** a menos de **20 m**, sin cambio. Ya no deciden si aparece un botón. | El caso PED-000061 no se arregla agrandando el radio: 91 m no es un error de GPS. Lo que faltaba era una salida manual. Los 30 m (spec tenant/041 D-45, pruebas en campo del 2026-12-08): parado en el punto, la app decía que faltaban 13 a 15 m; el GPS se equivoca de 5 a 20 m en la ciudad, el mapa de Google pega la flecha a la calle y el punto suele estar dentro del predio. 30 m sigue frenando a quien desliza por error a media cuadra |
| D4 | `POST /conductor/pedidos/{id}/estado` acepta, además de `estado`, cuatro campos opcionales: `latitud`, `longitud`, `distancia_metros` y `forma_llegada` (`BOTON` o `GEOCERCA`). | Las APKs viejas siguen mandando solo `estado` y funcionan igual. |
| D5 | Cada cambio de estado que hace el conductor por ese endpoint escribe una fila en `pedido_estados`, con o sin ubicación. | La tabla existe desde agosto y nunca se ha usado. Llenarla en todas las transiciones del conductor, no solo en las llegadas, deja el recorrido completo del viaje sin costo extra. |
| D6 | `pedido_estados` gana una columna, `distancia_metros` (entero sin signo, nulo). `forma_llegada` se guarda en la columna `motivo`, que ya existe. | Es lo mínimo para responder "¿a cuántos metros marcó la llegada?". Si la llegada fue dentro o fuera del radio se deduce comparando con D3. |
| D7 | La versión de la app es el `versionCode` de `android/app/build.gradle`. Vite lo lee al compilar y lo inyecta como constante (`__APP_VERSION_CODE__`). La app lo manda en el encabezado `X-App-Version` de **todas** las peticiones. | Una sola fuente de verdad, sin dependencias nuevas. Si se sube el `versionCode`, la app se entera sola. |
| D8 | El servidor compara `X-App-Version` con `CONDUCTOR_VERSION_MINIMA` (del `.env`, por defecto `0`). Si la versión es menor, responde `426 Upgrade Required`. Una petición sin el encabezado cuenta como versión `0`. | Con el valor por defecto en `0` no se bloquea a nadie: el mecanismo queda listo pero apagado, como se acordó en la adición 3. |
| D9 | Ante un `426`, la app nueva muestra una pantalla completa, "Actualiza Moto Panda", con un botón que abre la ficha de la app en Google Play. | Una APK vieja no sabe mostrar esa pantalla. Por eso hoy se avisa a mano y el bloqueo se deja para después. |

## 5. Actores y permisos

| Actor | Qué cambia para él |
|---|---|
| Repartidor | Vuelve a Moto Panda desde Waze o Maps. Puede marcar la llegada a la recogida y a la entrega a cualquier distancia, con confirmación. |
| Dueño de flotilla / despachador | Nada visible. El Panel ve los mismos estados de siempre (asunción 13). |
| Soporte (nosotros) | Puede consultar en `pedido_estados` dónde y a qué distancia se marcó cada llegada. |

## 6. Modelo de datos

### Base de cada flotilla — `pedido_estados` (existente)

Migración nueva de tenant: agrega `distancia_metros` después de `longitud`.

| Columna | Tipo | Uso en esta spec |
|---|---|---|
| `id_estado` | PK | — |
| `id_pedido` | FK | El pedido |
| `id_usuario` | FK nula | El usuario del conductor |
| `estado_anterior` | string nula | Estado antes del cambio |
| `estado_nuevo` | string | Estado después del cambio |
| `motivo` | string nula | `BOTON` o `GEOCERCA` en las llegadas; nulo en el resto |
| `origen` | enum | Siempre `CONDUCTOR` en esta spec |
| `latitud`, `longitud` | decimal nulas | Posición que mandó la app, si la tenía |
| **`distancia_metros`** | **entero sin signo, nulo (nuevo)** | Distancia al punto de llegada, solo en `ARRIBADO` y `ARRIBADO_A_ENTREGA` |
| `created_at` | timestamp | Hora del servidor |

### `.env` del backend

| Variable | Valor por defecto | Uso |
|---|---|---|
| `CONDUCTOR_VERSION_MINIMA` | `0` | `versionCode` mínimo que el servidor acepta de la app (D8) |

## 7. Endpoints

### Modificados

| Endpoint | Cambio |
|---|---|
| `POST /conductor/pedidos/{pedido}/estado` | Acepta `latitud` (−90 a 90), `longitud` (−180 a 180), `distancia_metros` (entero de 0 a 1 000 000) y `forma_llegada` (`BOTON`, `GEOCERCA`), todos opcionales. `latitud` y `longitud` van juntas o ninguna. Escribe la fila de `pedido_estados` en la misma transacción que el cambio de estado (D5). La respuesta no cambia. |
| Todas las rutas `/conductor/*`, incluido `POST /conductor/login` | Pasan por un middleware nuevo, `VersionMinimaConductor` (D8). Con `CONDUCTOR_VERSION_MINIMA=0` deja pasar todo. |

### Respuesta `426`

```json
{
  "message": "Hay una versión nueva de Moto Panda. Actualízala desde Google Play para seguir.",
  "actualizar": true
}
```

## 8. Reglas de negocio

### Volver a Moto Panda

- **RN-01.** Waze y Google Maps se abren en su propia tarea de Android (D1). En "apps recientes" se
  ven dos tarjetas separadas: Moto Panda y la app de navegación.
- **RN-02.** Al tocar el ícono de Moto Panda o su tarjeta en "apps recientes", se ve Moto Panda con el
  viaje activo tal como estaba. Waze o Maps siguen navegando por detrás.
- **RN-03.** El botón "Navegar" no cambia: reabre la app elegida hacia el punto que toca.

### Llegada a la recogida

- **RN-04.** En `TOMADO`, el botón "Ya llegué a la recogida" está visible siempre. Ya no depende de
  estar a 15 m.
  > **Nota (2026-12-07):** con el mapa integrado de la 1.6 (spec tenant/041, RN-08), el botón aparece
  > después de que el conductor elige "Iniciar navegación" o "Conozco el camino"; sigue sin depender
  > de la distancia. Sin mapa integrado, esta regla queda igual. Lo mismo vale para RN-10.
  >
  > **Nota (2026-12-08, spec tenant/041 D-38 y D-39):** desde la 1.6, la llegada a la recogida es el
  > deslizable **"Llegué a la recogida"** (con mapa integrado) o el botón del mismo nombre (sin él).
  > Aparece en cuanto el conductor contesta cómo ir (la pregunta sale al aceptar el viaje) y sigue sin
  > depender de la distancia. El GPS además anota la llegada en silencio a 50 m como respaldo; si ya la
  > anotó, deslizar no manda nada repetido y solo avanza la pantalla; si no, la app la manda con
  > `forma_llegada: BOTON` (RN-08). Lejos del punto, primero la confirmación de RN-05 con su texto de
  > siempre. Después aparece **"Iniciar viaje a la entrega"**, que pasa a `EN_CAMINO`. Hasta la 1.5,
  > esta regla queda igual.
- **RN-05.** Al tocarlo se abre la confirmación que ya existe, con este texto:

| Situación (D2) | Texto |
|---|---|
| Distancia conocida, mayor a 30 m | *"Estás a {distancia} del punto de recogida. ¿Ya llegaste?"* |
| Distancia conocida, 30 m o menos | *"¿Ya llegaste a la recogida?"* (como hoy) |
| Sin distancia | *"¿Ya llegaste a la recogida?"* |

- **RN-06.** La distancia se muestra en metros enteros hasta 999 m ("91 m") y en kilómetros con un
  decimal desde 1 km ("1.2 km").
- **RN-07.** No hay distancia máxima: se puede confirmar a cualquier distancia. El aviso es el freno
  (asunción 8).
- **RN-08.** Al confirmar, el viaje pasa a `ARRIBADO` y la app manda la posición, la distancia y
  `forma_llegada: BOTON`.

### Llegada a la entrega

- **RN-09.** La llegada automática no cambia: a menos de 20 m de la entrega, el viaje pasa solo a
  `ARRIBADO_A_ENTREGA` y aparece "Completar entrega". La app manda la posición, la distancia y
  `forma_llegada: GEOCERCA`.
- **RN-10.** En `EN_CAMINO` aparece un botón nuevo, **"Ya llegué a la entrega"**, junto a "Navegar".
  Abre una confirmación con las mismas reglas que RN-05 y RN-06, con "punto de entrega" y el mismo radio
  de 30 m (D3). La llegada automática sigue en 20 m (RN-09).
- **RN-11.** Al confirmar, el viaje pasa a `ARRIBADO_A_ENTREGA` y la app manda la posición, la
  distancia y `forma_llegada: BOTON`. Si la geocerca ya lo había avanzado, la confirmación se cierra
  sola, como ya pasa con la de la recogida.
- **RN-12.** "Completar entrega" y "El comprador no pagó" siguen apareciendo solo en
  `ARRIBADO_A_ENTREGA`.

> **Nota (2026-12-08, spec tenant/041 D-38 y D-39):** desde la 1.6, RN-10 a RN-12 cambian. No hay "Ya
> llegué a la entrega" ni "Completar entrega": queda solo el deslizable **"Entrega concluida"** (sin
> mapa integrado, un botón del mismo nombre) durante todo el tramo. La
> geocerca de 20 m (RN-09) sigue anotando la llegada, pero en pantalla no cambia nada. Si no la anotó,
> al terminar la app manda `ARRIBADO_A_ENTREGA` con `forma_llegada: BOTON` y luego `ENTREGADO`; lejos
> del punto, primero la confirmación con las reglas de RN-05 y RN-06 (*"Estás a {distancia} de la
> entrega. ¿Ya entregaste?"*). "El comprador no pagó" está en el panel abierto todo el tramo, solo
> contra entrega; si falta la llegada, la manda antes de `EN_REGRESO`. Hasta la 1.5, estas reglas
> quedan igual.

### Registro

- **RN-13.** Cada cambio de estado del conductor por `POST /conductor/pedidos/{id}/estado` escribe una
  fila en `pedido_estados` (D5). Si la app no mandó posición, `latitud`, `longitud` y
  `distancia_metros` quedan nulas.
- **RN-14.** El servidor no rechaza ninguna llegada por distancia (asunción 15).
- **RN-15.** La auditoría actual (`auditoria`) no cambia.

### Versión mínima

- **RN-16.** La app manda `X-App-Version` en todas las peticiones, incluidas las de segundo plano
  (`CapacitorHttp`).
- **RN-17.** Con `CONDUCTOR_VERSION_MINIMA` mayor que la versión de la app, el servidor responde `426`
  y la app muestra "Actualiza Moto Panda" (D9). La pantalla no se puede cerrar, y su botón abre
  `https://play.google.com/store/apps/details?id=com.pandaconnect.delivery`.
- **RN-18.** La variable se entrega en `0`. Subirla es una decisión aparte, cuando la app esté abierta
  en Google Play (adición 3).

## 9. Cambios en archivos

### panda_expess — existentes

| Archivo | Cambio |
|---|---|
| `android/app/src/main/java/com/pandaconnect/delivery/NavAppsPlugin.java` | `FLAG_ACTIVITY_NEW_TASK` en `intentGoogleMaps` e `intentWaze` (D1). El armado del intent queda en un método que la prueba pueda llamar |
| `android/app/build.gradle` | `versionCode 5`, `versionName "1.4"`. Dependencias de prueba: JUnit y Robolectric (adición 2) |
| `src/composables/useRealTracking.js` | Deja de usar `PICKUP_BUTTON_METERS` para mostrar el botón. Expone la última lectura con su hora (D2). La llegada por geocerca manda posición, distancia y `GEOCERCA` (RN-09) |
| `src/stores/trip.js` | `canMarkPickupArrival` pasa a ser solo `estado === 'TOMADO'`. Nuevo `canMarkDropoffArrival` (`EN_CAMINO`). Guarda la última posición con su hora |
| `src/composables/useTripManagement.js` | `updateStatus` acepta y manda los campos de D4. Nuevo `markDropoffArrival` |
| `src/components/driver/ActiveTripCard.vue` | Botón "Ya llegué a la entrega" (RN-10). Se actualizan los comentarios de "Ya llegué a la recogida" |
| `src/views/Dashboard.vue` | Las confirmaciones de llegada usan el texto de RN-05. Nueva confirmación de llegada a la entrega |
| `src/services/api.js` | Encabezado `X-App-Version` (RN-16). Ante un `426`, activa la pantalla de actualización |
| `src/App.vue` | Muestra la pantalla "Actualiza Moto Panda" por encima de todo |
| `vite.config.js` | Lee el `versionCode` de `build.gradle` y define `__APP_VERSION_CODE__` (D7) |

### panda_expess — nuevos

| Archivo | Qué es |
|---|---|
| `src/utils/llegada.js` | Funciones puras: distancia vigente (D2), formato (RN-06) y texto de la confirmación (RN-05) |
| `src/utils/__tests__/llegada.test.js` | Pruebas de esas funciones |
| `src/components/ActualizarAppScreen.vue` | La pantalla de D9 |
| `android/app/src/test/java/com/pandaconnect/delivery/NavAppsPluginTest.java` | La prueba de la adición 2 |

### Backend — existentes

| Archivo | Cambio |
|---|---|
| `app/Http/Controllers/Tenant/Conductor/PedidoController.php` | `cambiarEstado` valida los campos de D4 y escribe en `pedido_estados` (RN-13) |
| `routes/api.php` | `VersionMinimaConductor` en `POST /conductor/login` y en el grupo `/conductor` |
| `config/app.php` | `conductor_version_minima` desde `CONDUCTOR_VERSION_MINIMA` |
| `.env.example` | `CONDUCTOR_VERSION_MINIMA=0` |

### Backend — nuevos

| Archivo | Qué es |
|---|---|
| `database/migrations/tenant/..._add_distancia_metros_to_pedido_estados_table.php` | Columna de D6 |
| `app/Models/PedidoEstado.php` | Modelo de `pedido_estados`, si no existe |
| `app/Http/Middleware/VersionMinimaConductor.php` | D8 |
| Pruebas Pest | Ver la sección 11 |

## 10. Criterios de aceptación

1. Con un viaje activo, tocar "Navegar" y elegir Waze abre Waze. Tocar el ícono de Moto Panda
   muestra Moto Panda con el viaje, no Waze.
2. En "apps recientes" aparecen Moto Panda y Waze como tarjetas separadas, y cada una abre su app.
3. Lo mismo con Google Maps.
4. Al volver a Moto Panda, Waze o Maps siguen navegando, y "Navegar" los retoma.
5. En `TOMADO`, "Ya llegué a la recogida" está visible a cualquier distancia del punto.
6. A 91 m del punto, la confirmación dice *"Estás a 91 m del punto de recogida. ¿Ya llegaste?"*.
7. A 10 m, dice *"¿Ya llegaste a la recogida?"*.
8. Sin GPS, con una lectura de más de 60 segundos o con un pedido sin coordenadas, dice *"¿Ya llegaste
   a la recogida?"*.
9. A 1 200 m, dice *"Estás a 1.2 km del punto de recogida. ¿Ya llegaste?"*, y se puede confirmar.
10. Al confirmar, el viaje pasa a `ARRIBADO` y aparece "Ir al destino".
11. En `EN_CAMINO` aparece "Ya llegué a la entrega". Al confirmar, el viaje pasa a
    `ARRIBADO_A_ENTREGA` y aparece "Completar entrega" (y "El comprador no pagó" si es contra entrega).
12. A menos de 20 m de la entrega, el viaje sigue avanzando solo, como hoy.
13. Cada cambio de estado del conductor deja una fila en `pedido_estados`. Las llegadas llevan
    latitud, longitud, `distancia_metros` y `motivo` (`BOTON` o `GEOCERCA`).
14. Una APK anterior a esta versión puede avanzar sus viajes igual que hoy, y sus filas en
    `pedido_estados` quedan sin ubicación.
15. Con `CONDUCTOR_VERSION_MINIMA=0` nadie es bloqueado.
16. Con `CONDUCTOR_VERSION_MINIMA=6`, la versión 5 ve "Actualiza Moto Panda" y el botón abre su ficha
    en Google Play.
17. El Panel no muestra ningún cambio.
18. La versión 1.4 (`versionCode 5`) se instala desde la prueba interna de Google Play como
    actualización de la 1.3.

## 11. Pruebas automáticas

**Android (JUnit + Robolectric, adición 2)**

- El intent de Waze y el de Google Maps llevan `FLAG_ACTIVITY_NEW_TASK`.
- Siguen apuntando a su paquete (`com.waze`, `com.google.android.apps.maps`) y a la URI de siempre.

**App (`node --test`)**

- Distancia vigente: devuelve nulo sin lectura, con lectura de más de 60 s o sin coordenadas del
  pedido.
- Formato: `91` → "91 m", `999` → "999 m", `1200` → "1.2 km".
- Texto de la confirmación: dentro del radio, fuera del radio y sin distancia, en recogida y en entrega.

**Backend (Pest)**

- `cambiarEstado` sin campos nuevos funciona igual que hoy y escribe una fila sin ubicación.
- Con los campos nuevos, la fila lleva latitud, longitud, distancia y motivo.
- Rechaza `latitud` sin `longitud`, coordenadas fuera de rango y `forma_llegada` desconocida.
- Una llegada a 5 000 m no se rechaza (RN-14).
- `VersionMinimaConductor`: deja pasar todo con `0`; con `6`, responde `426` a la versión 5 y a una
  petición sin encabezado, y deja pasar a la versión 6.

**Manual, en teléfono real**

- Criterios 1 a 4 con Waze y con Google Maps, en un Android 10 o menor y en un Android 13 o mayor.

## 12. Cambios a otras specs y documentos

| Documento | Cambio |
|---|---|
| `specs/tenant/013-conexion-panda-express.md`, §"`pedidos` recupera coordenadas" (línea 142) y asunción 18 (línea 440) | Las coordenadas ya no sirven para "detectar la llegada automática a la recogida y la entrega" ni para "dibujar la ruta". Sirven para la llegada automática a la entrega, para calcular la distancia de la confirmación y para abrir Waze o Maps. Se agrega una nota que remite a SPEC-039 |
| `specs/pre/DriverAppView.md`, "Los pasos de un viaje" (líneas 49–56) | Se marca como histórico, con una nota que remite a SPEC-039: menciona el simulador (eliminado el 2026-11-28), una llegada automática a la recogida que no existe y el botón "Iniciar viaje al destino" (hoy "Ir al destino") |
| `Panda Tutorial/10 - Aplicación para repartidores/Guión/guion.md` (líneas 98–104) | Se menciona que "Ya llegué" se puede tocar aunque el GPS no ubique al repartidor justo en el punto, y se agrega "Ya llegué a la entrega". Se revisan las fotos 12 y 13 |

## 13. Plan de implementación

1. **Volver a Moto Panda:** D1 y su prueba automática. Se prueba en teléfono antes de seguir.
2. **Backend:** migración, `cambiarEstado` y pruebas Pest.
3. **Llegadas en la app:** `llegada.js` y sus pruebas, botones, confirmaciones y envío de posición.
4. **Versión mínima:** encabezado, middleware, pantalla de actualización y pruebas.
5. **Documentos:** sección 12.
6. **Publicación:** desplegar el backend (sigue funcionando con las APKs viejas), compilar la 1.4,
   subirla a la prueba interna y avisar por WhatsApp a los repartidores con APK instalada a mano
   (adición 3).

## 14. Riesgos

| Riesgo | Mitigación |
|---|---|
| Un repartidor marca la llegada desde lejos para "adelantar" el viaje | Lo frena el aviso de distancia, y queda registrado en `pedido_estados` con los metros |
| La APK vieja sigue con la pantalla azul de Waze | Aviso a mano por WhatsApp. El bloqueo queda listo para cuando la app esté abierta en Google Play |
| Quien instaló la APK a mano no puede actualizar desde Play (Google la firma con otra llave) | Debe desinstalarla una vez y luego bajarla de Play. Pierde la sesión y vuelve a entrar con su código de flotilla |
| La versión 4 de la prueba cerrada trae el problema de Waze | Cuando la prueba cerrada avance, promover la 5 y no la 4 |
| Subir `CONDUCTOR_VERSION_MINIMA` antes de tiempo deja sin servicio a las APKs viejas | Se entrega en `0`, y subirla es una decisión aparte (RN-18) |

## 15. Adiciones técnicas aprobadas

1. **Registro de la llegada en `pedido_estados`** (D4–D6, RN-13): ubicación, distancia y forma de
   llegada, sin cambios en el Panel.
2. **Prueba automática de la apertura por separado** (sección 11): JUnit + Robolectric sobre
   `NavAppsPlugin`.
3. **Versión mínima** (D7–D9, RN-16–RN-18): aviso a mano a los repartidores de hoy, y el mecanismo
   en la APK nueva, apagado hasta que la app esté abierta en Google Play.

## 16. Asunciones aprobadas

1. Waze y Google Maps se abren como apps aparte. El ícono de Moto Panda y "apps recientes" siempre
   regresan a Moto Panda.
2. En "apps recientes" se ven dos tarjetas separadas.
3. Al volver, Moto Panda muestra el viaje activo como estaba, y Waze sigue navegando.
4. El botón "Navegar" sigue igual.
5. "Ya llegué a la recogida" aparece siempre en "En recogida".
6. Lejos del punto, la confirmación avisa la distancia.
7. Cerca del punto, la confirmación queda como hoy.
8. No hay distancia máxima.
9. Sin GPS o sin coordenadas, el botón aparece y la confirmación no menciona distancia.
10. La llegada automática a 20 m de la entrega no cambia.
11. Botón nuevo "Ya llegué a la entrega", con la misma confirmación.
12. "Completar entrega" y "El comprador no pagó" no cambian.
13. El Panel no cambia.
14. Queda registrado si la llegada se marcó dentro o fuera del radio, y a cuántos metros.
15. El servidor no bloquea llegadas por distancia.
16. Llega solo con la APK nueva. Las APKs viejas siguen como hoy.
17. Se actualizan los textos desactualizados de otras specs y del tutorial.
