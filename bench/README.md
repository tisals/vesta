# bench — extraction benchmark for the TIS GO-001 attendance form

Measures how well a vision model reads handwritten attendance forms, using the
four real WhatsApp photos in `../` as the corpus.

## The one number that decides the architecture

Not accuracy. **Hallucination count.**

A model that reads every digit but invents the ones it cannot see scores high
accuracy and zero abstention, and it puts a wrong document number into a legal
identification record. An empty cell is a 3-second correction; a wrong cedula is
a compliance defect.

`score.mjs` therefore reports three numbers, not one:

| Metric | What it answers |
| --- | --- |
| `correct / answered` | Of what it returned, how much is right. |
| `HALLUCINATION` | Of what it could not read, how much did it invent anyway. |
| calibration matrix | When it self-reports `alta`, how often is it right? |

That third one decides the review UI. If `alta` is unreliable, the confidence
badge is lying to the operator and is worse than no badge at all.

## Pipeline — three stages, not one

```
prep.ps1     trim + upscale  → prepped/*.jpg
run.mjs  ──► stage 1  count the filled rows          (cheap, ~3 s)
           ──► stage 2  read the header block        (formulario + sesion)
           ──► stage 3  read the attendee rows       (expensive, needs rows from 1)
           ──► merge    → out/*.merged.json

to-rows.mjs   merged.json → Maestro row + Detalle rows, with a write gate
consensus.mjs N repeats   → which fields drift between runs
```

## Destination schema

```
Maestro   fecha · hora · lugar · instructor · total_pruebas        1 row per session
Detalle   Numero · nombre · Documento · cargo · [firma] · [correo] · Forma
                     ^ firma and correo are never written
```

Mapping:

| Sheet column | Source |
| --- | --- |
| `Maestro.fecha` | stage 2 `sesion.fecha` |
| `Maestro.hora` | stage 2 `sesion.hora_inicial` — the destination has one column; `hora_final` is not written |
| `Maestro.lugar` | stage 2 `sesion.lugar` |
| `Maestro.instructor` | stage 2 `sesion.instructor` |
| `Maestro.total_pruebas` | stage 1 `filas_llenas` |
| `Detalle.Numero` | stage 3 `asistentes[].no` |
| `Detalle.nombre` | stage 3 `asistentes[].nombre` |
| `Detalle.Documento` | stage 3 `asistentes[].documento` |
| `Detalle.cargo` | stage 3 `asistentes[].cargo` |
| `Detalle.Forma` | stage 3 `asistentes[].forma` |

`total_pruebas ← filas_llenas` is the one inferred link in this mapping. If the
client means something else by "total pruebas", it is a single line in
`to-rows.mjs`.

Dropping `firma` and `correo` is not just a schema change: `correo` was the most
error-prone field on the whole form (handwritten, wrapped across two lines, and
frequently illegible). Not writing it removes a whole class of hallucination.

## Two gates, and why there are two

`to-rows.mjs` refuses to emit a write payload while a critical field is
unresolved. That gate only catches what the model **admits** to.

Observed on img-04: the model returned documents `107095625` and `5237287` with
`confidence: "alta"`, and both are wrong — `102095625` and `5237577`. No
validator sees that, because the model does not know it erred.

`consensus.mjs` closes that gap without ground truth. The API pins `temperature`
to 1 with no override, so re-running the same photo is an independent draw. A
field the model read correctly comes back identical; a field it is guessing at
drifts.

| Agreement | Meaning | Effect |
| --- | --- | --- |
| `unanime` | every run agrees | safe |
| `mayoria` | majority agrees | taken, flagged for review |
| `disputado` | every run differs | not guessed, forced to the operator |
| `intermitente` | some runs null, some not | forced to the operator |

Disagreement does not prove a value is right. It proves the value is unstable,
and that is enough to make a human look at it.

**Consequence for the review UI:** every field must be editable, not just the
flagged ones. The flag is triage, not a safety net. A UI that shows only the two
suspicious rows of eight gets two rows read and six rubber-stamped.

## Why three calls

A single monolithic extraction call spent 23,016 of 24,577 completion tokens
on reasoning before writing a single field. It succeeded. On a slightly worse
photo it would have been truncated mid-thought and returned nothing, and you
would have concluded "the model cannot read this form" when the truth was "the
model ran out of budget".

Splitting makes each stage cheap, gives each its own budget, and turns one
all-or-nothing call into three partial results you keep.

## Credentials

```
Asistencia/bench/.env          <- your keys. NOT committed.
Asistencia/bench/.env.example  <- template. Committed.
Asistencia/bench/secrets/      <- Google service account JSON. NOT committed.
```

```powershell
copy .env.example .env
# edit .env, then just run -- no export needed
```

`env.mjs` loads it at startup. Windows PowerShell has no `export`, so without
this the only way to pass a key is to paste it into the shell, which is how it
ends up in a transcript. **If a real environment variable is already set, it
wins** over the file, so an exported var is never shadowed by a stale `.env`.

Two credentials, two different domains. Do not mix them:

| Variable | For |
| --- | --- |
| `MINIMAX_API_KEY` | reading the photos |
| `GOOGLE_APPLICATION_CREDENTIALS` | writing the sheet, once the PHP backend exists |

### What must never be committed

Verified with `git add --dry-run` — only 20 files of code and config get
versioned:

- `Asistencia/*.jpeg` — **71 photos containing real employees' names, ID numbers
  and handwritten signatures**
- `Asistencia/bench/golden/` — the human transcription: names, documents, emails
- `Asistencia/bench/.env`, `secrets/`
- `bench/out*/`, `prepped/`, `hires/` — ~145 MB of regenerable derivatives

**A `.gitignore` only applies to its own directory and below.** `../*.jpeg`
inside `bench/.gitignore` does nothing, which is why the photo rules live in
`Asistencia/.gitignore` instead.

## Run

```powershell
# 1. prepare images (no API key needed)
powershell -NoProfile -ExecutionPolicy Bypass -File .\prep.ps1 -Path ..\<foto>.jpeg

# 2. set the key for this shell only -- never commit it, never write it to a file
$env:MINIMAX_API_KEY = 'sk-...'

# 3. run N times so consensus has something to compare
node run.mjs --repeats 3

# 4. what actually reached the operator
node consensus.mjs
node to-rows.mjs --merged .\out\img-04.MiniMax-M3.r1.merged.json `
                  --consensus .\out\consensus.json `
                  --out .\out\img-04.payload.json
```

`to-rows.mjs` exits `1` while anything is unresolved — that is the gate, not a
crash. `--allow-unresolved` emits the payload anyway, for inspecting what the
operator would be asked to fix.

Useful flags: `--models MiniMax-M3,MiniMax-M3.1-Flash` · `--detail low|default|high` ·
`--only 01,04` · `--stages 1,2` · `--reasoning-effort max` (M3.1-Flash only).

### Verified API constraints

Checked against `https://platform.minimax.io/docs/api-reference/text-openai-api`
on 2026-10-22, not assumed:

- `POST https://api.minimax.io/v1/chat/completions`, `Authorization: Bearer $MINIMAX_API_KEY`
- Vision arrives as an `image_url` content part with `detail: low|default|high`
- Only `MiniMax-M3` and `MiniMax-M3.1-Flash` accept images
- `M3.1-Flash` is documented as M Plan / MiniMax Code only
- `temperature` is ignored (always 1); `top_p` fixed at 0.95
- Thinking tokens bill against `max_completion_tokens`. `--max-tokens` defaults
  to **32000**; at 8000 the model produced 30,070 characters of reasoning and
  was cut off inside the `<think>` block with an empty answer
- Success envelope: `base_resp.status_code === 0`

## Known data problems in the corpus

These are defects in the **paper**, not in the model. No extractor fixes them.

- `OFICINA` holds a numeric branch code in some forms (`675`, `806`) and a place
  name in others (`Plaza Imperial`, `Arenal`), depending on who filled it
- Some `DOCUMENTO` values are 7 digits next to 10-digit ones
- One `NOMBRE` cell has a second person's name appended to it
- Pages are photographed through a plastic sleeve: glare, rotation, creases

## Caveat on the golden files

`golden/` is a best-effort reading made by a vision model, **not** a ground truth
scanned by a human from the physical sheet. Treat it as a strong prior, not as
truth. The only real ground truth is the paper form. Cells that neither reader
could resolve are marked `confidence: "baja"` with a `note`, and those are
exactly the cells where agreement proves nothing.

Because of this caveat, a disagreement between the model and the golden file is
a **flag for a human**, not a defect verdict.

## Measured results - 2026-10-22

### The two lessons that cost the most

**1. Measure accuracy against the truth, not agreement between runs.**
The three-run consensus ("keep a field only if all three runs agree") was built
on run-to-run agreement and measured 57%. The real sheet
(`golden/planilla-real.csv`, the published copy of the destination) says
otherwise: the SINGLE run scores **70/70 on Total and 70/70 on Lugar**. The
consensus blanked 32 lugares and 34 instructors that one good reading already
had. Requiring three identical readings throws away data.

**2. The destination sheet is one row per PHOTO.**
The published sheet has 71 rows for 71 photos, columns
`Archivo, Fecha, Hora inicial, Lugar, Instructor, Total`. Grouping photos into
one row per programacion was the wrong output shape -- it made `Total` a sum and
hid the individual counts.

### Current output, against the real sheet

```
out-71/salida.csv   71 rows, one per photo
                    + idProgramacion, the raw readings, the verdict
```

| Field | Matches the real sheet |
| --- | --- |
| Total | **70 / 70** |
| Lugar | **70 / 70** |
| Hora inicial | 66 / 70 |
| Fecha | 50 / 70 |
| Instructor | 52 / 70 the same person (the roster's full name vs the sheet's short one) |

`Fecha` comes from the PROGRAMACION when the photo is tied to one: the model
reads "septiembre" as "abril" on 21 photos, and the master already knows the
real date.

`Instructor` is snapped to `Proveedores` by first name + fuzzy surname. The
surname is not necessarily the last token -- "Eliana Riveros Alfonso" carries it
in the middle -- and "Elena Riaño" is three characters away, so it stays as read.

### The master has sessions registered in several places

Six groups share date + hour + psychologist with different `id_lugar`: the same
session, one row per branch. A photo that names one branch belongs to that
branch's row, and the same session can be attended from several branches.


Ground truth: `golden/Registro.csv`, transcribed by a human from img-01.

### Maestro — 6/6 exact against the real CSV

| Column | Produced | CSV | |
| --- | --- | --- | --- |
| Archivo | `WhatsApp Image 2026-10-09 at 14.23.17.jpeg` | `WhatsApp Image 2026-10-09 at 14.23.17` | ✅ |
| Fecha | `02/10/2026` | `02/10/2026` | ✅ |
| Hora inicial | `9:05` | `9:05` | ✅ |
| Lugar | `CC Altavista` | `CC Altavista` | ✅ |
| Instructor | `Eliana Riveros` | `Eliana Riveros` | ✅ |
| Total | `7` | `7` | ✅ |

**The failure mode was never the value — it was the format.** The model wrote
`02-10-2026` and `9.05`; the sheet wants `02/10/2026` and `9:05`. Two
characters, invisible to a spot check, wrong in the report. `maestro.mjs` exists
to lock that down.

### Detalle — document numbers are not machine-reliable

| Resolution | Documents correct |
| --- | --- |
| 2800 px long side | 1 / 7 |
| 4200 px long side | 2 / 7 |

**Every** wrong document was reported with `confidence: "alta"` — 6 out of 6 on
img-01. Raising resolution bought exactly one extra correct document, so
resolution is not the lever.

The worst case is not the short number, it is the same-length wrong number:
real `79972217` → model `39972217`. One digit, plausible, invisible unless you
hold it against the paper.

**Therefore: Detalle rows are a draft. A human verifies every document before it
is written.** There is no confidence flag that makes this safe — the flag was
wrong every time it mattered.

### Where the real value is

Verifying 5 Maestro fields per photo is minutes of work. Verifying 27 document
numbers per photo is not. The app earns its keep on the Maestro, and only earns
partial credit on the Detalle.

`CC Altavista` and `CC ALTAVISTA` in the same sheet split one office into two in
a pivot. `oficinas.json` is the canonical list that prevents it, and an office
missing from it **blocks** the row — an unrecognised office is what you find
out about after you already sent the report.

## The review table — `asistencia-review/index.html`

A static app derived from `.plantilla.html` by `build-review-app.mjs`. The
canonical template is never modified; the build derives.

```powershell
node bench/cruce-final.mjs out-3x/consenso.json   # -> review.json + review-data.js
node bench/build-review-app.mjs                   # -> index.html
```

Gates:

```
check-plantilla.ps1  OK: coincide con la plantilla en las 7 regiones canonicas
check-palette.ps1    OK: 17 hex(es) revisados, todos en paleta
```

The data ships as `review-data.js` — a plain script assigning a global — because
the app is opened by double-click and `fetch()` of a local file is blocked.

### What it shows

- 4 KPIs: **para cargar** (12), **sin foto** (32), **fecha dudosa** (12),
  **asistentes verificados** (281)
- One row per programacion, sorted so the work comes first: CARGAR ASISTENCIA,
  DECIDIR SESION, revisar-estado, BUSCAR FOTO, ok
- Per row: the photos that compose it, each as a pill with its attendee count
  and the place that photo names — this is how a session that drew people from
  six branches becomes visible
- The **Total is an editable input**. It is the only field that survives three
  runs unchanged (90% of photos), so it is the one worth confirming.
- A second table: the photos that could not be tied to any programacion, with
  the reason

`Guardar` downloads a JSON with the corrections (`APP_HOOKS.collectOutput`
returns the deltas, not the whole dataset).

### Reading the confidence column

It is the share of that row's photos whose `Total` was identical across the
three runs. 100% means every photo in that session was read the same way three
times. It is NOT a measure of the document numbers — those are never written
automatically.

## Decisions on record

| Decision | Why |
| --- | --- |
| Miniapp, not microapp | Output is rows in a shared sheet; a single `.html` has nowhere to keep a credential. |
| PHP + service account, not OAuth | A person clicking "Authorize" should not be a runtime dependency. |
| Vision in 3 stages | One call spent 23,016 of 24,577 tokens reasoning before writing a field. |
| `--max-tokens 32000` | At 8000 the model was truncated inside `<think>` and returned nothing. |
| `firma` and `correo` never written | A signature is not representable digitally; the email column was the most error-prone field on the form. |
| `total_pruebas ← filas_llenas` | The one inferred link in the mapping. Single line in `to-rows.mjs` if wrong. |
| `hora` = `hora_inicial` only | The destination has one column. `hora_final` is dropped — a compliance datum about training duration is lost. |

## Files

| File | Role |
| --- | --- |
| `prompt.md` | Single-call contract (kept for the monolithic baseline). |
| `stages/1-conteo.md` | Count filled rows → `Maestro.total_pruebas`. |
| `stages/2-encabezado.md` | Read the header block → `Maestro`. |
| `stages/3-asistentes.md` | Read the attendee rows → `Detalle`. |
| `prep.ps1` | Trim + upscale. `System.Drawing`, no dependencies. |
| `extract.mjs` | One vision call. `--prompt` selects the stage. |
| `run.mjs` | Stage driver + aggregator. |
| `to-rows.mjs` | Merged extraction → Maestro + Detalle rows, with the write gate. |
| `consensus.mjs` | Field stability across repeated runs. |
| `score.mjs` | Golden vs extraction, field level. Needs `golden/`. |
| `images.manifest.json` | Generated: filename → `img-NN` id. |
| `golden/` | Reference readings. Optional; absent means `run.mjs` reports the count only. |
| `out/` | Generated. `report.json` and `consensus.json` are the summaries. |

## Environment gotchas hit while building this

- **No `pwsh` on this machine**, only Windows PowerShell 5.1. Every
  `pwsh -File tools/check-plantilla.ps1` in the repo standard fails as written.
- `$PSScriptRoot` is **empty while parameter defaults are bound** in 5.1. Resolve
  defaults in the body, not in the `param` block.
- `New-Object Rectangle $x, $y, [int]$w, [int]$h` parses `[int]$w` as the
  literal string `"[int]644"`. Use `[System.Drawing.Rectangle]::new(...)`.
- `spawn(..., { shell: true })` on Windows splits arguments on spaces, so
  `D:\sitios desarrollo\...` breaks silently. Use `shell: false`.
- Regex `/(\d{2})-(\d{2})-(\d{2})/` matches the **date** `26-10-09` inside
  `WhatsApp-Image-2026-10-09-at-14-25-36` before the time. These ids come from
  sort position, not from parsing the filename.