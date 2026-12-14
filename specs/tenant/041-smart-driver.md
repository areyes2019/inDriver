# SPEC-041 — Moto Panda Smart Driver 1.6

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-041 |
| Módulo | App de repartidores (`panda_expess`): navegación integrada con **Google Navigation SDK for Android** (Java + Capacitor), detección de llegada, botones operativos. Backend: concurrencia en el cambio de estado, banderas, autorización y métricas de navegación |
| Versión | 1.2 (2026-12-13: D-54, enlace de WhatsApp con lada 52; ver §21). Antes: 1.1 (2026-12-07: cierre de la Etapa 1) |
| Estado | **Etapas 1 a 3 terminadas (2026-12-07).** Etapa 1: prueba de concepto aprobada (§19). Etapa 2: protección del backend desplegada (`19374d0`). Etapa 3: puente Java y Capacitor en `panda_expess` (`28148f5`, sin publicar). Decisiones D-01 a D-24 tomadas (§17). Siguiente: Etapa 4, que espera la orden "ejecuta" |
| Versión de la app | 1.6 (`versionCode 8`). El 7 lo tomó la 1.5.1 (2026-12-06, en prueba interna). Convive con la 1.5.1 y versiones anteriores |
| Depende de | SPEC tenant/006 (máquina de estados), 013 (conexión con la app), 015 y 030 (prepago y comisión), 021 (live tracking), 028 (microservicio GPS), 036 (APK única en Google Play), 039 (regreso a Moto Panda, llegada sin GPS exacto), 040 (avisos de llegada, "Navegar" sin reiniciar la ruta) |
| Reemplaza | La versión 0.1 de esta misma spec (ventana flotante sobre Google Maps y Waze), **descartada completa** |

---

## 1. Historia de usuario

Como repartidor quiero, al aceptar un envío, elegir entre **navegar dentro de Moto Panda** o **ir por
mi cuenta porque conozco el camino**, y confirmar la llegada, la recogida y la entrega desde la misma
pantalla, sin cambiar de app y sin que me pidan toques mientras manejo.

## 2. Cambio de estrategia

| Versión 0.1 (descartada) | Versión 1.0 (esta) |
|---|---|
| Google Maps o Waze externos con una ventana de Moto Panda encima | Google Navigation SDK **dentro** de Moto Panda |
| `SYSTEM_ALERT_WINDOW`, `TYPE_APPLICATION_OVERLAY`, burbuja | **Fuera de alcance.** Ningún permiso nuevo que se pida al conductor |
| Avisos con botones como respaldo en Android Go | Android Go usa el flujo de "Conozco el camino" y Maps/Waze externos |
| Sesión nativa cifrada y peticiones HTTP desde Kotlin | Los botones siguen en Vue y usan los endpoints de hoy. **Kotlin no hace peticiones de negocio** |
| Sin costos | La navegación integrada se cobra por destino (§10) |

Maps y Waze externos **se conservan** como alternativa (errores, teléfonos no aptos, presupuesto
agotado o preferencia del conductor).

## 3. Resumen del diagnóstico

1. **Es viable con la arquitectura actual.** El proyecto Android ya cumple los requisitos de
   compilación del SDK 8.x (AGP 9.3.3 ≥ 9.0.1, Gradle 9.5 ≥ 9.1, minSdk 24, targetSdk 36) y **no
   usa el Maps SDK**, que es incompatible con el Navigation SDK.
2. **El mejor punto de integración es la misma `MainActivity`**: el mapa de navegación arriba
   (`NavigationFragment`) y el WebView abajo con el panel de Vue que ya tiene los botones y las
   validaciones. Así no se duplica la lógica de negocio en el código nativo y los dos modos (navegación o
   "Conozco el camino") usan **los mismos botones** (§8).
3. **Cinco hallazgos de Google que cambian el diseño:**
   - **El SDK agrega `ACCESS_BACKGROUND_LOCATION` al manifiesto** por fusión de Gradle. Se quita
     con `tools:node="remove"` (D-03, aprobada el 2026-12-07).
   - **El SDK trae su propio servicio en primer plano** con aviso de navegación. Durante la
     navegación habrá dos avisos fijos: "Viaje en curso" (GPS de Moto Panda) y el de Google (R-04).
   - **Requiere 2 GB de RAM, Google Play services y OpenGL ES 2.0.** Moto Panda pide más: 4 GB
     para ofrecer "Iniciar navegación", ajustable desde el servidor (§8.6, D-17).
   - **Se cobra cada destino pedido** (`setDestination(s)`), incluso si la ruta resulta
     `NO_ROUTE_FOUND` o se cancela por otra petición más nueva. Recalcular por tráfico o desvío
     **no** se cobra (§10).
   - **Hay que mostrar los términos de Google** una vez por teléfono y las notas de licencias en un
     menú de la app (§12).
4. **El problema de concurrencia del backend está confirmado** (§4.5): `cambiarEstado` valida el
   pedido **fuera** de la transacción y sin `lockForUpdate`. Dos peticiones casi simultáneas pueden
   dejar un pedido `ENTREGADO` y luego `EN_REGRESO`. Se corrige en la Etapa 2, que también protege a
   la 1.5.
5. **Estado de la 1.5 en Google Play: hay que confirmarlo** (D-01). El commit es `05411ac`, pero
   según el registro de la publicación, la prueba cerrada aprobada lleva la 5 (1.4) y no consta que
   la 6 (1.5) se haya subido.

---

## 4. Auditoría del sistema actual

### 4.1 Versión 1.5 y ramas

| Dato | Valor |
|---|---|
| Commit de la 1.5 | `05411ac004b0b23e3d3feb46e9577f8caa768f39` (2026-12-01 19:41, rama `spec-040` de `panda_expess`) |
| Compilado | `android/app/release/app-release.aab`, 8.3 MB, misma hora que el commit |
| `applicationId` / versión | `com.pandaconnect.delivery`, `versionCode 6`, `versionName "1.5"` |
| Firma | `android/keystore.properties` (fuera de git) + Play App Signing |
| En Google Play | **Confirmado por el dueño el 2026-12-04 (captura de Play Console):** la 5 (1.4, commit `d8deb00`) está en prueba interna y en prueba cerrada (`alpha`), sin cambios pendientes de publicar, con 1 instalación. **La 6 (1.5) nunca se subió** (D-01) |
| Cambios sin commit en `spec-040` | 4 archivos **posteriores a la 1.5**: `NavAppsPlugin.java` (`FLAG_ACTIVITY_RESET_TASK_IF_NEEDED`), su prueba, `avisosViaje.js` (los avisos de SPEC-040 nunca salían por el `.then()` del plugin) y `package.json`. No están en el `.aab` |
| `main` | Atrasada en los dos repositorios (`panda_expess`: un solo commit; `inDriver`: 118 commits detrás de `spec-040`). **La rama nueva sale de `spec-040`, no de `main`** |

### 4.2 App de repartidores (`panda_expess`)

Vue 3 + Pinia + Capacitor 8.3 + Android (minSdk 24, compileSdk y targetSdk 36, AGP 9.3.3,
Gradle 9.5, Java 21). Código nativo en Java; no hay Kotlin. `minifyEnabled false`. **No hay mapa en
la app** (desde la SPEC-026 solo el Panel dibuja rutas).

| Pieza | Archivo | Para Smart Driver |
|---|---|---|
| Sesión del conductor | `src/composables/useDriverSession.js` | **Modificar**: arranca el detector y el puente de navegación |
| Envío activo | `src/stores/trip.js` | **Modificar**: modo de cada tramo, estado de la navegación, detector |
| Cambios de estado | `src/composables/useTripManagement.js` | **Reutilizar**: `updateStatus`, `completeDelivery`, `cambiosEnVuelo`, sondeo de 10 s. Los botones de los dos modos pasan por aquí |
| GPS | `src/composables/useRealTracking.js`, `services/location/*` | **Reutilizar** como única fuente de rastreo; alimenta el detector |
| GPS en segundo plano | `services/location/BackgroundLocation.js` (`@capacitor-community/background-geolocation`, `play-services-location 21.0.1`) | **Modificar** poco: pasar `time` y `simulated` |
| Llegadas | `src/utils/llegada.js` | **Reutilizar** y extender con el detector (§9) |
| Navegación externa | `useTripNavigation.js`, `utils/navegacion.js`, `services/navigation/NavApps.js`, `NavigationAppModal.vue`, `NavAppsPlugin.java` | **Conservar** como alternativa. El modal que pregunta en cada envío se sustituye por botones en la tarjeta |
| Actividad | `MainActivity.java` (`singleTask`, `configChanges` con orientación, tamaño y `uiMode`) | **Modificar**: registra el plugin nuevo y aloja el contenedor del mapa. Con esos `configChanges`, girar el teléfono **no recrea la actividad** |
| Tablero | `views/Dashboard.vue`, `components/driver/ActiveTripCard.vue` | **Modificar**: botones "Iniciar navegación" y "Conozco el camino"; panel compacto |
| HTTP | `services/api.js` (`X-App-Version`, 401, 426) | **Reutilizar** |
| Tiempo real | `services/realtime.js` (Reverb) + sondeo | **Reutilizar**. Una cancelación también detiene la navegación |

### 4.3 Permisos actuales (manifiesto final de la 1.5)

| Permiso | Se pide al conductor |
|---|---|
| `INTERNET` | No |
| `ACCESS_FINE_LOCATION`, `ACCESS_COARSE_LOCATION` | Sí, al iniciar el GPS |
| `FOREGROUND_SERVICE`, `FOREGROUND_SERVICE_LOCATION` (plugin GPS) | No. Declaración de Play aprobada: "Uso compartido de la ubicación iniciado por el usuario" |
| `POST_NOTIFICATIONS` | Sí, en el registro de push |
| `RECEIVE_BOOT_COMPLETED`, `WAKE_LOCK`, `SCHEDULE_EXACT_ALARM` (avisos locales) | No |

No se pide `ACCESS_BACKGROUND_LOCATION`.

### 4.4 Backend (Laravel 12, stancl, una base por flotilla)

| Endpoint | Uso |
|---|---|
| `POST /t/{flotilla}/conductor/pedidos/{id}/aceptar` | Sin cambios de contrato. Bloqueo del conductor (§11.1, RN-31) |
| `POST /t/{flotilla}/conductor/pedidos/{id}/estado` | El único que usan los botones. Bloqueo de fila e idempotencia (RN-30) |
| `GET /t/{flotilla}/conductor/pedidos/activo` | Recuperación tras cerrar la app |
| `GET /t/{flotilla}/conductor/me` y login | Agregan `navegacion_integrada` (§11.3) |
| **Nuevo** `POST /t/{flotilla}/conductor/navegacion/solicitudes` | Autoriza y registra cada destino pedido al SDK (§11.4) |
| **Nuevo** `PATCH /t/{flotilla}/conductor/navegacion/solicitudes/{id}` | Resultado de la ruta (`OK`, `NO_ROUTE_FOUND`, error) |

Máquina de estados (`PedidoEstadoService::TRANSICIONES_CONDUCTOR`):

```
TOMADO → ARRIBADO → EN_CAMINO → ARRIBADO_A_ENTREGA → ENTREGADO
                                                   ↘ EN_REGRESO → DEVUELTO   (contra entrega no pagado)
```

### 4.5 Hallazgo confirmado: cambio de estado sin bloqueo

`Tenant\Conductor\PedidoController::cambiarEstado` (líneas 135–177):

1. Lee el pedido por *route model binding*, **fuera** de la transacción.
2. Valida la transición contra ese modelo en memoria.
3. Abre la transacción y llama a `transicionar()` **sin `lockForUpdate`**.

Dos peticiones que lleguen casi juntas leen el mismo estado y las dos pasan. Consecuencias reales:

| Efecto | ¿Se duplica? | Por qué |
|---|---|---|
| Fila en `pedido_estados` y auditoría | **Sí** | `create` sin restricción |
| Eventos de Reverb (`pedido.estado-cambiado`, `pedido.entregado`) y aviso al microservicio Go | **Sí** | Se difieren por cada `transicionar()` |
| Transición incorrecta | **Sí** | "Cobré y entregué" + "El comprador no pagó" a la vez: el pedido queda `ENTREGADO` y luego `EN_REGRESO`, con la liquidación ya hecha |
| `fecha_entrega`, resumen de ruta | Se reescriben | `calcularResumenRuta` corre dos veces |
| Descuento de prepago del mismo pedido | No | `prepago_descontado` es un booleano del pedido |
| Consumo de la flotilla y comisión | No | `firstOrCreate` sobre `UNIQUE(id_pedido)` |

Dos hallazgos más del mismo tipo:

- **`aceptar`** revisa `tienePedidoActivo()` **antes** de la transacción y bloquea el pedido, no
  al conductor: dos aceptaciones simultáneas de pedidos **distintos** pueden dejarle dos envíos
  activos.
- **`liquidarConductor`** (Prepago) calcula `vendidos − consumidos` sin bloquear al conductor. Si el
  caso anterior ocurre, dos entregas simultáneas pueden usar el mismo último viaje prepagado.

Hoy lo frena solo `cambiosEnVuelo` en JavaScript, que no cubre reintentos tras perder la respuesta
ni dos teléfonos con la misma sesión.

---

## 5. Google Navigation SDK: hechos verificados

Consulta del 2026-12-04 en la documentación oficial (§20). Lo que no se pudo confirmar está marcado
y se comprueba en la Etapa 1.

### 5.1 Versión y compilación

| Requisito | Documentación | Proyecto | Estado |
|---|---|---|---|
| Versión | 8.1.0 (4 nov 2026); 7.9.1 (25 nov 2026) en la línea 7 | 8.1.0 | ✓ D-02 |
| Coordenada | `com.google.android.libraries.navigation:navigation:<versión>` | — | Nueva |
| minSdk | Android 7 (API 24) desde 7.0.0 | 24 | ✓ |
| targetSdk | API 36 o mayor | 36 | ✓ |
| AGP / Gradle (8.x) | AGP 9.0.1 / Gradle 9.1.0 | 9.3.3 / 9.5.0 | ✓ |
| compileSdk | La 8.0.0 subió el SDK a API 37 | 36 | ✓ La 8.1.0 compila con 36 (P-01) |
| Desugaring | `coreLibraryDesugaring 'com.android.tools:desugar_jdk_libs_nio:2.1.5'` | Agregado | ✓ |
| Kotlin | Mínimo 2.3.0 desde la 7.7.0. AGP 9 trae Kotlin integrado | El puente va en **Java**; `kotlin-stdlib` del SDK se resuelve a 2.3.0 | ✓ No aplica (P-02) |
| Maps SDK | "No se pueden usar el Navigation SDK y el Maps SDK en la misma app"; excluir `play-services-maps` de las dependencias transitivas | No se usa | ✓. **Regla permanente: nunca agregar `@capacitor/google-maps` ni `play-services-maps`** |
| `play-services-location` | Sin mención de conflicto | 21.0.1 (plugin GPS) | ✓ Sigue en 21.0.1, sin `play-services-maps` (P-03) |
| R8 | Problema conocido 586824094 con reglas *keep* en 7.9.0, 8.0.0 y 8.1.0 | `minifyEnabled false` | No aplica hoy |
| Tamaño | La 8.0.0 redujo hasta 4.8 MB; **tamaño total no publicado** | AAB 8.3 → 39.4 MB | ✓ Medido (P-04, §19) |
| Clave | `com.google.android.geo.API_KEY` en el manifiesto, o `NavigationApi.setApiKey()` (7.6+) | — | §12 |

### 5.2 Dispositivo

- Google Play services instalado y activo, **2 GB de RAM o más**, OpenGL ES 2.0.
- No hay declaración sobre Android Go ni gama baja. La medición en un teléfono de 2 GB (P-05) pasa a
  la beta (D-18): Moto Panda exige 4 GB (D-17).

### 5.3 Permisos, ubicación y servicio en primer plano

- Permiso en tiempo de ejecución: `ACCESS_FINE_LOCATION` (ya se pide).
- **El manifiesto del SDK incluye `ACCESS_BACKGROUND_LOCATION`.** La guía recomienda pedir "Permitir
  todo el tiempo". Sin ese permiso, desde Android 14 el SDK captura el `SecurityException` (desde la
  5.4.0) y sigue navegando, con ubicación menos frecuente o precisa en segundo plano.
- Al llamar `startGuidance()`, **el SDK muestra su propio aviso de navegación en un servicio en
  primer plano**. Medido en la Etapa 1 (P-06): servicio `navcore…NavigationService`, tipo
  `location`, no exportado. El SDK agrega al manifiesto `ACCESS_BACKGROUND_LOCATION` (se quita,
  D-03), `ACCESS_WIFI_STATE`, `BLUETOOTH`, `BLUETOOTH_ADMIN`, `VIBRATE`, `WRITE_EXTERNAL_STORAGE`,
  `READ_GSERVICES` y `uses-feature location.gps`. Cuáles más se quitan se decide al armar la 1.6.
- `ForegroundServiceManager` permite compartir un aviso fijo entre servicios que lo usen.
  `NavigationApi.initForegroundServiceManagerMessageAndIntent()` cambia el texto y el intent del
  aviso. El servicio del plugin GPS actual no lo usa, así que **no se pueden unir** sin reescribirlo.
- `Navigator.setTaskRemovedBehavior()`: por defecto (`CONTINUE_SERVICE`) la guía y su aviso **siguen
  vivos al quitar la app de recientes**; `QUIT_SERVICE` los apaga (D-04).
- El SDK usa su propia ubicación (ajustada a la calle; `RoadSnappedLocationProvider`). No se puede
  apagar mientras guía.

### 5.4 Componentes y ciclo de vida

- Google recomienda **`NavigationFragment`**, que reenvía solo el ciclo de vida a su
  `NavigationView`. `SupportNavigationFragment` está **obsoleto desde la 8.0.0**.
- `Navigator` es único por proceso: `NavigationApi.getNavigator(activity, listener)` devuelve la
  misma instancia. `getNavigator(application, …)` falla con `TERMS_NOT_ACCEPTED` si faltan los
  términos.
- `setDestinations` **reemplaza** los destinos anteriores. `stopGuidance()` **no** borra destinos.
  Al terminar: `clearDestinations()` y `cleanup()`.
- Navegar **sin mapa** es posible (destino + `startGuidance()` sin vista): siguen los eventos, la
  hora estimada y la ubicación. Sirve de plan B si el mapa pesa demasiado en teléfonos económicos.
- Sin conexión, el SDK conserva entre 15 y 20 minutos de datos de la ruta precargados.
- Qué pasa con la navegación si Android mata el proceso: **no documentado**. Se asume que se pierde
  (§8.7).

### 5.5 Eventos

| Evento | Uso en Moto Panda |
|---|---|
| `ArrivalListener.onArrival(ArrivalEvent)` | Señal **auxiliar** de llegada (§9). El criterio de Google (distancia) no está publicado |
| `RouteChangedListener` | Métrica de recálculos (no se cobran) |
| `RemainingTimeOrDistanceChangedListener` | Distancia restante para el panel |
| Estado de la ruta (`RouteStatus`) | Resultado de cada solicitud, para métricas y cobro estimado |
| `Simulator.simulateLocationsAlongExistingRoute()` | Pruebas sin pedir rutas nuevas (no se cobra) |

### 5.6 Interfaz y políticas de uso

- Uso comercial permitido. No se permite rutear vehículos pesados sin consentimiento.
- **Términos**: el usuario debe aceptar los términos del Navigation SDK **una vez** antes de navegar.
  `NavigationApi.showTermsAndConditionsDialog(activity, "Moto Panda", …)`,
  `areTermsAccepted(application)` y `resetTermsAccepted()` (solo pruebas). La app debe recordar que
  el conductor use su propio criterio y que es responsable de costos como casetas.
- **Atribución**: no ocultar, tapar ni alterar el logotipo y la atribución de Google (16–19 dp, con
  10 dp de margen arriba y a los lados y 5 dp abajo). Las licencias van en **Perfil → Licencias**
  (D-46): el `NOTICE.txt` (corto) y el `LICENSE` (≈ 2.9 MB, licencias de terceros) que trae el
  `.aar` del SDK, copiados dentro de la app al compilar.
- **Mapa limpio, al estilo de las apps de viajes (D-32).** El encabezado de Google se apaga con su
  interruptor oficial, `setHeaderEnabled(false)`: no se ve la franja verde de la vuelta (flecha,
  "en dirección a…"), ni el cuadro de "Luego", ni los avisos que Google pone en ella
  ("Recalculando ruta", sin señal de GPS). No se tapa ni se busca con `findViewById`: Google
  simplemente no lo dibuja. Todo lo demás de Google sigue: la ruta, el cálculo de vueltas, la
  llegada, el recálculo al desviarse, la voz (apagada por defecto, D-13), el cuadro de tiempo y
  distancia de abajo, los botones de brújula, recentrar y reportar, y el logotipo. Con la voz
  apagada, el conductor se guía solo con la línea azul de la ruta; no se le muestra ningún aviso
  para encenderla (D-32).
- **No tapar** la posición del conductor, los carriles, la brújula ni los botones de Google. Sin
  animaciones que distraigan. Lo único de Moto Panda que vive encima del mapa es el **círculo del
  conductor** (D-29): sus iniciales en un círculo de ≈ 44 dp, morado con borde amarillo y sombra,
  arriba a la derecha, a 16 dp del borde superior del mapa y 12 dp del derecho, por debajo de la
  barra de hora y batería del teléfono. No responde al toque. Cualquier otra cosa sobre el mapa
  exige una acción del conductor.
- **Desde la Etapa 5, mapa de fondo (D-35).** Mientras el conductor está en línea, el mapa ocupa
  toda la pantalla detrás de la app y los menús de Moto Panda van encima. El mapa va todavía más
  limpio: además del encabezado, se apagan el cuadro de tiempo y kilómetros (`setEtaCardEnabled`;
  los minutos y kilómetros que faltan los muestra el renglón del destino del panel, D-44),
  los globitos de tráfico como "1 min más lento" (`setTrafficPromptsEnabled`) y los globitos sobre
  la ruta como "Segunda…" (`setCalloutInfoDisplayModeOverride`). Se quedan la posición, la línea
  azul cuando hay ruta, la brújula, recentrar, reportar y el logotipo. Para no tapar nada de Google,
  la app le dice al mapa cuánto ocupan sus menús (`GoogleMap.setPadding`): la flecha del conductor,
  el logotipo y los botones de Google se recorren a la parte visible. El círculo nativo de D-29 se
  quita; las iniciales van en la tira del menú de arriba.
- Personalización permitida: `setHeaderEnabled` (apagado en Moto Panda, D-32), `setCustomControl`
  (`SECONDARY_HEADER`, `BOTTOM_START_BELOW`, `BOTTOM_END_BELOW`, `FOOTER` en vista previa),
  `setStylingOptions`, `setForceNightMode`, `setEtaCardEnabled`, `setSpeedLimitIconEnabled`,
  `setTrafficPromptsEnabled`, `setCalloutInfoDisplayModeOverride` y `GoogleMap.setPadding`
  (verificados en el SDK 8.1.0). No cambiar el tamaño de los componentes de Google
  ni buscarlos con `findViewById`.
- Voz: `setAudioGuidanceSettings` con tres modos: voz completa (`VOICE_ALERTS_AND_GUIDANCE`), solo
  alertas o silencio. Es la voz de Google, no un asistente propio; no se le puede quitar solo el nombre
  de la calle. Moto Panda la deja apagada por defecto (D-13).
- No se pueden guardar nombres de calles ni límites de velocidad fuera de la sesión de navegación.

### 5.7 Cobertura en México

Tabla oficial de cobertura (fila MX): manejo y ajuste a calles **sí**, **vehículos de dos ruedas
sí**, tráfico sí, interrupciones en tiempo real sí, límites de velocidad no, semáforos y altos no.
Confirmado en la Etapa 1 (P-07): el modo es `TravelMode.TWO_WHEELER` y en Celaya dio rutas
correctas, sin sentidos contrarios ni calles inexistentes.

---

## 6. Alcance

**Incluye:**

- Navegación integrada opcional e independiente por tramo (recogida y entrega).
- "Conozco el camino" con el GPS y la pantalla de hoy.
- Maps y Waze externos como alternativa.
- Detector de llegada (distancia, velocidad, precisión, antigüedad, permanencia) más la señal de
  llegada del SDK.
- Botones operativos en el panel de Vue, iguales en los dos modos.
- Backend: bloqueo de fila, idempotencia, banderas (global, flotilla, conductor), autorización y
  métricas de cada destino pedido.
- Control de costos: límites, cuota diaria en Google Cloud, alertas de presupuesto.
- Versión 1.6 en la rama `feature/smart-driver`.

**No incluye (exclusión definitiva, confirmada por el dueño el 2026-12-04):**

- `SYSTEM_ALERT_WINDOW`, `TYPE_APPLICATION_OVERLAY`, ventanas o burbujas flotantes, servicios de
  accesibilidad, asistente de voz propio, `TextToSpeech`, sonidos propios.
- Un navegador GPS propio ni rutas propias.
- Un mapa en "Conozco el camino" (D-05).
- Un segundo servicio de rastreo hacia Go/Laravel.
- Lógica de negocio en el código nativo (Java).
- Cambios en la app de clientes. En el Panel, solo la pantalla mínima de banderas y métricas del
  super administrador (D-12).
- Deploy o publicación automáticos.

---

## 7. Flujo operativo

### 7.1 Envío normal

Flujo de la 1.6 (D-38, D-39), tipo DiDi: el objetivo es el seguimiento del viaje y de sus rutas,
no el control de entregas ni de cobros. Al aceptar, el conductor contesta cómo ir; después marca
tres momentos con el dedo: "Llegué a la recogida", "Iniciar viaje a la entrega" y "Entrega
concluida". La llegada a la entrega la anota el GPS en silencio; la de la recogida también, como
respaldo del deslizable.

| Paso | Pantalla | Estado | Navegación |
|---|---|---|---|
| 1. Acepta | Panel del viaje con la tarjeta mínima (D-33) y, en cuanto el servidor confirma, la pregunta de cómo ir (D-39). Sin mapa integrado no hay pregunta: "Navegar" (Maps o Waze) como en la 1.5 | `PUBLICADO → TOMADO` | 1 solicitud si elige navegar; ninguna si va por su cuenta |
| 2. Va a la recogida | Panel: el deslizable **"Llegué a la recogida"**, desde que contesta, a cualquier distancia (sin mapa integrado, un botón normal) | — | Sigue |
| 3. Entra a 50 m de la recogida | **No cambia nada en pantalla**: el GPS anota la llegada en silencio (respaldo). Si está en otra app, sale el aviso de la spec 040 | `TOMADO → ARRIBADO` (`GEOCERCA`) | Sigue: la llegada por GPS no cierra la guía |
| 4. Desliza **"Llegué a la recogida"** (lejos, primero la confirmación con la distancia de la spec 039) | Panel: el deslizable **"Iniciar viaje a la entrega"** | `TOMADO → ARRIBADO` (`BOTON`; si el GPS ya la anotó, no manda nada y solo avanza la pantalla) | Se detiene la guía y se borran los destinos; el mapa queda de fondo siguiéndolo |
| 5. Recibe el paquete (unos 2–3 minutos) y desliza **"Iniciar viaje a la entrega"** | Panel, y la pregunta del tramo nuevo | `ARRIBADO → EN_CAMINO` | Decisión nueva e independiente (RN-00) |
| 6. Entra a 20 m de la entrega | **No cambia nada en pantalla**: el GPS anota la llegada. Si está en otra app, sale el aviso de la spec 040 | `EN_CAMINO → ARRIBADO_A_ENTREGA` (`GEOCERCA`) | Sigue |
| 7. Entrega, cobra lo que toque y desliza **"Entrega concluida"** (lejos de la entrega, primero la confirmación con la distancia) | Panel | `EN_CAMINO → ARRIBADO_A_ENTREGA` (`BOTON`, solo si el GPS no la anotó) `→ ENTREGADO` | Se detiene y se limpia |

Toques operativos: aceptar, la pregunta, "Llegué a la recogida", "Iniciar viaje a la entrega", la
pregunta, "Entrega concluida". Los términos de Google se aceptan **una sola vez por teléfono**, la
primera vez que elige navegar.

### 7.2 Contra entrega

- Se termina igual, con **"Entrega concluida"**; lo que hay que cobrar se lee en la tarjeta (D-33).
- **"El comprador no pagó"** vive en el panel abierto, como "Cancelar viaje", durante **todo** el
  tramo de la entrega y solo en envíos contra entrega, con la confirmación de hoy (D-38). Si el GPS
  todavía no había anotado la llegada a la entrega, la app la manda antes (`BOTON`) y luego
  `EN_REGRESO`.
- El regreso no se simplifica: deslizar "Regresar con el vendedor", la pregunta y "Entregué al
  vendedor" (tercer tramo, `REGRESO`).

Mientras un cambio de estado está en vuelo, los dos quedan desactivados.

### 7.3 Navegación opcional

- **RN-00 (obligatoria, confirmada por el dueño el 2026-12-04).** El conductor acepta o rechaza la
  navegación integrada **por separado en cada tramo** (recogida, entrega y regreso). Ninguna elección
  se arrastra al tramo siguiente ni se guarda como preferencia que la salte.
- **RN-01.** No se pide ninguna ruta antes de que el conductor elija navegar en ese tramo ("Iniciar
  navegación" en la Etapa 4; "Continuar con la navegación" desde la Etapa 5). Mostrar el mapa de
  fondo sin destino no es pedir una ruta (D-35).
- **RN-02.** Se puede iniciar en cualquier momento del tramo, aunque antes eligiera "Conozco el
  camino".
- **RN-03.** "Detener navegación" quita el mapa y la guía, y **no** toca el envío. El destino se
  conserva en el `Navigator` mientras siga el mismo tramo y el mismo proceso: reanudar es
  `startGuidance()`, que no se cobra (verificar en P-08).
- **RN-04.** Botones, estados y validaciones son los mismos con navegación o sin ella.
- **RN-05.** En la Etapa 4, sin modales para elegir: la elección vive en botones de la tarjeta.
  Desde la Etapa 5, la elección es la pregunta que aparece al aceptar el viaje (tramo de la
  recogida, D-39) y después de deslizar para empezar los tramos siguientes ("Iniciar viaje a la
  entrega", "Regresar con el vendedor"; D-36); no se puede cerrar sin contestar, y si la app se cierra antes de contestar, al
  volver aparece otra vez.
- **RN-06.** Una cancelación, reasignación o cambio de destino desde el Panel detiene la guía y
  borra los destinos.
- **RN-08 (D-31, D-38, D-39).** Con mapa integrado, primero se elige cómo ir y después aparece el
  deslizable que sigue, en la parte visible del panel:
  - **Recogida:** **"Llegué a la recogida"** desde que contesta, a cualquier distancia. Al
    completarlo, el envío pasa a `ARRIBADO` (`BOTON`), se detiene la guía, se borran los destinos y
    el mapa queda de fondo siguiéndolo. Si el GPS ya había anotado la llegada a 50 m, no se manda
    nada repetido: solo avanza la pantalla. En su lugar aparece **"Iniciar viaje a la entrega"**, que
    pasa a `EN_CAMINO` y abre la pregunta del tramo nuevo (RN-00).
  - **Entrega:** **"Entrega concluida"** durante todo el tramo. No hay "Ya llegué a la entrega" ni
    "Completar entrega": la llegada la anota el GPS en silencio a 20 m sin cambiar nada en pantalla;
    si no la anotó, al deslizar la app manda la llegada (`BOTON`) y luego `ENTREGADO`; si el segundo
    falla, al reintentar solo manda el que faltó (el servidor ya responde los reintentos sin repetir
    efectos).
  - **Regreso:** "Entregué al vendedor", sin cambios.

  La elección se guarda en el teléfono por tramo y se olvida al terminarlo; un mapa vivo de ese
  tramo cuenta como elegido. La llegada por GPS a la recogida (50 m) sigue como respaldo y para el
  aviso de la spec 040, pero **no mueve nada en pantalla**. Lejos del punto, "Llegué a la recogida" y
  "Entrega concluida" abren primero la confirmación con la distancia de la spec 039. Sin mapa
  integrado, la misma secuencia y los mismos nombres con botones normales. El servidor no cambia:
  las APKs viejas siguen con sus botones.
- **RN-07 (reescrita, D-30).** "Abrir en Google Maps / Waze" es solo el **respaldo** cuando el mapa
  integrado no pudo abrirse en ese tramo: rechazo del servidor (tope, apagado, sin destino), sin
  conexión con Moto Panda, ruta no encontrada, términos o permiso negados, o error del SDK. Aparece
  en la tarjeta junto al aviso del motivo y se queda mientras dure el tramo, aunque el aviso se vaya;
  se oculta si después el mapa sí abre, y no pasa al tramo siguiente (RN-00). Al tocarlo funciona
  como en la 1.5 (elegir Maps o Waze). Con el mapa abierto no hay Maps/Waze a la mano: para salir,
  "Detener navegación".

### 7.4 Desde la Etapa 5: mapa de fondo, deslizar y preguntar (D-35, D-36)

Con mapa integrado disponible (RN-40, RN-19) y el conductor en línea, en la pestaña Inicio:

| Momento | Pantalla |
|---|---|
| En línea, sin viaje | Mapa de fondo siguiendo al conductor. Arriba, el menú deslizable hacia abajo: semi oculto, una tira con sus iniciales, "En línea" (siempre a la mano para desconectarse) y la rayita; abierto, el logo, su nombre, el monedero y "Viajes disponibles". Abajo ya no hay menú con la lista (D-40): las ofertas llegan **de una en una** en una ficha flotante, justo encima de la barra inferior (unos 8 dp), con las 4 esquinas redondeadas. **Tocar** cualquier parte de la ficha = acepto. **Deslizarla hacia la izquierda** = no me interesa y entra la siguiente de la cola. Sin ofertas no hay ficha: el mapa queda libre. La barra inferior de la app se ve |
| Acepta un viaje (toca la ficha) | La ficha se va y abajo aparece el panel del viaje (D-34) con la tarjeta mínima (D-33), semi oculto; abierto muestra además el dinero, el contacto y, abajo de todo, "Cancelar viaje" (disponible desde el principio). La barra inferior se oculta. En cuanto el servidor confirma que el viaje es suyo, aparece directo, sin deslizar nada, la pregunta: **"¿Continuar con la navegación o seguir por tu cuenta?"** (D-39). Si la aceptación falla, no sale |
| "Continuar con la navegación" | La pregunta desaparece de inmediato (no espera la ruta) y el panel y el menú de arriba bajan a semi ocultos. Se autoriza y se pide la ruta (§11.4); mientras tanto, la parte visible del panel dice "Abriendo el mapa…". Google guía con el mapa de fondo, sin franja arriba: en la parte visible del panel, el renglón del destino con los minutos y kilómetros que faltan (D-44) y la acción que termina el tramo (RN-08); en el panel abierto, "Detener navegación" y "Voz" (D-34). Si la ruta no pudo pedirse, sale el aviso con el motivo y el panel se abre solo para mostrar "Abrir en Google Maps / Waze" (RN-07) |
| "Seguir por mi cuenta" | La pregunta desaparece y el panel y el menú de arriba bajan a semi ocultos. Sin ruta. El mapa sigue de fondo con un pin en el destino del tramo (sin costo). En la parte visible del panel, el renglón del destino sin minutos (no hay ruta, D-44) y la acción que termina el tramo; en el panel abierto, "Vas a: …" y el enlace "Iniciar navegación" (RN-02) |
| Va a la recogida | Ya contestó: en la parte visible del panel, el deslizable **"Llegué a la recogida"**, a cualquier distancia. A 50 m el GPS anota la llegada en silencio como respaldo; en pantalla no cambia nada |
| Desliza "Llegué a la recogida" | `ARRIBADO` (`BOTON`; si el GPS ya la anotó, no se manda nada). A más de 30 m (D-45), primero la confirmación con la distancia. Se detiene la guía y se borran los destinos; el mapa sigue de fondo siguiéndolo. En la parte visible del panel queda el deslizable **"Iniciar viaje a la entrega"** mientras le dan el paquete |
| Desliza "Iniciar viaje a la entrega" | `EN_CAMINO`. El panel y el menú de arriba bajan de inmediato y aparece la misma pregunta (RN-00) |
| Va a la entrega | En la parte visible del panel, el deslizable **"Entrega concluida"**; en el panel abierto, "El comprador no pagó" si es contra entrega (§7.2). A 20 m el GPS anota la llegada en silencio |
| Desliza "Entrega concluida" | `ENTREGADO` (antes la llegada si faltaba; a más de 30 m, la confirmación con la distancia) |
| Regreso (`EN_REGRESO`) | El deslizable **"Regresar con el vendedor"**: al completarse, los dos menús bajan y aparece la misma pregunta |

- El deslizable se dispara cerca del final del recorrido; soltado antes, regresa solo. Vibra al
  completarse. Con TalkBack se activa con doble toque.
- **Un color por deslizable (D-42),** para reconocerlo de un vistazo sin leer el texto: **"Llegué
  a la recogida"** azul (`#0369a1`, el de "arribado" en el Panel, un tono más oscuro), **"Iniciar
  viaje a la entrega"** morado (`#5b21b6`, el primario de la app), **"Entrega concluida"** verde
  (`#15803d`) y **"Regresar con el vendedor"** naranja (`#c2410c`). Tonos oscuros para que la letra
  blanca se lea bajo el sol; sin rojo (se lee como cancelar) ni amarillo (no admite letra blanca).
  La flecha del círculo blanco toma el color de su botón. El color va con la acción, en el mismo
  lugar donde se decide qué deslizable sale. "Entregué al vendedor" (botón normal) sigue verde.
- **Flechas en movimiento (D-43),** para que se entienda que ahí se desliza: la flecha del círculo
  da un empujoncito a la derecha cada segundo y medio, y junto al círculo tres flechitas ››› se
  encienden una tras otra hacia la derecha. Se detienen mientras el conductor arrastra, mientras
  dice "Abriendo el mapa…" y al completarse; con "Quitar animaciones" del teléfono se quedan
  quietas. Solo `transform` y `opacity`, para no gastar batería encima del mapa. TalkBack no cambia. Al completarse cualquiera de los dos
  deslizables que empiezan un tramo ("Iniciar viaje a la entrega", "Regresar con el vendedor") el
  panel baja a semi oculto antes de que aparezca la pregunta. El primer tramo no tiene deslizable
  de inicio: la pregunta sale al aceptar (D-39).
- **Renglón del destino (D-44),** arriba del deslizable en la parte visible del panel, sin hacer
  más alto el panel ni tapar el mapa. A la izquierda, la frase del tramo, **"Estás yendo al punto de
  recogida"**, **"Estás yendo al punto de entrega"** o **"Estás regresando con el vendedor"** (frases
  completas, no palabras secas), y debajo la dirección corta del destino (calle, número y colonia)
  en un renglón, cortada con "…" si no cabe; la completa está en el panel abierto. A la derecha, en
  grande, los **minutos que faltan** en enteros ("4 min", "3 min"… y al final "Menos de 1 min") y
  debajo, chiquitos, los kilómetros. Los minutos salen del aviso de tiempo y distancia que el mapa
  ya manda (`distanciaRestante`, cada 60 s o 100 m): sin solicitudes nuevas ni costo. Sin ruta
  ("Seguir por mi cuenta", la ruta que no pudo pedirse o la guía detenida) va solo la frase y la
  dirección, sin minutos: calcularlos sin ruta costaría solicitudes y saldría mal. Mientras se pide
  la ruta, "Abriendo el mapa…" como hoy. TalkBack lo lee entero ("Estás yendo al punto de recogida,
  Av. Juárez 214, 4 minutos"). Sin mapa integrado no hay renglón: la pantalla es la de la Etapa 4.
- **Mapa a la vista (D-36):** al contestar la pregunta y al completar un deslizable, el panel del
  viaje y el menú de arriba bajan a semi ocultos, para que el conductor se guíe con el mapa. Si
  después abre el panel con el dedo o la flecha, se queda abierto hasta que lo baje o hasta el
  siguiente de esos momentos. La única excepción es la ruta que no pudo pedirse: el panel se abre
  solo para mostrar el respaldo.
- "Abrir en Google Maps / Waze" sigue siendo el respaldo si la ruta no pudo pedirse (RN-07).
- Sin mapa integrado (teléfono no apto o interruptor apagado) la pantalla es la de la Etapa 4, con
  botones normales y Maps o Waze, **sin** deslizable (D-36): es la red de seguridad. El flujo
  de la 1.6 (D-38, D-39) vale también ahí, con botones: "Llegué a la recogida", "Iniciar viaje a la
  entrega" y "Entrega concluida". La app
  1.5 y anteriores siguen con sus botones de siempre.
- Monedero y Perfil se abren a pantalla completa encima del mapa, como hoy; el mapa se pausa
  mientras tanto. Fuera de línea no hay mapa de fondo.

---

## 8. Arquitectura

### 8.1 Principio

**Laravel decide, Vue orquesta y muestra los botones, el código nativo solo aloja el SDK.**

> **Java, no Kotlin (P-02, 2026-12-06).** El puente se escribe en Java, como `NavAppsPlugin`: la app
> no tiene Kotlin y AGP corre con `builtInKotlin=false`. Donde esta spec dice "Kotlin" se entiende el
> código nativo en Java.

```
                 ┌──────────────────────── MainActivity (singleTask) ───────────────────────┐
                 │  ┌──────────────── contenedor nativo (FrameLayout) ────────────────┐     │
                 │  │  NavigationFragment (Google)  ◄── NavegacionPlugin.java         │     │
                 │  │  sin encabezado (D-32); logotipo, carriles, voz: sin tocar      │     │
                 │  └─────────────────────────────────────────────────────────────────┘     │
                 │  ┌────────────── WebView (Capacitor + Vue) ────────────────────────┐     │
                 │  │  Panel: destino · distancia · estado · botón principal          │     │
                 │  │  useTripManagement ─► POST /pedidos/{id}/estado                 │     │
                 │  │  useRealTracking ─► GPS ─► Go / Laravel (como hoy)              │     │
                 │  │  evaluarLlegada() ◄── lecturas GPS + llegada del SDK            │     │
                 │  └─────────────────────────────────────────────────────────────────┘     │
                 └───────────────────────────────────────────────────────────────────────────┘
```

- **Pantalla dividida, sin superposición**: el mapa ocupa la parte de arriba y el WebView se reduce
  a un panel abajo. Nada tapa la guía de Google (§5.6) y no se necesita un WebView transparente sobre
  el mapa. El panel es deslizable (D-34): semi oculto, el mapa ocupa casi toda la pantalla; abierto,
  el mapa se encoge. Como la página no puede pintar sobre el mapa, al deslizar no se superpone: al
  arrastrar solo se mueve el panel y, al soltarlo, `alturaMapa` acomoda el mapa una vez, con una
  animación corta. En las dos posiciones quedan a la vista el cuadro de tiempo y distancia de
  Google y su logotipo.
- **Desde la Etapa 5, mapa de fondo con la página encima (D-35).** El mapa ocupa toda la pantalla
  detrás del WebView, que es transparente donde no hay menús. Los toques se reparten: la página le
  manda a Java los rectángulos donde se ve el mapa cada vez que cambian (`zonasMapa`); un toque
  dentro de ellos va al mapa (mover, acercar, brújula, recentrar, reportar) y uno fuera va a la
  página. Por defecto todo va a la página: un error en las zonas nunca deja un botón sin respuesta. Es la misma
  técnica del plugin oficial de mapas de Capacitor. Los menús se enciman sobre el mapa; ya no se
  encoge (`alturaMapa` queda solo para la Etapa 4). Un solo mapa durante toda la conexión: se crea
  al ponerse en línea y se quita al desconectarse o salir; las rutas se ponen y quitan sobre él, sin
  parpadeo. Se pausa con la app en segundo plano o con Monedero o Perfil abiertos. Si el mapa no
  carga (sin servicios de Google, sin red al arrancar, error), la app muestra las pantallas de hoy
  con su fondo normal; nunca una pantalla vacía.
- **Una sola actividad**: el `Navigator` vive en el proceso de Moto Panda; con los `configChanges`
  actuales, girar el teléfono no recrea la actividad ni pide otra ruta.
- **Alternativa revisada**: en la Etapa 4 se descartó el WebView transparente sobre el mapa porque
  la pantalla dividida bastaba. Con el mapa de fondo de la Etapa 5 (D-35) pasa a ser la elegida:
  los menús tienen que vivir encima del mapa.
- **Alternativa evaluada y descartada**: una `NavigacionActivity` aparte. Duplicaría los botones en
  nativo o los mandaría por el puente a una actividad en pausa, y complica volver de Ajustes, avisos y
  recientes.

### 8.2 `NavegacionPlugin` (Java, API para JavaScript)

| Método | Qué hace | ¿Se cobra? |
|---|---|---|
| `aptitud()` | `{ soportado, puedePedirRutas, playServices, ramMb, ramBaja, permisoUbicacion, terminosAceptados, claveConfigurada, vozActiva, versionSdk, android }`. Java solo informa; la comparación con el mínimo de RAM la hace Vue (`telefonoApto`, §8.6) | No |
| `pedirPermisoUbicacion()` / `aceptarTerminos()` | Permiso de ubicación precisa; `showTermsAndConditionsDialog` si faltan | No |
| `iniciar({ idPedido, tramo, lat, lng, modo, titulo })` | `tramo` es `RECOGIDA`, `ENTREGA` o `REGRESO`. Muestra el mapa; `setDestinations` **solo si** ese pedido y tramo no tiene ya ruta viva al mismo punto y modo; si la tiene, solo `startGuidance()` | **Sí**, 1 destino, solo si pide ruta |
| `detener()` | `stopGuidance()`, oculta el mapa, conserva el destino | No |
| `reanudar()` | Muestra el mapa y `startGuidance()` con el destino conservado | No (P-08) |
| `terminarTramo()` | `stopGuidance()`, `clearDestinations()`, oculta el mapa, olvida el tramo | No |
| `estado()` | `idPedido`, `tramo`, si guía, si hay destino vivo, si hay solicitud en vuelo, `vozActiva` | No |
| `voz({ activa })` | Enciende o apaga la voz; se guarda en el teléfono (RN-52) | No |
| `alturaMapa({ fraccion })` | Parte de la pantalla que ocupa el mapa (0.3 a 0.85) | No |
| `circuloConductor({ iniciales })` | Solo Etapa 4. Fija las iniciales del círculo nativo del conductor (D-29); en la Etapa 5 se quita y las iniciales van en el menú de arriba | No |
| `mapaFondo({ activo, visible })` | Etapa 5. Crea o quita el mapa de fondo a pantalla completa, sin ruta, siguiendo al conductor (D-35). `visible: false` lo esconde sin destruirlo (Monedero, Perfil). Pide permiso, términos y clave; si falta algo, rechaza y la app queda como en la Etapa 4. Antes de llamarlo, si `aptitud()` dice que faltan los términos, la app llama `aceptarTerminos()` una vez por apertura (RN-51, D-52) | No (por confirmar, §10.1) |
| `zonasMapa({ zonas })` | Etapa 5. Rectángulos de la página (píxeles CSS) donde se ve el mapa: un toque dentro va al mapa y fuera a la página. Sin zonas (por ejemplo, con una ventana de confirmación abierta), todo va a la página. La primera zona fija también el relleno del mapa (`setPadding`, §5.6) | No |
| `pinDestino({ lat, lng })` / `quitarPin()` | Etapa 5. Pin del destino del tramo cuando va "por su cuenta" (D-36) | No |

Errores de `iniciar` (código de Capacitor): `SIN_DESTINO`, `SIN_TRAMO`, `NO_DISPONIBLE` (la app real
no pide rutas hasta la Etapa 4), `SIN_PERMISO`, `SIN_TERMINOS`, `EN_CURSO` (doble toque: ya hay una
solicitud en vuelo), `NOT_AUTHORIZED`, `NETWORK_ERROR` y los demás del SDK. En el navegador (PWA) el
plugin responde `soportado: false` y no lanza errores al preguntar.

| Evento | Cuándo |
|---|---|
| `rutaLista` / `rutaFallida` | Resultado de `setDestinations` con su `RouteStatus` |
| `llegadaSdk` | `onArrival` del SDK |
| `distanciaRestante` | Cada 100 m o 60 s |
| `terminosRechazados` | El conductor no aceptó |
| `navegacionDetenida` | Por el conductor, por error del SDK o por el sistema |

Todos los eventos llevan `idPedido` y `tramo` y se emiten con `retainUntilConsumed` (§8.4).

### 8.3 Ciclo de vida

- `NavigationFragment` se agrega al contenedor con el `FragmentManager` de la actividad y se
  encarga del ciclo de vida de su vista. `MainActivity` no reenvía nada a mano.
- `getNavigator` se pide la primera vez que se necesita, nunca al abrir la app.
- `setTaskRemovedBehavior` según D-04.
- Al cerrar sesión, al terminar el envío o al cancelarse: `terminarTramo()` y, si no queda nada
  pendiente, `cleanup()`.
- El mapa se crea solo al iniciar navegación y se destruye al terminar el tramo: sin navegación no
  hay costo de memoria.

### 8.4 Comunicación Java ↔ Vue

- Vue → Java: métodos del plugin (Capacitor `@PluginMethod`).
- Java → Vue: `notifyListeners` con `retainUntilConsumed` para que un evento no se pierda si el
  WebView está ocupado.
- El código Java **no** conoce la máquina de estados, ni el token, ni los endpoints.

### 8.5 GPS

- **Rastreo**: el de hoy (`BackgroundLocation` + servicio en primer plano + Go), pero **desde que el
  conductor se pone en línea**, no solo con viaje (D-48): notificación fija "Estás en línea · Recibiendo
  viajes", y "Viaje en curso" durante un envío. Fuera de línea no corre ningún GPS, ni el del WebView.
  Igual en los dos modos.
- El SDK usa su propia ubicación para guiar. Moto Panda **no** se suscribe a
  `RoadSnappedLocationProvider` para rastrear: sería duplicar.
- Durante la navegación hay **dos servicios en primer plano** (el del plugin GPS y el del SDK) y dos
  avisos fijos. Se acepta en la 1.6; unificarlos exigiría reescribir el servicio del plugin (R-04).

### 8.6 Aptitud del teléfono

"Iniciar navegación" aparece solo si: bandera efectiva encendida (§11.3), Android ≥ 7, RAM total ≥
el mínimo de Moto Panda y `!isLowRamDevice()`, Google Play services disponible, OpenGL ES 2.0. Si no,
la tarjeta es la de la 1.5: el botón "Navegar" con Google Maps o Waze y "Volver a trazar la ruta".

- **RN-19 (D-17, 2026-12-07).** Mínimo inicial: **4 GB nominales**. Android reporta menos de lo que
  dice la caja, así que el corte en código es ≈ 3.3 GB reportados. Es un parámetro del servidor que
  viaja con `navegacion_integrada` (§11.3): se sube a 6, 8 GB o más, o se baja, sin publicar app.
  Aplica solo al mapa integrado; el resto de la app no cambia. Hasta la Etapa 8 se cambia en la base
  a pedido del dueño; después, en la pantalla del super administrador (D-12).

### 8.7 Recuperación

| Situación | Qué pasa | ¿Pide ruta? |
|---|---|---|
| Girar, pantalla dividida, modo oscuro | La actividad no se recrea; el mapa se acomoda | No |
| App en segundo plano y vuelve | El `Navigator` siguió; se muestra el mapa | No |
| Vue se vuelve a montar | `estado()` dice que hay destino vivo; solo se muestra | No |
| Doble toque en "Iniciar navegación" | El segundo toque se ignora (candado en Java y botón desactivado) | No |
| Sin internet | El SDK sigue con 15–20 min de ruta precargada; los botones fallan como hoy y se reintentan | No |
| Sin GPS | El detector no activa los botones; queda la llegada manual de SPEC-039 (D-08) | No |
| Android mató el proceso | Se reconstruye el envío desde el servidor. La navegación **no** se reanuda sola: se ofrece **Reanudar navegación** | Sí, solo si la toca |
| Error del SDK o `rutaFallida` | Mensaje breve y "Abrir en Google Maps / Waze" | No |
| "Limpiar todo" en recientes (HyperOS de Xiaomi) | Cierra Moto Panda y corta rastreo y avisos (visto el 2026-12-06). El tutorial de repartidores explica no quitar Moto Panda de recientes y, donde exista, ponerle el candado (en HyperOS 3.0 del teléfono de prueba no apareció) | Sí, solo si toca "Reanudar" |

---

## 9. Detección de llegada

**Reescrita por D-50 (2026-12-08).** El detector que activaba los botones (función
`evaluarLlegada()` en `deteccionLlegada.js`, con permanencia, histéresis y siete parámetros desde el
servidor) **se descarta sin programarse**: con D-38, D-39 y D-45 los deslizables funcionan a cualquier
distancia y lejos del punto solo preguntan "¿Ya llegaste? Estás a X m", así que ya no hay un botón que
encender o apagar. También se descartan usar `llegadaSdk` (no llegó en la ruta real #4, §19) y el panel
compacto en movimiento (el panel ya baja solo, D-36). Las antiguas RN-10 a RN-18 de esta sección dejan
de aplicar; sus números no se reutilizan.

Lo que queda es la **llegada en silencio** de D-38, en `src/utils/llegada.js`:

- **RN-10b.** El GPS anota solo la llegada a la recogida a 50 m (`TOMADO` → `ARRIBADO`) y a la entrega a
  20 m (`EN_CAMINO` → `ARRIBADO_A_ENTREGA`), como `GEOCERCA`, una vez por tramo.
- **RN-11b (D-50).** Para esas dos llegadas solo cuentan lecturas con precisión de **25 m o menos**
  (`PRECISION_LLEGADA_METROS`). Una lectura peor se ignora y se espera la siguiente; una lectura sin
  precisión conocida tampoco cuenta. El envío de la ubicación al servidor y al Panel no cambia: ahí
  siguen valiendo lecturas de hasta 500 m.
- **RN-12b.** Si la llegada no se anotó (señal mala), la app la manda al deslizar, como `BOTON`
  (D-38). La detección **nunca** termina un viaje.

## 10. Costos y operaciones facturables

### 10.1 Qué cobra Google

SKU **Navigation Request** (Enterprise, ID `AF6D-A7B0-31CF`), **por destino incluido en la
solicitud**.

| Se cobra | No se cobra |
|---|---|
| `setDestination(...)` y `setDestinations(...)` con todas sus variantes | `startGuidance()` |
| `Simulator.simulateLocationsAlongNewRoute(...)` | Recálculos por tráfico, cierres o desvío del conductor |
| Resultado `OK`, `NO_ROUTE_FOUND` y `ROUTE_CANCELED` (otra solicitud más nueva la reemplazó) | `NETWORK_ERROR`, `QUOTA_CHECK_FAILED`, `LOCATION_DISABLED`, `LOCATION_UNKNOWN`, `WAYPOINT_ERROR`, `DUPLICATE_WAYPOINTS_ERROR`, `ROUTING_TIMEOUT` |
| | `Simulator.simulateLocationsAlongExistingRoute(...)` |

**No confirmado** (se asume lo más caro hasta medirlo): repetir `setDestinations` con el mismo
destino **se cobra otra vez**; `stopGuidance` + `startGuidance` sobre el mismo destino no se cobra;
mostrar el mapa sin destino no está en la tabla de precios. **Condición de la Etapa 5 (D-35):**
antes de dejar el mapa de fondo para todas las flotillas, pasar un día en línea con el mapa sin
ruta y revisar el informe de facturación de Google Cloud por SKU: no debe aparecer ningún cobro
fuera de "Navigation Request".

### 10.2 Precio (lista global, pago por uso)

| Destinos al mes (cuenta de facturación) | USD por cada 1,000 |
|---|---|
| Primeros 1,000 | Gratis |
| Hasta 100,000 | 25.00 |
| 100,001–500,000 | 20.00 |
| 500,001–1,000,000 | 15.00 |
| 1,000,001–5,000,000 | 8.00 |
| Más de 5,000,000 | 2.00 |

No hay lista para México: aplica la global. La documentación aclara que el precio "depende del
acuerdo de servicio" con Google Maps Platform (D-11).

Ejemplos (un destino por tramo navegado):

| Envíos al mes | Tramos con navegación | Destinos | Costo estimado |
|---|---|---|---|
| 1,000 | 50 % de 2 tramos | 1,000 | USD 0 |
| 3,000 | 60 % | 3,600 | USD 65 |
| 10,000 | 100 % | 20,000 | USD 475 |

Fórmula interna: `max(0, destinos_mes − 1000) × 0.025` USD. Es una **estimación**; el cargo real es
el del informe de facturación de Google Cloud (agrupado por SKU y por sufijo de la clave, con hasta
48 h de retraso).

### 10.3 Protección contra solicitudes evitables

| Riesgo | Protección |
|---|---|
| Solicitud preventiva | RN-01: solo tras tocar "Iniciar navegación" |
| Doble toque | Botón desactivado + candado en Java por `(pedido, tramo)` + `solicitudId` idempotente en el servidor |
| `ROUTE_CANCELED` cobrado por una segunda solicitud | Nunca hay dos `setDestinations` en vuelo |
| Rotación o cambio de configuración | La actividad no se recrea (`configChanges`) |
| Remontar componentes de Vue | `estado()` antes de pedir; con destino vivo, solo se muestra |
| Detener y volver a navegar | `stopGuidance`/`startGuidance` sobre el destino conservado (RN-03) |
| Recuperación tras cerrar la app | Nunca automática: botón "Reanudar navegación" |
| Recálculo manual | No hay botón de recalcular; el SDK recalcula gratis |
| Pruebas | Simulador solo con `simulateLocationsAlongExistingRoute` y solo en compilación de depuración |
| Ambos destinos al aceptar | Prohibido: un destino por tramo, cuando el conductor lo pide |

### 10.4 Límites y alertas

| Capa | Mecanismo | Al alcanzarlo |
|---|---|---|
| Por tramo | Máx. 3 solicitudes (D-10) | "Abrir en Google Maps / Waze" |
| Por conductor y día | Máx. 50 (D-10) | Igual |
| Por flotilla y mes | `navegacion_limite_mensual` (nulo = sin tope, valor inicial) | Igual; aviso en la bitácora del Panel |
| Global y mes | 3,000 en la beta, en la configuración central | Igual para todas las flotillas |
| Google Cloud | **Cuota diaria** de Navigation SDK: 200 en la beta (tope duro; `QUOTA_CHECK_FAILED` no se cobra) | El SDK falla y la app ofrece Maps/Waze |
| Google Cloud | Presupuesto con alertas al 50, 90 y 100 % (avisan, **no** detienen) | Correo al dueño de la cuenta |

- **RN-20.** Un límite **solo** bloquea solicitudes nuevas. Nunca detiene una guía activa ni cambia
  un envío.
- **RN-21.** Si el servidor no responde la autorización, la app **no** pide la ruta y ofrece
  Maps/Waze (falla cerrada en costo, abierta en operación).

### 10.5 Métricas

Tabla central `navegacion_solicitudes` (una sola, para poder sumar límites globales):

| Campo | Uso |
|---|---|
| `id` (UUID que genera la app por toque) | Idempotencia |
| `tenant_id`, `id_conductor`, `id_pedido`, `tramo` (`RECOGIDA`, `ENTREGA`, `REGRESO`) | Agrupación |
| `motivo` (`INICIO`, `REANUDAR_TRAS_CIERRE`, `REINTENTO`) | Diagnóstico |
| `autorizada`, `motivo_rechazo` | Límites y banderas |
| `estado_ruta` (`RouteStatus`) y `facturable_estimado` | Cobro estimado |
| `error`, `version_app`, `creada_en`, `resuelta_en` | Errores y reintentos |

Más, en `pedido_estados` de cada flotilla, el modo con que se hizo cada tramo (`SDK`, `CONOZCO`,
`EXTERNO`) para medir el uso de la navegación convencional. Ninguna métrica guarda nombres de calles
ni datos de la ruta (§5.6).

---

## 11. Backend

### 11.1 Concurrencia e idempotencia (Etapa 2)

- **RN-30.** `cambiarEstado`: dentro de `DB::transaction`, releer con
  `Pedido::lockForUpdate()->findOrFail()`, verificar propiedad y validar la transición **sobre la
  fila bloqueada**.
- **RN-31.** `aceptar`: bloquear también la fila del conductor y revisar `tienePedidoActivo()`
  **dentro** de la transacción.
- **RN-32.** **Idempotencia**: si la fila bloqueada ya está en el estado pedido y la última fila de
  `pedido_estados` es de este conductor con ese `estado_nuevo` (ventana de 10 min), responde 200 con
  el pedido **sin efectos**. Cubre el reintento tras perder la respuesta. Una transición distinta e
  inválida sigue en 422.
- **RN-33.** `liquidarConductor` (Prepago) calcula el saldo con el conductor bloqueado.
- **RN-34.** Sin cambios en la forma de las respuestas: la 1.5 sigue funcionando. Con RN-32, un doble
  toque de la 1.5 recibe 200 en vez de 422.
- **RN-35.** ~~Opcional: encabezado `Idempotency-Key` desde la 1.6.~~ **Descartado (D-19,
  2026-12-07):** basta RN-32, porque los estados solo avanzan. Se puede agregar después sin romper
  nada si aparece un caso que RN-32 no cubra.
- **RN-36 (D-21, 2026-12-07).** `aceptar` también reconoce el reintento: si el pedido ya es de este
  conductor y sigue `TOMADO`, responde el pedido con 200 y sin efectos (sin auditoría ni evento). Si
  lo tomó otro conductor, el error de siempre.
- Orden de bloqueo en todo el backend: **pedido → conductor** (`aceptar` y la liquidación del
  prepago al entregar), para no cruzar bloqueos.

### 11.2 Validaciones nuevas

- ~~`forma_llegada` acepta `DETECTADA`.~~ Descartado por D-50: sin detector, la llegada sigue siendo
  `GEOCERCA` o `BOTON`. Nunca se programó.
- `modo_tramo` opcional (`SDK`, `CONOZCO`, `EXTERNO`) guardado en `pedido_estados`.
- ~~`llegada_detectada_en`~~ (descartado por D-50, nunca se programó) opcional (fecha y hora en que el detector vio al conductor detenido en el
  punto), guardado en `pedido_estados` (columna nula nueva). Mide la espera en la puerta aunque el
  estado cambie al confirmar (D-07).

### 11.3 Banderas

| Nivel | Dónde | Valor por defecto |
|---|---|---|
| Global | `configuraciones_globales.navegacion_integrada` (tabla central clave-valor que ya existía) | Apagada |
| Flotilla | `configuracion_tenant.navegacion_integrada` | Apagada |
| Conductor | `conductores.navegacion_integrada` (nulo = hereda, 0 = no, 1 = sí) | Nulo (D-09) |
| Versión | Solo `X-App-Version` ≥ 8 (la 1.6; la 7 es la 1.5.1 de Play) | — |

- **RN-40.** Efectiva = global ∧ (valor del conductor si no es nulo; si es nulo, el de la flotilla) ∧
  versión ∧ teléfono apto (D-09). El global apagado gana siempre. Viaja en `GET /conductor/me` y en
  el login como `navegacion_integrada: { activa, ram_minima_mb, modo_viaje }`; `parametros_llegada` se
  agrega en la Etapa 6. La 1.5 lo ignora. Que el teléfono sea apto lo decide la app con
  `ram_minima_mb` (§8.6).
- **RN-41.** Se vuelve a evaluar **en cada autorización** (§11.4): apagarla surte efecto al
  siguiente toque, sin publicar APK.
- **RN-42.** Apagar una bandera no detiene una guía activa ni cambia envíos: solo impide nuevas
  solicitudes.

### 11.4 Autorización de cada destino

`POST /t/{flotilla}/conductor/navegacion/solicitudes` `{ id, id_pedido, tramo, motivo }`:

1. Verifica que el pedido sea del conductor y que el tramo corresponda al estado (recogida en
   `TOMADO` o `ARRIBADO`, entrega en `EN_CAMINO` o `ARRIBADO_A_ENTREGA`, regreso en `EN_REGRESO`).
   Los estados de llegada cuentan porque el GPS puede anotarla en silencio (RN-10b) antes de que el
   conductor deslice, y para él sigue siendo el mismo tramo (D-53).
2. Revisa banderas y límites con bloqueo del contador.
3. Registra la fila (idempotente por `id`) y responde
   `{ id, autorizada, motivo_rechazo, destino: { lat, lng, direccion } | null, modo_viaje }`.

`PATCH …/solicitudes/{id}` `{ estado_ruta, error? }` guarda el `RouteStatus` que devolvió el SDK y
marca `facturable_estimado` para `OK`, `NO_ROUTE_FOUND` y `ROUTE_CANCELED` (§10.1). Solo para
solicitudes autorizadas del mismo conductor.

- **RN-43 (Etapa 4).** Motivos de rechazo: `APAGADA` (interruptores o versión), `SIN_DESTINO` (el
  pedido no tiene coordenadas), `TOPE_TRAMO`, `TOPE_DIA`. Un rechazo se registra y responde 200 con
  `destino: null`; la app ofrece Maps/Waze.
- **RN-44.** Un tramo que no corresponde al estado (fuera de los del punto 1; por ejemplo, la
  recogida con el pedido ya `EN_CAMINO`) responde 422 y no se registra; un pedido ajeno,
  403. La misma `id` repetida devuelve la respuesta original aunque el pedido ya haya avanzado; una
  `id` de otro conductor, 409.
- **RN-45.** Los topes cuentan solo solicitudes autorizadas del conductor que Google cobró
  (`facturable_estimado`) o cuyo resultado todavía no llega; un "sí" que terminó sin cobro
  (`NO_PEDIDA`, sin red, GPS apagado…) no gasta tope (D-41). El día es el de la hora de
  operación (Celaya). El conductor se bloquea mientras se cuenta, para que dos preguntas
  simultáneas no se salten un tope. Valores en `configuraciones_globales`
  (`navegacion_tope_tramo` = 3, `navegacion_tope_conductor_dia` = 50, `navegacion_ram_minima_mb` =
  3300); sin fijar, valen esos.
- El regreso navega a la recogida: el paquete vuelve al vendedor.

El destino (coordenadas) sale del servidor, no del WebView.

---

## 12. Requisitos de Google Cloud

1. Proyecto con facturación activa (D-11: proyecto propio para navegación o el de Firebase).
2. Habilitar `navigationsdk.googleapis.com`.
3. Clave **restringida**:
   - Por app Android: `com.pandaconnect.delivery` + SHA-1 de la llave de **Play App Signing**, de la
     llave de subida y de la de depuración.
   - Por API: solo "Navigation SDK for Android".
   - Una clave solo para esto, para ver su costo por sufijo en el informe de facturación.
4. La clave va en el APK (es inevitable); su protección es la restricción. Se inyecta en la
   compilación desde `local.properties` o el Secrets Gradle Plugin, **nunca en git**.
5. Cuota diaria de Navigation SDK (§10.4).
6. Presupuesto con alertas al 50, 90 y 100 %.
7. Confirmar en la consola que la cuenta puede usar el Navigation SDK con pago por uso: la página de
   precios lo lista así, pero también dice que depende del acuerdo con Google (P-09).

## 13. Requisitos de Google Play

| Tema | Acción |
|---|---|
| Versión | `versionCode 8`, `versionName "1.6"`. Mismo `applicationId`, misma llave de subida |
| Nivel de API | targetSdk 36 (P-01: la 8.1.0 no exige 37) |
| Ubicación en segundo plano | Se quita `ACCESS_BACKGROUND_LOCATION` (D-03, aprobada): no hay declaración de ubicación en segundo plano |
| Servicio en primer plano | El del SDK es tipo `location` (P-06): actualizar la declaración existente con navegación iniciada por el conductor y video nuevo. El video muestra también ponerse en línea y la notificación fija "Estás en línea" (D-48). Este trámite **no** lo evita D-03 |
| Declaración de propósito de ubicación | La nota de la 8.0.0 pide declarar "Navigation". Verificar en Play Console |
| Seguridad de los datos | La ubicación precisa también se comparte con Google para navegar. Actualizar el formulario y la política de privacidad (motopanda.mx/privacidad) |
| Términos y licencias | Diálogo de términos de Google; pantalla "Licencias" en Perfil (D-46) |
| Prueba cerrada | La 1.6 pasa por prueba cerrada (12 testers × 14 días con la cuenta personal), igual que la 1.5 |
| APKs instaladas a mano | No se actualizan desde Play (Play App Signing). Siguen con su versión y el servidor las atiende igual |

## 14. Permisos y experiencia de usuario

- **RN-50.** No se pide ningún permiso nuevo al conductor. `ACCESS_FINE_LOCATION` y
  `POST_NOTIFICATIONS` ya se piden.
- **RN-51.** Los términos de Google se muestran la primera vez que el mapa de fondo debería
  aparecer (en línea, en Inicio, con mapa integrado disponible; D-52), sin esperar al primer viaje.
  Se piden una sola vez por apertura de la app: si no acepta, sigue la pantalla sin mapa (la de la
  Etapa 4) y no se insiste hasta la siguiente apertura. Al iniciar la navegación de un tramo se
  vuelven a mostrar si todavía faltan; si no acepta ahí, se le ofrece "Seguir por mi cuenta" y
  Maps/Waze. Aceptados, no se vuelven a mostrar en ese teléfono (salvo reinstalar la app).
- **RN-52.** Voz: la de Google. **Apagada por defecto**, con un botón en el mapa para encenderla; la
  app recuerda la elección de cada conductor para sus siguientes viajes (D-13, revisada el 2026-12-07).
- **RN-53.** Modo de viaje: dos ruedas para todas las flotillas (D-06).
- **RN-54.** Diseño: colores y tipografía de Moto Panda en el panel; el mapa de Google sin
  alteraciones; `setForceNightMode(AUTO)`.
- **RN-55.** En movimiento: panel compacto, sin botones grandes ni preguntas.

---

## 15. Protección de la versión 1.5

1. Etiquetar `05411ac` en `panda_expess` como `app-v1.5-vc6` (D-01).
2. Antes de abrir la rama, decidir qué pasa con los 4 cambios sin commit de `spec-040` (son
   correcciones de la 1.5, D-15).
3. Rama `feature/smart-driver` en `panda_expess` y en `inDriver`, desde `spec-040`.
4. Sin cambios en `applicationId`, firma, claves ni contratos de endpoints.
5. Todo lo nuevo del backend es aditivo: columnas nulas, tablas nuevas, endpoints nuevos.
6. Pruebas de regresión con la 1.5 (`versionCode 6`) contra el backend nuevo en cada etapa que toque
   Laravel.
7. La PWA (navegador) no carga el plugin: `aptitud()` responde "no soportado" y queda el flujo de hoy.

---

## 16. Riesgos

| # | Riesgo | Mitigación |
|---|---|---|
| R-01 | Costos fuera de control | §10.3, §10.4, cuota diaria como tope duro, bandera global |
| R-02 | Teléfonos económicos lentos o con poca memoria (mapa + WebView) | §8.6; medir en la Etapa 1; plan B: guía sin mapa (§5.4) |
| R-03 | El SDK exige `compileSdk 37` o choca con Capacitor 8 | P-01; usar la línea 7.9.x |
| R-04 | Dos avisos fijos durante la navegación | Aceptado en 1.6; texto del aviso de Google con `initForegroundServiceManagerMessageAndIntent` |
| R-05 | Google Play pide declaraciones nuevas y retrasa la beta | Quitar ubicación en segundo plano; revisar el manifiesto final en la Etapa 1 |
| R-06 | Android mata el proceso: se pierden GPS y navegación | Existe hoy. Reanudar con un toque; `QUIT_SERVICE` para no dejar una guía huérfana |
| R-07 | El tamaño de la app crece mucho | Medir en la Etapa 1; Play entrega por dispositivo |
| R-08 | Falsas llegadas (semáforos) | Permanencia, histéresis, precisión; parámetros desde el servidor |
| R-09 | Operaciones duplicadas | §11.1 en el servidor + candados en el cliente |
| R-10 | Sin acceso al Navigation SDK por tipo de cuenta | P-09 en la Etapa 1; Maps/Waze siguen |
| R-11 | Conflicto con `play-services-location` o Firebase | P-03 |
| R-12 | La 1.5 no está en Play como se cree | D-01 antes de la Etapa 1 |

## 17. Decisiones

| # | Pregunta | Recomendación |
|---|---|---|
| D-01 | En Play está la 5 (1.4); la 6 (1.5) nunca se subió y sus avisos no funcionan sin las correcciones de D-15. ¿Qué versión se protege y qué número lleva la 1.5 corregida? | Etiquetar `d8deb00` (`app-v1.4-vc5`, la publicada) y `05411ac` (`app-v1.5-vc6-sin-publicar`). Compilar la 1.5 **con** las correcciones como `versionCode 6`, probarla en un teléfono y subirla a la prueba cerrada. La 1.6 sigue siendo la 7 (luego pasó a la 8: la 1.5.1 tomó el 7 el 2026-12-06 para publicar las correcciones de los avisos). **Aprobada por el dueño (opción A) el 2026-12-04; sin ejecutar** |
| D-02 | ¿SDK 8.1.0 o 7.9.1? | 8.1.0 si compila con `compileSdk 36`; si no, 7.9.1. **Aprobada (opción A) el 2026-12-04. Resuelta el 2026-12-06: 8.1.0** (P-01 compila con 36) |
| D-03 | ¿Quitar `ACCESS_BACKGROUND_LOCATION` del manifiesto? | **Sí. Aprobada (opción A) el 2026-12-07** tras la P-10 con la 1.5.1: 12 min con pantalla apagada y Maps al frente sin cortes en el rastreo (§19). **Condición:** la prueba de la 1.6 en la flotilla de prueba incluye un viaje de ≥ 20 min con pantalla apagada y la guía del SDK con pantalla apagada; si falla, el permiso vuelve en la versión siguiente. Se aplica al armar la 1.6 |
| D-04 | `setTaskRemovedBehavior` | `QUIT_SERVICE`: si Moto Panda se cierra, que no siga una guía sin rastreo. **Aprobada (opción A) el 2026-12-04**; reanudar siempre con un toque, nunca solo |
| D-05 | ¿"Conozco el camino" muestra mapa? | **No.** No hay mapa en la app y el Maps SDK es incompatible. **Aprobada (opción A) el 2026-12-04**; se revisa la opción B solo si la beta lo pide y tras medir su costo |
| D-06 | Modo de viaje | Dos ruedas para todos (`vehiculos` no tiene tipo). Bandera por flotilla si algún día hay autos. **Aprobada (opción A) el 2026-12-04**: `configuracion_tenant.navegacion_modo_viaje` = `DOS_RUEDAS` por defecto, `AUTO` posible |
| D-07 | ¿La geocerca de 20 m sigue pasando sola a `ARRIBADO_A_ENTREGA` en la 1.6? | No en la 1.6: "Confirmar entrega" hace las dos transiciones. La 1.5 sigue igual. **Aprobada (opción A) el 2026-12-04**, con `llegada_detectada_en` (§11.2). El aviso "Llegaste a la entrega" de SPEC-040 sale por el detector |
| D-08 | ¿Se conserva "Ya llegué" a cualquier distancia (SPEC-039) cuando el detector no puede validar? | Sí, como acción secundaria con confirmación. **Aprobada (opción A) el 2026-12-04**: enlace "¿Ya llegaste y no se activa?", igual en los dos modos, registrado como `BOTON` (manual) frente a `DETECTADA` |
| D-09 | Bandera por conductor | En la beta, solo conductores marcados; después, hereda de la flotilla. **Aprobada (opción A) el 2026-12-04**: nulo = igual que su flotilla, 1 = sí, 0 = no. En la beta la flotilla queda apagada y los conductores de prueba en 1. Efectiva = global ∧ (conductor ?? flotilla) |
| D-10 | Límites iniciales | **Aprobada (opción A) el 2026-12-04**: 3 por tramo, 50 por conductor al día, flotilla sin tope al inicio (configurable), global 3,000 al mes en la beta (≤ USD 50), cuota de Google Cloud de 200 al día en la beta. Todos ajustables desde el servidor; se puede pasar a "sin topes" (opción C) sin publicar app, conservando la cuota diaria de Google |
| D-11 | ¿Qué proyecto y cuenta de facturación de Google Cloud? | Proyecto propio "Moto Panda Navegación" con clave única. **Aprobada (opción A) el 2026-12-04**: separado del proyecto de Firebase (no pasar Firebase a Blaze); lo crea el dueño siguiendo §12 |
| D-12 | ¿Pantalla de banderas y métricas en el Panel? | Mínima, solo super administrador, en la Etapa 8. **Aprobada (opción A) el 2026-12-04**: tablero del super administrador (interruptor global, tope y gasto estimado del mes) y ficha de flotilla (`DetalleTenantView`: interruptor, tope, conductores con su interruptor y sus rutas). Antes de la Etapa 8, los interruptores se cambian en la base de datos a pedido del dueño. Las flotillas no ven ni controlan nada (opción C, futura) |
| D-13 | ¿Voz encendida por defecto? | ~~Sí (opción A, 2026-12-04)~~. **Revisada el 2026-12-07: opción B, apagada por defecto**, con un botón en el mapa para encenderla; la app recuerda la elección de cada conductor. Motivo del dueño: en México casi ninguna calle tiene letrero, y la voz dice nombres de calles (no se pueden quitar solo esos) |
| D-14 | ¿Presupuesto de la prueba de concepto? | ≤ 50 destinos reales (dentro de los 1,000 gratis); el resto con el simulador sobre ruta existente. **Aprobada (opción A) el 2026-12-04**, con las condiciones de la Etapa 1 ("Condiciones del dueño") |
| D-15 | Las correcciones sin commit de `spec-040` (4 archivos modificados y 1 prueba nueva: Maps sin "¿Quieres salir de la navegación?", avisos de llegada que nunca salían, avisos que pedían alarma exacta) | Dos commits en `spec-040`, sin descartar ninguna; la rama nueva parte de ahí. Pruebas verdes el 2026-12-04: 103 de JavaScript y 8 de Android. **Aprobada (opción A) el 2026-12-04; sin ejecutar**: commit 1 = Maps (`NavAppsPlugin.java` + prueba), commit 2 = avisos (`avisosViaje.js`, `avisosViaje.test.js`, `package.json`). Prueba en teléfono antes de subir la 1.5 (junto con P-10) |
| D-16 | Nombre de la rama: el encargo pide `feature/smart-driver`; el repositorio usa `spec-0XX` | `feature/smart-driver`, como pide el encargo. **Aprobada (opción A) el 2026-12-04**: en `panda_expess` e `inDriver`, desde `spec-040` después de los commits de D-15 |
| D-17 | ¿Qué RAM mínima pide Moto Panda para el mapa integrado? | **Aprobada (opción A) el 2026-12-07: 4 GB nominales, solo para el mapa integrado**, ajustable desde el servidor sin publicar app (RN-19, §8.6). Un conductor por debajo navega con Maps/Waze y todo lo demás le funciona igual |
| D-18 | ¿Se prueba en un teléfono de 2 GB antes de la calle (P-05)? | **Aprobada (opción C) el 2026-12-07: no.** P-05 pasa a la beta. Antes de la beta se pregunta a los repartidores el modelo de su teléfono; si alguno es de gama baja, ese teléfono es la prueba |
| D-19 | ¿Encabezado `Idempotency-Key` (RN-35)? | **Aprobada (opción A) el 2026-12-07: no.** El reintento se reconoce por el estado (RN-32); sin cambios en la app y protege también a la 1.5.1 |
| D-20 | ¿Cuándo se despliega la Etapa 2? | **Aprobada (opción A) el 2026-12-07:** en cuanto esté programada y probada, con una orden "ejecuta" aparte para el despliegue, seguido de un envío de prueba con la 1.5.1. Arrastra el commit `55a91d8` (versión mínima de la app), que llega apagado (`CONDUCTOR_VERSION_MINIMA=0`) |
| D-21 | ¿`aceptar` también reconoce el reintento? | **Aprobada (opción A) el 2026-12-07: sí** (RN-36). No estaba en la versión 1.0 de la spec |
| D-22 | ¿La POC sigue después de la Etapa 1? | **Aprobada (opción A) el 2026-12-07: sí**, como herramienta de pruebas (compilación `.poc`, tope de 50). La app real recibe el puente completo pero no puede pedir rutas (`NO_DISPONIBLE`) hasta que la Etapa 4 conecte la autorización del servidor |
| D-23 | ¿Qué permisos que agrega el SDK se quitan? | **Aprobada (opción A) el 2026-12-07:** `ACCESS_BACKGROUND_LOCATION` (D-03) y `WRITE_EXTERNAL_STORAGE`, con `tools:node="remove"`. Se conservan Bluetooth, red y Wi-Fi, vibrar y `READ_GSERVICES`, que no son peligrosos. Condición cumplida: una ruta simulada en la POC después de quitarlos (ruta 7, §19.2) |
| D-24 | ¿Dónde se guarda la elección de voz? | **Aprobada (opción A) el 2026-12-07: en el teléfono**, no en el servidor. Apagada de fábrica (RN-52) |
| D-25 | ¿Cuánto control de gastos entra en la Etapa 4? | **Aprobada (opción A) el 2026-12-07:** interruptores, registro de cada solicitud y dos topes: 3 por tramo y 50 por conductor al día. El tope mensual global y de flotilla y la pantalla del Panel quedan en la Etapa 8; mientras, el freno final es la cuota diaria de Google Cloud |
| D-26 | ¿Cómo se instala la app real con el mapa para probarla? | **Aprobada (opción A) el 2026-12-07:** se desinstala la 1.5.1 de Play del teléfono del dueño y se instala la de desarrollo por USB (mismo paquete; la firma de Play impide instalar encima). Volver = desinstalar y bajar de Play |
| D-27 | ¿Cuándo sube el servidor de la Etapa 4? | **Aprobada (opción A) el 2026-12-07:** primero el servidor, programado, probado y desplegado con migraciones de solo agregar; luego se encienden en la base solo el interruptor global y el conductor de prueba; después la app. Motivo: diagnóstico más rápido (producción no tiene usuarios todavía) |
| D-28 | ¿Los botones quedan a la vista con el mapa abierto? | **Aprobada (opción A) el 2026-12-07; vigente en la Etapa 4. En la Etapa 5 la reemplaza D-34 (D-37)** (la franja queda tapada por la barra inferior de la app). Decía: arreglo mínimo en la Etapa 4. Con el mapa abierto, la parte de abajo empieza con una franja fija: hacia dónde va, el botón de acción del tramo ("Ya llegué…", "Entregué al vendedor"), "Detener navegación" y "Voz". La barra morada de Moto Panda (logo, nombre, "En línea") y las tarjetas de monedero y viajes se ocultan mientras el mapa está abierto. La Etapa 5 lo pule |
| D-29 | ¿Cómo se ve quién es el conductor con el mapa abierto? | **Aprobada (opción A) el 2026-12-07:** solo un círculo flotante con sus iniciales encima del mapa, arriba a la derecha, a 16 dp del borde superior (§5.6). Sin barra ni franja propia. Al principio iba debajo del encabezado verde de Google; con el encabezado apagado (D-32) sube hasta arriba. **Solo Etapa 4:** en la Etapa 5 el círculo nativo se quita y las iniciales van en la tira del menú de arriba (D-35) |
| D-32 | ¿Se quita del mapa la franja verde de la vuelta y el cuadro de "Luego"? | **Aprobada el 2026-12-07:** sí, con el interruptor oficial de Google (`setHeaderEnabled(false)`), para un mapa limpio como el de las apps de viajes. Se van también los avisos que Google pone en esa franja. Se quedan los botones de Google (brújula, recentrar, reportar), el cuadro de tiempo y distancia, el logotipo y la voz apagada por defecto (D-13). **Rechazado:** avisar al conductor que encienda la voz, o encenderla sola; con la voz apagada se guía solo con la línea azul. Se descartó quitar solo el cuadro de "Luego" |
| D-33 | ¿Qué muestra la pantalla del viaje ya aceptado? | **Aprobada el 2026-12-07:** lo mínimo, porque las direcciones y el pago ya se leyeron al aceptar. Arriba, el número de orden y "Pago estimado" (lo que gana el viaje), sin el letrero de estado ("En recogida"…). Se quitan las filas de recogida y entrega con sus direcciones. Se queda lo que hay que hacer con el dinero en ese tramo (adelantar al vendedor, cobrar al comprador o al vendedor, con su desglose en el regreso). El contacto va en una sola fila: solo el primer nombre del destinatario, sin icono ("Verónica Aguilar Ruiz" → "Verónica"; "María José" → "María"), siempre completo: si no cabe, la letra se hace más chica, nunca se corta con "…"; a su derecha WhatsApp y Llamar solo con icono (nombre oculto para TalkBack); en el regreso dice "Vendedor" y llaman al vendedor; sin teléfono no hay botones, sin nombre dice "Destinatario". La dirección del tramo en que va aparece en letra pequeña ("Vas a: …") solo cuando eligió "Conozco el camino" o el mapa no pudo abrirse: en esos casos no hay mapa en pantalla. El estado se lee en el botón principal y, con el mapa abierto, en la franja. Los botones de abajo siguen con texto por ahora |
| D-34 | ¿Cómo se acomodan los controles con el mapa abierto, si la barra inferior tapaba el botón de la franja? | **Aprobada el 2026-12-07:** la franja fija de D-28 se vuelve un panel deslizable con dos posiciones. **Semi oculto** (con el que empieza al abrir el mapa): una rayita para jalar con una flecha ˄/˅, el renglón del destino ("Estás yendo al punto de recogida", la dirección corta y los minutos que faltan; D-44) y el deslizable que toca ("Llegué a la recogida", "Iniciar viaje a la entrega", "Entrega concluida", "Entregué al vendedor"; D-38, D-39), siempre a la mano. **Abierto:** además la dirección, "Detener navegación", "Voz", el dinero, el contacto (WhatsApp y Llamar), "Cancelar viaje" cuando aplica, "El comprador no pagó" en la entrega contra entrega, y el lugar para opciones futuras. Se mueve arrastrando con el dedo o con la flecha; soltado a medio camino va a la posición más cercana, o a la que apunta si se lanza rápido. La flecha dice "Abrir panel" o "Bajar panel" a TalkBack. Mientras el mapa está abierto se oculta la barra inferior de la app (Inicio, Envíos, Monedero, Perfil), como en Uber o DiDi; vuelve al cerrar el mapa. Va en la Etapa 5 (D-37), encima del mapa de fondo (D-35): el panel se encima y el mapa recorre su logotipo y botones con `setPadding`; ya no encoge el mapa. **Con el mapa de fondo no hay franja arriba** (la de D-28 desaparece): los controles de la guía viven solo en el panel, la acción del tramo en la parte visible y "Detener navegación" y "Voz" en la abierta, así el mapa gana toda la parte de arriba (aprobado el 2026-12-07). Sin mapa integrado, la pantalla no cambia |
| D-35 | ¿Dónde vive el mapa de Google? | **Aprobada el 2026-12-07:** de fondo, a pantalla completa, todo el tiempo que el conductor está en línea en la pestaña Inicio, con o sin viaje; sin viaje lo sigue. Mapa limpio: sin encabezado, sin cuadro de tiempo y kilómetros y sin globitos (§5.6). Menú de arriba deslizable hacia abajo (semi oculto: iniciales, "En línea", rayita; abierto: logo, nombre, monedero, viajes disponibles) y menú de abajo deslizable hacia arriba (semi oculto: "Viajes disponibles N", recargar, rayita; abierto: la lista), los dos con el dedo o con un botoncito, como D-34. **Revisada por D-40 (2026-12-08):** sin viaje, el menú de abajo con la lista se quita y las ofertas llegan de una en una en la ficha flotante. Con viaje, abajo va el panel del viaje. La barra inferior se queda sin viaje y se oculta con viaje; Monedero y Perfil, a pantalla completa encima. Página transparente encima del mapa con reparto de toques (§8.1); el círculo nativo se quita. Fuera de línea, teléfono no apto o interruptor apagado: sin mapa de fondo, como en la Etapa 4. Motivo: el mapa sin ruta no pide destinos; condición de medir su costo (§10.1) y la batería en una hora en línea (§19.4) |
| D-36 | ¿Cómo empieza cada tramo con el mapa de fondo? | **Aprobada el 2026-12-07:** deslizando con el dedo de izquierda a derecha, tipo Uber, en cada tramo. **Revisada por D-39 (2026-12-08):** la recogida ya no tiene deslizable de inicio ("Iniciar viaje" se quita): la pregunta sale al aceptar; la entrega empieza con "Iniciar viaje a la entrega" (antes "Ir a la entrega") y el regreso con "Regresar con el vendedor". Luego la pregunta en la página: "¿Continuar con la navegación o seguir por tu cuenta?" (reemplaza los botones "Iniciar navegación" y "Conozco el camino"; RN-05). "Por tu cuenta" deja un pin en el destino. "Cancelar viaje" está disponible desde el principio, abajo de todo en el panel abierto (opción B: no obliga a fingir que empezó el viaje para cancelarlo). **Mapa a la vista (aprobado el 2026-12-07):** al completar un deslizable y al contestar la pregunta, la pregunta desaparece de inmediato y el panel del viaje y el menú de arriba bajan a semi ocultos; mientras se pide la ruta, la parte visible del panel dice "Abriendo el mapa…"; si la ruta falla, el panel se abre solo para mostrar Maps o Waze (§7.4). Sin mapa integrado, sin deslizable: la pantalla de la Etapa 4 es la red de seguridad (§7.4). Cada deslizable lleva su color (D-42) y flechas en movimiento (D-43) |
| D-37 | ¿En qué orden y en qué etapa entran los cambios de interfaz? | **Aprobada el 2026-12-07:** la Etapa 4 se cierra con los cambios 1 a 5 y el 7 del lote (D-29 a D-33 y el primer nombre). La Etapa 5 lleva el mapa de fondo (D-35), el panel deslizable ya encima del mapa (D-34) y deslizar y preguntar (D-36), programados en ese orden, para no programar dos veces el panel. Si algo sale mal, apagar el interruptor regresa la pantalla de la Etapa 4 |
| D-38 | ¿Hace falta marcar la llegada y luego terminar? | **Aprobada el 2026-12-07:** no. El objetivo de la app es el seguimiento del viaje y sus rutas, no el control de entregas ni de cobros (el conductor compra su saldo por adelantado). **Entrega (opción A):** se quitan "Ya llegué a la entrega" y "Completar entrega"; queda solo el deslizable **"Terminar entrega"**; la llegada la anota el GPS en silencio a 20 m y, si no, la app la manda al deslizar antes de `ENTREGADO`. **Recogida (opción A):** se quita "Ya llegué a la recogida"; el deslizable **"Ir a la entrega"** quiere decir "ya recogí"; la llegada la anota el GPS en silencio a 50 m (nuevo: la spec 040 la dejaba solo con botón) y, si no, la app la manda al deslizar. Lejos del punto, deslizar abre la confirmación con la distancia de la spec 039 (lejos = a más de 30 m, D-45). **"El comprador no pagó" (opción A):** se queda, en el panel abierto todo el tramo de la entrega, solo contra entrega; el regreso no cambia. La llegada se registra `GEOCERCA` o `BOTON`, como hoy, y el Panel sigue mostrando los mismos estados. Sin mapa integrado, lo mismo con botones normales. Sin cambios en el servidor: las APKs viejas siguen con sus botones. Se descartó quitar el paso también en el servidor (se perdía la hora y el lugar de llegada y había que desplegar). **Revisada por D-39 (2026-12-08):** la recogida vuelve a tener llegada explícita ("Llegué a la recogida") y "Ir a la entrega" pasa a ser "Iniciar viaje a la entrega"; "Terminar entrega" pasa a ser "Entrega concluida". La entrega sigue sin "Ya llegué a la entrega" |
| D-39 | ¿Cómo queda el flujo del conductor con el mapa de fondo, tipo DiDi? | **Aprobada el 2026-12-08 (cambio 12 del lote):** 1) **Al aceptar**, en cuanto el servidor confirma, sale directo la pregunta "¿Continuar con la navegación o seguir por tu cuenta?"; se quita el deslizable "Iniciar viaje". 2) Desde que contesta, el deslizable **"Llegué a la recogida"**, a cualquier distancia (lejos, confirmación de la spec 039): pasa a `ARRIBADO` (`BOTON`, o nada si el GPS ya la anotó a 50 m), detiene la guía y borra los destinos; el mapa sigue de fondo. 3) Mientras le dan el paquete (2–3 min), el deslizable **"Iniciar viaje a la entrega"**: `EN_CAMINO` y otra vez la pregunta (RN-00 se mantiene). 4) En la entrega, solo el deslizable **"Entrega concluida"** (llegada por GPS a 20 m en silencio o `BOTON` al deslizar). Contra entrega, cancelar, regreso y el respaldo de Maps/Waze no cambian. Sin mapa integrado, la misma secuencia y nombres con botones normales, sin pregunta. La pregunta pendiente se guarda en el teléfono y vuelve a salir si la app se cierra. Servidor sin cambios ni deploy; APKs viejas intactas. Efecto aparte: casi desaparece el caso de pedir el mapa a la recogida después de una llegada por GPS (el servidor solo autoriza esa ruta en `TOMADO`) |
| D-40 | ¿Cómo ve el conductor los viajes disponibles con el mapa de fondo? | **Aprobada el 2026-12-08 (cambio 13 del lote):** de **uno en uno**, para dejar el mapa a la vista (motociclistas y mandados). **Ficha:** flotante unos 8 dp arriba de la barra inferior (Envíos, Monedero, Perfil), las 4 esquinas redondeadas, margen a los lados; muestra compacto lo de la tarjeta de hoy: pago, de dónde a dónde (colonias), distancia y si es contra entrega. **Tocar** cualquier parte = acepto, al instante, sin confirmar (sigue la pregunta de D-39). **Deslizar hacia la izquierda** = no me interesa: se manda el rechazo que ya existe (`POST /conductor/pedidos/{id}/rechazar`, no penaliza, spec 020 RN-07) y entra la siguiente; no se le vuelve a ofrecer salvo que sea el único libre en la última ronda (020 RN-05). Se descartó derecha porque en esta app deslizar a la derecha confirma ("Llegué a la recogida", "Entrega concluida"). **Cola:** la que ya manda el servidor, el envío que más lleva esperando primero (026 RN-08); el servidor sigue ofreciendo cada envío a todos los libres a la vez y gana el primero que toca (020 RN-01); se descartó por ahora el reparto uno por uno desde el servidor (por cercanía y turnos), que puede llegar después sin cambiar la ficha. **Tiempo:** barrita en la orilla de la ficha que se vacía en los 45 s de la oferta (020 RN-03); al vencer entra la siguiente. **Más en cola:** un "+N" pequeño en una esquina, sin lista. **Otro la ganó:** la ficha se cambia por la siguiente sin mensaje de error (020 RN-08). **Sin ofertas:** no hay ficha. **Detalles:** toque = sin moverse más de ~10 px; soltar antes de la mitad regresa la ficha; la ficha no acepta toques en sus primeros ~0.6 s (para no aceptar una que acaba de reemplazar a otra); la ficha es zona de la página, no del mapa (§8.1); sin saldo, la ficha se ve y al tocarla avisa que recargue, como hoy; el sonido y la vibración salen cuando entra una ficha, no por cada oferta. **Sin mapa integrado** (teléfono no apto o interruptor apagado) se queda la lista de hoy, como red de seguridad. La pestaña **"Envíos"** se queda con la lista completa. Servidor sin cambios ni deploy |
| D-41 | ¿Qué solicitudes gastan los topes por tramo y por día? | **Aprobada el 2026-12-08:** solo las autorizadas que Google cobró (`OK`, `NO_ROUTE_FOUND`, `ROUTE_CANCELED`) o que aún no tienen resultado. Las que la app reporta sin cobro (`NO_PEDIDA` y los demás errores) no cuentan, para que un fallo del teléfono no deje al conductor sin mapa. Ajusta RN-45; solo cambia el servidor |
| D-42 | ¿Cómo distingue el conductor un deslizable de otro? | **Aprobada el 2026-12-08 (pruebas en campo):** con un color por deslizable: "Llegué a la recogida" azul `#0369a1`, "Iniciar viaje a la entrega" morado `#5b21b6`, "Entrega concluida" verde `#15803d` y "Regresar con el vendedor" naranja `#c2410c`. La flecha del círculo toma el color del botón. Tonos oscuros para leer la letra blanca bajo el sol; sin rojo ni amarillo. El color viaja con la acción (`accionDeCabeza`). "Entregué al vendedor" sigue verde. Solo la app (1.6); servidor y APKs viejas sin cambios (§7.4) |
| D-43 | ¿Cómo sabe el conductor que el botón se desliza? | **Aprobada el 2026-12-08 (pruebas en campo):** las flechas se mueven solas hacia la derecha: la del círculo da un empujoncito cada segundo y medio y tres flechitas ››› junto al círculo se encienden en secuencia. Se detienen al arrastrar, con "Abriendo el mapa…" y al completarse; quietas con "Quitar animaciones". Solo `transform` y `opacity`. TalkBack sin cambios. Solo la app (1.6) (§7.4) |
| D-44 | ¿Cómo sabe el conductor a dónde va y cuánto le falta, sin perder pantalla? | **Aprobada el 2026-12-08 (pruebas en campo):** en un renglón de la parte visible del panel del viaje, donde antes decía "Vas a la recogida", sin hacer más alto el panel. Izquierda: "Estás yendo al punto de recogida", "Estás yendo al punto de entrega" o "Estás regresando con el vendedor" y la dirección corta (calle, número, colonia; "…" si no cabe). Derecha: minutos enteros en grande ("4 min"… "Menos de 1 min") y kilómetros chiquitos. Datos del aviso `distanciaRestante` que el mapa ya manda (60 s / 100 m) y de la dirección del envío: sin costo ni cambios en el servidor. Sin ruta, solo frase y dirección. Se descartaron la pastilla flotante arriba del mapa (tapa mapa y vueltas) y los medios minutos (más avisos por poco) (§7.4) |
| D-45 | ¿Desde qué distancia se pregunta "¿Ya llegaste?" al deslizar o tocar la llegada? | **Aprobada el 2026-12-08 (pruebas en campo):** a más de **30 m** del punto, en la recogida y en la entrega (antes 15 m y 20 m, spec 039 D3). Parado en el punto, la app decía que faltaban 13 a 15 m: el GPS del teléfono se equivoca de 5 a 20 m en la ciudad, Google pega la flecha a la calle (en el mapa se ve en el punto, la app mide con el GPS crudo) y el punto suele estar dentro del predio. Vale con y sin mapa integrado. La llegada automática a 20 m de la entrega (039 RN-09) y la anotación en silencio a 50 m de la recogida no cambian. Se descartaron por ahora usar la precisión del GPS de cada lectura (opción B) y confiar en el aviso de llegada de Google (opción C; no llegó en la ruta real #4, se revisa en la Etapa 6). Solo la app (1.6); servidor sin cambios |
| D-46 | ¿Dónde muestra la app las licencias del Navigation SDK que Google exige (§5)? | **Aprobada el 2026-12-08:** en **Perfil**, un renglón discreto "Licencias" entre "Cerrar sesión" y "Eliminar mi cuenta", que abre una pantalla propia con título y flecha para regresar. La ven todos los conductores, con o sin mapa integrado, porque el SDK va dentro de la app para todos. Muestra primero el `NOTICE.txt` y después el `LICENSE` (≈ 2.9 MB) cargado por partes conforme baja el conductor, para no trabar teléfonos modestos. Los dos archivos se copian del `.aar` de la versión del SDK en uso con un paso de la compilación (no se pegan a mano), así que funcionan sin internet y se actualizan solos al cambiar de versión. Se descartó una sección "Acerca de" con versión, términos y licencias juntos (opción B). Solo la app (1.6); servidor y Panel sin cambios |
| D-47 | ¿Qué es "Estilos de Moto Panda" en la Etapa 5? | **Aprobada el 2026-12-08:** un repaso de las piezas nuevas de las Etapas 4 y 5 (ficha de ofertas, panel deslizable, pregunta de navegación, franja, tarjeta del viaje, deslizables, renglón del destino y Licencias) para que se vean como el resto de la app, sin diseño nuevo ni cambio de funcionamiento. Cinco ajustes: 1) precios y títulos con la letra de la marca (`--font-titulo`, Outfit): el pago de la ficha, el título de la pregunta, los minutos del renglón del destino y el título de Licencias; 2) sombras con el tono morado de la app (`--shadow-tarjeta`, `--shadow-flotante`) en lugar de gris o negro en la ficha, el panel, la pregunta y la franja; 3) esquinas de 28 px, como las tarjetas de siempre, en la ficha (antes 20), el panel y la pregunta (antes 24); los botones siguen en 16; 4) colores de la paleta: el aviso de dinero de la ficha ("Debes entregar $X al recoger"; antes texto café anaranjado) como la pastilla amarilla de la lista de envíos (`.order-advance`), y la línea de Licencias en `--color-border`. En el repaso se le llamó por error "aviso de saldo" y se propuso rojo; al programar se vio que es el aviso de dinero por adelantar y se igualó a la lista, porque en rojo parecería un error; 5) el "+N" y el aviso de dinero de la ficha a 14 px (antes 12), legibles al sol en 5". Se dejan a propósito los colores de los deslizables de D-42 (más oscuros que la paleta para que se lea la letra blanca) y el verde de WhatsApp (color de su marca). Se descartaron pintar el mapa de Google con colores de la marca (opción A; se revisa después de la beta) y darlo por hecho sin repaso (opción C). Solo la app (1.6) |
| D-48 | ¿Cómo se mantiene en línea un conductor con la app cerrada, y cómo coinciden el celular y el Panel? | **Aprobada el 2026-12-08:** hasta la 1.6, sin viaje, la app solo mandaba la ubicación con la app en pantalla; a los 10 min el servidor lo desconectaba (019, RN-04), el teléfono seguía mostrando "en línea" (lo guardaba en el teléfono y nunca preguntaba) y había que apagar y prender para volver a salir en el Panel; tampoco le llegaban avisos de viajes nuevos. **En línea siempre** (019, RN-09): el servicio en primer plano corre desde que se pone en línea, con la notificación fija "Estás en línea · Recibiendo viajes", y sigue mandando ubicación y señal de vida aunque esté quieto; solo se apaga al ponerse fuera de línea o cerrar sesión. **Fuera de línea, GPS apagado del todo**, aunque la app esté abierta. **Mismo estado en los dos lados** (019, RN-10): `conductor_estado.motivo_desconexion` (`MANUAL`, `INACTIVIDAD`, `CIERRE_SESION`; migración de solo agregar) y `conexion` en `GET /conductor/me` (013); al abrir y al volver, la app toma el estado del servidor y, si fue por `INACTIVIDAD`, muestra "Te desconectamos por falta de señal" con "Conectarme" (no se reconecta sola, a pedido del dueño). Push `ConductorDesconectadoPorInactividad` al desconectarlo (018, RN-04). Los 10 min del servidor no cambian. Requiere deploy; APKs viejas intactas. Riesgo: batería en línea, se mide en la hora de prueba de la Etapa 5. Prueba en la calle: 30 min quieto con app cerrada y pantalla apagada, en línea en el Panel todo el tiempo |
| D-49 | ¿Cómo se entera el conductor de un viaje nuevo con la app cerrada? | **Aprobada el 2026-12-08:** hasta la 1.6 el push de `PedidoDisponible` salía en el canal por defecto de Android (sonaba pero no flotaba) con "Pedido 123 listo para tomar". Ahora: canal propio "Ofertas de viaje" de importancia máxima (flota arriba, suena, vibra, se ve con la pantalla bloqueada), prioridad alta, vida de 45 s (nunca llega tarde), uno solo a la vez (el nuevo reemplaza al anterior), texto "Nuevo viaje · $45 · 2.3 km a la recogida" (018, RN-04b). Al tocarlo abre Inicio con esa oferta primero en la ficha; si ya no existe, abre sin error. Al abrir la app se limpian los avisos de ofertas. Con la app en pantalla no sale (avisa la ficha). Con la app cerrada Android no deja quitar el aviso cuando otro gana el viaje; lo cubren los 45 s y la limpieza al abrir. Sin pantalla completa tipo llamada (Play la reserva a llamadas y alarmas). Requiere deploy (mismo que D-48); APKs viejas siguen con el canal por defecto (020) |
| D-50 | ¿Qué queda de la Etapa 6 (detección de llegada)? | **Aprobada el 2026-12-08 (opción A):** solo un filtro: la llegada en silencio de D-38 cuenta únicamente lecturas con precisión ≤ 25 m (§9, RN-11b); hoy aceptaba hasta 500 m y una lectura mala podía anotar una llegada falsa en el Panel. Se descartan el detector completo (`deteccionLlegada.js`, permanencia de 5 s, histéresis, parámetros desde el servidor), `DETECTADA` y `llegada_detectada_en` (§11.2), `llegadaSdk` y el panel compacto en movimiento: D-38, D-39 y D-45 ya los hicieron innecesarios. Se descartaron también cerrar la etapa sin cambios (B) y hacerla completa (C). Solo la app (1.6); servidor sin cambios |
| D-51 | ¿Qué queda de la Etapa 7 (botones operativos)? | **Aprobada el 2026-12-09 (opción A):** nada por programar. Los deslizables de D-38 y D-39 ya hacen lo que pedía: "Llegué a la recogida", "Iniciar viaje a la entrega", "Entrega concluida" y "El comprador no pagó" (solo contra entrega), cada uno esperando la respuesta del servidor y con botones normales sin mapa integrado. D-07 y D-08 quedaron superadas por D-38, D-39 y D-45. Los dos caminos sin probar en la calle con la 1.6 ("El comprador no pagó" y regreso al vendedor) pasan a la prueba cerrada en lugar de frenar la subida. Se descartó una salida a la calle dedicada antes de subir (opción B) |
| D-52 | ¿Cuándo se piden los términos de Google? | **Aprobada el 2026-12-11 (prueba cerrada):** la 1.6.0 de Play no mostraba el mapa de fondo al instalarla: `mapaFondo` exige los términos aceptados y la app solo los pedía al iniciar la navegación de un viaje, así que el conductor nuevo veía la pantalla de antes hasta su primer viaje (con la APK de pruebas ya estaban aceptados y no se notó). Ahora la app los pide en cuanto el mapa de fondo debería aparecer (en línea, en Inicio), con la ventana oficial de Google, una vez por apertura; al aceptar aparece el mapa. Si no acepta, pantalla sin mapa y se vuelve a pedir en la siguiente apertura o al navegar (RN-51). Se pide al estar en línea y no al tocar "Conectarse" porque con D-48 el conductor queda en línea y no vuelve a tocarlo. Solo la app (1.6.1, versión 9); el servidor no cambia |
| D-53 | ¿Se autoriza la ruta si el GPS ya anotó la llegada en silencio? | **Aprobada el 2026-12-11 (prueba cerrada):** sí. El servidor solo autorizaba la recogida en `TOMADO` y la entrega en `EN_CAMINO`; con la llegada en silencio (D-38, RN-10b) el pedido pasa a `ARRIBADO` o `ARRIBADO_A_ENTREGA` sin que el conductor lo vea, y al tocar "Iniciar navegación" respondía 422 (en la prueba: un envío con la recogida a menos de 50 m de donde se aceptó). Ahora la recogida se autoriza en `TOMADO` o `ARRIBADO` y la entrega en `EN_CAMINO` o `ARRIBADO_A_ENTREGA` (§11.4); el regreso igual. Los topes (RN-45) cuentan igual. Solo el servidor; la app ya pide el tramo correcto en esos estados |
| D-54 | ¿Con qué número abre WhatsApp el botón del contacto? | **Aprobada el 2026-12-13 (prueba cerrada):** con la lada de México. La app armaba `https://wa.me/` con los 10 dígitos tal cual (`4613581090`) y WhatsApp los leía como otra lada ("+46 13 58 10 90", Suecia: "no existe en WhatsApp"). Ahora el enlace lleva solo dígitos y `52` adelante cuando son 10 (`https://wa.me/524613581090`); si ya trae `52` (12 dígitos) o el `521` de los celulares viejos (13), se deja igual. Misma regla que `TelefonoMexicano` del servidor. Aplica al comprador y al vendedor del regreso (D-33). "Llamar" (`tel:`) no cambia: marca bien con 10 dígitos. Se descartó cambiar el formato del teléfono en el servidor: afectaría al Panel, la app de clientes y los avisos, y no evita publicar app. Solo la app (1.6.2, versión 10); el servidor no cambia |
| D-30 | ¿Qué sentido tiene "Abrir en Google Maps / Waze" con mapa integrado? | **Aprobada (opción A) el 2026-12-07:** solo como respaldo cuando el mapa integrado no pudo abrirse en ese tramo (RN-07). La tarjeta ofrece dos opciones claras: "Iniciar navegación" y "Conozco el camino". Se descartó dejarlo siempre visible (competía con las dos opciones y sacaba al conductor de la app) y quitarlo del todo (sin salida si el mapa falla) |
| D-31 | ¿"Ya llegué" junto a "Iniciar navegación" y "Conozco el camino"? | **Aprobada (opción A) el 2026-12-07:** no. Primero se elige cómo ir, después aparece el botón de llegada (RN-08). Evita leer el final del tramo antes de empezarlo y el toque accidental; el caso "ya estoy aquí" cuesta un toque más ("Conozco el camino"). Se descartó mostrar "Ya llegué" solo cerca del punto: eso es la detección de la Etapa 6 y la spec 039 mostró que exigir cercanía atora al conductor cuando falla el GPS |

---

## 18. Plan por etapas

Cada etapa: autorización previa, commit propio, sin deploy ni publicación. No se avanza sola a la
siguiente.

### Etapa 0 — Auditoría y SPEC *(terminada el 2026-12-04)*

- **Archivos:** `specs/tenant/041-smart-driver.md`.
- **Criterios:** spec actualizada; decisiones listadas; sin código funcional.
- **Rollback:** restaurar la versión 0.1 desde el historial del editor (la spec aún no está en git).

### Etapa 1 — Prueba de concepto *(terminada el 2026-12-07; resultados en §19)*

- **Objetivo:** probar el SDK dentro de la `MainActivity` de Capacitor con destinos de prueba, sin
  operaciones de negocio.
- **Archivos:** `android/app/build.gradle`, `android/build.gradle`, `variables.gradle`,
  `AndroidManifest.xml`, `MainActivity.java`, nuevo `NavegacionPlugin.java` (P-02: Java, no
  Kotlin), `res/layout/activity_main.xml` (contenedor), una pantalla de prueba en Vue que solo existe
  en la compilación `.poc` (`src/poc/`, `npm run android:poc`).
- **Verifica:** P-01 a P-09 (§19), mapa visible, iniciar, cambiar destino, detener, reanudar sin
  cobro, botón propio, rotación sin nueva solicitud, memoria y batería en un teléfono de 2 GB y uno
  de gama media, manifiesto final y tamaño del AAB.
- **Criterios:** compila con Capacitor 8; navega en dos teléfonos; el manifiesto final solo agrega lo
  aceptado; ≤ 50 destinos facturables en total; informe con medidas.
- **Riesgos:** R-02, R-03, R-07, R-10, R-11.
- **Condiciones del dueño (D-14, 2026-12-04):**
  1. Antes de la primera ruta, verificar en Google Cloud la facturación, que el SDK esté habilitado,
     la cuota diaria y que la cuota gratuita del mes esté disponible.
  2. Máximo **50 rutas reales** en toda la prueba; todo lo demás con el simulador sobre una ruta ya
     pedida, siempre que sea técnicamente posible.
  3. La app de prueba es independiente de la app de Play: otro paquete, no la reemplaza.
  4. No toca pedidos, conductores, créditos ni flotillas reales.
  5. Cada ruta pedida queda registrada (número, fecha y hora, destino, propósito, resultado) en el
     teléfono y en el informe de la etapa; un candado en la app impide pedir la ruta 51.
  6. Al llegar a 50 se detienen las pruebas con rutas reales.
  7. Sin voz ni sonidos propios de Moto Panda (solo la voz de Google).
  8. La pantalla de prueba respeta la elección por tramo: nada se pide sin tocar "Iniciar navegación".
  9. Para las pruebas en la calle, instrucciones paso a paso para el dueño con los resultados a
     observar.
- **Aislamiento (obligatorio):** compilación de depuración con `applicationIdSuffix ".poc"`
  (se instala junto a la 1.5 sin reemplazarla); pantalla de prueba accesible solo en esa
  compilación, sin iniciar sesión y **sin llamar a ningún endpoint de Laravel ni a Go**; destinos
  fijos de prueba; nada se sube a Play ni se despliega. El único efecto fuera del teléfono son los
  destinos cobrados por Google (≤ 50, dentro de los 1,000 gratis).
- **Rollback:** la rama no se fusiona; la 1.5 no cambia.

### Etapa 2 — Protección del backend

- **Objetivo:** RN-30 a RN-35.
- **Archivos:** `Tenant/Conductor/PedidoController.php`, `PedidoEstadoService.php`, pruebas Pest.
- **Pruebas:** dos `cambiarEstado` concurrentes (una transición, una fila, un evento); reintento con
  el mismo estado responde 200 sin efectos; `ENTREGADO` + `EN_REGRESO` simultáneos (solo uno);
  aceptación doble de dos pedidos; regresión de la 1.5.
- **Criterios:** pruebas verdes; ninguna respuesta cambia de forma.
- **Rollback:** revertir el commit; sin migraciones.
- **Resultado (2026-12-07):** programada en `PedidoController` (`aceptar`, `cambiarEstado`) y
  `PedidoEstadoService::liquidarConductor`, con 5 pruebas Pest nuevas en `ConductorAppTest`. Las
  pruebas Pest usan SQLite, que no bloquea filas, así que el bloqueo se comprobó aparte con MySQL
  local y 6 servidores atendiendo peticiones simultáneas: con el código anterior se reprodujeron
  las tres fallas (4 filas `ENTREGADO` del mismo pedido; `ENTREGADO` seguido de `EN_REGRESO`; un
  conductor con dos pedidos `TOMADO`); con el código nuevo, en tres rondas, siempre una sola
  transición, una sola fila y un solo pedido aceptado.

### Etapa 3 — Puente Java y Capacitor

- **Objetivo:** API completa de §8.2 y ciclo de vida de §8.3.
- **Archivos:** `NavegacionPlugin.java` (ya existe desde la Etapa 1) y clases de apoyo, `src/services/navegacion/Navegacion.js`
  (envoltura; en navegador no hace nada), pruebas JVM y de `node --test`.
- **Pruebas:** candado de solicitud; `estado()` evita solicitudes al remontar; eventos retenidos.
- **Criterios:** ninguna ruta se pide sin llamada explícita; la PWA sin errores.
- **Rollback:** bandera apagada; revertir commit.
- **Resultado (2026-12-07):** el puente conoce pedido y tramo, no pide ruta si el tramo ya la tiene
  viva, rechaza el doble toque (`EN_CURSO`) y guarda la voz en el teléfono, apagada de fábrica
  (RN-52). Candado: la app real responde `NO_DISPONIBLE` a toda solicitud de ruta hasta la Etapa 4;
  la POC conserva su tope de 50. Se quitaron `ACCESS_BACKGROUND_LOCATION` y
  `WRITE_EXTERNAL_STORAGE` del manifiesto combinado (D-23) y la clave pasó al manifiesto principal,
  desde `local.properties`. En JavaScript: envoltura con respuesta para el navegador y
  `telefonoApto` / `tramoDeEstado` en `src/utils/aptitudNavegacion.js`. Pruebas: 7 JVM
  (`ReglasNavegacionTest`) y 11 de `node --test`; las 117 de JS y 8 de Android anteriores siguen
  verdes. En el teléfono (rutas 7 y 8 de §19.2): Detener → Reanudar no pidió ruta; la voz enciende y
  apaga. La ruta 8 se pidió porque la POC se cerró desde recientes entre medio: con `QUIT_SERVICE`
  el SDK suelta la ruta y volver a iniciar cuesta una nueva (esperado; Etapa 9).
- **Pendiente para la Etapa 5:** con el mapa arriba, los botones de la POC quedan abajo y hay que
  deslizar para alcanzarlos; en la app real los controles del conductor se ven sin deslizar.

### Etapa 4 — Navegación opcional

- **Objetivo:** "Iniciar navegación" y "Conozco el camino" por tramo; detener y reanudar; términos;
  autorización mínima del servidor (§11.4) y bandera efectiva (§11.3), para que ningún conductor real
  use el SDK sin registro.
- **Archivos:** `ActiveTripCard.vue`, `useTripNavigation.js`, `stores/trip.js`, migraciones aditivas,
  controlador nuevo de navegación, `AuthController.php`.
- **Criterios:** cada tramo decide por separado; detener no cambia el envío; RN-01 a RN-07.
- **Rollback:** bandera global apagada.
- **Parte 1, servidor (2026-12-07):** interruptores en `configuraciones_globales`,
  `configuraciones_tenant` y `conductores.navegacion_integrada`; tabla central
  `navegacion_solicitudes`; `navegacion_integrada` en el login y `GET /conductor/me`;
  `POST`/`PATCH /conductor/navegacion/solicitudes` con RN-43 a RN-45 (D-25). 19 pruebas Pest en
  `NavegacionTest`.
- **Parte 2, app — interfaz:** en cada tramo, "Iniciar navegación" (o "Reanudar navegación" si la
  ruta sigue viva) y "Conozco el camino"; "Abrir en Google Maps / Waze" solo si el mapa no pudo
  abrirse en ese tramo (D-30). El botón de llegada del tramo aparece solo después de elegir (RN-08,
  D-31). Con el mapa
  abierto: arriba, el mapa sin el encabezado de Google (D-32) y con el círculo del conductor hasta
  arriba a la derecha (D-29); abajo, la franja fija de D-28 y la tarjeta. La barra morada y las
  tarjetas de monedero y viajes se ocultan mientras el mapa está abierto. Limitación conocida: la
  barra inferior de la app tapa parte de la franja; la resuelve el panel de D-34 en la Etapa 5. La tarjeta del viaje aceptado es mínima (D-33): número de orden y "Pago
  estimado" arriba, sin letrero de estado ni direcciones; lo que hay que hacer con el dinero; una
  fila con el primer nombre del destinatario y los iconos de WhatsApp y Llamar; y "Vas a: …" solo tras "Conozco el
  camino" o un mapa que no abrió. Sin mapa integrado, la tarjeta es la de la 1.5 ("Navegar" con Maps o Waze).

### Etapa 5 — Interfaz del conductor

- **Objetivo:** la pantalla del conductor en línea sobre el mapa de Google (D-37), en este orden:
  1. Mapa de fondo con la página transparente encima y el reparto de toques (D-35, §8.1).
  2. Menús deslizables: el de arriba y el panel del viaje (D-34), con el dedo o con el botoncito.
     Sin viaje, en lugar de la lista, la ficha flotante con las ofertas de una en una (D-40).
  3. La pregunta de navegación al aceptar y deslizar en cada paso (D-36, D-39, §7.4); los menús
     bajan solos al deslizar y al contestar, y los controles de la guía pasan de la franja de arriba
     al panel (D-34). El flujo de la 1.6 (D-38, D-39): "Llegué a la recogida", "Iniciar viaje a la
     entrega" y "Entrega concluida", con la llegada a la entrega por GPS en silencio y la de la
     recogida como respaldo; también sin mapa integrado, con botones. Cada deslizable con su
     color (D-42) y flechas en movimiento (D-43). Arriba del deslizable, el renglón del destino con
     la dirección y los minutos que faltan (D-44).
  4. Estilos de Moto Panda: las piezas nuevas con la letra, sombras, esquinas, colores y tamaños de
     la app (D-47); y la pantalla "Licencias" en Perfil (D-46).
  5. Términos de Google antes del primer viaje (D-52, 1.6.1): si faltan, la app los pide en cuanto
     el mapa de fondo debería aparecer, para que el conductor recién instalado lo vea al conectarse.
- **Criterios:** nada tapa la flecha del conductor ni el logotipo de Google en ninguna posición de
  los menús; un toque fuera de los menús siempre mueve el mapa; mientras Google guía, nada de la app
  tapa la parte de arriba del mapa; sin ruta no se pide ningún destino
  (RN-01); el costo del mapa sin ruta medido en el informe de Google Cloud (§10.1); batería medida en
  una hora en línea (§19.4); legible en pantallas de 5".
- **Rollback:** interruptor apagado: vuelve la pantalla de la Etapa 4.

### Etapa 6 — Detección de llegada

- **Objetivo (reducido por D-50):** la llegada en silencio solo con lecturas de precisión ≤ 25 m
  (§9, RN-11b). El detector completo y `llegadaSdk` se descartan.
- **Pruebas:** con 24 m de precisión a 15 m de la entrega, anota; con 40 m de precisión o sin precisión,
  no anota; el envío de la ubicación al servidor no cambia.
- **Rollback:** volver a la regla de la 1.6 sin filtro (una línea).

### Etapa 7 — Botones operativos

- **Cerrada el 2026-12-09 sin programar (D-51):** la cumplen los deslizables de la Etapa 5 (D-38,
  D-39), ya probados en la calle. Equivalencias: "Confirmar llegada" → **"Llegué a la recogida"**;
  "Paquete recogido" → **"Iniciar viaje a la entrega"**; "Confirmar entrega" y "Cobré y entregué" →
  **"Entrega concluida"**; **"El comprador no pagó"** se queda en el panel, solo contra entrega. Cada
  deslizable queda ocupado hasta que responde el servidor; sin mapa integrado, la misma secuencia con
  botones.
- **Pendiente para la prueba cerrada (Etapa 11):** un envío contra entrega con "El comprador no pagó"
  y otro con regreso al vendedor, los dos caminos que la 1.6 aún no recorre en la calle.
- **Rollback:** bandera; la 1.5 sigue igual.

### Etapa 8 — Control de costos

- **Objetivo:** límites (§10.4), métricas (§10.5), pantalla mínima del Panel (D-12), cuota y
  presupuesto en Google Cloud (configuración manual del dueño).
- **Criterios:** un límite alcanzado ofrece Maps/Waze sin cortar una guía; las métricas cuadran con
  el informe de Google en ± 5 % a las 48 h.
- **Rollback:** bandera global.

### Etapa 9 — Estabilidad y recuperación

- **Casos:** sin internet, sin GPS, suspensión, proceso muerto, quitar de recientes, errores del SDK,
  rotación, pantalla dividida, modo oscuro, cancelación desde el Panel, doble toque.
- **Criterios:** tabla §8.7 cumplida; ninguna solicitud extra en el registro.

### Etapa 10 — Regresión

- **Verifica:** Laravel (Pest completo), Reverb, microservicio Go, PWA, Android 1.5 y 1.6 contra el
  mismo backend, flotillas reales con la bandera apagada.
- **Criterios:** sin cambios de comportamiento con la bandera apagada.

### Etapa 11 — Beta y Google Play

- **Objetivo:** APK y AAB 1.6 (8), bandera solo para los conductores de la beta, 12 conductores en la
  prueba cerrada, declaraciones de §13. Recorridos que deben hacer los testers: los de D-48 (en línea
  con la app cerrada, aviso de falta de señal), D-49 (aviso de viaje) y los dos caminos de D-51
  ("El comprador no pagó" y regreso al vendedor).
- **Criterios:** Play acepta la versión; 14 días sin incidencias graves; costo real dentro del
  presupuesto. Antes de la prueba cerrada se cumplen las pruebas que dejó la Etapa 1 (§19.4).
- **Rollback:** pausar el lanzamiento en Play y apagar la bandera global; Play no permite bajar el
  `versionCode`.

## 19. Etapa 1: resultados e informe

Prueba de concepto del 2026-12-06 y 2026-12-07 en `panda_expess`, rama `feature/smart-driver`:
commits `85261a6` (SDK 8.1.0 y compilación `.poc`) y `853d401` (puente Java y pantalla de prueba).
Teléfono: Xiaomi 2410FPCC5G, Android 16, HyperOS 3.0. Proyecto de Google Cloud
`moto-panda-navegacion` con clave restringida, cuota de 200 destinos al día y presupuesto con
alertas (§12).

### 19.1 Pruebas P-01 a P-10

| # | Qué se verifica | Resultado |
|---|---|---|
| P-01 | ¿La 8.1.0 compila con `compileSdk 36`? | ✓ Sí. D-02 = 8.1.0 |
| P-02 | ¿Kotlin compila con el soporte integrado de AGP 9? | No aplica: el puente se escribió en Java (decisión del 2026-12-06) |
| P-03 | Conflictos con `play-services-location 21.0.1` y Firebase Messaging | ✓ Sin conflictos; `play-services-location` sigue en 21.0.1, sin `play-services-maps` |
| P-04 | Aumento del AAB y del APK instalado | ✓ AAB 8.28 → 39.4 MB (lleva 4 arquitecturas; en arm64, bibliotecas 4.77 MB y dex 3.6 → 12 MB). Se estiman ≈ 14 MB más de descarga por teléfono. El tamaño instalado no se midió (menor) |
| P-05 | Memoria, cuadros por segundo y batería en un teléfono de 2 GB | Pasa a la beta (D-18). Moto Panda exige 4 GB (D-17) |
| P-06 | Servicio en primer plano del SDK, su tipo y permisos | ✓ Medido (§5.3). Pendiente decidir qué permisos además de `ACCESS_BACKGROUND_LOCATION` se quitan |
| P-07 | Modo de dos ruedas en Celaya | ✓ `TravelMode.TWO_WHEELER`; rutas reales correctas en la calle |
| P-08 | `stopGuidance` + `startGuidance` sin cargo | ✓ Ruta #3 con varios Detener/Reanudar: la consola marcó 1 destino ese día. "Reanudar" solo llama `startGuidance` |
| P-09 | La cuenta puede usar el SDK con pago por uso | ✓ |
| P-10 | Rastreo de la 1.5 con pantalla apagada, Maps al frente, 20 min; luego la guía del SDK con pantalla apagada | **A medias.** Con la 1.5.1: 12 min sin cortes (§19.3). La guía del SDK con pantalla apagada no se probó. Ambas pasan a la 1.6 (D-03) |

Además, en la calle: cambiar de destino a media ruta ✓, detener y reanudar ✓, guía real con voz ✓.
**No se probó:** girar el teléfono, el botón propio sobre el mapa (`setCustomControl`) ni si el
silencio de la voz se conserva entre viajes.

### 19.2 Rutas pedidas a Google (D-14)

| # | Fecha y hora | Destino | Modo | Uso | Resultado |
|---|---|---|---|---|---|
| 1 | 2026-12-06 21:02 | ≈ 1 km al norte | Moto, simulada | Simulador en casa | OK; llegada del SDK a los ≈ 2 min |
| 2 | 2026-12-06 21:11 | ≈ 2 km al este | Moto, simulada | Simulador en casa | OK |
| 3 | 2026-12-07 09:43 | ≈ 1 km al norte | Moto, simulada | P-08 | OK |
| 4 | 2026-12-07 13:48 | ≈ 1 km al norte | Moto, real | Calle: guía real | OK; **"LLEGADA del SDK" no apareció** |
| 5 | 2026-12-07 14:00 | ≈ 1 km al norte | Moto, real | Calle | OK |
| 6 | 2026-12-07 14:11 | ≈ 2 km al este | Moto, real | Calle: cambio de destino | OK |
| 7 | 2026-12-07 18:38 | ≈ 1 km al norte | Moto, simulada | Etapa 3 | OK; Detener → Reanudar sin ruta nueva |
| 8 | 2026-12-07 18:41 | ≈ 1 km al norte | Moto, simulada | Etapa 3 | OK; nueva porque la POC se cerró desde recientes |

**Total: 8 de 50** (6 al cerrar la Etapa 1), dentro de los 1,000 gratis del mes. En la pantalla de prueba, las rutas 4 a 6
quedaron con el propósito "Simulador en casa" porque no se cambió la etiqueta; el registro confirma
que fueron reales (sin simulador).

### 19.3 Salida a la calle con la 1.5.1 (2026-12-07)

Envío 87 de la flotilla `moto-celaya`, conductor de prueba, app 1.5.1 instalada desde Google Play.
Datos de la base de producción (consulta de solo lectura autorizada por el dueño; horas de Celaya):

| Momento | Hora |
|---|---|
| Publicado / aceptado | 13:32:17 / 13:32:30 |
| "Ya llegué a la recogida" (`BOTON`, a 26 m) y "Ir al destino" | 13:33:42 / 13:33:44 |
| Llegada a la entrega por `GEOCERCA` (a 17 m) | 13:45:33 |
| Entregado | 13:45:39 |

- **Avisos de SPEC-040 ✓:** "Estás llegando a la recogida" salió y al tocarlo abrió Moto Panda;
  "Llegaste a la entrega" sonó **con la pantalla apagada**. Maps no preguntó "¿Quieres salir de la
  navegación?". Moto Panda no se cerró. La repetición del aviso no aplicó (se completó a los 6 s).
- **Rastreo ✓:** 118 posiciones entre 13:32:33 y 13:45:36; en 112 de 118 intervalos la siguiente
  llegó en ≤ 10 s; precisión media 1.6 m. Los cuatro huecos mayores (85, 73, 47 y 31 s) coinciden
  con desplazamientos mínimos (altos y vueltas): el plugin filtra por distancia. El recorrido se ve
  completo en el Panel.
- **Duración:** el tramo con pantalla apagada duró ≈ 12 min, no 20, porque la entrega quedó a ≈ 800
  m en línea recta (≈ 2 km de recorrido).
- Batería: de 65 a 53 % en la salida completa, que incluyó las rutas de la POC y uso personal del
  teléfono. El campo `bateria` de `conductor_posiciones` llega nulo: la app no lo manda.

**Opinión del dueño:** pruebas "sumamente satisfactorias"; rutas y direcciones exactas; la POC ya
muestra la interfaz que busca para el conductor: sencilla, clara, dinámica y completa. La voz con
nombres de calles sirve poco en México (D-13).

**Hallazgos para el tutorial de repartidores y la Etapa 9:**

- "Limpiar todo" en recientes de HyperOS cierra Moto Panda y corta rastreo y avisos (2026-12-06).
  En HyperOS 3.0 del teléfono de prueba no apareció el candado en recientes: mantener presionada la
  tarjeta abre la información de la app.
- Una app de GPS falso que se desinstala sin detenerla deja los proveedores de ubicación congelados
  en su última posición hasta reiniciar el teléfono (le pasó a la POC y a Moto Panda el 2026-12-07).

### 19.4 Pendientes que pasan a la 1.6

1. Viaje de ≥ 20 min con pantalla apagada y la guía del SDK con pantalla apagada (condición de D-03).
2. ~~Por qué no llegó `llegadaSdk` en la ruta real #4.~~ Ya no importa: D-50 descarta usarlo.
3. ~~Qué otros permisos del SDK se quitan del manifiesto (§5.3).~~ Resuelto en la Etapa 3 (D-23).
4. Girar el teléfono, botón propio sobre el mapa y que la elección de voz se conserve entre viajes.
5. P-05 en un teléfono de gama baja durante la beta (D-18).
6. Tamaño instalado de la app (P-04).
7. Etapa 5: batería y datos en una hora en línea con el mapa de fondo, y el costo del mapa sin ruta
   en el informe de Google Cloud (D-35, §10.1).

## 20. Fuentes consultadas (2026-12-04)

- Navigation SDK for Android: https://developers.google.com/maps/documentation/navigation/android-sdk
- Configuración del proyecto: https://developers.google.com/maps/documentation/navigation/android-sdk/set-up-project
- Android Studio y versiones: https://developers.google.com/maps/documentation/navigation/android-sdk/android-studio-setup
- Notas de versión: https://developers.google.com/maps/documentation/navigation/android-sdk/release-notes
- Clave de API: https://developers.google.com/maps/documentation/navigation/android-sdk/get-api-key
- Ruta y términos: https://developers.google.com/maps/documentation/navigation/android-sdk/route
- Eventos: https://developers.google.com/maps/documentation/navigation/android-sdk/events
- Controles: https://developers.google.com/maps/documentation/navigation/android-sdk/controls
- Diseño personalizado: https://developers.google.com/maps/documentation/navigation/android-sdk/customize-layout
- Buenas prácticas con el mapa: https://developers.google.com/maps/documentation/navigation/android-sdk/nav-map-interactions-best-practices
- Limpieza de instancias: https://developers.google.com/maps/documentation/navigation/android-sdk/instance-cleanup-best-practices
- Ubicación en segundo plano: https://developers.google.com/maps/documentation/navigation/android-sdk/background-location-usage
- Energía: https://developers.google.com/maps/documentation/navigation/android-sdk/optimize-power
- Políticas: https://developers.google.com/maps/documentation/navigation/android-sdk/policies
- Preguntas frecuentes: https://developers.google.com/maps/documentation/navigation/android-sdk/faq
- Cobertura: https://developers.google.com/maps/documentation/navigation/android-sdk/coverage-nav-sdk
- Precios: https://developers.google.com/maps/documentation/navigation/android-sdk/pricing
- Lista de precios: https://developers.google.com/maps/billing-and-pricing/pricing
- SKU: https://developers.google.com/maps/billing-and-pricing/sku-details/routes
- Control de costos: https://developers.google.com/maps/billing-and-pricing/manage-costs
- Referencia `NavigationApi`, `Navigator`, `ForegroundServiceManager`:
  https://developers.google.com/maps/documentation/navigation/android-sdk/reference/com/google/android/libraries/navigation/NavigationApi

## 21. Versiones de la spec

| Versión | Fecha | Cambio |
|---|---|---|
| 1.2 | 2026-12-13 | D-54: el botón de WhatsApp del contacto abre `https://wa.me/52` + 10 dígitos. Solo la app, 1.6.2 (`versionCode 10`), a la prueba cerrada Alpha. La 1.6.1 (`versionCode 9`) quedó publicada en Alpha el 2026-12-11 |
