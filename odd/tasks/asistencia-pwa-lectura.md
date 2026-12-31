# PWA de lectura BRP — módulo `Asistencia`

**Ubicación.** Este documento vive en el repositorio de la app: `github.com/tisals/vesta`, en `odd/tasks/asistencia-pwa-lectura.md`. La app está en la raíz de ese repo (`backend/`, `bench/`, `deploy/`); el monorepo `janus-modulos` conserva el código fuente en `Asistencia/` y la rama de trabajo `feature/asistencia-pwa-lectura`. Las rutas que se citan más abajo son las del repo de la app; donde el texto habla del monorepo, lo dice explícitamente.

**Objetivo.** Reemplazar el dashboard de Looker Studio (y el gauge alojado en GCS) por una PWA instalable desde `deseguridad.net` que sirva la **lectura** del proceso BRP: cobertura de asistencia, resultados de riesgo, mapa de calor, pruebas adicionales y el listado de pendientes por programar.

**Rama.** `feature/asistencia-pwa-lectura` (base: `master` + el commit de POS heredado; rebase pendiente a criterio del owner).

**Entrega.** *Strangler*: AppSheet conserva la escritura administrativa; la PWA toma la lectura por fases. Cada fase deja algo funcionando solo.

**Runner de tests.** JS: `node --test`. PHP: lint y script de verificación con `docker run --rm -v <backend>:/app -w /app php:8.1-cli` (no hay PHP en el PATH de esta máquina; Docker 29.6.2 sí responde).

**Fuente de verdad de las métricas.** Este documento. Los números citados son verificados contra el Sheet publicado.

**Fuera de alcance de este corte:** escritura (marcación de asistencia), OCR/cruce, migración a MariaDB, rol `Consulta` para clientes, PDF del indicador.

---

## Specs

### S1 — Cobertura de asistencia (pestaña 1)

> "pestaña de cobertura de asistencia"
> "con filtros por area, regional, empresa, ciudad, cargo y mostrando los histogramas por día, las tablas de asistencia por ciudad y cobertura"

- Filtros: `Entidad` (empresa), `Area_1`..`Area_4`, `Region` (regional), `Ciudad` (municipio), `Desc_Cargo` (cargo), periodo (rango de fechas).
- Histograma por día: asistencias agrupados por fecha de programación.
- Tabla por municipio: `(Municipio, Forma)` con Maestros / Asistentes + fila Total.
- Etiqueta de ciudad resuelta contra `Ciudades.Municipio` (código → nombre).

### S2 — Resultados BRP (pestaña 2)

> "la pestaña de Resusltados BRP en donde se muestran los riesgos"
> "con filtros por área y mostrando cobertura y gauges con el nivel de riesgo de los 3 formularios y tipo de Forma"

- Filtros: EMPRESA, AREA, NOMBRE_AREA.
- KPIs: Muestra, Evaluados, Forma A, Forma B, `% COBERTURA`.
- 6 gauges: Estrés A/B, Intralaboral A/B, Extralaboral A/B — puntaje transformado + nivel de riesgo.

### S3 — Mapa de calor (pestaña 3)

> "crear otra pestaña con una grilla filtrando por tipo de grupo ocupacional (area1, ciudad, regional)"
> "D no, el mapa de calor en las filas va el grupo ocupacional filtrado y en columnas si esta bien, lo que define el riesgo es el color de las celdas"
> "D sin numeros en celdas solo colores"

- **Filas** = los grupos ocupacionales del filtro (dimensión: `Area_1` | `Ciudad` | `Regional` | `Entidad`).
- De dónde salen las filas: de las filas de `resultados` cuya columna `EQ: Grupo ocupacional` = la dimensión elegida. **La etiqueta de la fila es la columna `descripcion`**, no `Area` (que hoy viene vacía).
- **Columnas** = las 6 dimensiones (Estrés A, Estrés B, Intra A, Intra B, Extra A, Extra B).
- **Celda** = solo color por nivel de riesgo. Sin números. Tocar la celda abre el detalle (puntaje + nivel) y el gauge de esa dimensión.
- Leyenda con los 6 niveles y sus colores (misma paleta del gauge).
- Orden por defecto: peor riesgo primero.

### S4 — Pruebas adicionales (pestaña 4)

> "pestaña para pruebas adicionalesmostrando el gauge y la tabla"

Gauge + tabla de agotamiento, cinismo, eficacia profesional y burnout total (numérico y cualitativo, Forma A y B).

### S5 — Capa de conexión

> "crear un acapa de conexion que actualemtne es a un google sheet ... pero podria ser una base de datos tambien de mysql o maria db"

- Una interfaz, dos implementaciones: `SheetAdapter` (Google Sheets API, vía el `GoogleClientFactory` que ya existe) y `MySQLAdapter` (stub, mismo contrato).
- El resto del código nunca habla con Google directamente.

### S6 — PWA instalable, bundle estático

> "necesito crear una micro app que se pueda descargar com pwa desde la pagina de deseguridad.net"
> "el front que sea js puro para poder subir al hostinger cloud compartido en subdominio de deseguridad como se ha hecho en lallave.cick"

- **Bundle estático de JS puro**: HTML + CSS + JS (módulos ESM) + `sw.js` + `manifest.json` + íconos. Sin build step, sin bundler, sin CDN externo.
- **Se sube por FTP a un hosting compartido de Hostinger**, en un **subdominio de deseguridad.net**, en la raíz del subdominio. Precedente: `landing-lallave/index.html` y `lallave-enterprise/index.html` (el patrón de `lallave.click`).
- Todo relativo a la raíz del bundle (`./js/app.mjs`, `./sw.js`, `./manifest.json`), nunca a `/pwa/`. `start_url` y scope del SW: `./`.
- La URL base de la API sale de `config.js` (`window.APP_CONFIG.apiBase`), único punto que cambia entre entornos.
- Manifiesto + iconos 192/512 + maskable + `display: standalone` + meta de iOS (`apple-touch-icon`, `apple-mobile-web-app-capable`).
- **Offline**: el Service Worker cachea **solo el shell**. Los datos de la API nunca se cachean en el SW (son por cliente); el modo offline de datos usa el estado de la app, que se limpia al cambiar de usuario.

### S6b — Dónde vive la API, CORS y autorización

Preferencia: **la API en el mismo subdominio** (el hosting compartido de Hostinger corre PHP). Con eso el front y la API son el **mismo origen**: no hay CORS, el Service Worker sirve el shell sin pensar y no se cruzan credenciales entre dominios.

Si la API queda en otro host (VPS), el bundle sigue funcionando: `config.js` apunta a la URL absoluta y el backend responde CORS. El valor por defecto de `apiBase` es **relativo** (`./api`) para que el caso del mismo origen funcione sin tocar nada.

- El backend responde `OPTIONS` (el `Router` actual solo maneja GET/POST) y emite CORS con el **origen exacto** si está en la lista de `APP_ORIGINS` (subdominio de la PWA + `http://localhost:8090` en desarrollo). Nunca `Access-Control-Allow-Origin: *`. `Vary: Origin`.
- **Riesgo abierto y a resolver antes de exponer en público**: CORS restringe al navegador, no a curl. Mientras la API de lectura no tenga autorización propia, cualquiera que conozca la URL puede leer los datos. Requiere token por usuario (el rol `Consulta` de S14 es el momento natural para emitirlo). **No se implementa en este corte, pero no se oculta.**

### S6c — Reversible y desplegable

El contenido de `backend/public/pwa/` se sube tal cual a la raíz del subdominio. `README.md` del bundle documenta: qué subir, qué valor cambiar en `config.js` y qué URL de API espera. El backend puede seguir sirviéndolo en `/pwa/` para desarrollo local.

### S7 — Cobertura oficial (modelo cerrado)

> "Cobertura con meta de cliente, mas los anulados y sin diligenciar"
> "los retiros los entregan como listado de cedulas por lo general"

- Categorías: `meta` (datos recibidos del cliente), `aplicadas`, `anuladas`, `sin diligenciar`, `retirados`, `faltantes` (residual).
- `cobertura_oficial = aplicadas / (meta − retirados)` — la que va en el reporte al cliente.
- `cobertura_bruta = aplicadas / meta`.
- `cobertura_asistencia = asistencias / maestra_activos` — métrica técnica, **con su denominador explícito al lado**.
- El retiro se carga como **listado de cédulas**; se matchea contra `Empleados` y se reportan las cédulas no encontradas.

### S8 — Pendientes por programar

> "una de las mayores pedidos que nos hacen es el listado de la gente que falta por programar. Es decir, los que todavía no han entrado a la asistencia."

- Dos capas: **sesiones sin cerrar** (`Programaciones.Estado ≠ 9`) y **personas sin agendar** (`Empleados` activos de la evaluación sin `Fecha_evaluacion` y sin fila en `Asistencias`).
- Filtros por cliente, área, ciudad, cargo, sede/oficina.
- Acciones: exportar CSV, ver quién falta por sede, generar sesiones en lote.

### S9 — Novedades de personal

> "C se debe unificar, el psicologo lider o admin deben poder marcar las novedades de personal para que coincida"

Alta, baja (retiro), traslado y corrección de datos, por psicólogo líder o admin, con bitácora antes/después. Cada acción mueve el denominador de la cobertura.

### S10 — Marcación (fuera de este corte, pero el contrato queda fijado)

> "hoy al asignar alguien a la asistencia lo marca como aplico por defecto, solo se cambia el estado y la observacion por defecto de no no aplica Voluntariamente, cuando no diligencia, que es 1 de 1000 veces como pudiste ver, para no hacer doble accion"
> "la app no borra de asistencia si marca no aplico, solo cuando se selecciona que no asistio, y se debe corregir por error de digitación o similar"

- Asignar = un toque → `Aplicó`.
- "No aplicó" = un toque → estado 21 + observación prellenada "No Aplica Voluntariamente".
- "No asistió" = borra la fila **solo de `Asistencias`**, nunca de `Empleados`; y debe ser **deshacible** (borrado duro fuera: se prefiere estado terminal + bitácora).
- En la captura real el dato viene del papel → foto → OCR (`bench/`), no de la app. La PWA no reemplaza la planilla.

### S11 — Auditoría sobre las tablas que ya existen

> "en la tabla login estan quedando los ratros de inicio de sesion, control asistencias quien ingresa apertura, o consulta una sesion"

La PWA escribe en `login` y `Control_Asistencias`. No se crea una bitácora nueva.

### S12 — Gauge y baremos

- Reusar `D:\desarrollo\looker-gauge\GC\brp-gauge.js` tal cual (empaqueta DSCC + D3 v7). Entrada: `drawCore(data, containerEl, cfgStyle)`. **No** usar `drawViz` (hardcodea `id="container"`).
- Los baremos por dimensión y forma salen a código (`baremos.js`), no del panel de estilos de Looker.
- El gauge deja de depender de `gs://looker-gauge-tis/`.

**Cada gauge tiene sus límites oficiales, y se muestran.** Difieren por dimensión y por forma; la leyenda del gauge los escribe, y el puntaje total tiene que caer dentro del rango.

- El **nivel** se toma del dato (columna `nivel de riesgo`), normalizado. El dato manda.
- El **puntaje** se toma de la columna `puntaje transformado` de la dimensión y forma; para los gauges va el **puntaje total** (las columnas `PUNTAJE TOTAL ... intralaboral - Forma A`, `Puntaje total evaluación de estrés Forma A`, `PUNTAJE TOTAL ... extralaboral - Forma A` y sus pares B), no el de una dimensión suelta.
- **Garantía de rango**: si el puntaje total queda fuera del rango del baremo de esa dimensión y forma (o no hay baremo confirmado), **no se clampa en silencio**: la API lo marca (`fueraDeRango: true`, `nivel: null`) y la UI dice "fuera de rango" en vez de inventar un nivel.
- Cada puntaje viaja **con su baremo** (límites y etiquetas) para que el front pinte la leyenda sin otra llamada. El front no recalcula el nivel: lo usa.

**Cómo se confirman los baremos sin depender del panel de estilos.** El dato tiene, para cada fila, el puntaje **y** el nivel que le puso la plataforma. Eso permite **recuperar los límites desde el dato**: para cada dimensión y forma, el corte entre dos bandas consecutivees está entre el puntaje más alto de la banda N y el más bajo de la banda N+1. Con todas las filas de `resultados`, los cortes se acotan y se comparan con la tabla oficial. Baremo whose recovered range agrees 100 % con los niveles del dato ⇒ baremo correcto.

Esto es la tarea T11 y también cierra el pendiente con Looker sin depender de esa pantalla: un baremo cuyo rango recuperado coincide al 100 % con los niveles del dato queda confirmado por evidencia, no por memoria.

### S13 — Datos progresivos

> "la hoja de resultados ya está en el sheet y se ira actualizando con los grupos ocupacionales a medida que se llenen a mediano plazo nosotros deberemos hacer los calculos para poblar esta hoja pero esa fase aun no llega"

La app muestra lo que hay, marca lo que falta (`Sin datos de tabulación todavía`) y no rompe. Se muestra la fecha de la última tabulación.

### S14 — Aislamiento por cliente

> "el sheet es multicliente, por lo que los uaurios tambien deberian estar atados a un cliente, estos los podría configurar en el mismo sheet, si es necesario para no exponer la info que no debe ver"

`Usuarios.ClienteId` + filtro en la API **antes** de agregar. El browser nunca recibe cédula, teléfono, foto ni nombre de empleado.

### S15 — Ubicación

> "en donde va a vivirel feature? acá: D:\desarrollo\janus-modulos\Asistencia"

```
Asistencia/
├── backend/            # SE EXTIENDE (ya existe: Router, GoogleClientFactory, CruceWriter)
│   ├── src/            #   + ConnectionLayer, CoverageService, Baremos, EvaluacionesService
│   ├── config/routes.php # + endpoints de lectura
│   └── public/pwa/     #   + el front de la PWA (index.html, app.js, sw.js, manifest.json, icons/)
├── bench/              # NO SE TOCA (OCR)
├── asistencia-review/  # queda (escritorio)
└── odd/tasks/          # este documento
```

### S16 — Orden de ejecución

> "lectura es la funcionalidad que me falta"

Lectura primero. Lo demás se agrega después.

### S17 — Sincronizar contra tabulación (pantalla de admin)

> "implement admin 'Sincronizar contra tabulación' screen in Vesta PWA with sheet-id input, preview/dry-run + execute, reusing `scripts/cruzar_tabulacion.php` logic"

- **Quién**: solo admin (`esAdmin`). La pestaña se oculta para los demás (`data-admin="true"`) y la ruta vuelve a exigirlo en el servidor.
- **Dónde**: pestaña **Sincronizar** en el grupo *Aplicación*, panel `panel-sincronizar`.
- **Qué pide**: el **sheet id** de la hoja de tabulación (o su URL), el **gid** de la pestaña (opcional) y la **programación destino** (de una lista, no un id escrito a mano).
- **Qué hace**: el cruce de `scripts/cruzar_tabulacion.php`, contra **una evaluación** (la de la programación destino): escribe `Empleados.Fecha_evaluacion`, deja `Estado = 2` a los retirados y crea la fila de `Asistencias` de quien tiene fecha y no tiene asistencia (`20` aplicó / `21` no aplicó).
- **Dos tiempos**: **Previsualizar** (no escribe nada, muestra los conteos) y **Ejecutar** (escribe y purga la caché). "Ejecutar" solo se habilita después de una vista previa.
- **La hoja de tabulación** se baja por HTTP (CSV publicado o compartido con el enlace) y, si eso no alcanza, con la API de Sheets: se elige la pestaña cuyo encabezado tiene `Cedula`. El `gid` es opcional.
- **Nada de lo que no viene se inventa**: sin `Cedula` en la hoja, el error lo dice; sin fecha, no se escribe fecha.
- **Alcance**: la evaluación de la programación destino tiene que estar dentro del alcance de cliente del actor, como en las otras nueve rutas de datos.

---

## Contrato de datos (verificado)

Origen de cada dato:

| Dato | Tabla | Nota |
|---|---|---|
| Padrón, meta, activos,Filters de dimensión | `Empleados` | `id` = `<evaluacion_id>-<nro>`; `Estado` 1=Activo 2=Inactivo (`Parametros`) |
| Asistencia de sesión, fecha, forma | `Asistencias` | `estado` 20=Aplicó, 21=No aplicó |
| Sesiones | `Programaciones` | `Estado` 6=Pendiente, 7=En proceso, 9=Finalizado |
| Sedes | `Lugares` | `Area_oficina`, `Ciudad`, `evaluacion_id` |
| Etiqueta de ciudad | `Ciudades` | `cod_municipio` → `Municipio` |
| Empresas | `Empresas` | `identificacion` (NIT) es la clave estable; `Empleados.Entidad` es texto libre |
| Puntajes y niveles BRP | `resultados` | 1 fila = (evaluación × dimensión de agrupación × grupo) |
| Participantes A/B | `resultados` | es el numerador de `aplicadas` |
| Meta del cliente, retiros | *fuera del Sheet* | los carga el líder/admin |

### Forma de `resultados` (verificada el 2026-12-15, 148 columnas)

| Letra | Columna | Qué contiene |
|---|---|---|
| **A** | `Descripcion` | la **etiqueta del grupo**: `General` (el total de la evaluación) o el nombre del grupo (`Vicepresidencia de Tecnología`) |
| B, C | `Numero de participantes Forma A` / `Forma B` | los aplicados del grupo (numerador de `aplicadas`) |
| D..AW | `<dimensión> - <forma> (puntaje transformado)` / `(nivel de riesgo)` | puntaje y nivel de cada dimensión |
| **AX / AY** | `PUNTAJE TOTAL ... intralaboral - Forma A` (puntaje / nivel) | gauge Intralaboral A |
| **AZ / BA** | `Puntaje total evaluación de estrés Forma A` (puntaje / nivel) | gauge Estrés A |
| **CP / CQ** | `PUNTAJE TOTAL ... intralaboral - Forma B` | gauge Intralaboral B |
| **CR / CS** | `Puntaje total evaluación de estrés Forma B` | gauge Estrés B |
| **DH / DI** | `PUNTAJE TOTAL ... extralaboral Forma A` | gauge Extralaboral A |
| **DX / DY** | `PUNTAJE TOTAL ... extralaboral Forma B` | gauge Extralaboral B |
| **EP** | `Maestra` | **vacía**: la calcula la capa de conexión |
| **EQ** | `Grupo Ocupacional` | la **dimensión** por la que se agrupó la fila: `Entidad`, `Area_1`, `Ciudad`, `Regional`… |
| **ER** | `Cobertura` | **vacía**: la calcula la capa de conexión |

- `EQ` es la penúltima columna y `ER` la última. El filtro de agrupación se aplica sobre `EQ`; la etiqueta de la fila es `Descripcion`.
- **Los nombres de columna traen saltos de línea dentro.** Al comparar hay que normalizar (trim + colapsar espacios). Se detectan por texto normalizado, nunca por letra de columna.
- Las filas se leen por **nombre de columna**, no por posición: la posición depende de cuántas columnas de dimensión se agreguen.

Cálculo de las dos columnas vacías (es la fase de cálculos pendiente):

```
maestra(grupo)  = COUNT(Empleados de la evaluación, Estado = 1, en el grupo)
cobertura(grupo)= 100 × (participantes_A + participantes_B) / maestra(grupo)
```

- El grupo se resuelve del par (`EQ`, `Descripcion`): si `Descripcion` = `General`, el grupo es **toda la evaluación**; si no, `Empleados[<dimensión>] = <Descripcion>`.
- `cobertura` de la fila es la **cobertura oficial** (aplicados sobre meta), no la de asistencia. Para AvVillas: 2.823 / 3.169 = **89,1 %** — el mismo 89 % del reporte de la psicóloga.
- Si `EQ` trae una dimensión que no se conoce, el grupo **no se calcula**: se devuelve `maestra: null` y `cobertura: null`, nunca un número estimado.

Criterio de aceptación: `Entidad = AvVillas` + dimensión `Area_1` ⇒ **8 filas** en `Descripcion`: Vicepresidencia Comercial · Vicepresidencia de Desarrollo de Negocios e Innovación · Gerencia de Tecnología · Gerencia Nacional de Operaciones · Gerencia Nacional de Crédito · Vicepresidencia de Talento y Gestión Corporativa · VP de Riesgos · Vicepresidencia Financiera.

Fórmulas (verificadas contra AvVillas `8f90ad9f`):

```
maestra(E, g)    = COUNT(Empleados WHERE evaluacion_id = E AND Estado = 1 AND grupo(g))
asistencias(E,g) = COUNT(DISTINCT Asistencias.Id_empleado WHERE estado = 20 AND empleado ∈ grupo(g))
aplicadas(E, g)  = resultados.Numero_de_participantes_A + _B   (por grupo)
cobertura_oficial = 100 * aplicadas / (meta − retirados)
cobertura_asistencia = 100 * asistencias / maestra
faltantes = meta − aplicadas − anuladas − sin_diligenciar − retirados
```

Aritmética de control (AvVillas): meta 3.432 · meta sin retirados 3.181 · aplicadas 2.823 · anuladas 4 · sin diligenciar 4 · retirados 251 · faltantes 350 · **cobertura oficial 89 %** · cobertura de asistencia 86,5 % (2.741/3.170).

Normalizaciones obligatorias:

- `Ciudad`: `"BOGOTA"` → `11001`; `""` / `"null"` → `(Sin ciudad)`. Sin `padLeft` (el código va sin cero inicial: `5001`=MEDELLÍN, `8001`=BARRANQUILLA).
- `Nivel de riesgo`: texto libre → enumerado canónico de 6 (`SIN_RIESGO`|`BAJO`|`MEDIO`|`ALTO`|`MUY_ALTO`|`CRITICO`), tolerando `Riesgo Medio`, `RIESGO ALTO`, `Sin riesgo o riesgo despreciable`.
- Fechas: `dd/mm/yyyy hh:mm` → ISO.
- `Id_empleado` → `(evaluacion_id, nro)`.

---

## Contrato de API

```
GET /api/evaluaciones
GET /api/dimensiones?evaluacion={id}
GET /api/cobertura?evaluacion={id}&entidad=&area1=&area2=&area3=&area4=&ciudad=&region=&cargo=&desde=&hasta=
GET /api/brp/resultados?evaluacion={id}&dimension=&grupo=
GET /api/brp/mapa-calor?evaluacion={id}&dimension=&entidad=&area1=&ciudad=
GET /api/pendientes?evaluacion={id}&entidad=&area1=&ciudad=&cargo=
```

Todos devuelven JSON. `cobertura` devuelve:

```json
{ "meta": {"recibidos":3432,"aplicadas":2823,"anuladas":4,"sinDiligencia":4,
           "retirados":251,"faltantes":350},
  "cobertura": {"oficial":89.0,"bruta":82.0,"asistencia":86.5},
  "denominadores": {"oficial":3181,"bruta":3432,"asistencia":3170},
  "porDia": [{"fecha":"2026-10-01","conteo":18}],
  "porMunicipio": [{"codigo":"11001","nombre":"BOGOTÁ. D.C.","forma":"B",
                    "maestros":1234,"asistentes":1101,"cobertura":89.2}],
  "porGrupo": [{"dimension":"Area_1","grupo":"Vicepresidencia Comercial",
                "maestra":1907,"asistentes":1552,"cobertura":81.4}],
  "estadoProceso": {"corteAsistencia":null,"tabulacion":null,"cierreRetiros":null},
  "fuentes": {"resultados": {"filas":3,"actualizadoEn":null}} }
```

Las cifras del ejemplo son de AvVillas y sirven como criterio de aceptación.

---

## Publicar el Sheet: pasos concretos (para lo que el owner no sabe hacer)

Hoy el Sheet está publicado como "cualquiera con el enlace". Eso expone `Usuarios` (contraseñas **en texto plano**; la clave de todos es `123`) y `Empleados` (cédula, nombre, teléfono, correo y foto de 4.519 personas). Cualquiera que tenga el link lo lee, y con una credencial trivial.

No hace falta tocar el sharing del archivo: **Google Sheets permite publicar solo algunas pestañas**.

### Opción A — Looker sigue leyendo la hoja, sin cambiar nada en Looker

1. Abrí la hoja → **Archivo ▸ Compartir ▸ Publicar en la web**.
2. En el desplegable **Publicar**, cambiá "Publicar toda la hoja de cálculo" por **"Seleccionar hojas"**.
3. Desmarcá `Usuarios`, `Empleados` y `Asistencias`. Dejá marcadas las que Looker necesita: `Ciudades`, `Parametros`, `Empresas`, `Evaluaciones`, `Lugares`, `Programaciones`, `resultados`.
4. Volvé a publicar. La URL pública no cambia, cambia el contenido publicado.

### Opción B — Looker necesita `Empleados`

Que no debería (el dashboard solo agrega), pero si la necesita: se publica una **copia saneada** — otra hoja con `Empleados` sin `Cedula`, `Tipo_Doc`, `Nombre_completo`, `Correo_Corporativo`, `Tel`, `Foto`, conservando las columnas de dimensión (`Entidad`, `Area_1..4`, `Region`, `Ciudad`, `Desc_Cargo`, `Forma`, `Estado`, `evaluacion_id`). Looker apunta a la copia y la original deja de estar publicada. La copia se regenera con un script (T12).

### Lo que no hay que tocar

- **No** cambies el link compartido del archivo: los usuarios de la app (psicólogos, clientes) entran por el link normal de Google, que es privado.
- **No** publiques `Usuarios` "por si acaso".

### Qué pasa con la PWA

La PWA no lee el Sheet por la URL pública: lee por la API, con service account u OAuth. Reducir o cerrar la publicación **no la afecta**.

### Orden

Esto es independiente de la PWA y se puede hacer hoy. Pero hasta que se haga, las contraseñas están publicadas: es el punto de mayor urgencia de toda la lista.

---

## Tasks

| ID | Unidad | Specs | Ruta | Estado |
|---|---|---|---|---|
| T1 | Cimientos: versionar el módulo base, rama, este documento, `baremos.js` | S5, S12, S15 | inline | **cerrado** — rama `feature/asistencia-pwa-lectura` (+ `export/vesta` para el deploy), documento con S1–S16, baremos en `baremos.mjs` y `Baremos.php` |
| T2 | ConnectionLayer + API de lectura (`/api/evaluaciones`, `/api/dimensiones`, `/api/cobertura`) | S1, S5, S7, S14 | delegado | **cerrado** — `ConnectionLayer` + `SheetAdapter`/`MySQLAdapter`/`FixtureAdapter`; rutas `/api/evaluaciones`, `/api/cobertura`, `/api/resultados`, `/api/faltantes`, `/api/me`; alcance por cliente con `Alcance`/`AlcanceCliente` |
| T3 | Shell de la PWA: plantilla, tokens, SW, manifiesto, 4 pestañas | S6 | delegado (mismo worker que T2) | **cerrado** — instalable (manifiesto + SW + iconos versionados); `.mjs` servido como JavaScript (L25: LiteSpeed lo mandaba como `octet-stream` y el navegador rechazaba el módulo) |
| T4 | Pestaña 1 + panel de conciliación + indicador de cobertura | S1, S7 | delegado (mismo worker que T2) | **cerrado** — filtros por área/regional/empresa/ciudad/cargo, histograma por día, tablas por ciudad y por grupo, KPI de cobertura. La tabla por ciudad es una fila por ciudad, con el desglose A/B dentro de la fila (L50) |
| T5 | Gauges + pestañas 2 y 4 | S2, S4, S12 | delegado | **parcial** — gauges y pestaña 2 (Resultados) cerrados, con baremos oficiales (L28); la pestaña 4 "Pruebas adicionales" sigue siendo un placeholder honesto (S4) |
| T6 | Mapa de calor | S3 | delegado | **cerrado** — `pintarMapa()` dentro de Resultados, agrupable por área/ciudad/regional, con color por nivel |
| T7 | Pendientes por programar | S8 | inline | **cerrado** — por decisión del owner alcanza con el listado de faltantes que ya existe (activos sin fila en `Asistencias`, filtrable y exportable a CSV); no se agrega pantalla nueva (L48). El CSV ahora incluye `cedula` y `nombre_completo` (L49) |
| T8 | Novedades de personal (escritura) | S9 | diferido al corte de escritura | **diferido** — AppSheet sigue escribiendo; fuera de alcance de este corte |
| T9 | Cierre: rol Consulta, superficie publicada del Sheet, despliegue en deseguridad.net | S6, S14 | diferido | **cerrado en su versión actual** — desplegado en `vesta.tecnoinnsoft.com`, acceso admin y cliente por la identidad del CRM con login temporal, alcance por cliente resuelto; la superficie publicada del Sheet quedó cerrada (401) y el público ve el Benchmark BRP. Pendiente: el origen sigue siendo `tecnoinnsoft.com`, no `deseguridad.net` |
| T10 | Script de despliegue del bundle al subdominio (SFTP por paramiko, patrón de `la-llave/scripts/deploy_prod.py`) | S6c | diferido | **cerrado** — `deploy/deploy_web_cloud.py`; sube `src/` y `public/` desde el repo, no desde una copia (L26) |
| T11 | Descubrir los baremos desde el dato (cortes por dimensión y forma) y confirmar los oficiales | S12 | diferido | **cerrado** — cortes oficiales del Manual general de la Batería, factor por factor y por nivel ocupacional (L28): 173/174 coinciden con el nivel que trae el dato (antes 116/174) |
| T12 | Copia saneada de `Empleados` + republicación selectiva del Sheet | S14 | diferido (urgente) | **cerrado por otra vía** — el Sheet no está publicado (todas las pestañas devuelven 401) y la cara pública es el Benchmark BRP estático; la PII de `Empleados` (4.519 personas) no está expuesta |
| T13 | Pantalla admin "Sincronizar contra tabulación" (sheet id + vista previa + ejecución) | S17 | inline | **cerrado** — `TabulacionCsv` + `TabulacionDescarga` + `SincronizarService`, ruta `POST /api/sincronizar-tabular` (admin + alcance), panel `panel-sincronizar`, escrituras por lotes; 59 asserts nuevos, suites PHP (466) y JS (76) en verde (L36) |
| T14 | Auditoría en las pestañas existentes: `login` (inicio de sesión) y `Control_Asistencias` (quién abre/cierra/consulta sesión) | S11 | inline | **cerrado** — `AuditoriaService` escribe por nombre de columna en `login` (callback y login SSO crean la fila `Abierto`; logout la cierra con `fecha logout` + `Cerrado`) y en `Control_Asistencias` (abrir/cerrar/reabrir/consultar sesión; `Estado` = UUID del `device` del login). La pestaña `login` no se cachea en disco (trae `Contraseña` heredada). La escritura de control corre tras `finish_request`. 52 asserts nuevos; suite PHP 618 y JS 86 en verde; commit `2270adc`; producción **1.7.3** verificada por `/api/salud` (L48) |

T2–T4 son **una sola unidad de comportamiento** (ver la cobertura en la PWA): un solo worker, un solo commit. T5–T7 pueden ir en paralelo después, con superficies de edición disjuntas.

---

## Log

### L1 — 2026-12-15 — pedido original (verbatim)

> "necesito crear una micro app que se pueda descargar com pwa desde la pagina de deseguridad.net, y tiene estos features:
> pestaña de cobertura de asistencia [...] con filtros por area, regional, empresa, ciudad, cargo y mostrando los histogramas por día, las tablas de asistencia por ciudad y cobertura
> la pestaña de Resusltados BRP en donde se muestran los riesgos: [...] con filtros por área y mostrando cobertura y gauges con el nivel de riesgo de los 3 formularios y tipo de Forma
> y toca crear otra pestaña con una grilla filtrando por tipo de grupo ocupacional (area1, ciudad, regional), con los 6 niveles de los gauges mostrando en color el nivel de riesgo, una fila por cada nivel y las columnas los niveles estres forma a y b, intra forma a y B, extra forma a y B).
> pestaña para pruebas adicionalesmostrando el gauge y la tabla
> crear un acapa de conexion que actualemtne es a un google sheet (https://docs.google.com/spreadsheets/d/e/2PACX-1vSc4ntXj8bvnVi09zTotBlnAugpLupJyK5N9II-iesNsI_lF34noIlEvdsgL4OcI6U8Sm0Z3WvAgxpk/pubhtml), pero podria ser una base de datos tambien de mysql o maria db.
> muestrame el plan primero."

### L2 — 2026-12-15 — correcciones del usuario al plan

> "del modulo B, hoy al asignar alguien a la asistencia lo marca como aplico por defecto, solo se cambia el estado y la observacion por defecto de no no aplica Voluntariamente, cuando no diligencia, que es 1 de 1000 veces como pudiste ver, para no hacer doble accion."
> "la app no borra de asistencia si marca no aplico , solo cuando se selecciona que no asistio, y se debe corregir por error de digitación o similar"
> "marcado masivo puede estar bien pero como explique no se usaría."

### L3 — 2026-12-15 — el modelo de cobertura real (reporte de la psicóloga)

> "Cobertura con meta de cliente, mas los anulados y sin diligenciar"
> "los retiros los entregan como listado de cedulas por lo general"

Reconciliado contra el Sheet: meta 3.432 · sin retirados 3.181 · aplicadas 2.823 · anuladas 4 · sin diligenciar 4 · retirados 251 · faltantes 350 · oficial 89 %. La cobertura de la app (86,5 %) es otra métrica y va con su denominador.

### L4 — 2026-12-15 — el mapa de calor se corrige

> "D no, el mapa de calor en las filas va el grupo ocupacional filtrado y en columnas si esta bien, lo que define el riesgo es el color de las celdas"
> "D sin numeros en celdas solo colores"

### L5 — 2026-12-15 — ubicación y alcance

> "en donde va a vivirel feature? acá: D:\desarrollo\janus-modulos\Asistencia"
> "lectura es la funcionalidad que me falta"

### L6 — 2026-12-15 — análisis propio: el módulo ya existe

El módulo en el monorepo (`Asistencia/`) ya tiene `backend/` (PHP 8.1 sin framework, `Router` propio, `GoogleClientFactory` con OAuth y service account, `CruceWriter`), `bench/` (OCR de planillas en papel, con resultados medidos) y `asistencia-review/` (verificación en escritorio; en el repo de la app queda fuera por ser datos de personas). Decisiones ya tomadas que el plan respeta: OAuth preferido sobre service account (la historia del Sheet debe nombrar a una persona), cruce como snapshot y no append, y `firma`/`correo` nunca se escriben.

La asistencia real no viene de AppSheet: viene de **papel → foto → OCR → revisión**. Por eso el corte es de lectura y la captura en papel no se toca.

### L7 — 2026-12-15 — entorno de trabajo

No hay PHP en el PATH de esta máquina (XAMPP vacío). Docker 29.6.2 responde ⇒ lint y tests PHP con `docker run --rm -v <backend>:/app -w /app php:8.1-cli`. Node v22.18.0 disponible ⇒ `node --test` para el front.

### L8 — 2026-12-15 — pendientes con terceros

1. Link de la hoja `resultados` externa (ya está en el Sheet; falta confirmar el grano final por dimensión de agrupación).
2. Que la salida de tabulación exporte `anuladas` y `sin_diligenciar` por grupo, y una fila por grupo de cada dimensión de agrupación (Área_1, Ciudad, Regional, Entidad).
3. Que los baremos por dimensión se confirmen contra el panel de estilos de Looker (el repo tiene los valores oficiales en `Benchmark BRP/index.html:1376`; el estrés tiene una diferencia de 0,1 entre el repo y el gauge).

### L9 — 2026-12-15 — el front se despliega en Hostinger, no desde el backend

> "el front que sea js puro para poder subir al hostnger cloud compartido en subdominio de deseguridad como se ha hecho en lallave.cick"

Consecuencias asumidas: bundle estático sin build en la raíz de un subdominio; `config.js` con la URL base de la API (relativa `./api` por defecto, para el caso de mismo origen); CORS en el backend como *fallback* si el API queda en otro host; el Service Worker cachea solo el shell; y **la API de lectura necesita autorización propia antes de exponerse en público** (CORS no alcanza: no restringe a curl). Ese punto queda como riesgo abierto explícito en S6b, no como detalle de implementación.

### L10 — 2026-12-15 — precedente de despliegue y entorno

- `lallave.click` = WordPress en un hosting compartido de Hostinger, desplegado por **SFTP con paramiko** (`la-llave/scripts/deploy_prod.py`): credenciales en `~/.config/gentle-ai/web-cloud-prod.env` (`WEB_CLOUD_SSH_HOST`, `_PORT` 65002, `_USER`, `_PASSWORD`), sitio en `/home/u143119490/domains/<dominio>/public_html`. El flujo es: zip → SFTP → `unzip` remoto → import SQL → `wp cache flush`.
- El bundle de este proyecto sigue ese patrón: se sube el contenido de `backend/public/pwa/` a la raíz del subdominio.
- **PHP 8.3.36 nativo** en `D:\desarrollo\xampp\php\php.exe` (XAMPP en D:, no en C:). El lint y los tests PHP se corren con ese binario; Docker (`php:8.1-cli`) queda de fallback.
- `backend/.env.example` trae dos IDs de spreadsheet reales (`GOOGLE_SHEET_REGISTRO_ID`, `GOOGLE_SHEET_MAESTRA_ID`). No son secretos (no dan acceso sin permiso), pero no deberían estar en una plantilla: moverlos al `.env` real.

### L11 — 2026-12-15 — forma de `resultados`, baremos por gauge y publicación del Sheet

> "el filtro es por la penultima columna EQ: Grupo ocupacional, ahora solo esta entidad y debe mostrar la columna descripcion"
> "luego filtro por Vicepresiedencia por ejemplo y en descricion van a salir 8 (vice de tecnologia, de talento himano administrativa, riesgo, operaciones...)"
> "los baremos cambian paa cada gauge, se muesran los limites oficiales, por lo que debemos es garantizar que las columnas puntaje total (AX o AZ) se marquen en el rango"
> "4. no sé como hacerlo"

Ajustes al contrato:

1. En `resultados`, la **dimensión** de la fila vive en `EQ: Grupo ocupacional` y la **etiqueta del grupo** en `descripcion`. `Area` viene vacía y no se usa. Los encabezados se detectan por texto, nunca por letra de columna.
2. Los baremos cambian por gauge: cada dimensión y forma tiene sus límites oficiales, que se muestran en la leyenda. El nivel se toma del dato; el puntaje, de la columna de **puntaje total** de esa dimensión y forma. Si el puntaje total cae fuera del rango del baremo, se marca (`fueraDeRango`) en vez de clampear en silencio.
3. Los baremos se pueden **recuperar desde el dato** (cada fila tiene puntaje y nivel): el corte entre bandas se acota con el máximo de una banda y el mínimo de la siguiente. Tarea T11. Esto confirma los baremos oficiales con evidencia, sin depender del panel de estilos de Looker.
4. La publicación del Sheet se documenta paso a paso en la sección "Publicar el Sheet". El owner no sabe hacerlo; es la tarea T12 y es lo más urgente de la lista.

### L12 — 2026-12-15 — datos reales: flujo OAuth, API de Sheets y front legacy

> "pero los datos no son los reales"
> "sale esto del link http://127.0.0.1:8093/auth/login: Error iniciando la autorizacion: Todavia no hay autorizacion. Abrí /auth/login una vez."
> "1. Error 400: invalid_scope"
> "en teoría me autentique: pero ya no deja hacer nada"

Hecho y verificado (commits `19163c1`, `738c1ce`, `f6db282`, `99027c1`, `fed6a20`):

1. **Flujo OAuth circular**: `authUrl()` y `storeTokenFromCode()` llamaban a `client()`, que exige token. Se extrajo `oauthClient()` (cliente sin token). Además `createAuthorizationUrl()` no existe en apiclient v2: es `createAuthUrl()`.
2. **`invalid_scope`**: `createAuthUrl($scope, $queryParams)` aplana su primer argumento como scopes. Se le pasaba un array asociativo y el scope llegaba como `...drive.file offline consent 1`. Ahora el scope va como string y solo `include_granted_scopes` como parámetro. Test de regresión en `conexion.test.php`.
3. **`client()` con token vigente rompía**: el token de Google trae `created` + `expires_in`, no `expires_at`. El guard leía una clave indefinida, creía que estaba vencido y llamaba `refreshToken()` sin argumentos (en v2 es `refreshToken($refreshToken)`) → `ArgumentCountError` y 500 en `/api/evaluaciones`. Ahora usa `isAccessTokenExpired()` y `fetchAccessTokenWithRefreshToken()`.
4. **`SheetAdapter`**: `spreadsheets()`/`values()` no existen en apiclient v2; son las propiedades `spreadsheets` y `spreadsheets_values`.
5. **Service account de Mercury** (`mercurio-db-backup@auto-agente-ai-test`): su proyecto `461021783972` fue eliminado; Google responde 403. Queda como `secrets/service-account.json.bak`. El JSON nuevo de la mini app (mismo `client_id`, secret rotado, redirect `http://localhost:8088/callback`) quedó instalado en `secrets/oauth-client.json`.
6. **Iconos de la PWA** sin versionar: el manifest, el `index.html` y el precache del `sw.js` los referencian; sin ellos la PWA no es instalable y `cache.addAll` rechaza el precache completo.
7. **Front legacy de `/`**: `public/js/app.js` arrancaba con `<?php` (sin código PHP debajo) — el navegador cortaba en el primer `<` y el dashboard quedaba en cero con todo en 200. Corregido y con test (`tests/js/legacy.test.mjs`).

Bloqueantes vigentes:

- **La API de Sheets está deshabilitada en el proyecto `1080856826609`** (el de la mini app). Google responde 403 `accessNotConfigured`. Es una acción de consola del owner: habilitar `sheets.googleapis.com` en ese proyecto. Hasta entonces `/api/evaluaciones` y `/api/cobertura` no leen la hoja real.
- **El front legacy tiene el HTML y el JS de generaciones distintas**: `public/index.html` define `tabla`, `tbody`, `in-1..in-4`, `tabla-resumen`, `tabla-nota`; `public/js/app.js` busca `panel-imagenes`, `tbody-programaciones`, `detalle`, `i-buscar`, `filtro-velo`, `p-revisar` (9 ids que no existen). El script que corresponde a ese HTML solo existe inline en `bench/build-review-app.mjs` (generador del snapshot de revisión). El dashboard pinta los KPI y muere con `Cannot set properties of null (setting 'hidden')`. Ambos archivos vienen del mismo commit `427a074`: el desajuste es preexistente, no lo introdujo este trabajo.

### L13 — 2026-12-15 — ID de la maestra con una letra menos, API de Sheets habilitada y front legacy restaurado

> "este es el id entre d/ y /edit: 1O52YsfF_YFCmkC1LYfDbIeKPpa87eC9gLobC9zFAiRw"
> "este debe ser el id de Sheets: 1674445228"

1. **El `1674445228` no es un spreadsheetId**: es el `gid` de la pestaña `resultados` (verificado contra la API: ese valor como ID devuelve 404; `resultados(1674445228)` aparece en la lista de pestañas de la maestra). El ID real es el texto entre `/d/` y `/edit`.
2. **El ID en `.env` tenía una letra menos**: 43 caracteres contra 44; faltaba la `C` en `...pa87eC9gLob...` (posición 30). Por eso Google respondía 404 `Requested entity was not found` aunque la cuenta sí tenía acceso. Corregido en `.env` y en `.env.example`. Con el ID correcto la API devuelve 200, título `MiAsitenciaBRP`, y las 22 pestañas (incluida `resultados`).
3. **La API de Sheets ya quedó habilitada** en el proyecto `1080856826609`: el 403 `accessNotConfigured` desapareció. `/api/evaluaciones` responde 200 con datos reales y `/api/cobertura?evaluacion=8f90ad9f` responde 200 con padrón 3426 y aplicadas 2823. Oficial/bruta quedan `null` porque todavía no llega la tabulación externa con meta/recibidos/retirados (diseño previsto, no regresión).
4. **Front legacy restaurado** (decisión del owner: "Restaurarlo"): `public/js/app.js` reescrito contra los ids que `index.html` realmente define (`tabla`, `tbody`, `in-1..in-4`, `kpi-*`, `tabla-resumen`, `tabla-nota`, `footer-meta`). Estado del cruce desde la `accion` de la fila (ASIGNADO→atada, SIN ATAR→sin-atar, DECIDIR→por-decidir) con respaldo por `idProgramacion`. Funciones puras exportadas para node (`esc`, `urlFoto`, `clasificar`, `filtrar`, `contar`, `iniciar`); `tests/js/legacy.test.mjs` queda en 19 tests, incluida la verificación estática HTML↔JS. Verificado en navegador: consola limpia salvo el aviso de `id`/`name` en los inputs de edición, KPI FOTOS 71 / ATADAS 52 / SIN ATAR 18 / ASISTENTES 400. Los botones de escritura (`Guardar`, `Subir a Sheets`) no se ejercitaron en navegador a propósito.
5. Las "71 fotos" son las 71 imágenes de `bench/prepped/`; `/api/cruce` sirve el snapshot local `bench/out-71/registro.json` (generado 2026-10-23, origen `out-3x/consenso.json`): 52 atadas, 18 sin atar, 1 por decidir; `total_bruto=400` es la gente contada, no la cantidad de fotos.

Siguiente paso: `/api/resultados` para la pestaña 2 (gauges), y recordatorio de que sin auth por usuario (rol Consulta) esto no se expone en público.

### L14 — 2026-12-15 — `/api/resultados` y pestaña 2 (gauges) cableadas

> "dale" (autorización para implementar `/api/resultados` + pestaña 2)

1. **Ruta**: `/api/resultados?evaluacion=&dimension=&grupo=` (mismo patrón que `/api/evaluaciones` y `/api/cobertura`; el borrador del contrato decía `/api/brp/resultados`). Sin `evaluacion` → 400 "Falta el parámetro evaluacion.".
2. **Backend**: `src/ResultadosService.php` lee la pestaña `resultados` por texto de encabezado normalizado (nunca por posición): dimensión = `Grupo Ocupacional`, grupo = `Descripcion`, participantes A/B, y los 6 pares puntaje-total/nivel. La pestaña no trae columna de evaluación, igual que ya hacía `CoverageService` con las aplicadas: la maestra se calcula contra la evaluación pedida (activos `Estado=1`; `General` = toda la evaluación; dimensión desconocida → `maestra: null`). `src/Baremos.php` es espejo deliberado de `public/pwa/js/baremos.mjs` (límites por gauge fijados por test en ambos lados): puntaje fuera del baremo → `fueraDeRango: true` y `nivel: null`, nunca clamp silencioso (S12); puntaje vacío → `null` ("Sin dato"), nunca 0.
3. **Front**: pestaña 2 con KPIs (Muestra/Evaluados/Forma A/Forma B/% Cobertura), select de dimensión y grupo, y 6 tarjetas de gauge. Decisión: barra CSS con gradiente de bandas desde los límites del baremo + marca del puntaje, en vez de copiar `brp-gauge.js`/`drawCore` al bundle por ahora (menos peso, cero dependencia externa; el gauge circular puede volver si se pide). El nivel lo pone el dato normalizado; la app no lo recalcula.
4. **Verificación**: `resultados.test.php` 35 ok; `app.test.mjs` 20/20 (nuevas `normalizarResultados`, `filasDeDimension`, `filaPorGrupo`, `formatearPuntaje`); suites existentes verdes (PHP 187 asserts, JS legacy/manifest/sw/baremos). Contra datos reales: `dimension=Entidad&grupo=General` → A=724, B=2099, aplicadas=2823, maestra=3170, cobertura=89,1 (el 89 % oficial redondeado), y los 6 gauges con baremo. La pestaña hoy solo tiene esa fila `General`: las filas por grupo/dimensión llegan con la tabulación externa (S13).
5. **Pendiente en esta feature**: pestaña 3 (mapa de calor, T6) y pestaña 4 (pruebas adicionales); auth por usuario rol Consulta antes de exponer en público (T9); T11 (confirmar baremos) y T12 (republicación saneada) siguen abiertos.

Risk: none (endpoint nuevo aditivo; no cambia contratos existentes).

### L15 — 2026-12-15 — bug: 6885,4 % de cobertura (tabulación cruzada con la evaluación equivocada)

> "% Cobertura 6885,4 % — 2.823 aplicadas sobre 41 de maestra ????"

1. **Causa**: la pestaña `resultados` no trae `evaluacion_id` (es la tabulación vigente, hoy la de AvVillas: 2823 aplicadas). El selector de la PWA abría por defecto con la primera evaluación con gente (`7658d9d1`, BRP-STT-2026, 41 activos) y `ResultadosService` cruzaba esa maestra con las aplicadas de AvVillas: 100 × 2823 / 41 = 6885,4 %.
2. **Fix en tres capas**: (a) `ResultadosService`: si las aplicadas superan la maestra de la evaluación pedida, la cobertura va `null` con nota "corresponde a otra evaluación" (la maestra se sigue mostrando: es un dato verdadero de la evaluación elegida; la ficción era el cociente). (b) `CoverageService`: la misma guarda para `meta.aplicadas` de la pestaña 1 (4000 > 3169 en el fixture → `null` + nota). (c) Front: `evaluacionPorDefecto()` elige la evaluación de mayor maestra al abrir, no la primera de la lista.
3. **Verificación**: RED primero (PHP resultados: 300 % en el fixture; cobertura: aplicadas 4000; JS: export inexistente). GREEN: PHP resultados 38, cobertura 96, resto de suites verdes; JS app 21/21. En vivo: `evaluacion=7658d9d1` → cobertura `null` + nota; `8f90ad9f` → 89,1 % intacto; `/api/cobertura` STT → `meta.aplicadas: null`, AvVillas → 2823.

Risk: none (guardas aditivas sobre el endpoint nuevo; la pestaña 1 solo anula un número que ya era incoherente).

### L16 — 2026-12-16 — limpieza del trabajo concurrente: defectos corregidos y árbol versionado

> "C" (limpiar y versionar el trabajo concurrente, y después implementar el SSO con el contrato real del broker)

**Estado que se encontró**: había trabajo de otro autor sin commitear (pestañas 3/4, filtros disponibles, exportación CSV de faltantes, esqueleto de SSO, cambio de baremo del estrés a RES 2764) y `.gitignore` borrado en el árbol. Todo se revisó antes de versionarlo; se corrigieron los defectos que se encontraron.

**Defectos corregidos (con test en rojo primero)**:
1. **`etiquetaGrupo()` no existía** → `/api/faltantes?grupo=…` respondía 500 en cada enlace por grupo. Implementado como la misma ruta de columnas que usa `porGrupo()`.
2. **`meta` inventada**: `Evaluaciones.Meta` está VACÍA en 8 de 9 evaluaciones (solo AvVillas tiene `0.8`). El servicio devolvía 80 por defecto y el front lo pintaba como objetivo del cliente. Ahora: `null` cuando la hoja no lo dice, y el front no inventa umbral ni color de veredicto (`umbralMeta()`).
3. **Escala de baremo inventada** cuando faltaba el gauge (`[20,40,60,80,100]`): ahora se muestra el puntaje y se dice "Sin baremo".
4. **Null pintado como 0**: "Faltan" usaba `Number(x) || 0` y mostraba 0 faltantes cuando faltaba el dato (`faltantesDe()` → null → "Sin dato").
5. **Notas de la API invisibles**: seis selectores (`#notas`, `#bloque-notas`, `#notas-res`, `#bloque-notas-res`, `#resumen-filtros`, `#btn-limpiar`) no existían en el HTML → las explicaciones del backend nunca se veían. Agregado el markup.
6. **"Todas" desaparecía** del selector de empresa de Resultados: la pestaña se auto-estrechaba a la primera entidad y no se podía volver a abrir.
7. **Enlace CSV por ciudad mal acotado**: las filas "(Sin ciudad)" perdían el filtro y exportaban todos los faltantes. Ahora el backend entiende la marca "(Sin …)" como "los que NO lo tienen".
8. **"Retirados" no eran retirados**: el conteo era de inactivos (`Estado=2`), no de los retirados del cliente (251 en la aritmética de control, que llega con la tabulación externa). Renombrado a "Inactivos" con nota que aclara la diferencia.
9. **Texto doble-codificado en la hoja**: 296 celdas de `Empleados` traen "DirecciÃ³n" (doble UTF-8, confirmado en la respuesta cruda de Google). `Codificacion::reparar()` lo arregla en el único lugar por donde pasa toda celda (`SheetAdapter::texto()`): "Dirección General" volvió a una sola etiqueta (21 → 20 valores distintos en `Area_1`).

**Verificación**: PHP 250 asserts (conexion 38, router 39, cobertura 96, evaluaciones 16, resultados 39, codificacion 12, faltantes 10) y JS 63 tests (app 23, legacy 19, manifest 7, sw 4, baremos 10), todo verde. En navegador (localhost:8088/pwa): 3 pestañas, consola limpia, notas visibles, "AvVillas" sin mojibake, "Todas" sin auto-estrechar, 6 gauges con la leyenda RES 2764, inactivos 254 etiquetado.

**Pendiente**: la pestaña 4 "Pruebas adicionales" sigue siendo un placeholder honesto (no hay columnas de pruebas complementarias tabuladas todavía); el SSO se implementa en la rebanada siguiente contra el contrato real del broker.

Risk: item 3 (contrato de la API: `meta` puede venir null y `retirados` pasa a llamarse `inactivos`; ambos los consume solo esta PWA).

### L17 — 2026-12-16 — SSO con el contrato real del broker y guard de sesión en las rutas de datos

**Qué se encontró revisando el esqueleto sin versionar**: su contrato con el broker no existía. `SsoAuth` posteaba a `/sso/exchange` con `{code, client_id, client_secret}` y leía `access_token` del nivel superior; el broker real (Mercury) expone `POST /auth/exchange-code` con `{code, app_slug}` (+ `app_secret` opcional = `HMAC_SHA256(secreto, code)`) y responde `{success, data:{access_token, ...}}`. Además la identidad se leía de `id` del nivel superior, cuando el broker la manda en `data.user.id`. Ese archivo nunca se commiteó: se reemplazó por la implementación correcta.

**Implementado**:
- `src/SsoBroker.php`: canje contra `/auth/exchange-code`, envelope `data.*`, reintentos solo ante 5xx (un 4xx no se reintenta), 5xx con token = éxito, errores traducidos a códigos públicos (`SSO_CODE_INVALID`, `SSO_BROKER_UNAVAILABLE`, `CODE_MISSING`) sin filtrar los del broker, `app_secret` como HMAC del code, y lectura de identidad desde `/me/identity` (`data.user`, `tenants`, `permissions`). Transporte HTTP inyectable → contrato probable sin red.
- `src/SsoToken.php`: verificación local del JWT HS256 (firma con `hash_equals`, `aud` = slug de la app, `exp` vigente, algoritmo `none` rechazado) — sin `aud`, un token emitido para otro módulo pasaba `/me/identity` y se aceptaba como identidad de esta app.
- `src/SsoAuth.php`: sesión con cookie `HttpOnly`/`SameSite=Lax`/`Secure` según HTTPS, `session_regenerate_id` al guardar y al cerrar (session fixation), identidad en sesión, `return_to` restringido a caminos internos (nada de `//host` ni URLs absolutas: redirect abierto) y URL de reingreso con `lanzar` + `return_to` como hace Faro.
- `src/SsoNoAutenticado.php` + guarda en `public/index.php`: las 9 rutas de datos (`/api/evaluaciones`, `/api/cobertura`, `/api/resultados`, `/api/faltantes`, `/api/cruce`, `/foto/{id}`, `/api/push`, `/api/correcciones` y la página legacy) exigen sesión y responden **401 con la URL de reingreso**. Quedan públicas solo `/api/salud`, `/api/me`, `/sso/callback`, `/sso/logout` y el callback de OAuth de Google.
- La PWA maneja el 401: si viene `loginUrl`, lleva al login en vez de mostrar un error pelado.
- `.env.example` con los nombres reales (`MERCURIO_BASE_URL`, `SSO_APP_SLUG`, `SSO_APP_SECRET`, `SSO_JWT_SECRET`, `SSO_SHELL_URL`, `SSO_REQUIRED`) y sin los IDs de spreadsheets, que viven solo en `.env`.

**Comportamiento**: sin esas variables, el módulo se sigue sirviendo abierto (para trabajar en local) y deja una advertencia en `php_error.log`: "se sirve SIN SSO… No publiques el módulo así". Con `SSO_REQUIRED=1` el guard se fuerza aunque no haya broker.

**Verificación**: `sso.test.php` 37 asserts (contrato, reintentos, envelope, verificación de firma/audiencia/vencimiento, `return_to`); suite completa PHP 287 asserts y JS 63, verde. En vivo con el guard activo: las 9 rutas devuelven 401 con `loginUrl`, `/api/salud` sigue 200; sin SSO: las mismas rutas devuelven 200 con los datos de siempre (9 evaluaciones, maestra 3170, 1 fila de resultados).

**Pendiente (decisión del owner)**: (1) los valores de `MERCURIO_BASE_URL`, `SSO_APP_SLUG`, `SSO_JWT_SECRET` y `SSO_SHELL_URL` en el `.env` del servidor; (2) el registro de la app en el portal de entrada con `launchUrl` = `https://<subdominio>/sso/callback` y `targetOrigin`; (3) el aislamiento por cliente (S14): falta la columna `Usuarios.ClienteId` para atar cada usuario a su cliente, así que el guard autentica pero todavía no filtra por empresa.

Risk: item 2 (seguridad: las rutas de datos ahora exigen sesión cuando el SSO está configurado; cambia el contrato de acceso del API).

### L18 — 2026-12-16 — qué falta para el aislamiento por cliente (S14), según el modelo real del CRM

**Hallazgo central**: el `id_company` de la hoja (`901307114`) **no** es el `entidad.id` del CRM (llave surrogada: 128, 2476, 2438…). El `id_company` tiene forma de **NIT**, y en el CRM el NIT vive en `entidad.identificacion` (ej. `830057687` = ATECNO S.A.S., `860002964` = Banco de Bogota), que es el mismo valor que aparece en `id_company`. Plausible, **no verificado**: hay un desajuste de dígitos sin resolver (`901307114` en la hoja vs `9013071149` en `clientes_facturacion.json`).

**Lo que el CRM sí tiene**:
- `entidad_usuario` (usuario ↔ entidad, sin columna de tipo): un usuario puede estar en **N** entidades. No existe `tipo_relacion`, ni rol "proveedor" ni "cliente" (`crm-laravel`, 0 coincidencias).
- `app_entidad` (app ↔ entidad, con `estado`): una entidad solo es visible si tiene la app en estado `Activo`.
- `rol_id`: `SuperAdmin` / `Comercial` / `Operaciones` / `Finanzas`; **todos** los roles no-admin tienen la misma lista de vistas. El bypass de admin (`rol_id === 1`) existe **solo** para el catálogo de apps, **no** para los tenants: un admin sin filas en `entidad_usuario` recibe `apps` completo pero `tenants: []`. O sea: "admin ve todo" **no** es la semántica del CRM y no se puede suponer.

**Cómo llega el alcance al módulo**: el portal de entrada no manda datos de entidad (`X-Tenant-Id` se ignora explícitamente) y el JWT del broker **no** lleva `tenant_id`. El `identity` del canje es solo `{id, email, nombres}`. Por lo tanto **el módulo tiene que llamar a `/me/identity` por su cuenta** (eso ya lo hace: `SsoBroker::identidad()`) y leer `data.tenants[]` = `{id, nombre, dominio, linea, apps}` + `data.user.rol_id`.

**Diseño propuesto (a decidir por el owner)**:
1. "Proveedor" y "cliente" **se derivan de la cantidad de tenants** (N>1 vs 1), porque el CRM no lo codifica. Queda como convención, no como dato.
2. El módulo resuelve el NIT de cada entidad con `GET /api/v1/me/apps/<slug>/permisos` del CRM usando el `sanctum_token` que devuelve el canje (respuesta `permisos[].{entidad_id, identificacion, estado}`). Mercury **no** proxea ese endpoint: hay que llamarlo al CRM directo.
3. Con esa lista de NITs se arma la allowlist y la API filtra `Evaluaciones.id_company`; una evaluación fuera de la allowlist se rechaza (403), nunca se devuelve.
4. **Fail closed**: sin tenants, sin NIT o sin mapeo → no hay datos, con mensaje explícito.
5. **Admin**: no se usa `rol_id === 1` como "ve todo" (el CRM tampoco lo hace). Si el owner quiere que un admin vea todos los clientes, es una regla **explícita y configurable** en el módulo.

**Bloqueos de infraestructura (no son código)**:
1. El slug de la app debe entrar en la allowlist de Mercury (`config/apps_allowlist.py`): sin eso, `/me/identity` responde 503.
2. `MERCURIO_SSO_APP_SECRETS_ASISTENCIA` sin provisionar en Mercury (hoy hay MINERVA, FAMA, CONCORDIA y TIS).
3. `scope_label`: el CRM entrega `v2` y Mercury espera `v1` por defecto → la ruta viva lanza `ContractViolation` y responde 503. Hay que fijar `SAILUS_SCOPE_LABEL=v2` (o el equivalente del portal, `JANUS_MERCURIO_EXPECTED_SCOPE_LABEL`).

**Nota**: mientras tanto, el guard de sesión ya está puesto: sin sesión no se devuelve cobertura, resultados, fotos ni el cruce. Lo que falta es *quién ve qué cliente*, no si está abierto.

Risk: none (esta entrada es investigación; no cambia código).

### L19 — 2026-12-16 — corrección de L18 y el hallazgo que define el aislamiento

**Corrección**: en L18 asocié `901307114` con AvVillas. **Es falso**: ese `id_company` es de "BRP - VORTICE - 2025". El `id_company` de AvVillas (evaluación `8f90ad9f`) es `860035827`. No hay, por lo tanto, ningún desajuste de dígitos que resolver: la supuesta anomalía era mi lectura equivocada de la fila.

**El `id_company` de las 9 evaluaciones** (verificado contra la hoja):
`901307114` VORTICE-2025 · `830057687` ATECNO-2025 · `860002964` BBOG-2025 · `9019405708` AVC-2026 · `900903463` SOLCREAT-2026 · `901436224` STT-2026 · `800223957` CISP-S-2026 · `860035827` **AvVillas-2026** · `900034786` Federa-2026.

**Regla de NIT (verificada)**: el CRM guarda el NIT a veces con dígito de verificación y a veces sin él (`Aviatec SAS` = `9003233661`; `ATECNO S.A.S` = `830057687`). La comparación tiene que ser sobre los **9 primeros dígitos**, no el NIT exacto.

**Hallazgo que define el diseño**: contra las 141 entidades del CRM (`database/csv/Entidades.csv`, `Identificacion`), **solo 2 de los 9 clientes del BRP coinciden** (ATECNO `830057687` y Banco de Bogotá `860002964`). Los otros 7 no están registrados como entidad del CRM (aunque `901436224` (STT) sí aparece en `clientes_facturacion.json`, que es otra lista, de facturación).

⇒ **El CRM no es la fuente de verdad del universo de clientes del BRP; la hoja lo es.** Un aislamiento construido como "el usuario ve las entidades que tiene en el CRM" dejaría a AvVillas (y a 6 clientes más) sin nadie que los vea, y no por una regla: por datos que faltan.

**Diseño que se sigue (propuesto, a confirmar por el owner)**:
1. El módulo tiene su propio **registro de clientes**, derivado de la hoja (`id_company` + `Entidad` de `Empleados` + descripción de la evaluación), con el NIT normalizado a 9 dígitos.
2. Al iniciar sesión se resuelve la lista de NITs del usuario (tenants del CRM → `identificacion`) y se intersecta con el registro por NIT normalizado.
3. La API filtra por esa intersección; una evaluación fuera de la allowlist se rechaza (403). Sin intersección → **fail closed**, con mensaje explícito.
4. Las diferencias se **reportan** (clientes del BRP que el CRM no tiene, entidades del usuario que no son clientes del BRP): son datos que faltan, no un error silencioso.
5. **Admin**: no se usa `rol_id === 1` como "ve todo" (el CRM tampoco lo hace). Si el owner quiere que un admin vea todos los clientes, es una regla explícita y configurable del módulo.

**Quién falta y por qué**: (a) el owner decide la regla de admin; (b) el equipo del CRM registra como entidades los 7 clientes que faltan, con su NIT (el módulo puede reportar la lista exacta); (c) Mercury provisiona allowlist + secreto por app + `scope_label`.

Risk: none (investigación; no cambia código).

### L20 — 2026-12-16 — la pestaña `Empresas` cierra el circuito, y el admin sale de `entidad` + `entidad_usuario`

**Hallazgo**: la hoja tiene una pestaña **`Empresas`** (gid 475133313) que es el **registro de clientes**: `identificacion` (NIT) · `Company_name` · `Commercial_Name` · `Ciudad` · `Email`. Sus 9 filas son exactamente los 9 `id_company` de las evaluaciones:

`860002964` Banco de Bogota S.A. · `901307114` VORTICE S.A.S. · `830057687` ATECNO S.A.S · `9019405708` Aval Valor Compartido SAS · `900903463` SOLUCIONES CREATIVAS Y TUR · `901436224` SUPPLYING TOTAL TALENT (Grupo STT) · `800223957` CISP SVILUPPO DEL POPOLI · **`860035827` Banco AvVillas** · `900034786` Federacion de Pequeños pal (Fundepalma).

⇒ **`Empresas.identificacion` = `Evaluaciones.id_company` = NIT del cliente**, y coincide con `entidad.identificacion` del CRM (ATECNO `830057687` y Banco de Bogotá `860002964`, verificados en ambos). El registro de clientes ya está en la hoja: no hace falta un archivo de configuración nuevo.

**Regla de NIT**: el NIT se guarda a veces con dígito de verificación y a veces sin él (`Aviatec SAS` = `9003233661` en el CRM; `9019405708` = Aval Valor Compartido en la hoja). Comparación: **exacto primero; si no hay match, los 9 primeros dígitos**. En `clientes_facturacion.json` coexisten `8300138028` y `830013802` (el mismo cliente con y sin dígito), así que la regla debe ser determinista.

**La cadena, con el CRM como dueño del alcance**:
`entidad_usuario` (qué entidades tiene el usuario) → `entidad.identificacion` (NIT) → `Empresas.identificacion` (hoja) → `id_company` de la evaluación → filtro de la API.
Salta un paso: `/me/identity` devuelve el tenant como `{id, nombre, dominio, linea, apps}`, **sin NIT**. Para el NIT exacto hay que llamar al CRM `GET /api/v1/me/apps/<slug>/permisos` con el `sanctum_token` del canje (`permisos[].{entidad_id, entidad_nombre, identificacion, estado}`; Mercury no lo proxea). Mapear por nombre/dominio sería frágil: "Av Villas" / "Banco AvVillas" / "AVVILLAS" no son la misma clave.

**El admin sale del CRM, y el hueco está en `IdentidadTenantService`**: el bundle tiene dos nociones en paralelo — `apps` (catálogo **con** bypass de admin, `rol_id === 1` → todas) y `tenants` (entidades del usuario vía `entidad_usuario`, **sin** bypass). Un módulo que lee `tenants` (que es lo correcto para datos) no ve nada para un super-admin sin filas en `entidad_usuario`: "admin ve todos los clientes" **no está definido en ninguna parte** hoy. Dos salidas, y las dos son del lado del CRM:
- **(a) dato**: que el admin tenga filas en `entidad_usuario` para los clientes que debe ver. Es la vía que ya existe y no pide código, pero hay que mantenerla a mano cuando entra un cliente nuevo.
- **(b) código**: el mismo bypass de admin en `tenantsDe()` que ya tiene `appsDe()`. Es lo que se recomienda: no hay que recordar attachar nada, y el módulo recibe los tenants correctos por la vía normal.
En los dos casos, **el módulo no inventa la política**: aplica lo que el CRM entregue, y si no puede resolver el NIT de un tenant, lo reporta en vez de adivinar.

**Estado del onboarding (informado por el owner, rama del portal de entrada)**: módulo onboardeado con `apps/frontend/scripts/onboard-app.mjs asistencia --launch-url="https://asistencia.tecnoinnsoft.com/sso/callback" --entidades=2438,2593`, **sin** `module.json` en el portal de entrada (S3): la tarjeta y el destino salen de la fila en minerva. Se arregló un bug preexistente en Mercury (`apply_contract_guard` llamaba `redis_store.get()` sin `await` → caía al seed de 13 slugs y rechazaba el bundle): rama `fix/identity-allowlist-async`. Verificado: `/me/identity` → 200 con 15 apps, y `/api/v1/sso/launch?app=asistencia` → 302 a `https://asistencia.tecnoinnsoft.com/sso/callback?code=…&return_to=%2F&state=…`.

Risk: none (investigación; no cambia código).

### L21 — 2026-12-16 — aislamiento por cliente: registro desde la hoja, filtro fail-closed y reporte de diferencias

**Implementado** (con test en rojo primero: `alcance.test.php` 25 asserts, `evaluaciones.test.php` +3):

1. **`src/Alcance.php`** — el alcance en tres piezas:
   - `nitNormalizado()`: solo dígitos y, si son 10, el último es el dígito de verificación. Es la regla que hace que el NIT del CRM y el de la hoja se emparejen (`901940570` ↔ `9019405708`).
   - `registro()`: los clientes salen de la pestaña **`Empresas`** de la hoja (`identificacion`, `Company_name`, `Commercial_Name`), leída por texto de encabezado. No hay lista escrita a mano.
   - `resolver()`: cruza los NITs del usuario (del CRM) con el registro y devuelve `permitidos` (con el NIT **de la hoja**, que es el que compara con `id_company`), `sin_cliente` (entidades del usuario que no son clientes del BRP) y `sin_crm` (clientes del BRP que el CRM no conoce).
   - `puedeVer()`: fail closed. Sin allowlist no se ve nada; una evaluación sin `id_company` tampoco.
2. **`src/CrmCliente.php`** — `GET {CRM_BASE_URL}/api/v1/me/apps/{slug}/permisos` con el `sanctum_token` del canje (contrato verificado en `crm-laravel`: `MeController::appPermisos` → `{success, data:[{entidad_id, entidad_nombre, identificacion, estado}]}`, con `auth:sanctum` y `app_entidad.estado = 'Activo'`). Un 404 se distingue de un fallo técnico: "el CRM no encontró la app o el usuario no tiene acceso" ≠ "el CRM no respondió".
3. **`SsoBroker`** conserva el `sanctum_token` del canje (antes se descartaba).
4. **`SsoAuth`** guarda el alcance en la sesión (`nits`, `sin_cliente`, `sin_crm`, `error`) y expone `permitidos()` (null = SSO apagado, sin filtro) y `alcance()` (para reportar).
5. **Rutas**: `/api/evaluaciones` recorta la lista a los clientes permitidos; `/api/cobertura`, `/api/resultados` y `/api/faltantes` responden **403** con el detalle del alcance si la evaluación no es del usuario; `/api/me` devuelve el alcance.
6. **La PWA** pregunta `/api/me` al arrancar y, si no hay clientes, lo dice ("No tenés clientes asignados en el CRM: no hay datos que mostrar") en vez de mostrar tablas vacías.

**Verificación**: PHP 318 asserts y JS 64 tests, todo verde. Contra la **hoja real**: 9 clientes leídos de `Empresas`; con un NIT de CRM de AvVillas (`860035827`) el permitido es ese y los otros 8 aparecen como `sin_crm`; la variante de 9 dígitos (`901940570`) resuelve al NIT de la hoja (`9019405708`); `puedeVer('8f90ad9f')` true con AvVillas y false con el NIT de ATECNO.

**Estado con el `.env` local**: el owner ya puso `MERCURIO_BASE_URL=http://mercurio-fastapi-dev:8000` y `SSO_APP_SLUG=asistencia`, así que **el guard está activo**: las rutas de datos devuelven 401 sin sesión. Falta `SSO_SHELL_URL` (sin él el módulo no sabe a dónde mandar al usuario: ahora lo dice explícitamente en el 401 en vez de armar un loop) y `CRM_BASE_URL` (sin él el alcance por cliente queda vacío → fail closed). La URL del broker es la interna de Docker: desde esta máquina no se alcanza; desde la red del portal sí.

**Lo que sigue Depending del CRM** (no del módulo): la política de admin — el bypass en `IdentidadTenantService::tenantsDe()` o el marcador explícito de alcance — y el registro en `entidad_usuario` de los usuarios que deben ver cada cliente.

Risk: item 2 (seguridad: las rutas de datos ahora filtran por cliente cuando el SSO está activo).

### L22 — 2026-12-17 — Vesta viva en producción, con datos reales

**Qué es**: la app de lectura BRP se despliega como microapp propia en `https://vesta.tecnoinnsoft.com` (Hostinger Web Cloud, LiteSpeed), con el front estático en `/pwa/` y la API en el mismo proceso PHP (`public/index.php`). El portal de entrada NO está expuesto en producción: la app se sirve sola.

**El camino de los datos**: `vesta → mercury → crm → mercury → vesta`. Mercury es el gateway: valida el token de destino, saca el `crm_token` de los claims y reenvía al CRM. **El CRM nunca queda expuesto** y la app no tiene `CRM_BASE_URL` (usa `AlcanceCliente` contra el gateway).

**El registro de la app**: una fila en la tabla `apps` de minerva (slug `vesta`, `launch_url` = `https://vesta.tecnoinnsoft.com/sso/callback`) + las filas en `app_entidad` + regenerar el manifiesto/cache. **No se toca el portal de entrada.**

**Verificado contra la hoja real** (evaluación `8f90ad9f`, AvVillas 2026): `/api/me` → 4 tenants (2391, 9236, 2438, 2593) y `alcance.nits = ["9019405708","860035827"]`; `/api/evaluaciones` → 2 evaluaciones (`886CAAED` BRP Aval 2026 con padrón 711 y `8f90ad9f` Afrontamiento AvVillas 2026 con padrón 3.426); `/api/cobertura`, `/api/resultados` y `/api/faltantes` → 200 con datos.

**Lo que faltaba para que el usuario viera sus clientes**: la membresía en el CRM (`entidad_usuario`), no solo la asignación de la app. El superadmin ve todas las `app_entidad` de la app; los demás ven las entidades de las que son miembros.

### L23 — 2026-12-17 — login temporal: el reingreso sin portal de entrada

**El dilema**: el reingreso de la app apuntaba a `SSO_SHELL_URL` (`https://janus.tecnoinnsoft.com`), que no está expuesto (000). Mientras la sesión viviera, todo andaba; cuando venciera, no había forma de volver a entrar.

**Decisión del usuario**: en vez de exponer el portal de entrada, una pantalla de login temporal en la app.

**Implementado** (commit `bba1345`): `SSO_LOGIN_TEMPORAL=1` enciende `GET/POST /sso/login` (pantalla en `src/SsoLoginPage.php`, sin JS). El POST llama a `POST {MERCURIO_BASE_URL}/auth/login` → el JWT de Mercury → `SsoBroker::identidad()` → `AlcanceCliente::permisosDeApp()` → `SsoAuth::guardarIdentidad()` → redirect a `/pwa/`. `loginUrl()` devuelve `/sso/login?return_to=…` cuando el flag está prendido, y `/sso/logout` vuelve al login.

**El token de login sirve para el alcance**: el JWT de `/auth/login` trae el `crm_token` en sus claims, y tanto `/me/identity` como `/me/apps/{slug}/permisos` lo aceptan (verificado contra el broker).

**Tests**: `sso.test.php` 57 ok (4 casos nuevos). Suite 365 ok / 0 fallas.

### L24 — 2026-12-17 — Mercury: el login aceptaba CUALQUIER contraseña

**Hallazgo (diagnóstico, luego con aprobación del usuario)**: `POST /auth/login` mandaba el canje al CRM con la cabecera de servicio `X-Mercurio-Key`, y el CRM (`TokenExchangeUseCase`) **salta la validación de la contraseña** cuando la identidad viene afirmada (`if (! $serviceAsserted && ! Hash::check(...))`). O sea: la contraseña nunca se comparaba. La caché de 60s por email (`_crm_exchange_cache_get`) solo aceleraba el agujero.

**Reproducido**: clave inventada → **200 con JWT válido** (local y producción), con caché frío y caliente.

**Fix** (Mercury, commit `881c0f2`):
1. `CRMClient.exchange_token(..., service_asserted=False)`: la aserción de servicio es explícita y por defecto **OFF**. El login por password NO afirma la identidad; la aserción queda en el SSO (donde Mercury ya validó al usuario con su JWT) y en el login_v2 de respaldo.
2. La caché del canje se indexa por credenciales: HMAC de (email, password) con el secreto del broker → una entrada solo se reproduce con la misma contraseña.
3. Tests nuevos en `tests/test_login_password_validation.py` (4 casos).

**Comparación contra el baseline** (worktree limpio, mismos archivos): baseline **15 fallas**, con el fix **14** (arregla una previa) y los 4 casos nuevos en verde → **ninguna regresión**.

**Verificado tras reiniciar el broker**: clave correcta → 200 con JWT; clave incorrecta (caché frío) → **401 `invalid_credentials`**; el launch por el portal de entrada sigue dando code y la app abre sesión.

### L25 — 2026-12-17 — la PWA no arrancaba en el navegador

**Síntoma**: la app se entraba y las llamadas de la API respondían 200, pero en pantalla no se veía nada (el selector de evaluaciones vacío).

**Causa**: LiteSpeed no conoce la extensión `.mjs` y la servía como `Content-Type: application/octet-stream`. El navegador aplica el chequeo estricto de MIME a los `<script type="module">` y **rechaza** el módulo: `app.mjs` y `baremos.mjs` nunca se ejecutaban. En local (php -S) el MIME sí es correcto, por eso no se veía en dev.

**Fix** (commit `2314af2`): `AddType text/javascript .mjs` en el `.htaccess` del document root + la entrada `mjs` en el mapa de MIME del `Router`. El deploy ahora sube ese `.htaccess` desde su fuente (`deploy/public/.htaccess`), no desde la copia del bundle.

**Verificado en navegador real**: los seis gauges se pintan, sin errores de consola.

### L26 — 2026-12-17 — el deploy subía el bundle, no el repo

**Causa**: `deploy_web_cloud.py` subía `src/` desde `deploy/dist/vesta/src` (una copia) → un fix quedaba en el repo y el servidor seguía con la versión vieja. Y el bundle tampoco subía el front estático, así que la PWA servía la versión anterior.

**Fix** (commit `53c2efe` y `04d7ac3`): el deploy sube `src/` y `public/` **desde el repo** (`REPO/backend`), y el `.htaccess` desde `deploy/public/`.

### L27 — 2026-12-17 — Resultados: la población por grupo y por dimensión

**Lo que pidió el usuario** (verbatim): "el filtro de entidad es por medio de evaluacion_id join a entidad"; "las areas 1 no estan mostrando la informacion de maestra e inactivos ni cobertura, que debe calcular haciendo join a empleados por estado y filtrando por el area 1, Area 2, area 3, Area 4, cargo, entidad, ciudad o regional, depende lo que se elija en grupo ocupacional".

**Tres causas distintas**:
1. **La allowlist se guardaba vacía**: `Alcance::resolver()` devuelve la lista bajo `permitidos` y `SsoAuth` la leía bajo `nits` → siempre `[]` → la PWA no mostraba datos. Corregido en `cf70c98` (con test de regresión).
2. **La maestra del grupo nunca resolvía**: la tabulación nombra sus dimensiones como vienen en la hoja ("Area 1") y `Empleados` las nombra con guion bajo (`area_1`) → la búsqueda fallaba → MAESTRA, INACTIVOS y COBERTURA en "Sin dato" para todas las filas de área.
3. **El filtro de entidad vaciaba los grupos**: la hoja `resultados` **no tiene columna de entidad** (149 columnas) y el filtro comparaba la etiqueta del grupo ("General") contra el nombre de la entidad → descartaba la fila `Entidad/General` → el selector de grupos quedaba en "Sin grupos".

**Implementado** (commits `7b25b15`, `8c4c9a7`): los empleados se agrupan por `evaluacion_id` y cada fila cuenta los de **su** evaluación; el filtro de entidad se resuelve por el join `evaluacion_id → entidad`; la dimensión mapea al campo de `Empleados` que nombra (área 1..4, cargo, entidad, ciudad/municipio, regional); las ciudades se cruzan por **código** (la tabulación escribe el nombre, `Empleados` el código) con la hoja `Ciudades`; el dropdown de entidad lista los clientes de las evaluaciones que el usuario puede ver.

**Verificado**: Area 1 + "Vicepresidencia Comercial" → MAESTRA 1.908, INACTIVOS 211, EVALUADOS 1.658, cobertura 86,9 %; Municipio "BOGOTÁ D.C" → 1.878 (91,9 %).

### L28 — 2026-12-17 — los baremos oficiales, factor por factor

**Síntoma**: "los limites para cambiar de riesgos en cada factor (estres A y B, Intra A y B, Extra A y B) no estan coherentes" — la banda donde caia la aguja del gauge no era la del nivel que muestra la insignia.

**Causa**: los limites venian del panel de estilos de Looker Studio, con 4 de los 6 factores sin confirmar (`pendiente: true`), y **extralaboral A y B tenian los mismos limites** (copia). Ademas el archivo traia dos cuadros de cortes distintos con numeros que no coincidian.

**Fuente oficial**: las cuatro partes del Manual general de la Bateria que el usuario dejo en `Docs/` (se leen con `pdfplumber`, que trae las tablas con celdas):
- **parte 1, Tabla 33 (pág. 87)**: intralaboral, forma A `0,0-19,7 │ 19,8-25,8 │ 25,9-31,5 │ 31,6-38,0 │ 38,1-100`; forma B `0,0-20,6 │ 20,7-26,0 │ 26,1-31,2 │ 31,3-38,7 │ 38,8-100`.
- **parte 2 (pág. 55)**: extralaboral nivel A `0,0-11,3 │ 11,4-16,9 │ 17,0-22,6 │ 22,7-29,0 │ 29,1-100`.
- **parte 3 (pág. 1)**: extralaboral nivel B `0,0-12,9 │ 13,0-17,7 │ 17,8-24,2 │ 24,3-32,3 │ 32,4-100`.
- **parte 4 (pág. 142)**: estrés A `0,0-7,8 │ 7,9-12,6 │ 12,7-17,7 │ 17,8-25,0 │ 25,1-100`; B `0,0-6,5 │ 6,6-11,8 │ 11,9-17,0 │ 17,1-23,4 │ 23,5-100`.

**Aprendizaje clave**: los tres cuestionarios tienen **cinco** bandas y se bareman **por nivel ocupacional** (jefes/profesionales/técnicos = forma A; auxiliares/operarios = forma B). Por eso la forma A y la B del extralaboral NO pueden compartir tabla.

**Medición**: contra la propia clasificación de la plataforma (28 filas × 6 factores = 174 pares puntaje/nivel), los limites viejos coincidían en **116/174** (intra A 2/27, intra B 3/31) y los nuevos en **173/174** (el único que difiere es un 31,3 en intra B que la hoja reporta como "Medio" con el corte oficial en 31,2: redondeo del dato).

**Commits**: `5141c2b` (intra + estrés), `332cf05` (extralaboral), más el test estático que fija los cortes en ambos lados (`baremos.test.mjs` 13 ok, `resultados.test.php` 65 ok).

### L29 — 2026-12-17 — limpieza de la interfaz (todo pedido del usuario, punto por punto)

1. **Nota de los inactivos eliminada**: los inactivos (Estado=2) **son** los retirados del cliente; esa aclaración no solo generaba confusión.
2. **"Maestra" → "Maestra activos"** (las dos pestañas: el dato es el padrón activo).
3. **Botones**: los "Actualizar" se van (elegir un filtro ya refresca); "Actualizar datos" pasa a ser un **ícono de flecha circular en el header**; queda solo **"Limpiar filtros"** como botón, **en las dos pestañas**.
4. **Resumen de filtros**: se va la línea "grupo: Area 1" (no aplica).
5. **"Notas de la fuente"** (Cobertura) y **"Notas de la tabulación"** (Resultados) eliminados: esos mensajes explicaban **cómo está hecho el código**, no el dato (anti UX). La API conserva solo las notas que describen un problema real de datos. Commit `6c31ed9`.
6. **Fecha de tabulación**: la columna `Fecha` que el usuario agregó al final de la hoja `resultados` viaja por fila y sale en el header ("TABULACIÓN 15/12/2026").
7. **Usuario en el header** + botón **Salir** (`/sso/logout`).
8. **El número del gauge**: se dibujaba a la altura del pivote y la aguja lo tapaba → ahora va más abajo (y=144, viewBox 220×152). Commit `5edd59e`.

### L30 — 2026-12-17 — Benchmark BRP (los datos generales que se exponen a clientes)

**Pedido**: "actualizar benchmark BRP se usa para exponer datos generales a clientes".

**Lo que tenía**: el motor de baremos con la versión vieja de **tres cortes y cuatro etiquetas**, que corría **un nivel por encima** de la tabla oficial (un 28,5 en intralaboral A salía "Alto" cuando la tabla dice "Riesgo Medio"). Además su vocabulario estaba corrido una banda entera (su "Bajo" era en realidad "Sin riesgo").

**Fix** (commit `16cbd6b`): los cortes oficiales (cinco bandas, una tabla por nivel ocupacional) y la **misma escala de colores que el gauge de la PWA** (cinco tokens `--riesgo-*`, semánticos: no cambian con el tema), para que un nivel se lea igual en los dos tableros. Las copias `janus-modulos/BRP/index.html` y `deseguridad.net/brp/index.html` se actualizaron en disco (la segunda está ignorada por su `.gitignore`: `/*`).

**Ojo con el trabajo en paralelo**: el primer commit del Benchmark se llevó por error cambios que estaban sin commitear en el working tree (la sección "Radiografía Sociodemográfica" y otros). Se rehizo el commit para que contenga solo el motor de baremos, y el trabajo en paralelo quedó restaurado en el working tree, sin commitear, como estaba.

### L31 — 2026-12-18 — la app pasa a su propio repo: PR a `tisals/vesta`

**Pedido**: "ya estamos en PROD, has el PR a https://github.com/tisals/vesta".

**El repo estaba vacío**: `tisals/vesta` (público, "Asistencia-BRP-dashboard") no tenía ramas ni contenido. El PR es entonces la **importación inicial** de la app con su historial: el subtree `Asistencia/` del monorepo se partió con `git subtree split` (42 commits) y se hizo cherry-pick sobre una `main` de arranque (el `README`), para que la rama tenga a `main` como ancestro (sin historia común GitHub no arma el PR).

**Cómo quedó**:
- `main`: el commit de arranque (el `README`).
- `feat/importar-app-vesta`: 44 commits (la historia de la app + la importación), 127 archivos: `backend/` (app + tests), `deploy/` (bundle, deploy y runbook) y `bench/` (banco de pruebas).
- Issue #1 ("Importar la app Vesta…") con `status:approved` y `type:feature`; el PR #2 con `Closes #1` y un único label `type:feature`.

**Auditoría de datos personales antes de publicar** (el repo es público): `bench/roster.json` traía nombre, cédula, teléfono y correo de los proveedores, y `asistencia-review/` era la app de revisión generada (con el nombre de la psicóloga). **No van**: se eliminan en el commit de importación y quedan listados en el `.gitignore` (junto con las fotos, las credenciales de Google y `Docs/`).

**El `README` del repo** cuenta qué es la app, el camino de los datos (`vesta → mercury → crm → mercury → vesta`), cómo correrla, los tests, el deploy y **de dónde salen los cortes de riesgo** (el Manual general de la Batería, partes 1 a 4).
### L31 — 2026-12-17 — actualización del plan original: qué cierra la publicación en Vesta

**Contexto**: el módulo quedó **publicado en `vesta.tecnoinnsoft.com`** (la tarjeta sale de la fila en minerva; no hay `module.json` en el portal de entrada) y hay **acceso de admin y de cliente desde el CRM con login temporal** (`SSO_LOGIN_TEMPORAL=1` → `/sso/login`). Esta entrada actualiza la tabla de tareas, que seguía con el estado del plan original.

**Fases que cierra**:

| Fase | Antes | Ahora |
|---|---|---|
| **T9** — cierre: despliegue + acceso | diferido | **cerrado en su versión actual**: desplegado y funcionando con identidad del CRM. El reingreso es por login temporal (el portal de entrada, `janus.tecnoinnsoft.com`, no está expuesto), así que el flujo no depende de que el portal esté público. |
| **T10** — script de despliegue | diferido | **cerrado**: `deploy/deploy_web_cloud.py`, que sube `src/` y `public/` **desde el repo** (L26: antes subía una copia y los fixes no llegaban). |
| **T11** — baremos oficiales | diferido | **cerrado** (L28): cortes del Manual general de la Batería, factor por factor y por nivel ocupacional. 173/174 coinciden con el nivel del dato (antes 116/174). |
| **T12** — superficie publicada del Sheet | diferido (urgente) | **cerrado por otra vía**: el Sheet **no está publicado** — todas las pestañas devuelven 401 — y la cara pública es el Benchmark BRP estático (L30). La PII de `Empleados` (4.519 personas) no está expuesta. |
| **S6** — PWA instalable | en curso | **cerrado**: instalable y verificado en producción (con el fix de MIME `.mjs`, L25). |
| **S14** — aislamiento por cliente | pendiente | **cerrado en su parte de autenticación y alcance**: la identidad viene del CRM, el scope por cliente se resuelve con `AlcanceCliente::permisosDeApp()` y la API falla cerrada. El módulo no inventa la política de admin: la aplica. |
| **T1–T4, T6** | pendientes | **cerrados** (la tabla de tareas quedó congelada en "pendiente" desde el plan original y ya no reflectía el estado real). |

**Dos hallazgos de seguridad que quedan visibles**:
1. **Mercury aceptaba cualquier contraseña** (L24): el canje al CRM saltaba la validación de contraseña cuando la identidad venía afirmada por servicio. Corregido en Mercury (`881c0f2`), con la aserción de servicio explícita y OFF por defecto, la caché del canje indexada por credenciales (HMAC de email+contraseña) y tests. Verificado: contraseña incorrecta → 401 `invalid_credentials`.
2. **El login temporal expone la ruta de contraseña del CRM**: es una pantalla propia del módulo, pensada para mientras el portal de entrada no esté expuesto. Cuando el portal esté disponible, es el camino a usar.

**Lo que NO cierra (queda abierto, con dueño)**:
- **T7 / S8 — el listado de pendientes por programar**: es el pedido más citado ("los que todavía no han entrado a la asistencia"). No está implementado: ni las sesiones sin cerrar (`Programaciones.Estado ≠ 9`) ni las personas sin agendar. Es la fase más pesada que queda.
- **T5 parcial / S4 — pestaña 4 "Pruebas adicionales"**: sigue siendo un placeholder honesto. Depende de que la tabulación traiga las columnas de agotamiento, cinismo, eficacia y burnout (columnas 130–145 de `resultados`).
- **S7 — cobertura oficial**: sigue sin meta, anuladas, sin diligenciar ni retiros por grupo. Hoy se muestra la cobertura de asistencia, con su denominador explícito. Falta la tabulación externa que los trae.
- **El origen**: la PWA quedó en `tecnoinnsoft.com`, no en `deseguridad.net` como decía el objetivo original. Se instala igual; lo que cambia es de dónde se instala. La página de `deseguridad.net` expone hoy el Benchmark BRP (datos generales), no la PWA.
- **El admin**: la política "admin ve todos los clientes" quedó resuelta del lado del CRM (por `entidad_usuario` o por el bypass de `IdentidadTenantService`), no por el módulo. Si el día de mañana el admin tiene que ver clientes que no tiene asignados, eso es un pedido al equipo del CRM, no un cambio acá.

**Orden sugerido para lo que queda**:
1. **T7/S8 (pendientes por programar)** — el pedido más citado, y el único que agrega una capacidad nueva.
2. **S4 (pestaña 4)** — depende de datos que llegan de afuera; conviene cerrar primero la tabulación de las columnas 130–145.
3. **S7 (cobertura oficial)** — depende de la misma tabulación externa.
4. **Republish de la PWA en `deseguridad.net`** — decisión de producto (el Benchmark y la PWA pueden convivir o no).

Risk: none (esta entrada actualiza el plan; no cambia código).

### L32 — 2026-12-17 — cierre de fase de lectura (Vesta) y apertura de fase de Asistencia (registro)

Precisiones del usuario sobre **L31**:
- **S8 (Pendientes por programar/asistir)**: ya se descargan en CSV desde la pestaña Cobertura.
- **S7 (Anulados)**: corresponden a los empleados marcados con `Estado = 2` en `Empleados`; la **meta** viene en `Evaluaciones`.
- **Instalación en Tecnoinnsoft (`vesta.tecnoinnsoft.com`)**: validada y funcional.
- **Pendientes del dashboard (en pausa)**: únicamente **Pruebas adicionales** (cuando se publiquen en el Sheet). *Puntaje consolidado* salió del alcance en L36.

Con esto se cierra la fase de lectura/dashboard y se inicia la **fase de Asistencia (registro y marcación en campo)** en `backend` (flujo AppSheet de 9 pantallas: Programaciones, Marcación en sesión abierta, Acciones `Aplicó`/`No aplicó`, Cierre de sesión, Reporte del psicólogo + CSV, y Administración/Onboarding).

### L33 — 2026-12-17 — avance fase Asistencia en dev (sin subir a prod)

Implementado en local (`127.0.0.1:8088/pwa/`):
- **Título y tema**: app renombrada a **Vesta - Gestión BRP**, con selector de **modo claro / oscuro** (`localStorage`) y `sw.js` en `brp-lectura-v3`.
- **Navegación**: menú lateral en desktop e inferior de 1 nivel a la vez en móvil (`Dashboard`, `Asistencia`, `Seguridad`) con `← Volver` que también regresa del detalle al listado.
- **Responsive**: filtros de Cobertura (`.cob-top-grid`, `.cob-filtros`) y Resultados (`.res-top-grid`, `.res-filtros`) adaptados a 1 columna en móvil.
- **Backend escritura + caché**: `SheetAdapter` (`agregarFila`, `actualizarFila`, `eliminarFila`) y `CacheConexion` delegando escrituras y purgando snapshots automáticamente.
- **Asistencia (`AsistenciaService` + API + PWA)**:
  - Joins reales: `Programaciones.psicologo` → `Proveedores.Telefono`, `id_lugar` → `Lugares.id`, `Estado` → `Parametros.id` (incluye `Finalizado`), conteo desde `Asistencias`.
  - Listado en cards sin scroll lateral (Evaluaciones → Programaciones respetando la evaluación elegida), acciones por estado: Ver (`👁`), Abrir (`▶` solo `Pendiente`), Cerrar (`■` solo `En proceso` con ≥1 `Aplicó`), Reabrir (`»` solo `Finalizada` y Admin/Líder).
  - Detalle programación con FAB flotante teal `Cerrar sesión` (`■`), buscador/asignación (estado `20`), pills de estado (`Aplicó` esmeralda, `Pendiente` naranja, `No aplicó` cyan) y acciones SVG inline (`No asistió` elimina fila en `Asistencias`, `No diligencia` marca estado `21` con motivo, `Aplicó` marca estado `20` visible en `Pendiente` y `No aplicó`).

**Verificado**: `node --check` y **67/67 tests JS** en verde (`node --test`).
**Pendiente**: crear empleado nuevo (con alerta de cédula duplicada), escribir `Fecha_evaluacion` en `Empleados` al cerrar sesión, y las pruebas adicionales en el Dashboard.

### L34 — 2026-12-18 — cruce de tabulación en dev, ajustes de roles, modo oscuro y navegación

- **Cruce de tabulación (`scripts/cruzar_tabulacion.php`)**:
  - Ejecutado sobre el Sheet de desarrollo (`1QT2OeLclK_GmghEraI64yktSK0o-hZo9VtVTdSy1aYA`) cruzando el CSV publicado contra `Empleados` y `Asistencias` (asociando faltantes a `13b3d0e2` / lugar `d08e6ced` `AvVillas-virtual`), considerando `FECHA`, `Notas` (`20` Aplicó / `21` No aplicó) y `Cruce con retirados` (`Estado = 2`).
  - `CoverageService` en **Asistencia/Cobertura** contabiliza **Maestra total** (activos + retirados), mientras **Resultados** mantiene **Maestra activos** (`Estado = 1`) y **Retirados** (`Estado = 2`).
- **Identidad de empresas y evaluaciones**:
  - `EvaluacionesService` resuelve `entidad` desde `Empresas` (`Company_name`) vía `id_company`, y `AsistenciaService` resuelve `cliente` vía `Evaluaciones.id_company` → `Empresas`.
  - Listado de evaluaciones muestra `Evaluaciones.descripcion`.
- **Roles, menú y UI**:
  - Menú agrupado en **Dashboard** (`Asistencia`, `Resultados`, `Pruebas adicionales`), **Aplicación** (`Evaluaciones`, `Mis programaciones`), **Seguridad** (`Iniciar/Cerrar sesión` + enlaces **AppSheet móvil/navegador** para `admin`).
  - Menú inferior móvil fijo al borde sin tapar cards (`body padding-bottom`), `sw.js` en `brp-lectura-v6`.
  - Footer actualizado (`Vesta - Gestión BRP · Hecho por Tecnoinnsoft · Todos los derechos reservados`) con versión desde `/api/salud` (`composer.json` `1.2.0`).
  - Modo oscuro ajustado con contraste `teal-400` (`#2dd4bf`) y agujas de gauges claras (`#e4e7eb`).

**Verificado**: `/api/salud` devuelve `version: 1.2.0`; `node --check` y **67/67 tests JS** en verde.

### L35 — 2026-12-18 — las rutas de la fase Asistencia no exigían sesión (hallazgo en producción)

**Verificado contra `https://vesta.tecnoinnsoft.com`:**

| Ruta | Sin sesión | Devuelve |
|---|---|---|
| `GET /api/programaciones` | **200** | programaciones con nombre y correo de psicólogos, evaluación, cliente |
| `GET /api/sesion?id=147e4d7d` | **200** | 8 participantes con `cedula`, `nombre`, `cargo`, `forma` |
| `POST /api/sesion/abrir`, `/cerrar`, `/reabrir`, `/api/asistencias/asignar`, `/marcar`, `/api/empleados/crear` | **abiertas** | escritura sobre el Sheet |
| `GET /api/evaluaciones`, `/api/cobertura`, `/api/resultados`, `/api/faltantes` | 401 | la guarda de S14 funciona |

**Causa**: las 9 rutas nuevas se registraron en `public/index.php` (L435–558) fuera de `$protegido(...)`; el handler toleraba `$identidad = null` para desarrollo local y en producción quedó abierto. Además la fase entera estaba **sin commitear** (`AsistenciaService.php` untracked) y producción la sirve porque el deploy sube el working tree.

**Hecho**:
- `fdf8ac0` — versiona la fase de registro en campo (18 archivos, 2.496 líneas), el `.gitignore` de `storage/*.csv` y borra `storage/tabulacion_tmp.csv` (CSV temporal con datos de empleados).
- `092008d` — las 9 rutas pasan por `$protegido(...)`; test estático en `index-routes.test.php` (rojo 9/9 contra la versión sin guard, verde 11/11 con el fix). Con el SSO apagado en local siguen abiertas, como antes.

**Abierto (P1, misma raíz: la identidad)**: `SsoAuth::identidad()` devuelve `{usuario, tenants, permisos}` y el `usuario` trae `{id, email, name, rol_id}`. Las rutas de Asistencia leen `$identidad['email']` y `$identidad['rol']` en el nivel de arriba → llegan `null`:
- `listarProgramaciones(null, false, ...)` no filtra (el filtro se saltea si el email normalizado es vacío) → **cualquier usuario logueado ve todas las programaciones**, de todos los clientes.
- `detalleSesion($id)` no mira alcance → cualquier usuario logueado abre cualquier sesión por id.
- El admin nunca entra por la rama admin: el código busca la clave `rol`, la identidad trae `rol_id` (1 = admin).

**Arreglo propuesto**: leer `usuario.email` / `usuario.rol_id` y filtrar por el alcance de cliente (`Alcance::permitidos()`) la evaluación de cada programación y el detalle de sesión. No inventa política nueva: aplica la que el código ya quiso aplicar.

**Roto**: `cobertura.test.php` con 8 aserciones rojas — el contrato espera activos (3169, asistencias 2741) y el código ahora usa maestra total (3426, asistencias 2761) desde L34. Falta decidir el denominador de la pestaña Cobertura (S7 dice `meta − retirados`; el owner dijo que la cobertura oficial vive en la hoja).

**Producción vs repo**: `/api/salud` de producción no trae `version` → prod está atrás del working tree (L34 agregó `version` en el footer). Falta desplegar.

Risk: item 2 (seguridad: rutas de datos y escritura en producción).

### L36 — 2026-12-18 — pantalla "Sincronizar contra tabulación" (admin): implementada, verificada y corregida

**Pedido (verbatim)**: "implement admin 'Sincronizar contra tabulación' screen in Vesta PWA with sheet-id input, preview/dry-run + execute, reusing `scripts/cruzar_tabulacion.php` logic"

**Estado en que se encontró**: el código existía en el working tree, **sin commitear**, con su propio documento ODD en `backend/odd/tasks/sincronizar-tabular.md` (fuera de la convención `odd/tasks/` de la raíz y sin conectar con este documento), y con las suites **en rojo**: `asistencia.test.php` con 6 asserts rojos y la suite JS con 1 rojo.

**Defectos que ningún test cazaba** (y que rompían la pantalla en producción):

1. `SincronizarService::cruzar()` hacía `echo` de dos líneas de texto antes de que la ruta devolviera el JSON → el cuerpo de la respuesta quedaba corrupto y el front nunca podía parsearlo.
2. La tabulación se leía de la pestaña `resultados`, que en la hoja real tiene columnas agregadas (`Descripcion`, `Maestra`, `Grupo Ocupacional`, `Fecha`) y **no** tiene `Cedula`: contra datos reales el cruce era un **no-op silencioso** (0 filas, sin error). La CSV de L34 venía de otra hoja, la publicada por la tabulación.
3. El `usleep(1,1 s)` por escritura (heredado del script de consola) quedaba **dentro de un request HTTP**: con cientos de filas se comía el tiempo máximo de ejecución a mitad del cruce.
4. La ruta no aplicaba `$enAlcance`, como sí hacen las otras nueve de Asistencia: un admin podía cruzar fuera de su alcance de cliente.
5. El destino se pedía como "lugar" escrito a mano y se autodescubría la primera programación de ese lugar (la misma fragilidad del script).
6. El test PHP poblaba el fixture por `$conexion->tablas[...]` cuando la propiedad del harness es privada: el fixture quedaba **vacío** y las aserciones (1 vs 0) se veían como un fallo, no como el no-op que eran.

**Decisiones**:

- El destino es la **programación** (de una lista, no escrita a mano): la evaluación se deriva de ella y el alcance se verifica contra esa evaluación.
- La hoja de tabulación se baja por HTTP (CSV publicado o compartido con el enlace) y, si eso no alcanza, con la API de Sheets eligiendo la pestaña cuyo encabezado tiene `Cedula`. El `gid` es opcional.
- Las escrituras van **por lotes** (un `batchUpdate` + un `append`): se acaban el timeout y la espera.
- La lógica del cruce vive en **un solo servicio** (`SincronizarService`), que usan tanto la pantalla como `scripts/cruzar_tabulacion.php`.
- La fila de `Asistencias` se arma con los mismos valores del script de siempre (`20`/`21`, `Aplicó`/`No aplicó`, `motivo`).

**Hecho**: `src/TabulacionCsv.php` (parseo del CSV y mapa cédula → dato), `src/TabulacionDescarga.php` (id/URL → CSV, con API como respaldo), `SincronizarService` reescrito (sin `echo`, por lotes, con alcance y destino explícitos), `SheetAdapter::actualizarFilas/agregarFilas` + `CacheConexion` (escrituras en lote + purga), ruta `POST /api/sincronizar-tabular` (admin + `$enAlcance`), panel `panel-sincronizar` (sheet id, gid opcional, programación destino de una lista, "Previsualizar" y "Ejecutar"), helpers puros `validarSincronizacion` y `formatearResumenSincronizacion`, y `scripts/cruzar_tabulacion.php` rehecho sobre el servicio.

**Verificado**: `tests/php/sincronizacion.test.php` nuevo (59 asserts, **RED** primero: las clases no existían), suites PHP completas en verde (466 asserts) y JS 76/76. El rojo de JS era el placeholder del panel con una URL de Google: rompía el invariante "sin recursos externos" de `manifest.test.mjs`.

**Alcance (owner, verbatim)**: "Puntaje consolidado me lo enviaron como imagen quitemoslo del alcance por ahora." → **Puntaje consolidado sale del alcance**; queda solo *Pruebas adicionales* como pendiente del dashboard (L32/L33 actualizados).

**Pendiente**: el cruce todavía no se ha corrido **desde la pantalla** contra una hoja real (el de L34 se corrió por consola). Probarlo en la hoja de desarrollo antes de usarlo en producción.

Risk: item 1 (escribe datos persistentes en la hoja: `Fecha_evaluacion`, `Estado` y filas de `Asistencias`) + item 2 (escritura en producción, solo admin).

### L37 — 2026-12-18 — el menú de Aplicación queda oculto hasta que el CRM tenga los roles (fail-closed)

**Reporte del owner (verbatim)**: "pero la cagaste, porque dejas el menu de aplicación visible para el cliente en producción la nueva version nada que resuelve eso." → "por ahora dejalo oculto mientras se ajusta la implementacion de roles en crm"

**Causa**: la regla de visibilidad era "cliente = `rol_id` 5, o el nombre del rol contiene 'cliente'". Con `rol_id` en null (justo lo que el CRM está revisando) no hay forma de saber si quien entra es un cliente: el menú de Aplicación se le mostraba a todo el mundo, cliente incluido. Peor: la heurística estaba **duplicada** en el back y en el front, y no coincidían.

**Lo que se revisó (evidencia, no opinión)**:

- El broker entrega `user: {id, email, name, estado, rol_id}`: llega el **id** del rol, **no** el nombre. Sin nombre, la heurística por nombre no sirve.
- La pestaña `Usuarios` del Sheet (72 usuarios) solo tiene Admin (3), Psicólogo (67), Psicólogo Líder (1) y Super Administrador (1), y **ningún `client_id`**: el Sheet no sabe quiénes son los clientes.
- La pestaña `login` es un log de sesiones, no un padrón de usuarios.
- O sea: la única fuente posible de "quién es cliente" es el CRM, y hoy no es confiable.

**Decisión (owner)**: **fail-closed**. Mientras el CRM no exponga el rol de forma confiable, el menú de Aplicación **no se muestra a nadie**. Se apaga el acceso desde el menú, no el dato: las rutas de la API siguen exigiendo dueño (o admin/líder) y alcance de cliente.

**Implementado**:

- `Roles::ROLES_CRM_CONFIABLES = false`: una sola constante, con el motivo y el qué cambiar. Con `true`, la regla pasa a ser "rol conocido y no cliente".
- `/api/me` devuelve los roles **ya resueltos** (`roles: {esAdmin, esLider, esCliente, rolConocido, puedeVerAplicacion}`): el front no vuelve a adivinar.
- `visibilidadRoles(me)` (front) obedece al servidor y, si el servidor no manda `roles` (bundle viejo en caché), **falla cerrado**.
- La pantalla **Sincronizar** sale del grupo "Aplicación" a un grupo nuevo **Administración**, visible solo para admin: la herramienta de admin sigue en pie aunque el grupo de campo esté apagado.
- Service worker `brp-lectura-v7`: el shell nuevo tiene que reemplazar al que quedó cacheado.

**Verificado**: 45 asserts de roles (backend; el caso "CRM ya confiable" se prueba por override, sin depender de la constante), 77/77 en la suite JS, suites PHP completas en verde.

**Para cuando el CRM esté listo**: `Roles::ROLES_CRM_CONFIABLES = true` (y verificar que `rol_id` llegue siempre). No hay que tocar el front.

Risk: item 2 (seguridad: el menú decide a quién se le muestra la fase de campo).

### L38 — 2026-12-20 — el rol se resuelve por NOMBRE: el CRM ya lo mandaba, el módulo lo descartaba

**Síntoma (owner)**: "ya acabo de loggearme con un psicologo Oscar pero no se muestra el rol en /me" y "para direccion .tis llegó el rol 2 y tampoco me mostró el menu aplicacion".

**Causa raíz (verificada en el código del CRM y del broker)**:

- El CRM manda el rol **por nombre**, y además el rol que el usuario tiene **en cada app**. Es su contrato: *"Lo que la app recibe es el NOMBRE del rol que el usuario tiene en esa app (y el global, si no tiene ninguna asignada)"* (`config/alcance.php` del CRM, `rol_por_app`).
- El bundle de identidad trae `user.rol_nombre`, `rol: {id, nombre}` y `apps: [{slug, rol, rol_id, ...}]` (`GetMyIdentityUseCase`, `IdentidadTenantService::appsDe`), y Mercury lo pasa tal cual.
- **Vesta lo estaba descartando**: `SsoBroker::identidad()` guardaba solo `user`, `tenants` y `permisos`. Y `Roles` adivinaba con el **número** (`rol_id`), con un mapeo inventado (2 = Comercial, 5 = Cliente, 6 = Líder, 7 = Psicólogo) que **no es el del CRM**: el `rol_id` depende del orden de la siembra (el propio CRM lo dice: *"its id depends on the order of the seed"*).

Por eso a `direccion.tis` le llegó `rol_id: 2` y el módulo lo tomé por "Comercial": ni admin, ni líder, ni psicólogo → fail-closed → sin menú de Aplicación. El número no dice nada de esta app.

**Implementado**:

- `SsoBroker::identidad()` conserva `rol` (global) y `apps` (con el rol por app); `SsoAuth` los guarda en la sesión y los devuelve en `/api/me`.
- `Roles::desdeIdentidad()` resuelve **por nombre**: primero el rol del usuario **en Vesta** (`apps[slug=vesta].rol`), y si no hay, el global (`rol.nombre`). Solo si no llega ningún nombre se cae al número (con el mapeo del `RoleSeeder` del CRM).
- Quién administra Vesta, por nombre, es la misma lista del CRM: `admin`, `SuperAdmin`, `Administrador de app`, `Psicólogo líder`.
- `/api/me` devuelve el rol resuelto **y** de dónde salió (`rolGlobal`, `rolEnLaApp`); el header de la app muestra "Rol: X" (con el detalle en el tooltip). "Sin rol" es información, no un fallo silencioso.
- El fallo sigue siendo fail-closed: un rol que no se puede identificar (ni por nombre ni por app) no ve el menú de Aplicación, y el Cliente nunca.

**Verificado**: 61 asserts de roles en `asistencia.test.php` (incluido el caso real: global "Comercial" + rol en la app "Administrador de app" → admin), 82 en `sso.test.php` (el broker conserva rol y apps), suite JS 78/78.

**Nota**: la sesión abierta en producción antes de este deploy **no** tiene el rol guardado (la sesión es un snapshot). Hay que **cerrar sesión y volver a entrar** para que el bundle nuevo se guarde.

Risk: item 2 (seguridad: a quién se le muestra la fase de campo).

### L39 — 2026-12-20 — "Mis programaciones" con dos vistas y filtro; el psychologist solo ve su trabajo

**Pedido (owner, verbatim)**: "coloquemos 2 pestañas en mis programaciones que es el menu de gestion de los psicologos y de un solo golpe de vista deberia ver pendientes y en proceso y la segunda pestaña para consultar finalizados. ademas coloquemos un filtro superior por evaluacion, o fecha." y "ya recibio el rol 40 y se vio el menú de aplicación pero en evaluaciones le lista evaluaciones en las que no tiene programaciones activas. sería para restringir algo mas eso, igual para el dashboard, solo deberia ver asistencia, no resultados, ni pruebas adicionales."

**Hecho**:

- **Dos vistas en "Mis programaciones"**: *Pendientes y en proceso* (lo que hay que hacer, de un golpe de vista) y *Finalizados* (consulta). Son sub-pestañas dentro del bloque (`subtab`), no pestañas del menú principal.
- **Filtro superior**: evaluación (las que el usuario tiene programaciones), fecha desde/hasta y "Limpiar". El filtrado es en el navegador (`filtrarProgramaciones`, helper puro): la lista ya viene filtrada por dueño en el servidor, así que no hace falta otro request.
- **El catálogo de evaluaciones se restringe** (`/api/evaluaciones`): el psicólogo de campo (ni admin ni líder) ve **solo las evaluaciones donde tiene programaciones**. Antes le listaba el catálogo del cliente entero.
- **El dashboard del psicólogo es solo "Asistencia"**: las pestañas *Resultados* y *Pruebas adicionales* se ocultan para el psicólogo de campo. El admin, el líder y el cliente las siguen viendo (los resultados del BRP son del cliente).
- La fecha de la hoja (`dd/mm/yyyy hh:mm`) se traduce a ISO (`fechaIso`) para comparar con los inputs de tipo date.

**Nota de alcance**: la restricción del dashboard aplica al **psicólogo de campo**, no al cliente (que necesita ver sus resultados) ni al admin/líder. Si el owner quería que el cliente tampoco viera "Resultados", es un cambio de una línea.

**Verificado**: 81/81 en la suite JS (con los helpers `fechaIso` y `filtrarProgramaciones` probados), 18 asserts de rutas (el catálogo restringido), suites PHP en verde.

Risk: none (no cambia la autorización de los datos: las rutas siguen exigiendo dueño y alcance; esto es qué se muestra en el menú y qué se lista).

### L40 — 2026-12-20 — la información de la sesión pasa a un menú desplegable de usuario

**Pedido (owner, verbatim)**: "ya se llenó el header de info, coloquemosla en un menu desplegable de info usuario como lo hacen las aplicaciones normalmente alli dejemos todo lo dele header actual menos notificaciones y sincronizar de resto la info de rol nombre correo, fechas de actualizacion y cerrar sesion"

**Hecho**:

- El header queda con lo compacto: título, tema, **insignias de estado** (corte/tabulación: las notificaciones), refrescar y el **avatar** de la sesión.
- El avatar abre un panel desplegable (`#panel-usuario`) con: nombre, correo, **rol** (y de dónde salió: el de la app y el global), **fechas de actualización** (corte de asistencia, tabulación, cierre de retiros y resultados) y **cerrar sesión**.
- Se cierra con click afuera o Escape; el botón lleva `aria-expanded`.
- "Sincronizar" no se toca: vive en el grupo *Administración* del menú, no en el header.
- El avatar muestra las iniciales (`inicialesDe`): "Jaime Novoa" → JN; sin nombre, la inicial del correo.
- `fechaLegible` acepta las dos formas de fecha (ISO y `dd/mm/aaaa` de la hoja): lo que no se entiende sale "Sin dato".

**Verificado**: 84/84 en la suite JS (`inicialesDe`, `fechaLegible` y una comprobación estática del HTML: el header no tiene el correo, el rol ni el botón de salir sueltos).

Risk: none (es reubicación de información que ya estaba en pantalla).

### L42 — 2026-12-21 — al asignar, el psicólogo sigue en el buscador de pendientes

**Reporte del owner (verbatim)**: "cuando se agrega o se asigna una persona nueva, voy y busco en uno en la base de empleados pendientes, pero cuando le voy a asignar me devuelve a la hoja de programación, me saca de empleados pendientes. Me debería dejar en la hoja de búsqueda para poder seguir al agregando más empleados a esta sesión"

**Causa**: `mostrarSesion()` vaciaba `#emp-resultados` en cada re-render. Asignar re-renderiza la sesión (para actualizar la lista de participantes), así que la búsqueda se borraba: el psicólogo volvía a la hoja de participantes y tenía que buscar de cero.

**Arreglo**:

- `mostrarSesion(det, {conservarBusqueda: true})`: con la búsqueda activa, la lista de pendientes **se refresca** en vez de borrarse (así ve a quién ya asignó y sigue con el siguiente).
- Los flujos que conservan el contexto: asignar, crear y asignar, y las tres marcas (aplicó / no aplicó / no asistió). Abrir una sesión desde la lista **limpia** la búsqueda (la de otra sesión no aplica).
- Después de asignar, el buscador queda a la vista (`scrollIntoView`): el siguiente nombre se escribe ahí.
- El buscador acepta **Enter** además del botón "Buscar".

**Verificado**: 85/85 en la suite JS, suites PHP en verde.

**Corrección (owner)**: "no quedó bien primero se devuelve y luego vuelve, porque no hace la asignación por debajo sin navegar en la pagina?" → el `scrollIntoView` y el cartel "Buscando…" (que colapsaba la lista un instante) hicieron que la página se moviera dos veces. Ahora el refresco es **silencioso**: la lista de pendientes se queda como está hasta que llega la nueva, la asignación se refleja **abajo**, en la lista de participantes, y la página no se mueve.

### L43 — 2026-12-21 — el Dashboard es del cliente, del líder y del admin; y la búsqueda se puede cerrar

**Pedidos del owner (verbatim)**:

1. "los tiempos estan altos para la asignación" — con la medición de la red: `asignar` 2,9–3,5 s y el `buscar` siguiente 1,4–2 s (el primero, 143 ms, era el que salía de la caché).
2. "el manú completo de Dashboard no debe quedar disponible para rol psicologo, de revision con el equipo sacamos esta conclusión. osea Dashboard es visible para Cliente, Psicologo lider y Admin".
3. "y no hay botón para cerrar la busqueda".

**1. Los tiempos (la causa real)**: al escribir, `CacheConexion` **purgaba TODA** la caché. La siguiente búsqueda tenía que releer del Google `Empleados` (4.519 filas) y `Asistencias` (3.872), que no habían cambiado. Ahora `purgar(?string $tab)` borra **solo la pestaña escrita**: al asignar se invalida `Asistencias` y `Empleados` sigue en la caché. La búsqueda que sigue a una asignación pasa de ~1,5 s a lo que tarda la caché.

**2. El Dashboard**: para el psicólogo de campo (ni admin ni líder) **se oculta el grupo entero** (Asistencia, Resultados y Pruebas adicionales): el Dashboard es del cliente, del líder y del admin. Además, el psicólogo de campo **no carga** la pestaña `resultados` (148 columnas) al arrancar: no la va a ver. Si la pestaña activa o el hash de entrada queda oculto, la app salta a la primera pestaña que se vea.

**3. Cerrar la búsqueda**: botón "Cerrar búsqueda" (deja la sesión limpia, solo participantes) y "+ Buscar participantes" para volver a abrirlo. El estado del buscador se conserva entre re-renders de la misma sesión; al abrir una sesión nueva queda abierto y vacío.

**Verificado**: 86/86 en la suite JS, 46 asserts de caché (el nuevo prueba que purgar una pestaña no invalida la otra), suites PHP en verde.

### L44 — 2026-12-21 — el asignar restante: actualizar el snapshot en vez de invalidarlo; estado de la auditoría (S11)

**Pedido del owner (verbatim)**: "si mejoraron casi a la mitad pero el asignar sigue alto: asignar 2,27 s / 2,13 s / 1,76 s / 1,84 s; buscar 173 ms / 161 ms / 149 ms / 158 ms" y "de acuerdo a las fases preliminares logs de inicio de sesion y de actualizacion de las programaciones en las hojas de login y control asistencias en que etapa son?".

**1. El asignar**. El `buscar` ya quedó en ~160 ms (caché). El `asignar` seguía en ~2 s porque, al escribir la fila en `Asistencias`, la pestaña se purgaba y `detalleSesion()` (la respuesta del mismo request) **releía las 3.872 filas de Google** de lo que recién se había escrito. Ahora `CacheConexion::agregarFila/actualizarFila/agregarFilas/actualizarFilas` **actualizan el snapshot en disco** con la fila escrita (sin tocar la fuente). Solo se purga si no hay snapshot vivo (vencido según TTL, ausente o índice inexistente) o si se elimina una fila (cambian los índices). Un snapshot vencido no se "refresca" agregándole la fila: `snapshotVivo()` también respeta el TTL. Queda en el request solo la escritura a Google (`append`/`update`) y lecturas de disco.

**2. La auditoría (S11: `login` y `Control_Asistencias`)**. **No está implementada**: hoy la PWA no escribe ninguna de las dos pestañas. La única mención en código es la pantalla vieja `/control-asistencias` (shell de papel contra la planta maestra), que no toca la hoja. S11 sigue como spec sin tarea asignada; `Usuarios`/`login` no identifican cliente (lo resuelve el CRM). Si se retoma, entra como tarea nueva (T14) con bitácora en esas dos pestañas existentes, sin crear una nueva.

**Verificado**: 57 asserts en `conexion.test.php` (14 nuevos: agregar/actualizar actualizan el snapshot sin releer la hoja, snapshot vencido se purga y la lectura siguiente va a la fuente), suites PHP en verde (llamadas completas), 86/86 JS.

### L45 — 2026-12-21 — la sonda en producción: el `asignar` ya es casi todo la escritura a Google

Medición del owner tras L44: `asignar` 1,00–1,29 s; `buscar` 152–174 ms. La sonda read-only en el servidor (script temporal por SSH, sin escribir la hoja) dio:

- Snapshots en disco: `Empleados` 1,4 MB → 15,9 ms decode; `Asistencias` 609 KB → 7,0 ms. Los demás, menos.
- Google API desde el hosting: `values.get` de 1×2 celdas = **290–370 ms**; `spreadsheets.get` (metadatos) = **221 ms**. Cada llamada paga su TLS.
- `tabs()` se consultaba antes de CADA lectura fría (`SheetAdapter::leer` validaba con `spreadsheets.get`): ~220 ms de más por pestaña leída fría.
- En un mismo request la misma pestaña se decodificaba varias veces (`Empleados` 2×, `Programaciones` 3×, `Asistencias` 4×): ~100 ms.

**Cambios**:
1. `CacheConexion` memoiza por request (`$memoria[tab]`): una pestaña se decodifica una sola vez; las escrituras actualizan el memo y `purgar` lo limpia.
2. `SheetAdapter::leer` ya no llama `tabs()` antes de `values.get`: si Google falla, recién ahí consulta la lista para el mensaje (ahorra ~220 ms en cada lectura fría).

**Lo que queda** es la escritura a Google (`append`, una llamada, ~0,5–0,8 s desde el hosting) + ~70 ms de PHP. No se tocó la semántica del `append`: sigue siendo `INSERT_ROWS` para que Google resuelva el fin de la tabla aunque haya edits concurrentes (escribir por rango calculado desde el snapshot podría pisar filas si otra persona agregó). Si se quiere bajar de ~1 s, la única vía real es responder antes de la escritura (background), y eso cambia la garantía de dato guardado: queda a decisión del owner.

**Verificado**: suites PHP todas en verde (57 asserts de caché), sonda local con memo 70 ms vs 120 ms sin memo.

### L41 — 2026-12-20 — tres correcciones del menú de usuario y del mapa

**Reportes del owner (verbatim)**: "el modal esta siempre activo no solo al hacer click en las iniciales" · "el menu sigue mostrando la informacion de dashboard que pedi ocultar" · "el registro el mapa selccionado pierde el contraste de la letra en descripción".

**Causas y arreglos**:

1. **El panel de usuario quedaba siempre abierto**: el navegador esconde lo que tiene `hidden`, pero cualquier regla de autor con `display` le gana (el panel tiene `display: flex`). Ahora hay una regla global `[hidden] { display: none !important; }`, que además arregla el avatar, el botón de salir y cualquier otro elemento con `hidden`.
2. **El dashboard del psicólogo seguía mostrando "Resultados" y "Pruebas adicionales"**: el front deducía "es psicólogo" de `usuario.rol_nombre`, pero el rol puede venir en otra parte del bundle del CRM (`rol.nombre` / `apps[].rol`) y ahí no llega. Ahora `/api/me` manda `roles.esPsicologo` y el front obedece al servidor, como ya hacía con los demás roles.
3. **El grupo de la fila activa del mapa quedaba ilegible**: la fila activa y el hover tenían fondo claro (`#e6f4f1`, `#f0f4f8`) y en modo oscuro el texto es claro → blanco sobre blanco. En modo oscuro ahora usan un teal translúcido.

**Verificado**: 85/85 en la suite JS (incluye un test que exige la regla global de `hidden` para que el "siempre visible" no vuelva), suites PHP en verde. Versión 1.6.1.

### L46 — 2026-12-21 — cierre de sesión: latencia aceptada hasta MariaDB y estado de lo que queda

**Decisión del owner (verbatim)**: "dejemoslo así va a mejorar cuando migremos a bd de mariadb, ahora falta actualizar ODD y el tema de los logs para cerrar esta sesion o dime si queda algo mas?"

- **Latencia**: se deja como está. `asignar` ~1,0–1,3 s y `buscar` ~150–175 ms; el costo es la escritura `append` a Google Sheets (`~0,5–0,9 s` + PHP 31 ms en caliente, L45). Al migrar a MariaDB (`MySQLAdapter` ya existe como stub, S5) desaparece. No se hace la escritura en segundo plano.
- **Logs (S11 → T14, abierto)**: implementado: nada todavía. La PWA no escribe `login` ni `Control_Asistencias`; cuando se haga, el «quién» sale del actor SSO/CRM y se usan esas dos pestañas existentes (no se crea bitácora nueva). Ver L44.
- **Lo que queda abierto**:
  1. T14 — auditoría en `login` / `Control_Asistencias` (S11).
  2. T7 — pendientes por programar (S8).
  3. T5 parcial — pestaña 4 "Pruebas adicionales": bloqueada hasta que el owner publique las columnas 130–145 de `resultados` (S4).
  4. Dependencias del CRM: asignación del rol por app (p. ej. `direccion.tis` → "Administrador de app") y 7 de 9 clientes BRP sin entidad en el CRM.
  5. La pantalla admin "Sincronizar contra tabulación" todavía no se probó contra una hoja real desde la UI.
  6. Origen en `tecnoinnsoft.com` (no `deseguridad.net`); `SSO_SHELL_URL` sin configurar (se usa el login temporal, L23).
  7. Migración a MariaDB (fuera de este corte, S5): cuando entra, se cae el `append` lento y se puede revisar TTL de caché.
- **Estado al cerrar**: rama `feature/asistencia-pwa-lectura` (HEAD `f63a74d`), producción `vesta.tecnoinnsoft.com` en **1.7.2**, SW `brp-lectura-v13`, suites PHP y JS (86/86) en verde.

### L47 — 2026-12-21 — correcciones del owner al cierre: qué es T7, 4 y 5 ya listas, 7 fuera del MVP

**Owner (verbatim)**: "2 esto es crear programaciones o a que se refiere? / 4, 5 ya deberian estar listas / 6 ok / 7 fuera de este MVP"

- **T7 (S8) no es crear programaciones.** Es el listado de a quién falta programar/evaluar: (a) sesiones creadas y **sin cerrar** (`Programaciones.Estado ≠ Finalizado`) y (b) personas **activas** de la evaluación sin `Fecha_evaluacion` y sin fila en `Asistencias`. Lo que ya existe hoy es una parte de (b): el número de faltantes por ciudad/grupo y el botón "Exportar faltantes (CSV)" (activos con filtros, sin fila en `Asistencias`). Falta la pantalla dedicada, los filtros por cliente/área/ciudad/cargo/sede y la generación de sesiones en lote que decía S8.
- **Ítem 4 (CRM: rol por app y clientes con entidad) y 5 (Sincronizar)**: el owner indica que ya están listos; se retiran de pendientes. No verificable desde acá sin una sesión real del CRM ni una corrida desde la UI.
- **Ítem 6**: ok, queda como está (`tecnoinnsoft.com`, `SSO_SHELL_URL` pendiente).
- **Ítem 7 (MariaDB)**: fuera del MVP.

**Pendientes vigentes**: T14 (S11 logs `login`/`Control_Asistencias`), T7 (S8 listado de pendientes por programar), T5 parcial (pruebas adicionales, espera columnas 130–145 de `resultados`) y el ítem 6 (origen/`SSO_SHELL_URL`).

### L48 — 2026-12-21 — T14 cerrado: auditoría en `login` y `Control_Asistencias`; T7 cerrado como listado

**T7 (S8)**: por decisión del owner el listado de pendientes queda resuelto con lo que ya existe (faltantes por ciudad/grupo + exportación CSV de activos sin fila en `Asistencias`); no se agrega pantalla nueva.

**T14 / S11**:
- `AuditoriaService` (`src/AuditoriaService.php`): resuelve columnas por NOMBRE normalizado (no por posición), tolera pestaña ausente o fallo de escritura sin romper la acción principal y nunca escribe `Contraseña` (la columna heredada queda vacía; tampoco se inventa `Tel`).
- `login`: `/sso/callback` y `POST /sso/login` agregan una fila tras `guardarIdentidad` (`id_login` 8 hex, `device` UUID, `user`/`email` normalizado del actor, `fecha login` `d/m/Y H:i:s`, `Estado=Abierto`, `Rol` legible resuelto con `Roles::desdeIdentidad`). La referencia `id_login` + `device` queda en la sesión (`SsoAuth::auditoria()/guardarAuditoria()/dispositivo()`); un login nuevo limpia la referencia anterior. `/sso/logout` actualiza la MISMA fila (`fecha logout` + `Estado=Cerrado`) antes de `cerrarSesion()`.
- `Control_Asistencias`: `GET /api/sesion`, `POST /api/sesion/abrir`, `/cerrar` y `/reabrir` agregan una fila con `id_control` UUID en mayúsculas, `email` del actor, `id_programacion_activa`, `Id_evaluacion_activa`, `Fecha_sesion_activa` y `Estado` = `device` del login actual. La escritura corre después de entregar la respuesta (`litespeed_finish_request`/`fastcgi_finish_request`; si no existe, al shutdown) para no sumar los 0.5–0.9 s del `append`.
- `CacheConexion`: `login` está en `SIN_CACHE` — se lee de Google, se memoiza solo por request y se borra cualquier snapshot viejo en disco, porque trae contraseñas legacy en texto plano. `Control_Asistencias` sigue cacheable.
- Verificación: `tests/php/auditoria.test.php` (52 asserts: mapeo por nombre, encabezado en otro orden, logout sobre la misma fila, ids/formatos, fail-closed sin actor/programación, tolerancia a pestaña ausente y a error de escritura, sesión/dispositivo); `conexion.test.php` suma 6 asserts (login no se escribe en disco); `index-routes.test.php` suma 11 asserts (las rutas de sesión auditan y el helper usa `finish_request`). Suites: PHP 618 asserts / 13 archivos y JS 86/86 en verde.
- Producción: desplegado **1.7.3**; `/api/salud` responde `ok: true`, `version: 1.7.3`, `modo: oauth`, `autorizado: true`, con las hojas de prod (`registro 1mc6…`, `maestra 1O52…`). Falta la prueba end-to-end con login real del CRM (no hay credenciales acá).

**Pendientes vigentes**: T5 parcial (pruebas adicionales, fuera de este MVP salvo que el owner lo reabra). Ítem 6 (origen `tecnoinnsoft.com`, `SSO_SHELL_URL`) queda como está.

### L49 — 2026-12-21 — CSV de faltantes con datos de la persona

**Pedido del owner (verbatim)**: «pero si hay un ajuste el csv que se descarga no tiene la informacion de la persona, falta cedula, nombres y apellidos, cargo y areas».

- El CSV de faltantes (`/api/faltantes` → `CoverageService::faltantesCsv`) ya traía `cargo`, `area_1..area_4`, `entidad`, `ciudad`, `region`, `forma`; le faltaban los datos de la persona.
- Se agregaron `cedula` y `nombre_completo` al encabezado y a cada fila (el encabezado queda: `id, cedula, nombre_completo, entidad, ciudad, region, area_1, area_2, area_3, area_4, cargo, forma`).
- Evidencia contra la hoja maestra real: `Empleados` tiene 4.519 filas; `Cedula` y `Nombre_completo` están en el 100 %. Las columnas separadas `Nombre_1`/`Nombre_2`/`Apellido_1`/`Apellido_2` solo están en ~16 % de las filas y `Sede` en ~16 %, por eso no se usaron: habrían dejado el CSV vacío para la mayoría. `Desc_Cargo` 99,7 %, `Area_1` 94 %, `Area_2..4` ~91 %.
- Verificación: `tests/php/faltantes.test.php` 18 asserts en verde (encabezado nuevo, `cedula`, `nombre_completo`, `cargo`, `area_1..area_4`, `ciudad` y los filtros existentes intactos); resto de la suite PHP en verde.
- Commit `f969bcc`; versión `1.7.4`; desplegado con `deploy/deploy_web_cloud.py`; `/api/salud` en producción responde `ok: true`, `version: 1.7.4`.

### L50 — 2026-12-21 — la tabla por ciudad es una fila por ciudad (no partida por Forma)

**Pedido del owner (verbatim)**: «solo eo que la tabla de por ciudad sigue separando los registros de Forma a pesar de que ya no se muestra».

- Causa: `CoverageService::porMunicipio` agrupaba por `ciudad|forma`, así que la UI —que no tiene columna Forma— veía la misma ciudad dos veces (A y B) sin poder distinguirlas. En la hoja real de producción las dos ciudades tenían A y B, o sea 4 filas para 2 ciudades.
- Cambio: `porMunicipio` agrupa por ciudad y guarda el desglose por Forma DENTRO de la fila (`formas`: lista de `{forma, maestros, asistentes}`, ordenada A, B, resto y `(sin forma)` al final). La fila ya no trae `forma`.
- El front (`totalesPorForma` en `app.mjs`) arma el detalle A/B de los indicadores desde ese desglose; también entiende el payload viejo (fila por forma), así que un front cacheado no deja los KPI en cero.
- El CSV de la ciudad ahora baja todas las formas de esa ciudad (antes filtraba por la forma de la fila y salía una mitad).
- Verificación: `tests/php/cobertura.test.php` 116 asserts (una fila por ciudad, sin clave `forma`, el desglose suma la ciudad y la maestra total); `tests/js/app.test.mjs` 89 asserts (detalle A/B con el desglose nuevo, con el payload viejo y sin datos). Suite completa: PHP 646 asserts / 13 archivos y JS 89/89 en verde. Sonda contra la hoja real: 2 ciudades (Bucaramanga 17/14 y Bogotá 12/10), antes 4 filas.
- Commit `c246e3f`; versión `1.7.5`; SW `brp-lectura-v14` (el front cambió); desplegado y verificado con `/api/salud` → `version: 1.7.5`.

### L51 — 2026-12-22 — la app Vesta pasa a su propio repositorio: `github.com/tisals/vesta`

**Hecho**: la app tiene repo propio. `github.com/tisals/vesta` (descripción «Asistencia-BRP-dashboard», issue #1 «Importar la app Vesta desde el monorepo janus-modules» con `status:approved` + `type:feature`). En ese momento el código fuente seguía en el monorepo (`Asistencia/`); L52 cuenta el traslado de este documento al repo de la app.

**Lo que se entregó**:
- **PR #3** `feat/importar-app-vesta` → `main` (MERGED, `3d3601a`): la app completa con su historial, en el layout del repo (`backend/`, `bench/`, `deploy/`). 137 archivos, 66 commits. Cuerpo: `Closes #1`, label `type:feature`.
- **PR #5** `feat/bundle-runtime-legible` → `main` (MERGED, `b84909d`): el fix del bundle que deja el runtime legible para el Apache (el `composer install` dentro del container dejaba directorios en 700 y todo daba 403). Issue #4 (`status:approved` + `type:bug`) y label `type:bug` creados para seguir el flujo issue → PR → merge del repo.

**Sin datos de personas**: el repo es publico y el `.gitignore` del repo deja fuera `bench/roster.json`, `bench/images.manifest.json` y `asistencia-review/` (nombre, cédula, teléfono, correo y fotos de personas evaluadas). Verificado: `git ls-tree -r vesta/main` no devuelve ninguno de esos paths.

**Verificación en el layout del repo**: la suite corrida sobre la rama del repo `vesta` (no sobre el árbol del monorepo) — PHP **650 asserts / 13 archivos** y JS **89/89**, en verde. `backend/` es **byte a byte** el estado probado en el monorepo (1.7.5); `deploy/` también; `bench/` difiere solo en los dos archivos de datos que no van.

**Error propio, corregido**: primero se entregó al monorepo `janus-modulos` (PR #1 squash + PR #2 encadenado) antes de que el owner marcara el repo correcto. Como el monorepo `main` no tenía la app, el squash agregaba 33.405 líneas duplicadas: se revirtió con un commit `revert` (`9adbc43`, `main` quedó idéntico a `46d05eb`) y se borraron las dos ramas publicadas. **Lección**: antes de abrir un PR, confirmar el repo destino (y si la app tiene repo propio, el monorepo no es el destino).

**Herramienta, con trampa**: `git subtree split --prefix=Asistencia` **dejó afuera** el commit `df9b93e` («el login acepta el correo o el teléfono») aunque tocara el prefijo: el árbol resultante mezclaba código nuevo con tests viejos (2 asserts rotos en `sso.test.php`). Se detectó comparando el árbol del split contra el del monorepo (`git diff <split>:backend <rama>:Asistencia/backend`) y se corrigió con un `cherry-pick` del commit faltante. **Regla**: después de un `subtree split`, verificar `git diff` contra el árbol de origen antes de publicar; si no coincide, algo se cayó.

**Otro detalle de GitHub**: un force-push que reescribe la historia **cierra solo** el PR (el commit anterior deja de estar en la rama): el PR #2 del repo `vesta` se cerró solo y hubo que abrir el #3. Y un PR entre ramas sin historia común no se puede crear («no history in common»): hubo que unir `main` dentro de la rama antes de abrirlo.

### L52 — 2026-12-22 — este documento pasa al repo de la app (`tisals/vesta`)

**Pedido del owner (verbatim)**: «si ok muevela» (el documento ODD de la app, que hasta ahora vivía en el monorepo).

- Este documento se copia a `github.com/tisals/vesta` en `odd/tasks/asistencia-pwa-lectura.md` (PR con `Closes #<issue>`, label `type:docs`) y en el monorepo queda un puntero corto al repo de la app, para que nadie busque la spec en el lugar viejo.
- Las rutas del texto se reescribieron al layout del repo de la app (`Asistencia/backend/...` → `backend/...`, igual `bench/`, `deploy/`, `Docs/`). Se dejan intactos: la cita textual del owner en S15 (que nombra `D:\desarrollo\janus-modulos\Asistencia`), el comando literal `git subtree split --prefix=Asistencia` y las referencias que nombran al monorepo de forma explícita.
- El código fuente sigue en el monorepo (`Asistencia/`, rama `feature/asistencia-pwa-lectura`): el repo de la app es la entrega y este documento es su spec.
- El encabezado ahora dice dónde vive el documento y cuál es la convención de rutas, para que el lector no lo confunda con la copia del monorepo.

### L53 — 2026-12-22 — el login temporal pide correo o teléfono; la app se describe sin el portal

**Pedido del owner (verbatim)**: «en el crm se implemento el login con telefono o correo, eso no lo hemos implementado para el login temporal. quita las observaciones que hablan de janus, al final tambien».

- **El login temporal ya aceptaba los dos identificadores en el código, pero no en producción**: la pantalla pedía solo el correo porque el archivo desplegado (`src/SsoLoginPage.php`) era el anterior al cambio. La cadena estaba completa: la pantalla pide el identificador, el broker manda `email` o `telefono` según corresponda, Mercury acepta los dos campos y el CRM normaliza el teléfono antes de buscar. Lo que faltaba era que el despliegue llegara.
- De paso, el campo identificador recuperó el formato: el selector de estilos era `input[type="email"]` y el campo pasó a `type="text"`, así que se veía sin formato.
- **Menciones al portal retiradas** (15 en este documento, más los comentarios del código, el runbook de deploy y el README): la app se describe por lo que es, con su portal de entrada. Se conservan a propósito: las citas textuales del owner, las referencias al monorepo y los valores reales de configuración (`SSO_SHELL_URL`, el host del portal).
- Verificación: suite del monorepo PHP **650 asserts / 13 archivos** y JS **89/89**; `backend/` y `deploy/` de la rama del repo de la app **byte a byte** iguales al commit del monorepo; producción con la pantalla "Correo o teléfono" y `/api/salud` → `version: 1.7.6`. Issue #8 (`status:approved`, `type:bug`) y PR #9 (mergeados).

### L54 — 2026-12-22 — el copy de la app en español colombiano

**Pedido del owner (verbatim)**: «esto es rioplatense no es de colombia» (sobre la pantalla de login: "Ingresá con tu cuenta para ver la cobertura y los resultados.").

- **Regla de la casa**: la app es para Colombia. El copy visible y los mensajes de error van en español colombiano, sin voseo. Se corrigieron 11 cadenas: `Ingresá`→`Ingresa`, `Revisá`/`revisá`→`Revisa`/`revisa`, `Copiá`→`Copia`, `Probá`→`Prueba`, `Elegí`→`Elige`, `tenés`→`tienes`, `Publicá`→`Publica`, `compartila`→`compártela`, `Abrí`→`Abre`. De paso, el aviso de autorización de Google recuperó las tildes ("Todavía no hay autorización").
- Alcance: `backend/src/SsoLoginPage.php`, `backend/public/pwa/js/app.mjs`, `backend/public/index.php`, `backend/src/TabulacionCsv.php`, `backend/src/TabulacionDescarga.php`, `backend/src/GoogleClientFactory.php` y las expectativas de `backend/tests/js/app.test.mjs`.
- Método: primero se actualizaron las expectativas del test (rojo: el testfallen con el copy viejo) y después las cadenas (verde).
- Verificación: suite del monorepo PHP **650 asserts / 13 archivos** y JS **89/89**; `backend/` de la rama del repo de la app **byte a byte** igual al commit del monorepo; producción con la pantalla "Ingresa con tu cuenta..." y `/api/salud` → `version: 1.7.7`. Issue #11 (`status:approved`, `type:bug`) y PR #12 (mergeados).
- **Lección**: el copy de una app es parte del producto, no un detalle de redacción. El motor que escribe la app tiene que hablar el idioma del país donde se usa, o el voseo se cuela hasta la pantalla de login.

### L55 — 2026-12-22 — el alcance por cliente se empareja por nombre cuando el CRM no manda el NIT

**Pedido del owner (verbatim)**: «este servicio es el de /me, que no muestra información para este usuario, debia traer datos de AVC aval Valor compartido» (payload de `/api/me` de una clienta, rol "Cliente" en la app).

- **Síntoma**: la sesión abría bien y la PWA no mostraba nada. En `/api/me`: `"alcance": {"nits": [], "sin_cliente": [], "sin_crm": [9 NITs], "error": null}`. Los 9 NITs de `sin_crm` son los nueve clientes del programa (la hoja los tiene todos, con evaluación cada uno); su entidad no estaba en la lista.
- **Causa**: el CRM (`GET /me/apps/vesta/permisos` → `data.permisos[]`) devuelve la entidad **sin `identificacion`**. La app la descartaba en silencio (`AlcanceCliente` solo aceptaba NITs con dígitos), así que la allowlist quedaba vacía → fail closed → cero datos. El propio manual de la app dice que "lo que no empareja se REPORTA": no se estaba REPORTando.
- **Arreglo**: (1) la entidad sin NIT se reporta con su `entidad_id` y su nombre; (2) se empareja con el cliente de la hoja **por nombre**, y **solo si ese nombre corresponde a un único cliente** (si dos se llamaran igual, no hay acceso: fail closed); (3) el emparejamiento por nombre queda a la vista (`por_nombre`), nunca es un ajuste silencioso; (4) el `/api/me` ahora dice cuántos permisos llegaron del CRM (`recibidos`) y cuáles quedaron sin resolver (`sin_identificacion`). Los identificadores que no son NIT también se reportan, en vez de tirarse.
- **Verificación**: `tests/php/alcance.test.php` 40 asserts (rojo primero: 9 fallas con el código viejo), suite del monorepo PHP **662 asserts / 13 archivos** y JS **89/89**; `backend/` de la rama del repo de la app byte a byte igual al commit del monorepo; producción en **1.7.8**. Issue #14 (`status:approved`, `type:bug`) y PR #15 (mergeados).
- **Pendiente del lado del CRM** (no se puede hacer desde la app): la fila de `entidad` de la clienta debería traer `identificacion` (el NIT). El emparejamiento por nombre es el rodeo, no el arreglo de fondo; mientras el CRM no lo mande, `/api/me` lo deja a la vista.

### L56 — 2026-12-23 — la arquitectura de Vesta queda como plantilla de las mini-apps

**Pedido del owner (verbatim)**: «ajustemos el skill del repo manejando la arquitectura de Vesta como plantilla de las mini APPs, que no tenemos definido allí, y que nos permita agilizr la implementación de las mismas, desde asignar el repo a github, crear las tareas de odd y todo lo demas».

- El estándar de micro-apps del monorepo (`estandar-ui-ux-micro-apps`) sabía **clasificar** microapp vs miniapp y tenía el contrato de SSO (`miniapp-sso.md`), pero **no decía cómo se levanta una miniapp con backend propio**: eso estaba implícito en este repo y se perdía con el tiempo.
- Se agregó `references/miniapp-vesta.md` al skill: el layout del repo (`backend/`, `bench/`, `deploy/`, `odd/tasks/`), el esqueleto del backend (ConnectionLayer + SSO + alcance + roles + cache), el **flujo completo en orden** (repo en GitHub → spec ODD → esqueleto → datos → SSO → alcance → front PWA → tests → deploy → verificación), el alcance por cliente (la cadena `entidad_usuario → entidad.identificacion → Empresas → id_company` y las tres piezas que hacen falta en el CRM: `apps`, `app_entidad` con `estado='Activo'` y `usuario_app_rol`), el flujo de GitHub (issue con `status:approved` + un `type:*`, PR con `Closes #N`, merge) y **las ocho trampas ya pagadas** (el `subtree split` que deja commits afuera, el `rmdir` de un junction que borra el destino, PowerShell rompiendo UTF-8, el bundle como copia que pisa el código nuevo, los permisos 700 del runtime, el archivo desplegado viejo, el onboarding que solo asigna las entidades listadas, y el nombre duplicado que no habilita nada).
- `SKILL.md` suma el **Procedimiento C** y el gate que lleva a él (miniapps con backend propio); la `description` ahora dispara también con "app nueva". Versión del skill 3.1 → 3.2.
- El registro del skill (`.atl/skill-registry.md`) se refresca con `gentle-ai skill-registry refresh` (50 skills); `AGENTS.md` del monorepo registra el skill y la plantilla.

### L57 — 2026-12-23 — el nombre del CRM empareja con el cliente aunque no traiga el sufijo; requerimiento al CRM

**Evidencia del owner (verbatim)**: el `/me` del CRM para la clienta (`user_id: 7`, `jpoveda@avalvc.com.co`) muestra `tenants: [{id: 2197, nombre: "AVAL VALOR COMPARTIDO", apps: ["vesta"]}]` y `apps: ["vesta"]`; para la cuenta del owner, `2197` es la misma entidad "AVAL VALOR COMPARTIDO" (con `vesta`) junto a `2438` Deseguridad.net y `128` Tecnoinnsoft SAS BIC.

- **Diagnóstico cerrado**: `2197` es AVAL VALOR COMPARTIDO ✓, su usuario es la clienta ✓ y la entidad **tiene** la app `vesta` activa ✓ → el join del CRM (`entidad_usuario ⋈ app_entidad ⋈ entidad`) tiene que devolver la fila → y el app no recibía NIT ⇒ **`entidad.identificacion` de esa entidad viene vacío**.
- **Y el nombre no cerraba**: el CRM escribe "AVAL VALOR COMPARTIDO" y la hoja tiene "Aval Valor Compartido SAS" → el emparejamiento por nombre de L55 comparaba strings distintos. Ahora el nombre comparable quita tildes, puntuación y **el sufijo societario** (SAS, SA, S.A.S., LTDA, CIA, S.R.L.), con la misma unicidad estricta: si dos clientes comparten el nombre, no hay acceso (fail closed).
- **El NIT sigue siendo la clave**: el nombre es un rodeo para que la clienta no vea la pantalla vacía mientras el CRM se corrige, y no alcanza para los demás clientes. **Requerimiento al CRM** (issue `tisals/crm-laravel#31`, `status:approved` + `type:bug`): (A) llenar `entidad.identificacion` con el NIT de cada cliente del programa (empezando por **2197 → 9019405708**); (B) asignar la app `vesta` a las entidades de los clientes en `app_entidad` con `estado='Activo'` (hoy solo están 2197, 2438 y 128).
- Verificación: `tests/php/alcance.test.php` 44 asserts (rojo primero), suite del monorepo PHP **666 asserts / 13 archivos** y JS **89/89**; producción en **1.7.9**. Issue #18 y PR #19 del repo de la app (mergeados).

### L58 — 2026-12-22 — el copy sin voseo y el deploy que no deja la app muerta

**Pedido del owner (verbatim)**: «en prod y dev me sale cada vez que entro el mensaje el refresh token ya no sirve. Volvé a autorizar /auth/login» y «1. está en rioplatense y 2. error injustificado cada vez que hago login salgo y vuelvo a entrar y vuelve a mostrar lo mismo».

- **El copy estaba en voseo**: los cuatro mensajes de autorización de Google (`Poné`, `Volvé`) en una app que usan clientes en Colombia. Ahora: "Pon el JSON...", "Vuelve a autorizar".
- **El error no era injustificado por parte de nadie: lo pasó el deploy.** El deploy sube el `secrets/tokens.json` **de este equipo** al server (el flujo OAuth de Google usa una redirección `localhost`, así que la autorización se hace en local y el token viaja). Ese token local estaba **revocado por Google** (`invalid_grant: "Token has been expired or revoked."`) y al subirlo **piso el token bueno que tenía el server** → desde las 08:54 toda lectura de la hoja falla (500 en `/api/evaluaciones`, en prod y en dev).
- La **service account** tampoco sirve: `403: Project #461021783972 has been deleted`. El **cliente OAuth sí vive** (creado el 23-10, secreto del 15-12, "Activo", usado hoy) → **se puede volver a autorizar** ✓.
- **Arreglos**: (1) el copy sin voseo; (2) gate nuevo `deploy/tools/check-copy-colombiano.php` que falla si aparece una forma de voseo en el código de la app, y el deploy lo corre; (3) el deploy **comprueba el refresh token local contra Google antes de subirlo** (si Google lo revocó, no lo sube y avisa) y **al terminar lee una hoja de verdad**: `/api/salud` responde 200 aunque la app no pueda leer los datos, así que un token revocado pasaba el deploy en verde; ahora el deploy **falla**.
- **Para dejar la app viva** (acción del owner): abrir `http://localhost:8088/auth/login` en el equipo local y autorizar (la redirección `http://localhost:8088/callback` ya está autorizada en el cliente), y repetir el deploy: el token nuevo sube al server y la verificación de lectura pasa.
- Verificación: gate de copy en verde; suite del monorepo PHP **666 asserts / 13 archivos** y JS **89/89**; producción en **1.7.10** (el código subió; el deploy falló en la verificación de lectura, que es lo correcto mientras el token esté revocado). Issue #21 y PR #22 del repo de la app (mergeados).

### L59 — 2026-12-22 — el token vivía en el bundle, no en el repo; y el contrato real de `/api/me`

**Lo que faltaba del L58**: el deploy seguía subiendo el token **del repo** (`backend/secrets/tokens.json`), que era el viejo. La app en dev corre **desde el bundle** (`deploy/dist/vesta`, el 8088) y ahí queda el token que el owner autoriza ✓ (el del repo se agingua y el del bundle no). El deploy ahora **busca en los dos**, comprueba contra Google cuál renueva y sube ese ✓ (el del bundle ✓). Con eso **producción volvió a leer la hoja**: la verificación del deploy dio `lectura de la hoja: OK (filas=2)` ✓.

- El otro aprendizaje: **el token de Google se autoriza donde corre la app**. Si la app de dev corre desde el bundle, la autorización escribe en el bundle, no en el repo: hay que mirar los dos.

**El contrato de `/api/me`, con respuestas reales** (las aporta el owner; quedan como referencia del skill en `references/contrato-me.md`):

| Rol | `alcance.nits` | `alcance.sin_crm` | Lo que enseña |
|---|---|---|---|
| Administrador de la app (staff, `rolEnLaApp: "Administrador de app"`, id 8) | los **9** clientes del programa | vacío | el admin ve el programa entero |
| Cliente (id 8, AvVillas) | **1** NIT (`860035827`) | los otros 8 | el cliente ve solo su empresa |

Y tres cosas que se leen mal si no se saben:

1. **`rol.nombre` y `rolGlobal` vienen vacíos** (`""`): el rol que manda es **`rolEnLaApp`** (el que el usuario tiene *en esa app*), no el global. Por eso el staff (global "Comercial") ve la app como "Administrador de app" ✓.
2. **`permisos` NO es el alcance de datos**: es el catálogo del CRM (150 permisos para el staff, 29 de lectura para la clienta) ✓. El alcance de datos son los NITs ✓.
3. **`apps[]` puede traer la app sin que su entidad tenga `app_entidad`** (el rol se asigna por persona) ✓: ver la app en el menú no garantiza que el usuario vea datos ✓.

- Verificación: deploy en producción **1.7.10** con `lectura de la hoja: OK` ✓; issue #24 y PR #25 del repo de la app (mergeados).

### L60 — 2026-12-22 — el super admin renueva el acceso de Google desde el menú

**Pedido del owner (verbatim)**: «dejame ese link el menu de admin para no olvidarlo y este solo visible para el rol super admin».

- El link de autorización de Google (`http://localhost:8088/auth/login`) queda en el **grupo de Administración**, visible **solo para el super admin**.
- Para eso hizo falta un rol nuevo, `esSuperAdmin`, distinto de `esAdmin`: el grupo de Administración también lo ve la **líder del programa** (administra el programa), pero la cuenta de Google del server es del super admin ✓. Se resuelve por **nombre** como el resto (`admin`, `superadmin`, `administrador de app`) y lo dice el **servidor**: el front obedece y no lo adivina ✓.
- El link vive en `config.js` (`googleAuthUrl`) porque es lo único que cambia por entorno: el flujo OAuth usa una redirección `localhost`, así que la autorización se hace en la **máquina donde corre la app local** (el bundle en el 8088) y después el deploy sube ese token al server ✓.
- Verificación: `tests/php/asistencia.test.php` 64 asserts (el admin de la app es super admin; la líder es admin pero NO super admin), `tests/js/app.test.mjs` 89 (el servidor lo dice y el front obedece); suite del monorepo PHP **669 asserts / 13 archivos** y JS **89/89**; producción en **1.7.11** (SW `brp-lectura-v15`, el front cambió). Issue #27 y PR #28 del repo de la app (mergeados).

### L61 — 2026-12-23 — el shell llegaba viejo: el SW no era network-first de verdad

**Síntoma**: el item "Renovar acceso a la hoja" (solo super admin) **no aparecía** ni al super admin (`admin@tecnoinnsoft.dev`, rol "SuperAdmin") ni al "Administrador de app", y el `/api/me` pegado salía sin `roles.esSuperAdmin`.

- **El código desplegado estaba bien** (verificado por `grep` en el server: `public/index.php:585`, `src/Roles.php:183/230`, `public/pwa/js/app.mjs:405/449/2607`, y el item en `public/pwa/index.html`). El `/api/me` que se pegaba era de una **pestaña vieja**, idéntico byte a byte al anterior ⇒ el campo `roles.esSuperAdmin` **sí** llega en 1.7.11+.
- **La causa del item invisible era el Service Worker**: es *network-first*, pero su `fetch()` **respeta la caché HTTP del navegador** ⇒ podía devolver un `app.mjs` viejo, mientras el HTML nuevo ya traía el item ⇒ el item quedaba en el DOM con su `hidden` y el JS viejo nunca lo mostraba. Arreglo: `fetch(event.request, { cache: 'reload' })` ⇒ el shell siempre se pide a la red ✓ (v1.7.13, SW `brp-lectura-v17`, con un test que fija el comportamiento).
- **Lección**: un SW "network-first" sin `cache: 'reload'` no es network-first. Y para diagnosticar "el feature no aparece": primero **verificar en el server lo desplegado** (grep) y **comparar el paste con el deploy** (este era el de un deploy anterior).

### L62 — 2026-12-23 — el dev corre desde el bundle, y el build lo destruía

- **El dev local corre desde el bundle** (`deploy/dist/vesta`, el `php -S` en el 8088 con el router propio), **no desde el repo**: por eso un cambio del repo no se veía en dev (el pie marcaba `v1.7.5`, código del 17 de diciembre). El bundle se sincroniza o se reconstruye.
- Al reconstruirlo, el build hacía **`rm -rf` del bundle en el sitio**: con la app local corriendo, Windows tiene el directorio tomado ⇒ el `rm` falló **a medias** y dejó el árbol sin `vendor/`, sin `secrets/` y sin `.env` ⇒ la app local con **500** y **el token de Google recién autorizado, perdido** (vivía en `dist/vesta/secrets/tokens.json`). Se restauró el bundle (vendor del tarball, `.env` del repo, `storage/` y **el token descargado del server**, que sí lo tenía vivo).
- **Arreglo**: el bundle se **arma aparte** (`/out/vesta.new`) y **se cambia al final** (`mv`); si está en uso, el build falla con un mensaje claro (`el bundle esta en uso... parala y repeti el build`) y **el bundle que estaba bien no se toca**. **Regla**: para reconstruir el bundle, primero se para el servidor local.
- Verificación: dev local y producción en **1.7.13**; suite JS **90/90** y PHP **669 asserts / 13 archivos**. PR #33 (SW) y PR #34 (build) del repo de la app (mergeados).

### L63 — 2026-12-24 — el grupo de Administración es solo del super admin

**Pedido del owner (verbatim)**: «al Psicologo lider quitale todo el menu admin eso de sincronizar solo para admn de plataforma y super admin».

- Antes el grupo de Administración (Sincronizar) lo veían `admin`, `superadmin`, `administrador de app` **y la líder del programa** (la lista de admins de la app sale de `config/alcance.php` del CRM, `rol_por_app.vesta.admin`, que incluye a la líder).
- Ahora el grupo y sus pestañas usan **`esSuperAdmin`** (`admin`, `superadmin`, `administrador de app`; la líder **no**). La líder sigue viendo el dashboard, los resultados, la fase de campo y los enlaces de AppSheet ✓.
- **Y no es solo el menú**: `POST /api/sincronizar-tabular` ahora exige `esSuperAdmin` también (antes aceptaba a la líder). Ocultar el botón y dejar la ruta abierta era un agujero.
- Verificación: `tests/php/index-routes.test.php` ahora fija que la ruta exige `esSuperAdmin`; suite PHP **669 asserts / 13 archivos** y JS **90/90**; producción en **1.7.14** (SW `brp-lectura-v18`). Issue #38 y PR #36 del repo de la app (mergeados).

### L64 — 2026-12-24 — el bundle de dev se sincroniza con un comando

**Síntoma**: después del cambio del menú de Administración (L63), el **bundle de dev seguía en la versión anterior**: la app local corre desde `deploy/dist/vesta` y un cambio del repo no se ve ahí hasta que se sincroniza.

- Antes había que rehacer el bundle entero (con container, `composer install` incluido) o copiar archivos a mano. Y rehacerlo **con la app local corriendo** es lo que rompió el bundle en L62 (Windows bloquea el directorio y el `rm` lo dejaba a medias).
- Ahora el build tiene un modo rápido: `node deploy/build-bundle.mjs --solo-codigo` sincroniza `src/`, `public/` y `composer.json` al bundle que ya está, **sin tocar `vendor/`, `secrets/` ni el `.env`** (ahí vive el token de Google autorizado) y **se puede usar con la app corriendo** ✓.
- Verificación: el bundle de dev quedó en **1.7.14** ✓ y el `/api/salud` local responde esa versión ✓. PR #39 del repo de la app (mergeado) y la plantilla del skill lo documenta.

### L65 — 2026-12-24 — el header y el menú muestran solo el corte de asistencia

**Pedido del owner (verbatim)**: «creo que solo falta quitar lo que resalto en rojo para todos los roles» (en una captura del menú de usuario, con tachadas las insignias **CORTE** y **TABULACIÓN** del header, y en el bloque "Última actualización" las filas **Tabulación**, **Cierre de retiros** y **Resultados**).

- Se quitan, **para todos los roles** (no dependía del rol ✗): las insignias `CORTE` y `TABULACIÓN` del header, y las tres filas del menú de usuario. En el menú queda **solo "Corte de asistencia"** ✓ (muchas de las que se quitaban salían como "Sin dato" ✗).
- La fuente del dato sigue en el pie de la app ✓ (se fue una llamada muerta a una insignia que ya no existía ✗).
- Verificación: suite JS **90/90** y PHP **669 asserts / 13 archivos**; dev y producción en **1.7.15** (SW `brp-lectura-v19`). PR #41 del repo de la app (mergeado).

### L66 — 2026-12-24 — la maestra completa de la evaluación, con su CSV

**Pedido del owner (verbatim)**: «me falta la opcion de exportar maestra completa en la pantalla de detalle de evaluacion deonde tambien se listan las programaciones, pero solo para admin, super admin y lider. al lado de ver programaciones pero manejemos iconos para estas acciones. programacion un calendario y luego ver maestra nueva pantalla en donde se listan los empleados con el estado de si aplicó la fecha y datos de cedula nombre y cargo, solo debe mostrar lo de la evaluacion seleccionada. y la opción de exportar a csv. con la misma info (estructura) que se exportan los pendientes, acá se exportan todos los empleados independiente del estado, o si aplicaron o no.»

- **Acciones con iconos** en la tarjeta de la evaluación: **calendario** = Ver programaciones, **personas** = Ver la maestra (la maestra solo existe para el equipo: `esAdmin` = admin de plataforma, super admin de la app o líder del programa).
- **Pantalla nueva** `#bloque-maestra` ("Maestra Empleados"): lista **todos** los empleados de la evaluación elegida (activos e inactivos), con **estado de asistencia** (`Aplicó` / `No aplicó` / `Pendiente`), su fecha, cédula, nombre y cargo. Abre desde la tarjeta, vuelve con el icono de flecha y muestra solo esa evaluación ✓.
- **Backend**: `CoverageService::maestraDe()` y `maestraCsv()`; rutas `GET /api/maestra` y `GET /api/maestra.csv`, ambas por `$protegido(...)`, exigiendo `esAdmin` y respetando `$enAlcance(...)`. El CSV tiene la **misma estructura que el de pendientes** (`id, cedula, nombre_completo, entidad, ciudad, region, area_1..4, cargo, forma`), pero incluye a todos, apliquen o no ✓.
- Verificación: `tests/php/maestra.test.php` 15 asserts (RED → GREEN), `index-routes.test.php` 35 (exige `esAdmin` y alcance), suite PHP **690 asserts / 14 archivos** y JS **90/90**, gate de copy en verde. Dev y producción en **1.7.16** (SW `brp-lectura-v20`). PR #43 del repo de la app (mergeado).

### L67 — 2026-12-24 — metadatos y filtros en la maestra de empleados

**Pedido del owner (verbatim)**: «me faltan un par de metadatos en esta pantalla de maestra de empleados el total, los activos e ineactivos y los que asistieron. tambien el filtro por cedula, cargo y nombre. de resto lo veo bien».

- **Metadatos** (`#maestra-meta`, patrón `prog-eval-resumen`): **Total**, **Activos**, **Inactivos** y **Asistieron** (`estado_asistencia = Aplicó`). Se calculan sobre lo que se está viendo (con filtros aplicados) ✓.
- **Filtros** por **cédula**, **nombre** y **cargo** (contiene, se combinan; la cédula se compara por dígitos así "10.01" encuentra 1001; nombre y cargo sin mayúsculas ni tildes), con botón **Limpiar** ✓. Al abrir una evaluación nueva, filtros en blanco.
- **Funciones puras** exportadas y probadas: `filtrarMaestra(filas, filtros)` y `resumenMaestra(filas)`; el resto usa el mismo patrón de los filtros de programaciones.
- Verificación: RED → GREEN en `tests/js/app.test.mjs` (2 tests nuevos); suite JS **92/92**, PHP **690 asserts / 14 archivos**, gate de copy en verde. Dev y producción en **1.7.17** (SW `brp-lectura-v21`). PR #45 del repo de la app (mergeado).

### L68 — 2026-12-28 — el CRM ya tiene el NIT de la entidad 2197 y la app asignada

- El owner aplicó en el CRM lo que pedía **`crm-laravel#31`** (issue cerrado): la entidad **2197 (AVAL VALOR COMPARTIDO, NIT 9019405708)** ya trae su `identificacion`, y la app `vesta` queda asignada a las entidades de los clientes del programa ✓.
- **Cómo queda la app**: el alcance se resuelve por **NIT** (`entidad.identificacion` ↔ `Empresas.identificacion` de la hoja), que es la única clave estable entre el CRM y la hoja. El parche por nombre (`Alcance.php`, sin sufijo societario, exige unicidad y **falla cerrado**) queda como **red de seguridad**, ya no como camino normal ✓.
- **Sin cambio de código**: la app sigue en **1.7.17** (SW `brp-lectura-v21`) en dev y producción; esto es **dato del CRM**, no release.
- **Pendiente de comprobación visual** (del owner, 1 minuto): entrar como la clienta de AVC y confirmar que ya ve sus datos, y que su `/api/me` trae el NIT en `alcance.nits`.

### L69 — 2026-12-31 — service account: la app deja de depender de un token de persona

**Hechos verificados (no teoría):**
- El token de Google de la persona **caducaba a los 7 días**: la respuesta de Google traía `refresh_token_expires_in: 604799` (7 días exactos) ⇒ la pantalla de consentimiento estaba en **modo Pruebas** ⇒ la app se caía cada semana con `El refresh token ya no sirve` y 500 en `/api/evaluaciones`.
- El `refresh_token` de la app **ya normalizaba el NIT con dígito de verificación** (`Alcance::nitNormalizado()`: 10 dígitos → 9), así que el NIT de Minerva cruzaba bien con el de la hoja.
- **Dev y prod leen hojas distintas**: dev = `1QT2OeLclK_GmghEraI64yktSK0o-hZo9VtVTdSy1aYA` (una **copia** con los nombres de empresa renombrados a "… COPIA", o sea el emparejamiento por nombre **apagado** en dev) y prod = `1O52YsfF_YFCmkC1LYfDbIeKPpa87eC9gLobC9zFAiRw` (la original, con los nombres reales). La de registro es la misma: `1mc6bj9UgiXl_W_a-cFWrxsNcwddykV0XOlhOgynfSOY`.
- El **alcance se resuelve una vez, en el login**, y queda cacheado en la sesión (`SsoAuth::permitidos()`): un cambio en el CRM **no se ve hasta que el usuario vuelve a entrar**.

**Qué se cambió (v1.7.18, SW `brp-lectura-v21`):**
- **Service account** `mini-app@mercury-510213.iam.gserviceaccount.com`: sin persona, sin consentimiento y **sin token que caduque**. La llave vive en `secrets/` (local y server), nunca en el repo (`.gitignore` blindado con `*service-account*.json` y `backend/secrets/`).
- El **deploy** usa el service account cuando hay llave (y cae al OAuth si no la hay) y **sube siempre la llave buena**: antes, si la buena estaba local, no subía ninguna y el server se quedaba con la **muerta** (proyecto de Google borrado).
- **"Renovar acceso a la hoja"** (que era del super admin) **se esconde** con service account: no hay token de persona que renovar. Con OAuth sigue ahí y **avisa** si el token está por vencer.
- **`/api/salud` dejó de mentir**: antes decía `autorizado: true` solo porque existía un `refresh_token` en el archivo, mientras la app estaba caída con 500. Ahora `autorizado` es real y publica `refresh_expira_en` (días que le quedan).
- La **red de seguridad por nombre** queda en el código, pero solo sirve mientras las entidades lleguen sin NIT desde el CRM.

**Verificación:** dev y producción en **1.7.18** con `modo: service account` ✓; el deploy lee la hoja en el server (`lectura de la hoja: OK`) ✓; suite JS **95/95** y PHP **695 asserts / 14 archivos** ✓; gate de copy en verde ✓.

**Pendientes que dejó esto:**
- Compartir la hoja de **registro** con el service account (403): solo la usa el cruce legacy (`CruceWriter`), no la app normal.
- **Alcance congelado en el login**: cualquier cambio en el CRM exige re-login. Hay que re-resolverlo por pedido (o con un "refrescar alcance").
- **SOLUCIONES CREATIVAS** tiene NIT distinto en la hoja (`900903463`) y en Minerva (`9021140010`): alinear uno de los dos.

### L70 — 2026-12-31 — el front reventaba con "salud is not defined" (bug propio)

**Síntoma**: en dev y en producción la pantalla mostraba `salud is not defined` y **no cargaban las evaluaciones**. Sin errores en la consola.

- **Causa**: en `aplicarVisibilidadRoles()` la variable `salud` quedó declarada **const dentro del `try`** que la pide, y se usaba **más abajo** (para el item de "Renovar acceso a la hoja" y su aviso). Cuando la primera lectura de `/api/salud` fallaba, el `catch` vacío la dejaba sin declarar ⇒ `ReferenceError` ⇒ la función moría antes de resolver la visibilidad **y antes de cargar las evaluaciones**. El error no aparecía en la consola porque la llamada estaba dentro de un `try/catch` del arranque.
- **Fix**: `salud` se declara con `let` **antes** del `try`, y un test estático lo fija (`app.test.mjs`: no puede quedar `const salud = await pedir('salud')` adentro del `try`). Suite JS **96/96**.
- **Verificación del alcance (que NO era el problema)**: el `alcance` cacheado en la sesión viva de producción estaba bien ⇒ `nits` con **8 NITs** (830057687, 9019405708, 860035827, 860002964, 800223957, 900034786, 901436224, 901307114), `sin_cliente` = 9021140010 (SOLUCIONES) y 9009354530 (Tecnoinnsoft), `sin_crm` = 900903463 (el NIT de SOLUCIONES en la hoja), `sin_identificacion` = la entidad 2438, `recibidos` = 11, `error` = null ⇒ el fix de Minerva **sí** llegó a producción y el catálogo debe mostrar **8 evaluaciones**.
- **Pendiente**: por el NIT distinto, **SOLUCIONES CREATIVAS queda fuera** (el CRM dice 9021140010 y la hoja 900903463): alinear uno de los dos para que aparezca la novena.
- Version **1.7.19** (SW `brp-lectura-v22`) en dev y producción ✓.

### L71 — 2026-12-31 — el alcance deja de estar congelado en el login

**El problema**: el alcance (qué clientes puede ver el usuario) se cruzaba con la hoja **una sola vez, en el login**, y quedaba cacheado en la sesión. Con el CRM cambiando (un NIT nuevo, la app asignada a otra entidad), la app seguía mostrando el catálogo viejo —o vacío— hasta que el usuario cerraba sesión y volvía a entrar. Pasó con el fix de `crm-laravel#31`: el NIT llegó a Minerva, pero la app no lo vio hasta el re-login.

- La sesión ahora guarda **el token con el que se inició sesión** (`SsoAuth::token()`) y **cuándo se resolvió el alcance** (`alcance_resuelto_en`).
- **Las rutas protegidas re-resuelven el alcance** cuando tiene más de 5 minutos (`SsoAuth::alcanceAntiguo()`): una llamada al gateway por sesión cada 5 minutos, y **nunca rompen la app** (si el CRM no responde, se conserva el alcance viejo y se anota en el log).
- **`POST /api/alcance/refrescar`**: para hacerlo a mano, cuando el usuario sabe que el CRM cambió.
- **El front reintenta el catálogo una vez** si llega vacío: refresca el alcance y vuelve a pedir las evaluaciones. El mensaje quedó honesto: "No hay evaluaciones cargadas para tu alcance."
- Verificación: `index-routes.test.php` 47 asserts (la ruta existe, el refresco automático está en el guard, la sesión sabe guardar y fechar el alcance); suite PHP **702 asserts / 14 archivos** y JS **96/96**; gate de copy en verde (atrapó un "cerrá sesión" que se coló y se corrigió). Version **1.7.20** (SW `brp-lectura-v23`) en dev y producción ✓.
- **Pendientes que siguen**: compartir la hoja de **registro** con el service account (403; solo la usa el cruce legacy) y alinear el NIT de **SOLUCIONES CREATIVAS** (hoja `900903463` vs Minerva `9021140010`), que por eso queda fuera de las 8 evaluaciones.
