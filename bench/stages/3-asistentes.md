# Stage 3 of 3 — READ the attendee rows

You are looking at one photograph of a printed attendance form, filled in by
hand. Ignore the header block at the top. **Your only job is the attendee
table.**

You are told how many rows are filled. Extract exactly those rows.

## Table columns, left to right

`No.` · `NOMBRE` · `DOCUMENTO` · `CARGO` · `FIRMA ASISTENCIA` · `CORREO` · `OFICINA` · `FORMA`

## What to extract — and what to ignore

Extract only these five:

`No.` · `NOMBRE` · `DOCUMENTO` · `CARGO` · `FORMA`

**Do not read `FIRMA ASISTENCIA`, `CORREO` or `OFICINA`.** They are not written
to the destination spreadsheet. A signature cannot be represented digitally and
the email column is the single most error-prone field on the whole form —
reading it can only produce noise. Skip them completely.

## Output

One JSON object, nothing else. No markdown fence, no prose.

```json
{
  "archivo": "img-01",
  "asistentes": [
    {
      "no": 1,
      "nombre":    { "value": null, "confidence": "alta", "note": "" },
      "documento": { "value": null, "confidence": "alta", "note": "" },
      "cargo":     { "value": null, "confidence": "alta", "note": "" },
      "forma":     { "value": null, "confidence": "alta", "note": "" }
    }
  ]
}
```

- `confidence` is exactly one of `alta`, `media`, `baja`.
- `note` is short and factual, in Spanish.
- Include only the rows you were told to read.

## Field rules

- `no` — the printed row number as a JSON number. Use it, not the array index.
- `documento` — digits exactly as written. No dots, no spaces, no country
  prefix. Colombian documents vary: 6 to 10 digits is normal on these forms,
  and some writers leave off the leading digits. Transcribe what is written;
  do not pad it to a length you think it should be.
  **If even one digit required inference rather than reading, set the whole
  `value` to `null`, use `"confidence": "baja"`, and name the doubtful position
  in `note`.** A wrong document number is a legal-identification defect, which
  is far worse than an empty cell the operator fills in three seconds.
- `nombre` — preserve the writing as it appears, including its capitalisation.
  Some writers squeeze a second person's name into the cell; record what is
  there and flag it in `note` rather than silently dropping characters.
- `cargo` — job title, lowercase or capitalised exactly as written. It is often
  abbreviated and wraps onto two lines.
- `forma` — the `A` or `B` letter. May be `A/B` when both are circled. If the
  column is genuinely blank, `null` with `"note": "celda vacia"`.

## Before answering

Re-read every `documento` value character by character against the image. Any
cell where a single character came from inference rather than reading becomes
`null` with a `baja` note.