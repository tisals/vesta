# Sin Google Sheets — base de datos, onboarding y motor de tabulación

**Ubicación.** Este documento vive en el repositorio de la app: `github.com/tisals/vesta`, en `odd/tasks/sin-google-sheets.md`. El diseño que lo governa está en `Docs/design/ADD-BRP-002-sin-google-sheets.md` (el documento de ejecución es este; el de arquitectura, aquel).

**Objetivo.** Vesta debe poder dar de alta un cliente nuevo, tabular sus resultados y servirlos **sin depender de Google Sheets**: los datos nuevos viven en una base MySQL propia (esquema `vesta_*` en la base de WordPress del hosting) y el cálculo de los niveles de riesgo lo hace el backend con los cortes oficiales del manual.

**Rama.** El código se escribe en el monorepo `janus-modulos` (`Asistencia/backend`, rama `feature/asistencia-pwa-lectura`) y se lleva al repo de la app con el flujo habitual (copia byte a byte + PR).

**Entrega.** Por iteraciones (ITER-1..4 del ADD), cada una un documento de diseño propio antes de escribir código. Las iteraciones son independientes en su entrega pero **dependen en el orden**: la base (ITER-1) antes del motor (ITER-2).

**Runner de tests.** JS: `node --test "tests/js/*.test.mjs"`. PHP: `D:\desarrollo\xampp\php\php.exe tests\php\<archivo>.test.php`. Gate de copy: `php deploy\tools\check-copy-colombiano.php`.

---

## Specs

### S1 — Dejar de depender de Sheets

> "planemos la siguiente fase para dejar de depender de sheets"

> "usar la BD de wordpress de mysql en el mismo hosting con esquema diferente para Vesta"

- La base es **la MySQL de WordPress del mismo hosting**, con **prefijo de tablas propio** (`vesta_`, configurable por `.env`: `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_PREFIX`). No se contrata addon de base de datos.
- El **histórico no se migra** (ver S5): la app resuelve **por evaluación**, y cada evaluación tiene una fuente (`sheet` | `mysql`). Nunca se adivina.
- El **token de Google deja de ser dependencia** del camino de datos nuevo: el gate del despliegue deja de exigir "leer la hoja" y verifica la base.
- Precauciones: el dump de WordPress **nunca** se restaura encima del de Vesta; los respaldos de Vesta se separan por tabla; el prefijo configurable deja la migración a una base dedicada como un cambio de configuración.

### S2 — Onboarding: cliente nuevo de punta a punta

> "Nueva empresa, nueva eval, nuevos lugares, nueva maestra de personal (lote)"

- **Empresa** con su **NIT** (la clave de negocio: empresa ↔ alcance ↔ hoja `Empresas`).
- **Evaluación** asociada a la empresa, con año, descripción, estado y su **fuente**.
- **Lugares** (sedes/oficinas) de la evaluación.
- **Maestra de personal en lote**: el padrón completo de la evaluación, con **unicidad por `(evaluación, cédula)`**, rechazo con motivo y **reporte de la carga** (leídos / exactos / rechazados).
- Las **novedades de personal** (S9 del spec anterior) **no** entran en esta fase.
- Es una **operación del equipo** (admin, super admin, líder): el cliente no onboardea clientes.

### S3 — Tabulación: el cálculo lo hace el sistema

> "agregar el onboarding y la tabulacion de acuerdo al manual y a los exceles de D:\desarrollo\janus-modulos\Asistencia\Docs"

> "incluir D:\desarrollo\janus-modulos\Benchmark BRP"

- El motor calcula los **6 puntajes** (intralaboral A/B, extralaboral A/B, estrés A/B) y su **nivel de riesgo** con los **24 cortes oficiales** (`Docs/rangos Baremos.md`), que **ya están implementados** en `src/Baremos.php` y `public/pwa/js/baremos.mjs` (verificados 173/174 contra el dato, L28 del spec anterior): **se reusan, no se recalculan**.
- La **regla del aplicativo** que hay que respetar: los totales se calculan sobre el **número real de trabajadores diligenciados**, nunca sobre el máximo de filas del formato (`Docs/transcripcion excel.md:65-81`).
- El **manual** (4 partes, PDF) es la fuente normativa cuando el aplicativo y el manual no coincidan; las contradicciones detectadas (4 vs 5 bandas de riesgo; Resolución 2764 de 2022 vs "26 46 de 2008"; Top 5 vs Top 10 de síntomas) quedan **abiertas** (OQ-05 del ADD) y se resuelven **antes** de escribir el motor.
- **Benchmark BRP** entra en la fase: sus reglas (baremos, agregación ponderada por evaluados, cobertura 80/50, demografía sumada cruda) y su salida agregada por cliente-año (`Spec/DATOS BRP 2026.csv`, 120 columnas) pasan a ser **generados por la API**, no a mano. En la base, la clave del cliente es el **NIT** (en ese CSV hoy está vacío: se une por nombre, con typos).
- El `resultados` conserva el **contrato lógico** que hoy lee `ResultadosService` (los mismos nombres normalizados), para que la UI no cambie.

### S4 — Entrada de la tabulación: import ahora, captura después

> "Los dos: import del Excel ahora, captura en la app después"

- Camino principal: **import del archivo del aplicativo** (la salida consolidada `BASES`, 330 columnas: 8 de cabecera + 19 de datos generales + 31 de estrés + intralaboral A y B + 31 extralaboral + 16 de burnout). El **join con la evaluación es por cédula** (misma clave que ya usa `TabulacionCsv`).
- La **captura en la app** (ITER-4) reusa el mismo motor: el cálculo no se duplica.
- La importación masiva es un **job** con estado, log y **reintento idempotente** (clave natural evaluación + cédula); no se hace dentro de un request HTTP.

### S5 — Datos: solo lo nuevo

> "solo nuevo, no tenemos tabulacion del historial a no ser qque lleguemos negociación con el proveedor"

- La base **arranca vacía** y se llena con lo nuevo (S2). **No hay migración del histórico** (4.519 empleados, 3.885 asistencias, 9 evaluaciones, 163 programaciones).
- El histórico **sigue en la hoja** y se lee por el adaptador de siempre, con el formato heredado (`id = <ev>-<nro>`) y su parseo.
- Si alguna vez se negocia la tabulación del histórico con el proveedor, esa migración es **otra iteración**, no parte de esta.

---

## Tasks

| ID | Unidad | Specs | Ruta | Estado |
|---|---|---|---|---|
| T1 | Esquema Vesta en la base + `MySQLAdapter` real + **contrato de escritura** (upsert por clave natural, en vez del índice de fila de la hoja) | S1 | delegado | **pendiente** — ITER-1 |
| T2 | Resolver **por evaluación** (fuente `sheet` \| `mysql`), lectura dual y caché coherente con las dos fuentes | S1, S5 | delegado | **pendiente** — ITER-1 |
| T3 | Onboarding: empresa (con NIT) → evaluación → lugares, en la PWA y con API | S2 | delegado | **pendiente** — ITER-1 |
| T4 | Padrón de personal **en lote**: job idempotente, validación de duplicados, reporte de rechazos | S2 | delegado | **pendiente** — ITER-1 |
| T5 | Auditoría de cambios de datos (quién, qué, cuándo, por qué) sobre las mutaciones | S2, S3 | inline | **pendiente** — ITER-1 |
| T6 | Motor de tabulación: import de `BASES`, cálculo de los 6 puntajes y niveles con `Baremos.php`, escritura de `resultados` | S3, S4 | delegado | **pendiente** — ITER-2 |
| T7 | **Casos dorados**: el nivel calculado coincide 100 % con el aplicativo (muestra dorada versionada) | S3 | inline | **pendiente** — ITER-2 |
| T8 | API del agregado por cliente-año (120 columnas) que regenera `DATOS BRP 2026.csv`; el dashboard deja de cargar el CSV a mano | S3 | delegado | **pendiente** — ITER-3 |
| T9 | Gate del despliegue: verifica la base (no la hoja); el token queda para el histórico | S1 | inline | **pendiente** — ITER-3 |
| T10 | Captura de las respuestas en la PWA, reusando el motor de T6 | S4 | diferido a ITER-4 | **pendiente** — ITER-4 |

**Orden**: T1 → (T2, T3, T4, T5) → (T6 → T7) → (T8, T9) → T10.
**Riesgo de cada tarea**: T1 y T6 son **alto** (contrato de escritura y modelo de datos: cambian la base y las reglas que consume la UI) → llevan verificador independiente. T2–T4, T8: **medio** (contratos de API y alcance por cliente). T5, T7, T9: **ninguno** (aditivos).

---

## Log

### L1 — 2026-12-31 — pedido original (verbatim)

> "planemos la siguiente fase para dejar de depender de sheets, agregar el onboarding y la tabulación de acuerdo al manual y a los exceles de D:\desarrollo\janus-modulos\Asistencia\Docs incluir D:\desarrollo\janus-modulos\Benchmark BRP"

Contexto acumulado: la app de lectura (spec anterior, L1–L68) está en producción y **estable**, pero depende de la hoja de Google, y su token de OAuth **caduza cada 7 días** (pantalla de consentimiento en modo Pruebas): la app se cayó el 31/12 y volvió a subir con una re-autorización en dev + deploy (L69).

### L2 — 2026-12-31 — decisiones del owner (verbatim)

> "usar la BD de wordpress de mysql en el mismo hosting con esquema diferente para Vesta." (dónde vive la base)

> "Nueva empresa, nueva eval, nuevos lugares, nueva maestra de personal (lote)." (qué cubre el onboarding)

> "Los dos: import del Excel ahora, captura en la app después" (entrada de la tabulación)

> "solo nuevo, no tenemos tabulacion del historial a no ser qque lleguemos negociacion con el proveedor." (alcance de los datos)

De ahí salen las decisiones **D1–D10** del ADD.

### L3 — 2026-12-31 — qué se verificó del corpus documental

- El manual (4 PDF) **tiene capa de texto** (parte 1: 99 páginas, 119.528 caracteres) ⇒ se puede leer y citar.
- El **aplicativo grande** (`Aplicativo Excel Psicosocial 100 A y 440 B Final (1) (1).xlsx`) es un **`.xls` con extensión `.xlsx`**: ni `openpyxl` ni `xlrd` lo abren (no está cifrado: no tiene streams `EncryptedPackage`/`Workbook`). La copia **`A PRUEBA_unprotected.xlsx` sí se lee** y tiene las 9 hojas: `BASES`, `CONSENTIMIENTO`, `DATOS GENERALES`, `ESTRES`, `INTRALABORAL A`, `INTRALABORAL B`, `EXTRALABORAL`, `BURNOUT`, `Tablas`.
- `BASES` = la salida consolidada (**330 columnas**); cada celda es una **referencia** al cuestionario (p.ej. `IQ3 = ='INTRALABORAL B'!A73`). **No trae columnas de puntaje total ni de nivel**: los totales se calculan dentro de cada hoja de cuestionario ⇒ el motor del backend tiene que replicar ese cálculo (o leer los totales que el aplicativo exporte).
- Los **24 cortes** están en `Docs/rangos Baremos.md` (con la página del manual de origen) y coinciden con `BAREMOS_BRP` de `Benchmark BRP/index.html:1369-1380` ⇒ **una sola fuente**.
- Contradicciones detectadas (a resolver con el owner, OQ-05): 4 vs 5 bandas de riesgo; Resolución 2764 de 2022 vs "26 46 de 2008"; Top 5 vs Top 10 de síntomas; la columna `META INCIAL` (typo).
- **"Onboarding" y "tabulación" no están definidos en ningún documento** (0 matches en `Docs/**` y `Benchmark BRP/**`): eran huecos de diseño y quedaron definidos por las decisiones de L2.

### L4 — 2026-12-31 — incidente del token (resuelto en el camino)

- El token del server murió (`invalid_grant`) y al re-autorizar desde prod, Google respondió **`redirect_uri_mismatch`**: el deploy ponía `OAUTH_REDIRECT_URI=https://vesta.tecnoinnsoft.com/auth/callback`, que no estaba en las URIs autorizadas (la registrada es `http://localhost:8088/callback`). Corregido el default a `https://vesta.tecnoinnsoft.com/callback` (el alias existe en el backend) y resuelto autorizando **en dev** (que es donde corre el bundle y donde vive el token) + deploy.
- **Evidencia del límite de 7 días**: el token nuevo trae `refresh_token_expires_in: 604799` (7 días exactos) ⇒ la pantalla de consentimiento sigue en modo Pruebas. **Mientras no se publique, esto se repite cada semana.**
- Pendientes de esta línea (fuera de esta fase): publicar la pantalla de consentimiento (OQ-06) y registrar la URI de producción en la consola.
