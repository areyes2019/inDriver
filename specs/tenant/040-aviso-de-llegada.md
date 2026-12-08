# SPEC-040 — Aviso de llegada y regreso a la navegación

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-040 |
| Módulo | App de repartidores (`panda_expess`): avisos locales de llegada, botón "Navegar", lista de apps de navegación |
| Versión | 1.0 |
| Estado | Aprobada el 2026-12-01 (15 asunciones y 3 adiciones técnicas). Sin implementar |
| Depende de | SPEC tenant/039 (regreso a Moto Panda y llegada sin GPS exacto), tenant/021 (live tracking), tenant/036 (APK única en Google Play) |
| Reemplaza | — |

---

## 1. Historia de usuario

Como repartidor que navega con Waze o Google Maps quiero que Moto Panda me avise cuando llego a la
recogida o a la entrega, y que con un toque me regrese a la app, para no tener que estar cambiando de
app a mano ni perder el momento de marcar la llegada.

## 2. Objetivo

Con la 1.4 (SPEC-039) el repartidor ya puede volver a Moto Panda y marcar la llegada a cualquier
distancia. En la prueba del 2026-12-01 (PED-000075 y PED-000076) quedaron tres molestias:

1. **Waze no avisa nada al llegar.** Sigue navegando, no sale de la navegación y no regresa a Moto
   Panda. Google Maps sí sale de la navegación, pero tampoco regresa. Ninguna de las dos apps puede
   regresar a quien la abrió: no hay forma de pedírselo por un enlace.
2. **Tocar "Navegar" otra vez reinicia la ruta.** Moto Panda le vuelve a mandar el destino a Google
   Maps, y Maps pregunta "¿Quieres salir de la navegación?".
3. **Waze y Maps quedan abiertos al terminar la entrega.** No se puede evitar (ver §3, "No incluye").

Esta spec resuelve las dos primeras. Moto Panda ya sabe dónde está el repartidor aunque esté en otra
app (la geocerca y el GPS en segundo plano de SPEC-021), así que es Moto Panda la que avisa: un aviso
que baja encima del mapa y que, al tocarlo, trae Moto Panda al frente.

## 3. Alcance

**Incluye:**

- Un aviso local al entrar a 50 m de la recogida y otro al llegar a la entrega (20 m), solo con Moto
  Panda en segundo plano (asunciones 1–9).
- Repetir una vez el aviso de entrega a los 2 minutos si no se atendió (adición 3).
- Un canal de avisos propio, "Avisos del viaje", de prioridad alta (adición 2).
- "Navegar" trae al frente la app de navegación sin mandar otra ruta dentro del mismo tramo, más el
  enlace "Volver a trazar la ruta" (asunciones 10–12).
- Google Maps primero en la ventana "¿Cómo quieres seguir el viaje?" (asunción 13).
- La versión `versionCode 6` / `1.5`, por la prueba interna de Google Play.

**No incluye:**

- **Cerrar Google Maps o Waze al terminar la entrega.** Android no deja que una app cierre a otra.
  `ActivityManager.killBackgroundProcesses()` solo puede cerrar los procesos de la propia app desde
  Android 14, y Google Play la desaconseja. Tampoco hay una orden para que Maps o Waze terminen la
  navegación desde fuera. Google Maps sale solo de la navegación al llegar; Waze no. En ambos casos la
  app queda quieta en segundo plano y Android la cierra cuando necesita memoria.
- Botones de acción dentro del aviso ("Completar entrega", "Ya llegué"). El aviso solo avisa y abre
  Moto Panda.
- Marcar sola la llegada a la recogida. Sigue siendo con el botón "Ya llegué" (asunción 3). **Desde
  la 1.6 el GPS también la anota sola**, en silencio, como respaldo del deslizable "Llegué a la
  recogida" (spec tenant/041, D-38 y D-39).
- Avisos por el servidor (Firebase). El aviso lo crea el teléfono, sin internet (adición 1).
- Burbujas o ventanas flotantes encima del mapa (descartadas en SPEC-039 por pedir permisos).
- Cambios en el backend o en el Panel (asunción 14).

## 4. Decisiones

| # | Decisión | Por qué |
|---|---|---|
| D1 | Los avisos se crean con `@capacitor/local-notifications` (8.x), la librería oficial de Capacitor (adición 1). | Ya resuelve sonido, vibración, canales, avisos programados y el toque que abre la app. Va en la misma versión mayor que el resto de Capacitor. |
| D2 | Canal `avisos-viaje`, nombre visible "Avisos del viaje", importancia `5` (alta), con sonido y vibración (adición 2). Se crea al arrancar la sesión del conductor; crearlo otra vez no cambia nada. | Solo un canal de prioridad alta baja encima de otra app. Separado de los avisos de viajes nuevos (push) y de la notificación fija del GPS, que es silenciosa. |
| D3 | "Moto Panda en segundo plano" es `document.visibilityState === 'hidden'`, el mismo criterio que ya usa `useDriverSession`. | No agrega dependencias. Con la app en pantalla el repartidor ya ve el botón y el aviso sobra (asunción 1). |
| D4 | Las llegadas se siguen detectando en `useRealTracking`, con todas las lecturas del GPS. La recogida gana un radio de aviso de **50 m** (`RADIO_AVISO_RECOGIDA_METROS` en `utils/llegada.js`). La entrega usa la geocerca de 20 m que ya existe. | El GPS en segundo plano ya entrega lecturas cada pocos segundos con Waze o Maps al frente (lo confirman las posiciones de PED-000061). |
| D5 | El aviso de entrega sale **después** de que el servidor aceptó el paso a `ARRIBADO_A_ENTREGA` por la geocerca. | El aviso dice "Toca para completarla": si el servidor no respondió, todavía no se puede completar. |
| D6 | Cada aviso se anota en el store como `{id_pedido}:{etapa}`. Si ya está anotado no vuelve a salir, aunque el GPS entre y salga del radio (asunción 4). La anotación se borra al cerrar el viaje. | Evita avisos repetidos por el vaivén del GPS cerca del borde. |
| D7 | La repetición de la entrega se **programa** al mismo tiempo que el primer aviso, con `schedule.at` a 2 minutos y `allowWhileIdle`. Se cancela si Moto Panda vuelve al frente, si el viaje avanza o si lo cancelan (adición 3). | No depende de que el JavaScript siga despierto en segundo plano: la repetición la dispara Android. Sin permiso de alarmas exactas puede llegar con un poco de retraso, y eso es aceptable. |
| D8 | Ids fijos de aviso: `40001` recogida, `40002` entrega, `40003` repetición de entrega. | Hay un solo viaje activo a la vez. Con ids fijos, cancelar es directo y un aviso nuevo reemplaza al anterior. |
| D9 | Al volver Moto Panda al frente (`visibilitychange` → `visible`) se cancelan los tres avisos (asunción 7). | Si el repartidor ya está en la app, el aviso no tiene nada que decirle. |
| D10 | Tocar el aviso usa el comportamiento por defecto de la librería: abre la actividad principal. Como es `singleTask` (SPEC-039), trae al frente la Moto Panda que ya estaba abierta, con el viaje activo (asunción 6). | No hace falta navegar a ninguna pantalla: el tablero ya muestra el viaje. |
| D11 | El store recuerda en qué tramo se abrió la navegación (`navEtapa`: `recogida` o `entrega`). Si "Navegar" se toca en el mismo tramo, se llama a un método nativo nuevo, `NavApps.traerAlFrente({ app })`. Ese método lanza `getLaunchIntentForPackage()` de Waze o Maps con `FLAG_ACTIVITY_NEW_TASK`, que reanuda la app donde estaba sin mandarle ruta (asunción 10). | Es el mismo efecto que tocar el ícono de Maps: si va navegando, sigue navegando. |
| D12 | Si cambia el tramo, o si se toca "Volver a trazar la ruta", se usa `NavApps.abrir` con el destino, como hoy (asunciones 11 y 12). | El tramo nuevo necesita su destino. Y si Maps o Waze ya terminaron la navegación o se cerraron, el repartidor necesita una forma de volver a empezarla. |
| D13 | El orden de la lista sale de `NavAppsPlugin.disponibles()`, que ya pone Google Maps antes que Waze. Se deja como regla y se vigila con la prueba de Android (asunción 13). | Hoy ya es así. La spec solo evita que cambie por accidente. |

## 5. Actores y permisos

| Actor | Qué cambia para él |
|---|---|
| Repartidor | Recibe un aviso encima del mapa al acercarse a la recogida y al llegar a la entrega, y vuelve a Moto Panda con un toque. "Navegar" ya no reinicia la ruta. |
| Dueño de flotilla / despachador | Nada. |

**Permisos de Android:** ninguno nuevo. Los avisos usan `POST_NOTIFICATIONS`, que la app ya pide para
los viajes nuevos. Si el repartidor lo negó, no salen avisos y todo funciona como en la 1.4
(asunción 9).

## 6. Reglas de negocio

### Aviso de recogida

- **RN-01.** Con el viaje en `TOMADO`, al entrar a 50 m o menos del punto de recogida, y con Moto Panda
  en segundo plano, sale el aviso:
  - Título: **"Estás llegando a la recogida"**
  - Texto: **"Toca para abrir Moto Panda"**
- **RN-02.** El aviso no marca la llegada. La llegada sigue siendo con "Ya llegué a la recogida"
  (SPEC-039, RN-04).
  > **Nota (2026-12-08, spec tenant/041 D-38 y D-39):** desde la 1.6, a los mismos 50 m el GPS además
  > anota la llegada en silencio (`TOMADO → ARRIBADO`, `forma_llegada: GEOCERCA`), una sola vez por
  > tramo, sin cambiar nada en pantalla ni cerrar la guía. La pantalla cambia solo cuando el conductor
  > desliza **"Llegué a la recogida"**. El aviso sale igual y lleva a ese deslizable.
- **RN-03.** Si el pedido no trae coordenadas de recogida, no hay aviso.

### Aviso de entrega

- **RN-04.** Con el viaje en `EN_CAMINO`, la geocerca de 20 m avanza el viaje a `ARRIBADO_A_ENTREGA`,
  como hoy. Cuando el servidor lo acepta, y con Moto Panda en segundo plano, sale el aviso:
  - Título: **"Llegaste a la entrega"**
  - Texto: **"Toca para completarla en Moto Panda"**
  > **Nota (2026-12-08, spec tenant/041 D-38 y D-39):** desde la 1.6, al tocarlo Moto Panda abre con
  > el deslizable "Entrega concluida" (ya no hay "Completar entrega").
- **RN-05.** Si la llegada se marca con el botón "Ya llegué a la entrega", no hay aviso: el repartidor
  ya está en la app. (Desde la 1.6 ese botón no existe; la llegada por botón la manda "Entrega
  concluida" y tampoco lleva aviso.)
- **RN-06.** Al mismo tiempo se programa la repetición, con el mismo título y texto, para 2 minutos
  después (D7).

### Comunes

- **RN-07.** Un solo aviso por punto en cada viaje (D6). La repetición de la entrega no cuenta como
  aviso nuevo.
- **RN-08.** Los avisos van por el canal "Avisos del viaje" (D2): bajan encima de la app que esté al
  frente, con el sonido y la vibración de notificación del teléfono. Si el teléfono está en silencio o
  en "No molestar", se respeta.
- **RN-09.** Tocar el aviso trae Moto Panda al frente con el viaje activo (D10).
- **RN-10.** Los avisos de llegada se cancelan, incluida la repetición, cuando:
  - Moto Panda vuelve al frente (D9);
  - el viaje cambia de estado;
  - el viaje se cancela o se cierra por incidencia;
  - la sesión se cierra.
- **RN-11.** Funciona igual con Waze, con Google Maps o sin app de navegación (asunción 8).

### Botón "Navegar"

- **RN-12.** La primera vez que se toca "Navegar" en un tramo, se pregunta la app (si aún no se eligió
  en el viaje) y se manda el destino, como hoy. Se anota el tramo (D11).
- **RN-13.** Si se toca otra vez en el mismo tramo, solo se trae al frente la app elegida, sin mandar
  destino (D11).
- **RN-14.** En el tramo nuevo (de la recogida a la entrega, o de la entrega al regreso), "Navegar" y
  "Ir al destino" mandan el destino nuevo (D12).
- **RN-15.** Debajo de "Navegar", con un tramo ya iniciado, aparece el enlace **"Volver a trazar la
  ruta"**. Manda otra vez el destino del tramo actual a la app elegida (D12).
- **RN-16.** Si traer la app al frente falla (por ejemplo, porque se desinstaló), se manda el destino
  como la primera vez.

### Lista de apps

- **RN-17.** En "¿Cómo quieres seguir el viaje?", Google Maps aparece antes que Waze (D13).

## 7. Cambios en archivos

### panda_expess — existentes

| Archivo | Cambio |
|---|---|
| `package.json` | `@capacitor/local-notifications` 8.x |
| `android/app/build.gradle` | `versionCode 6`, `versionName "1.5"` |
| `android/app/src/main/java/com/pandaconnect/delivery/NavAppsPlugin.java` | Método `traerAlFrente` (D11). El armado de su intent queda en un método que la prueba pueda llamar |
| `android/app/src/test/java/com/pandaconnect/delivery/NavAppsPluginTest.java` | Pruebas de `traerAlFrente` y del orden de la lista (sección 9) |
| `src/services/navigation/NavApps.js` | `traerAlFrente(app)`. En navegador no hace nada |
| `src/utils/llegada.js` | `RADIO_AVISO_RECOGIDA_METROS = 50` y una función pura que decide qué aviso toca (sección 9) |
| `src/composables/useRealTracking.js` | Detecta la entrada a los 50 m de la recogida y la anota en el store |
| `src/composables/useDriverSession.js` | Crea el canal al iniciar sesión. Lanza el aviso de entrega cuando la geocerca avanza el viaje (D5). Cancela los avisos al volver al frente y al cerrar sesión |
| `src/composables/useTripNavigation.js` | Lógica de tramo: `traerAlFrente` en el mismo tramo, destino en tramo nuevo, `retrazar()` para el enlace (RN-12 a RN-16) |
| `src/stores/trip.js` | `navEtapa` y los avisos ya mostrados (D6). Se limpian al cerrar el viaje |
| `src/composables/useTripManagement.js` | `resetTripState` limpia `navEtapa` y los avisos |
| `src/components/driver/ActiveTripCard.vue` | Enlace "Volver a trazar la ruta" debajo de "Navegar" (RN-15) |
| `src/views/Dashboard.vue` | Conecta el enlace con `useTripNavigation` |

### panda_expess — nuevos

| Archivo | Qué es |
|---|---|
| `src/services/avisosViaje.js` | Envoltura de la librería: crear el canal, avisar de la recogida, avisar de la entrega con su repetición, y cancelar. En navegador no hace nada |
| `src/utils/__tests__/avisosLlegada.test.js` | Pruebas de la decisión de avisos |

## 8. Criterios de aceptación

1. Navegando con Waze hacia la recogida, al entrar a 50 m del punto, baja encima de Waze el aviso
   "Estás llegando a la recogida".
2. Lo mismo con Google Maps.
3. Al tocar el aviso se abre Moto Panda con el viaje y el botón "Ya llegué a la recogida".
4. Con Moto Panda en pantalla, al entrar a 50 m no sale ningún aviso.
5. Si el GPS sale y vuelve a entrar a los 50 m, no sale un segundo aviso.
6. Navegando hacia la entrega, a 20 m el viaje pasa solo a "Llegó a la entrega" y baja el aviso
   "Llegaste a la entrega".
7. Si no se toca, el aviso vuelve a sonar una vez, aproximadamente a los 2 minutos, y ya no más.
8. Si se abre Moto Panda antes de los 2 minutos, la repetición no suena.
9. Con las notificaciones de Moto Panda desactivadas, no sale ningún aviso y el viaje funciona igual
   que en la 1.4.
10. En los ajustes de notificaciones del teléfono aparece el canal "Avisos del viaje", aparte del de
    viajes nuevos.
11. Con Google Maps navegando hacia la recogida, tocar "Navegar" en Moto Panda regresa a Maps **sin**
    la pregunta "¿Quieres salir de la navegación?", y la navegación sigue.
12. Lo mismo con Waze.
13. Al tocar "Ir al destino", Maps o Waze reciben el destino de la entrega.
14. "Volver a trazar la ruta" vuelve a mandar el destino del tramo actual.
15. En "¿Cómo quieres seguir el viaje?", Google Maps aparece primero.
16. La versión 1.5 (`versionCode 6`) se instala desde la prueba interna como actualización de la 1.4.

## 9. Pruebas automáticas

**Android (JUnit + Robolectric)**

- El intent de `traerAlFrente` para Waze y para Maps es el de arranque del paquete, lleva
  `FLAG_ACTIVITY_NEW_TASK` y no lleva destino.
- `disponibles()` devuelve Google Maps antes que Waze cuando ambas están instaladas.

**App (`node --test`)**

- Decisión del aviso de recogida: sale a 50 m o menos en `TOMADO` y con la app en segundo plano; no
  sale con la app en pantalla, fuera del radio, en otro estado, sin coordenadas o si ya se mostró.
- Decisión de "Navegar": trae al frente en el mismo tramo; manda destino en tramo nuevo, sin app
  elegida o al pedir "Volver a trazar la ruta".

**Manual, en teléfono real**

- Criterios 1 a 14 con Waze y con Google Maps, al menos en un Android 13 o mayor.

## 10. Plan de implementación

1. **"Navegar" sin reiniciar la ruta:** `traerAlFrente`, la lógica de tramo, el enlace y sus pruebas.
2. **Avisos:** la librería, el canal, el aviso de recogida, el de entrega con su repetición, la
   cancelación y sus pruebas.
3. **Versión 1.5:** compilar, probar en teléfono y subir a la prueba interna.

## 11. Riesgos

| Riesgo | Mitigación |
|---|---|
| Android duerme el JavaScript en segundo plano y la geocerca no se evalúa | El GPS en segundo plano (SPEC-021) ya mantiene la app despierta durante el viaje: lo confirman las posiciones cada 4 s de PED-000061 con Waze al frente. La repetición la programa Android (D7) |
| En algunas marcas (Xiaomi, Oppo, Huawei) los avisos de prioridad alta se silencian por ahorro de batería | Documentarlo en el tutorial 10 y pedir a los repartidores que permitan los avisos de Moto Panda. Lo mismo que hoy con "Pausar la actividad si no se utiliza" |
| La repetición llega tarde sin permiso de alarmas exactas | Es aceptable: es un recordatorio, no una alarma |
| `traerAlFrente` abre Maps o Waze sin navegación si ya habían terminado | Está el enlace "Volver a trazar la ruta" (RN-15) |
| La prueba cerrada sigue en la versión 4 | Promover la versión más reciente que esté probada, no la 4 |

## 12. Adiciones técnicas aprobadas

1. **`@capacitor/local-notifications`** (D1): la librería oficial de Capacitor para avisos locales.
2. **Canal "Avisos del viaje"** (D2): propio y de prioridad alta, para que el aviso baje encima del
   mapa.
3. **Repetir el aviso de entrega una vez a los 2 minutos** (D7, RN-06): programado en Android y
   cancelado si el repartidor vuelve a la app.

## 13. Asunciones aprobadas

1. El aviso sale solo con Moto Panda en segundo plano.
2. Entrega: a 20 m el viaje avanza solo y sale "Llegaste a la entrega".
3. Recogida: a 50 m sale "Estás llegando a la recogida". No marca la llegada. *(Desde la 1.6 la marca
   en silencio, como respaldo del deslizable "Llegué a la recogida"; spec tenant/041, D-38 y D-39.)*
4. Un solo aviso por punto en cada viaje.
5. Baja encima del mapa con sonido y vibración, y respeta el modo silencio.
6. Al tocarlo, Moto Panda pasa al frente con el viaje.
7. El aviso se quita al volver a Moto Panda, si el viaje avanza o si lo cancelan.
8. Funciona con Waze, con Google Maps o sin navegación.
9. Sin permisos nuevos. Sin permiso de notificaciones, todo funciona como hoy.
10. En el mismo tramo, "Navegar" solo trae al frente la app de navegación.
11. Al cambiar de tramo, "Navegar" manda la ruta nueva.
12. Enlace "Volver a trazar la ruta" debajo de "Navegar".
13. Google Maps primero en la lista.
14. El Panel no cambia.
15. Llega con la APK 1.5.
