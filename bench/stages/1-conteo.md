# Stage 1 of 3 — COUNT the filled rows

You are looking at one photograph of a printed attendance form, filled in by
hand. Ignore every other field. **Your only job is to count how many attendee
rows contain data.**

## How to count

- The leftmost column is `No.` with printed numbers 1 through 20.
- A row counts as **filled** if ANY cell in that row has handwriting in it:
  name, document, cargo, signature, email, office, or the A/B mark.
- The printed grid lines, the grey header strip and empty cells are not data.
- Rows 6 through 20 are usually empty on a half-filled sheet. Do not count the
  printed row numbers — count the rows that have ink.

## Output

One JSON object, nothing else. No markdown fence, no prose.

```json
{
  "archivo": "img-01",
  "filas_llenas": 8,
  "numeros": [1, 2, 3, 4, 5, 6, 7, 8],
  "confianza": "alta",
  "note": ""
}
```

- `numeros` is the sorted list of `No.` values that are actually filled.
- `confianza` is exactly one of `alta`, `media`, `baja`.
- `note` is a short Spanish sentence when something made the count ambiguous —
  for example a row where only a faint smudge is visible, or a photo that cuts
  off the bottom of the table. Empty string when the count is clear.

## Do not

- Do not try to read names or document numbers. That is a later stage.
- Do not count the `No.` column entries themselves.
- Do not count rows twice because two cells in the same row have writing.

## Before answering

Recount by walking the table from row 1 downward and stopping at the first
completely empty row after row 5. Then confirm the last filled row has content
in at least one cell.