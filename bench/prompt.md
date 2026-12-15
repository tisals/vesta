# Extraction contract — TIS GO-001 attendance form

## 1. What you see

A photograph of a printed form, filled in by hand with a pen. The form is
**REGISTRO DE ASISTENCIA A CAPACITACIÓN** (code GO-001), used for
Batería de Riesgo Psicosocial trainings.

Expect: the page is rotated slightly, there is glare from a plastic sleeve,
the paper is creased, and the handwriting is cursive Spanish in ballpoint pen.
Grid lines sometimes run through the writing.

## 2. Single most important rule

**An unreadable character is worse than an empty field.**

A wrong document number is a legal-identification defect in an occupational
safety record. An empty field is a 3-second correction for the human operator.

Therefore:

- If you cannot resolve a character, return `null` for that value.
- NEVER guess, autocomplete, or infer from what a name "should" be.
- NEVER infer a digit from a pattern (e.g. Colombian CC numbers are 6-10
  digits, but that tells you nothing about the actual value).
- If you read 8 of 10 digits, return the 8 you are sure about is NOT an option
  either — return `null` and put the partial reading in `note`.

## 3. Confidence vocabulary

Use exactly one of three values:

| Value | Meaning |
| --- | --- |
| `alta` | Every character is individually unambiguous. |
| `media` | You are confident about the reading, but one or more characters had a plausible alternative. |
| `baja` | You are guessing at one or more characters. Say exactly which in `note`. |

An empty printed cell that the person did not fill in is `"confidence": "alta"`
with `"value": null` and `"note": "celda vacia"`. That is NOT `baja` — absence of
data is certain; an illegible character is not.

## 4. Output

Return **one JSON object and nothing else**. No markdown fence, no prose,
no explanation before or after. The JSON must match this shape exactly:

```json
{
  "archivo": "img-01",
  "formulario": {
    "titulo":      { "value": null, "confidence": "alta", "note": "" },
    "version":     { "value": null, "confidence": "alta", "note": "" },
    "fecha":       { "value": null, "confidence": "alta", "note": "" },
    "codigo":      { "value": null, "confidence": "alta", "note": "" },
    "proceso":     { "value": null, "confidence": "alta", "note": "" },
    "responsable": { "value": null, "confidence": "alta", "note": "" },
    "vigencia":    { "value": null, "confidence": "alta", "note": "" }
  },
  "sesion": {
    "fecha":       { "value": null, "confidence": "alta", "note": "" },
    "lugar":       { "value": null, "confidence": "alta", "note": "" },
    "hora_inicial":{ "value": null, "confidence": "alta", "note": "" },
    "hora_final":  { "value": null, "confidence": "alta", "note": "" },
    "responsable": { "value": null, "confidence": "alta", "note": "" },
    "cargo":       { "value": null, "confidence": "alta", "note": "" },
    "institucion": { "value": null, "confidence": "alta", "note": "" },
    "instructor":  { "value": null, "confidence": "alta", "note": "" },
    "temas":       { "value": [], "confidence": "alta", "note": "" },
    "tema_otros":  { "value": null, "confidence": "alta", "note": "" },
    "tema_bateria_psicosocial": { "value": null, "confidence": "alta", "note": "" }
  },
  "asistentes": [
    {
      "no": 1,
      "nombre":    { "value": null, "confidence": "alta", "note": "" },
      "documento": { "value": null, "confidence": "alta", "note": "" },
      "cargo":     { "value": null, "confidence": "alta", "note": "" },
      "correo":    { "value": null, "confidence": "alta", "note": "" },
      "oficina":   { "value": null, "confidence": "alta", "note": "" },
      "forma":     { "value": null, "confidence": "alta", "note": "" },
      "firma":     { "value": null, "confidence": "alta", "note": "" }
    }
  ],
  "notas_generales": []
}
```

## 5. Field rules

- `formulario.*` — the printed block at the top. Most of it is **printed, not
  handwritten**, so it is high confidence unless the photo is too degraded.
- `sesion.fecha` — handwritten, format `dd-mm-yyyy` as the label specifies
  (`dd-mm-yyyy` literally appears above the box). Write the digits you see.
- `sesion.temas` — array of the printed checkbox labels that are marked.
  Allowed values are the four printed options:
  `CUMPLIMIENTO NORMATIVO`, `MEDICINA PREVENTIVA`, `OTRO...`, `BATERIA PSICOSOCIAL`.
  If the `X` lands on the text rather than the box, still count it as marked.
- `sesion.tema_otros` / `tema_bateria_psicosocial` — `value` is `true` when
  marked, `null` when not.
- `asistentes` — include **only** rows that have a number written in the `No.`
  column. Rows 6-20 of the printed grid are normally empty and must be omitted.
- `asistentes[].documento` — digits exactly as written. No dots, no spaces, no
  country prefix, even if the person wrote them.
- `asistentes[].correo` — emails often wrap onto a second line inside the cell.
  Join the lines. If the local part is not fully legible, return `null` and
  describe what is visible in `note` — do not reconstruct it from the domain.
- `asistentes[].forma` — the printed column marked `A` or `B`. May be `A/B`
  when both are circled.
- `asistentes[].firma` — `"presente"` when the cell contains handwriting,
  `"ausente"` when the cell is visibly blank but the rest of the row is filled.
- `archivo` — echo the `id` given in the instruction verbatim.
- `notas_generales` — image quality problems, glare, rotation, occlusion.

## 6. `note` language

Write `note` in **Spanish**, short and factual. Name the uncertainty, do not
apologise and do not restate the value.

Good: `"el 4o digito puede ser 8 o 3"`, `"aparece en dos lineas, prefijo tapado"`,
 `"celda vacia"`.

Bad: `"no estoy seguro"`, `"posiblemente sea 1026588898"`.

## 7. Before you answer

Re-read your own `documento` values character by character against the image.
If any single character required inference rather than reading, set that cell to
`null` and explain in `note`.