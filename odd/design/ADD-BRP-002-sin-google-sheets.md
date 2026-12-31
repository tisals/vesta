# ADD-BRP-002 — Vesta sin Google Sheets: base de datos, onboarding y motor de tabulación

| Field | Value |
|---|---|
| Status | Draft (ITER-0 cerrado: drivers, decisiones y plan) |
| Date | 2026-12-31 |
| Scope | Dejar de depender de la hoja de Google: base de datos propia en el hosting, alta de clientes nuevos (onboarding) y cálculo de la tabulación en el backend según el manual y el aplicativo |
| Método | ADD (Arquitectura Dirigida por Diseño). ITER-0 = requerimientos (este documento). ITER-1..N = diseño e implementación, un documento por iteración |
| Documento de ejecución | `odd/tasks/sin-google-sheets.md` (S# y T#) |
| Cambio previo | `odd/tasks/asistencia-pwa-lectura.md` (L1–L68): la app de lectura que hoy vive sobre la hoja |

---

## 1. Drivers categorizados

### Restricciones (R)

- **R01**: La base de datos es **la MySQL de WordPress en el mismo hosting**, con **esquema propio para Vesta** (prefijo de tablas separado). No se contrata un addon de base de datos.
- **R02**: **Solo se cargan datos nuevos** en la base. El historial (4.519 empleados, 3.885 asistencias, 9 evaluaciones, 163 programaciones) **no se migra**: no hay tabulación del histórico y negociarla con el proveedor no está sobre la mesa.
- **R03**: El motor de tabulación debe seguir **el manual y el aplicativo**: la fuente de verdad de los cortes es `Docs/rangos Baremos.md` (24 cortes, 6 series × 4), ya implementados en `src/Baremos.php` y `public/pwa/js/baremos.mjs`.
- **R04**: La app es **de lectura para el cliente y el psicólogo de campo**, y de escritura solo para el equipo (admin, super admin, líder). El aislamiento por **NIT** manda; el nombre no.
- **R05**: El despliegue sigue siendo **SFTP a hosting compartido** (Hostinger Web Cloud, LiteSpeed, PHP 8.1+). Sin contenedores en producción.
- **R06**: Copy en **español colombiano**, sin voseo (gate `deploy/tools/check-copy-colombiano.php`).
- **R07**: Nada de datos personales de terceros en el repo público `tisals/vesta` (PII, roster, credenciales, `.env`).
- **R08**: El **manual de la batería** (4 partes en PDF) es la fuente normativa cuando el aplicativo y el manual no coincidan.

### Preocupaciones arquitectónicas (PA)

- **PA01**: El **refresh token de Google caduca cada 7 días** (pantalla de consentimiento en modo Pruebas) ⇒ la app se cae cada semana por una dependencia externa. Con base de datos, esa dependencia desaparece del camino de datos.
- **PA02**: El **contrato de escritura es informal**: hoy se detectan las escrituras con `method_exists()` y direccionan por **índice de fila** (`actualizarFila($tab, $indice, $fila)`) — un modelo que **no existe en SQL**. Hay que fijar el contrato de escritura antes de escribir el adaptador.
- **PA03**: El modelo de datos vive en **cabeceras de texto normalizado**, y ya hay un desalineo real (`Emercial_Name` en la hoja vs `commercial_name` en el código). Una migración necesita un **mapa explícito hoja → tabla** con los nombres exactos que la hoja tiene hoy.
- **PA04**: Sin índices, la base no mejora nada: hoy lo que hace viable cada request es el **cache de disco** (`CacheConexion`, TTL 60 s) y el re-escaneo completo de `Asistencias` por petición.
- **PA05**: La tabulación masiva **no entra en un request HTTP**: el cruce actual va batcheado a propósito. El cálculo de resultados tiene que ser un **job** con estado, no un endpoint que se queda colgado.
- **PA06**: Dos fuentes de verdad conviven durante la fase (hoja para el histórico, base para lo nuevo) ⇒ hace falta una **fuente explícita por evaluación**, no una heurística.
- **PA07**: El **token de Google** es, hoy, la disponibilidad de la app entera. Con base, Sheets queda como fuente secundaria (histórico) y el gate de despliegue que hoy exige "leer la hoja" tiene que reescribirse.

### Propósito (PR)

- **PR01**: Que la operación del programa BRP **no dependa de Google Sheets** para ningún dato nuevo: ni por caída del token, ni por permisos de la hoja, ni por límites de la API.
- **PR02**: Que el **cálculo de los niveles de riesgo** lo haga el sistema, con los cortes oficiales y **verificables**, en lugar de depender de que alguien ejecute el aplicativo de Excel y pegue el resultado.
- **PR03**: Que **dar de alta un cliente nuevo** (empresa + evaluación + lugares + padrón) sea una operación de la app y no un trabajo manual con archivos sueltos.

### Funcional (HU)

- **HU01**: Crear una **empresa** (cliente) con su NIT y registrarla en Vesta.
- **HU02**: Crear una **evaluación** asociada a esa empresa, con año, descripción y estado.
- **HU03**: Registrar los **lugares** (sedes/oficinas) de la evaluación.
- **HU04**: Cargar la **maestra de personal en lote** (padrón completo de la evaluación) con validación de duplicados por cédula y de unicidad por evaluación.
- **HU05**: **Importar la tabulación** desde el archivo del aplicativo (salida consolidada `BASES`) y **calcular** en el backend los 6 puntajes y su nivel de riesgo por dimensión y grupo.
- **HU06**: **Consultar** los resultados calculados en la app (gauge, mapa de calor, cobertura) con los mismos valores que antes, ahora servidos desde la base.
- **HU07**: **Regenerar el agregado por cliente-año** que hoy se mantiene a mano en `Benchmark BRP/Spec/DATOS BRP 2026.csv` (120 columnas).
- **HU08**: (fase posterior) **Capturar las respuestas desde la app**, reusando el motor de ITER-2.

### Atributos de calidad (AC) — formato QAW

- **AC01 [Correctitud, I=10, P=10]** Stimulus: llega una tabulación nueva · Source: archivo del aplicativo · Artifact: motor de cálculo · Environment: producción · Response: los 6 puntajes y sus niveles se calculan sin intervención · Measure: **100 % de coincidencia de nivel con el aplicativo** en la muestra dorada (casos dorados versionados).
- **AC02 [Integridad de datos, I=10, P=10]** Stimulus: se carga un padrón en lote · Source: archivo del padrón · Artifact: carga de onboarding · Environment: producción · Response: cada fila queda trazada (cedula, evaluación, fecha, origen del archivo) y los duplicados se rechazan con motivo · Measure: **0 filas perdidas y 0 duplicados aceptados**; el reporte de la carga dice exactos/rechazados.
- **AC03 [Disponibilidad, I=10, P=9]** Stimulus: caduca el refresh token de Google · Source: Google · Artifact: camino de datos de las evaluaciones nuevas · Environment: producción · Response: **la app sigue leyendo la base**; el token no participa · Measure: **0 caídas por token** (hoy ~1 cada 7 días).
- **AC04 [Aislamiento, I=10, P=10]** Stimulus: un usuario de cliente pide datos de otra empresa · Source: petición HTTP · Artifact: capa de autorización · Environment: producción · Response: solo los NIT de su alcance; el alcance se resuelve por NIT y falla cerrado · Measure: **0 filtraciones**; el alcance se rechaza por NIT y la app lo reporta.
- **AC05 [Trazabilidad, I=8, P=8]** Stimulus: se corrige un dato de una evaluación · Source: equipo · Artifact: bitácora de cambios · Environment: producción · Response: queda quién, qué, cuándo y por qué (antes/después) · Measure: **100 % de las mutaciones** con registro.
- **AC06 [Usabilidad operativa, I=8, P=8]** Stimulus: hay que dar de alta un cliente nuevo · Source: líder/admin · Artifact: onboarding · Environment: producción · Response: empresa → evaluación → lugares → padrón, en ese orden, con mensajes claros · Measure: alta completa **< 1 hora** y sin archivos intermedios.
- **AC07 [Escalabilidad, I=7, P=7]** Stimulus: 5 usuarios concurrentes y una evaluación de 5.000 personas · Source: carga real · Artifact: API + base · Environment: producción · Response: lectura de resultados **< 1 s (p95)** y la importación masiva como **job** (no bloquea el request) · Measure: prueba de carga con N usuarios concurrentes y M filas.
- **AC08 [Fallos, I=9, P=9]** Stimulus: la base no responde / el job de tabulación falla a mitad · Source: infraestructura · Artifact: API + job · Environment: producción · Response: la API responde con error explícito y **no con datos parciales**; el job queda en estado fallido con su motivo y **se puede reintentar sin duplicar** · Measure: escenarios de fallo ejecutados en prueba (base caída, Google caído, importación a medias).
- **AC09 [Contenido, I=8, P=8]** Stimulus: entra un usuario con un rol · Source: CRM/identidad · Artifact: PWA · Environment: producción · Response: el cliente ve **solo sus datos** y su cobertura oficial; el psicólogo de campo ve sus programaciones; el equipo ve el dashboard, la tabulación y el onboarding; **nadie ve datos de otro cliente** · Measure: recorrido por rol con verificación de alcance.
- **AC10 [Mantenibilidad, I=8, P=8]** Stimulus: cambia la forma de la hoja · Source: hoja/Excel · Artifact: adaptadores · Environment: desarrollo · Response: el cambio no toca el dominio (el mapa de columnas y el normalizador son el único punto de contacto) · Measure: el contrato de la conexión queda en **una** interfaz con test de contrato.
- **AC11 [Interoperabilidad, I=7, P=7]** Stimulus: otro sistema quiere leer resultados · Source: consumidor externo · Artifact: API · Environment: producción · Response: payload versionado y documentado, con campos nuevos siempre opcionales · Measure: `Docs/openapi/vesta.yaml` versionado en el repo y validado.

---

## 2. Objetivo

Vesta debe poder dar de alta un cliente nuevo, tabular sus resultados y servirlos sin depender de Google Sheets: los datos nuevos viven en una base MySQL propia (esquema `vesta_*` en la base de WordPress del hosting), y el cálculo de los niveles de riesgo lo hace el backend con los cortes oficiales del manual.

---

## 3. Utility tree (H-H primero)

```
Calidad
├── Correctitud
│   └── [H, H] AC01: nivel de riesgo idéntico al del aplicativo  → motor + casos dorados
├── Integridad
│   └── [H, H] AC02: nada se pierde ni se duplica al cargar       → esquema con FK + idempotencia
├── Disponibilidad
│   └── [H, H] AC03: la app no depende de Google para lo nuevo     → base propia + deploy sin gate de hoja
├── Aislamiento
│   └── [H, M] AC04: un cliente no ve datos de otro                → NIT como clave, fail closed
├── Trazabilidad
│   └── [M, M] AC05: quién cambió qué y por qué                    → bitácora de cambios de datos
├── Usabilidad
│   └── [M, M] AC06: alta de cliente en menos de una hora          → onboarding en la app
├── Escalabilidad
│   └── [M, M] AC07: 5 usuarios y 5.000 filas, <1 s p95            → índices + job de importación
├── Fallos
│   └── [M, M] AC08: caída de base o job a medias                  → errores explícitos, sin datos parciales
├── Contenido
│   └── [M, M] AC09: cada rol ve lo que le corresponde             → permisos por rol ya existentes
├── Mantenibilidad
│   └── [M, L] AC10: cambiar la hoja no toca el dominio            → ConnectionLayer con contrato único
└── Interoperabilidad
    └── [L, L] AC11: otro sistema puede leer resultados            → API versionada + OpenAPI
```

---

## 4. Top 3 drivers H-H

1. **AC01 (Correctitud)**: el nivel de riesgo es el producto. Si el motor no coincide con el aplicativo, la app miente sobre la salud de una organización. ⇒ El motor se valida contra **casos dorados del aplicativo**, no contra la hoja.
2. **AC03 (Disponibilidad)**: hoy la app se cae cada semana por un token que caduca solo. ⇒ Ningún camino de datos nuevo pasa por Google.
3. **AC02 (Integridad)**: la migración y las cargas en lote mueven datos de personas. ⇒ Lo que no se puede recuperar, no se toca: esquema con claves foráneas, unicidad por `(evaluación, cédula)`, importación idempotente y reporte de rechazos.

---

## 5. Elementos a refinar

| Componente | Estado actual | Acción típica en iter | Por qué |
|---|---|---|---|
| `src/ConnectionLayer.php` | 3 métodos de lectura; las escrituras se detectan por `method_exists()` con índice de fila | Fijar el contrato de escritura (upsert por clave natural) y hacerlo explícito en la interfaz | Un índice de fila no existe en SQL (PA02) |
| `src/SheetAdapter.php` | Lee por nombre de pestaña, repara doble UTF-8, implementa 5 escrituras | Se queda como **fuente del histórico**; se le fija el contrato de escritura nuevo (no se toca su semántica) | R02: el histórico no se migra |
| `src/MySQLAdapter.php` | Stub: `tabs()` y `leer()` lanzan RuntimeException | Implementar esquema, repositorios, lectura por filtro e idempotencia | Es el entregable de ITER-1 |
| `src/CacheConexion.php` | Cache de disco TTL 60 s, write-through, `login` sin cache | Mantener el cache para la fuente hoja; para MySQL, cache por consulta con invalidación por escritura | No hay que reinventar la caché (AC07) |
| `src/CoverageService.php` | Deriva la evaluación **parseando el id** `<ev>-<n>` | Leer la columna `evaluacion_id` cuando exista y **fallar al parseo** solo para la fuente hoja | Con FK real, parsear el id es frágil |
| `src/Roles.php`, `src/Alcance.php` | Alcance por NIT, `esAdmin`/`esSuperAdmin` | Sin cambios de reglas; solo dejar de depender de que el NIT exista en la hoja | El alcance ya es por NIT (R04) |
| `src/SincronizarService.php` | Cruce de la hoja de tabulación: escribe `Empleados` y `Asistencias` en la hoja | Dejar de escribir en la hoja para evaluaciones nuevas; escribir en la base | PA05 + R02 |
| `src/TabulacionCsv.php` / `TabulacionDescarga.php` | Descargan CSV de una hoja y lo parsean por `Cedula` | Reusar el parseo; sumar la lectura del archivo local (import) y la salida consolidada `BASES` | El import del aplicativo es un archivo, no una hoja |
| `src/Baremos.php` / `public/pwa/js/baremos.mjs` | 24 cortes ya verificados (173/174 contra el dato) | **Reusar sin cambios**; el motor los consume por la misma tabla | R03: ya están verificados |
| `src/ResultadosService.php` | Lee `resultados` de la hoja (148 columnas) | Leer `resultados` de la base con **el mismo contrato lógico** (mismos nombres normalizados) | La UI no debe cambiar por esto |
| `public/pwa/js/app.mjs` | Tabs, gauges, mapa de calor, onboarding inexistente | Agregar la pantalla de onboarding; el resto consume la API igual | HU01–HU04 |
| `deploy/deploy_web_cloud.py` | Sube código, `.env`, token; **falla si no puede leer la hoja** | Reescribir el gate: la verificación pasa a la base; el token queda siendo opcional | PA01, PA07 |
| `deploy/build-bundle.mjs` | Modo `--solo-codigo` (no toca `vendor/`, `secrets/`, `.env`) | Igual, más la configuración de base por entorno | El bundle no debe llevar credenciales de base fuera de `.env` |
| `tests/php/conexion.test.php` | Fija que `MySQLAdapter` **no esté configurado** | Invertir el test cuando exista el adaptador real | El test dice explícitamente que hay que cambiarlo |

---

## 6. Métricas de éxito

| KPI | Baseline | Target | Cómo se mide |
|---|---|---|---|
| Evaluaciones nuevas nacidas en la base | 0 % | 100 % | Conteo por `evaluaciones.fuente` |
| Lecturas de Sheets para evaluaciones nuevas | 100 % | 0 % | Log del resolver por fuente |
| Caídas por refresh token | ~1 cada 7 días | 0 | Incidentes por mes |
| Coincidencia de nivel con el aplicativo | — (no existe) | 100 % en la muestra dorada | Casos dorados versionados |
| Filas perdidas al cargar padrón | — | 0 | Reporte de carga (exactos + rechazados con motivo) |
| Tiempo de alta de cliente nuevo | Manual, no medido | < 1 hora | Cronometraje del recorrido HU01–HU04 |
| Actualizaciones manuales del CSV del benchmark | 1 por corte | 0 | El archivo se genera por API |
| Cobertura de bitácora de cambios | 0 % | 100 % de las mutaciones | Conteo en la tabla de auditoría |

---

## 7. Open questions

| OQ | Pregunta | Owner | ¿Bloqueante? | Resolver en |
|---|---|---|---|---|
| OQ-01 | ¿El hosting permite una **segunda base de datos** en la misma cuenta? (hoy se usaría la de WordPress con prefijo propio) | owner | No (el diseño lo soporta con cambio de `.env`) | ITER-1 |
| OQ-02 | ¿Cuál es el **archivo del padrón** (el que trae Área_1..4, Región, Ciudad, Forma) y quién lo produce? | owner | **Sí** — HU04 | ITER-1 |
| OQ-03 | ¿La importación del padrón entra por **archivo** o por **API del CRM**? | owner | **Sí** — HU04 | ITER-1 |
| OQ-04 | ¿Cuál es el **baremo que no coincide** (1 de 174) y por qué? | owner | **Sí** — AC01 | ITER-2 |
| OQ-05 | Cuando el corpus se contradice, ¿manda el **manual** (R08) o el **aplicativo**? Casos: 4 vs 5 bandas de riesgo; Resolución 2764 de 2022 vs "26 46 de 2008"; Top 5 vs Top 10 de síntomas | owner | **Sí** — AC01 | ITER-2 |
| OQ-06 | ¿Quién publica la **pantalla de consentimiento** de Google y deja de estar en modo Pruebas (para que el token no caduque)? | owner | No bloquea esta fase; bloquea la operación del histórico | ITER-3 |
| OQ-07 | ¿El dashboard de Benchmark BRP se publica en el subdominio de Vesta o sigue como artefacto estático? | owner | No | ITER-3 |

---

## 8. Decisiones (D)

- **D1 — Base de datos**: la **MySQL de WordPress del mismo hosting**, con **esquema propio de Vesta** (prefijo `vesta_` configurable por `.env`: `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_PREFIX`). *Motivo*: sin costo de addon y sin mover la app. *Consecuencia*: la base es compartida con WordPress ⇒ **el dump de WordPress nunca se restaura encima del de Vesta** y los respaldos de Vesta se separan por tabla. El prefijo configurable deja la migración a una base dedicada como un cambio de configuración.
- **D2 — Alcance del onboarding**: **cliente nuevo completo**: empresa (con NIT) → evaluación → lugares → padrón de personal en lote. Las **novedades de personal** (S9) quedan fuera de esta fase.
- **D3 — Entrada de la tabulación**: **import del archivo del aplicativo** (salida consolidada `BASES`, 330 columnas) como camino principal; la **captura en la app** queda para ITER-4, reusando el mismo motor de cálculo.
- **D4 — Datos**: **solo datos nuevos** en la base. El histórico **se sigue leyendo de la hoja**. ⇒ la app resuelve **por evaluación**: cada evaluación tiene una fuente (`sheet` o `mysql`) y el resolver no adivina.
- **D5 — Clave del cliente**: el **NIT** es la clave de negocio (empresa ↔ alcance ↔ hoja `Empresas`). El `DATOS BRP 2026.csv` con NIT vacío queda como un problema del dashboard estático, no de la base.
- **D6 — El archivo del aplicativo es el padrón de las respuestas**: `BASES` trae, por persona, la cédula, sus datos y el puntaje de cada ítem; el **join con la evaluación es por cédula** (la misma clave que ya usa `TabulacionCsv`).
- **D7 — Modelo relacional con claves foráneas**: `empleados` con `evaluacion_id` real y unicidad `(evaluacion_id, cedula)`. `CoverageService::idEmpleado()` deja de parsear el id y lee la columna, con el parseo como **fallback** exclusivo de la fuente hoja.
- **D8 — Una sola fuente de baremos**: `src/Baremos.php` (ya en el código y verificado). El motor y la UI leen la misma tabla; la UI no recalcula niveles.
- **D9 — La importación masiva es un job**: la importación del padrón y la tabulación se procesan fuera del request, con estado, log y **reintento idempotente** (clave natural por evaluación + cédula).
- **D10 — El token de Google deja de ser dependencia**: la verificación del despliegue pasa a **leer la base**; el token queda para el histórico (sincronización del histórico, si alguna vez se necesita).

---

## 9. Modelo de datos (delta)

Esquema de Vesta en la base compartida, con prefijo configurable (`vesta_` por defecto).

```
empresas        (id, nit UNIQUE, nombre, tipo_identificacion, estado, created_at, updated_at)
evaluaciones    (id CHAR(32) PK, empresa_id FK, anio, descripcion, estado, psicologo_lider_id,
                 fuente ENUM('sheet','mysql'), created_at, updated_at)
lugares         (id, evaluacion_id FK, area_oficina, direccion, ciudad, created_at, updated_at)
maestra_personas(id BIGINT PK, evaluacion_id FK, cedula, tipo_doc, nombre_completo, fecha_ing,
                 desc_cargo, entidad_id FK, area_1..area_4, region, ciudad, forma,
                 estado ENUM('1','2'), observaciones, fecha_evaluacion,
                 origen ENUM('import','manual'), UNIQUE (evaluacion_id, cedula))
asistencias     (id, empleado_id FK, datetime, forma_aplicada, estado ENUM('20','21'),
                 observaciones, programacion_id FK, created_at,
                 UNIQUE (programacion_id, empleado_id, datetime))
programaciones  (id, evaluacion_id FK, fecha, hora_inicio, hora_fin, psicologo_id,
                 lugar_id FK, estado ENUM('6','7','9'), created_at, updated_at)
respuestas      (id, evaluacion_id FK, empleado_id FK, dimension, forma, puntaje,
                 nivel, origen ENUM('import','app'), UNIQUE (empleado_id, dimension, forma))
resultados      (evaluacion_id FK, dimension, grupo, descripcion,
                 participantes_a, participantes_b, puntaje_intra_a, nivel_intra_a, ... ,
                 puntaje_total_intra_a, nivel_total_intra_a, ... ,
                 fecha_tab, UNIQUE (evaluacion_id, dimension, grupo))
bitacora_datos  (id, evaluacion_id, entidad, clave, usuario_id, accion, antes JSON, despues JSON,
                 created_at)
importaciones   (id, tipo ENUM('padron','tabulacion'), archivo, evaluacion_id, estado, leidos,
                 exactos, rechazados, log, created_at, finished_at)
parametros      (id, nombre, campo, habilitado)     -- catálogo 1/2, 20/21, 6/7/9, 22/23
ciudades        (cod_municipio PK, municipio, departamento, tipo_municipio)   -- solo lectura
```

**Reglas**
- Índices obligatorios: `maestra_personas(evaluacion_id)`, `maestra_personas(cedula)`, `asistencias(empleado_id)`, `asistencias(programacion_id)`, `resultados(evaluacion_id, dimension)`, `evaluaciones(empresa_id)`.
- `evaluaciones.fuente` decide qué adaptador responde por esa evaluación. La fuente `sheet` conserva el formato heredado (`id = <ev>-<nro>`) y su parseo.
- El `resultados` conserva el **contrato lógico** que hoy lee `ResultadosService` (los mismos nombres de columna normalizados), para que la UI no cambie.

---

## 10. Plan de implementación (iteraciones)

| ITER | Nombre | Entrega | Depende | DoD |
|---|---|---|---|---|
| **ITER-1** | Base de datos y onboarding | Esquema `vesta_*` en la base del hosting; `MySQLAdapter` real con lectura/escritura y **contrato de escritura nuevo** (upsert por clave natural); onboarding: empresa → evaluación → lugares → padrón en lote (job con reporte de rechazos); resolver por evaluación (`sheet` \| `mysql`); auditoría de cambios | R01, R02, D1, D2, D4, D7 | Un cliente nuevo onboardeado de punta a punta, visible en la app, con el histórico de la hoja intacto; AC02, AC04, AC05, AC06, AC08 |
| **ITER-2** | Motor de tabulación | Import del archivo del aplicativo (`BASES`); cálculo de los 6 puntajes y niveles con `Baremos.php`; escritura de `resultados`; job idempotente; casos dorados | ITER-1, OQ-04, OQ-05 | Los resultados coinciden 100 % con el aplicativo en la muestra dorada; AC01, AC07, AC08 |
| **ITER-3** | Benchmark BRP sobre la API | Endpoint de agregado por cliente-año (120 columnas) que regenera `DATOS BRP 2026.csv`; el dashboard deja de cargar el CSV a mano; el gate del despliegue pasa a verificar la base; el token queda como dependencia del histórico | ITER-1, ITER-2 | El CSV del benchmark se genera por API; 0 actualizaciones manuales; AC03, AC11 |
| **ITER-4** | Captura en la app | La PWA captura las respuestas y el mismo motor calcula (reemplaza el import para las evaluaciones nuevas) | ITER-2 | Un cliente nuevo se tabula sin tocar Excel; AC06 |

Cada iteración abre su propio documento `ADD-BRP-002-ITER-N-*.md` (§4–§7 del método: decisiones de diseño, conceptos, instancias, vistas) antes de escribir código.

---

## 11. Tabla de drivers + estado

| Driver | Tipo | ITER | Estado |
|---|---|---|---|
| R01, R02, R05 | Restricción | ITER-1 | Incorporado en D1, D4, R05 |
| R03, R08 | Restricción | ITER-2 | Incorporado en D8 + OQ-05 |
| R04, R06, R07 | Restricción | Transversal | Vigente (sin cambios) |
| PA01, PA07 | Preocupación | ITER-1/3 | Planificado (D10) |
| PA02, PA03, PA04, PA05, PA06 | Preocupación | ITER-1/2 | Planificado (D7, D9, ITER-1) |
| PR01–PR03 | Propósito | ITER-1..3 | — |
| HU01–HU04 | Funcional | ITER-1 | Pendiente |
| HU05, HU06 | Funcional | ITER-2 | Pendiente |
| HU07 | Funcional | ITER-3 | Pendiente |
| HU08 | Funcional | ITER-4 | Diferido |
| AC01–AC11 | Calidad | ITER-1..4 | Métricas en §6 |

---

## 12. Compatibilidad futura

- **Versionado de URL**: las rutas nuevas nacen bajo `/api/v1/...` (las existentes quedan como están y se deprecaran cuando la fuente por evaluación esté estable).
- **OpenAPI versionado**: `Docs/openapi/vesta.yaml` en el repo, validado en CI.
- **Payloads tolerantes**: todo campo nuevo es **opcional** con valor por defecto sensato; el front ignora lo que no conoce.
- **El contrato de la conexión** queda en una sola interfaz con **test de contrato** que se ejecuta contra los dos adaptadores (hoja y base).

---

## 13. Escenarios de carga, fallos y contenido

- **AC07 (carga)**: 5 usuarios concurrentes; una evaluación con 5.000 personas. Objetivo: lectura de resultados < 1 s (p95); la importación de 5.000 filas no bloquea el request (job). Se mide con la importación y la consulta repetidas.
- **AC08 (fallos)**: (a) la base no responde → la API responde con error explícito, **sin datos parciales**; (b) Google no responde → la app sigue leyendo la base y solo falla el histórico; (c) importación interrumpida a mitad → el job queda fallido con motivo y se reintenta **sin duplicar** (idempotencia por clave natural); (d) archivo de padrón con duplicados → se aceptan los válidos y se reportan los rechazados con motivo.
- **AC09 (contenido por rol)**: cliente → solo sus datos y su cobertura oficial; psicólogo de campo → sus programaciones (sin dashboard); líder/admin → dashboard, tabulación y onboarding; super admin → además, administración y sincronización. Ningún rol ve datos fuera de su alcance por NIT.
