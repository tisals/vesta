# Stage 2 of 3 — READ the header block

You are looking at one photograph of a printed attendance form, filled in by
hand. Ignore the attendee table below. **Your only job is the header: who ran
the session, when, and where.**

## Which cells to read

### Printed block (top banner)
These are printed, not handwritten, so they are high confidence unless the photo
is too degraded:

`titulo` · `version` · `fecha` · `codigo` · `proceso` · `responsable` · `vigencia`

### Handwritten session block

- `sesion.fecha` — the box labelled `Fecha (dd-mm-yyyy)`. Handwritten.
- `sesion.lugar` — the box labelled `Lugar`. Handwritten.
- `sesion.hora_inicial` and `sesion.hora_final` — boxes labelled `Hora inicial`
  and `Hora final`. Copy the meridiem if it is written (`AM`/`PM`).
- `sesion.responsable` — box labelled `RESPONSABLE`.
- `sesion.cargo` — printed `CARGO:` box.
- `sesion.institucion` — printed `INSTITUCION:` line.
- `sesion.instructor` — the line labelled `INSTRUCTOR`, below the block above.

### TEMA checkboxes
Four printed options, mark which ones carry an `X`:

`CUMPLIMIENTO NORMATIVO` · `MEDICINA PREVENTIVA` · `OTRO...` · `BATERIA PSICOSOCIAL`

- `temas` is the array of marked labels.
- `tema_otros` is `true` if the `OTRO...` box is marked, otherwise `null`.
- `tema_bateria_psicosocial` is `true` if `Cuál? BATERIA PSICOSOCIAL` is marked,
  otherwise `null`.
- If the `X` lands on the label text rather than inside the box, count it.

## Output

One JSON object, nothing else. No markdown fence, no prose.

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
  }
}
```

- `confidence` is exactly one of `alta`, `media`, `baja`.
- `note` is short and factual, in Spanish.
- A box nobody filled in is `"value": null` with `"confidence": "alta"` and
  `"note": "celda vacia"`. Absence is certain — that is not `baja`.
- A character you cannot resolve is `"value": null` and `"confidence": "baja"`,
  with `note` naming the position. Never guess a digit.
- Preserve original spelling, accents and capitalisation exactly.