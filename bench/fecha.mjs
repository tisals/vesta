// fecha.mjs — the only place a date is allowed to become a dd/mm/aaaa cell.
//
// Extracted from maestro.mjs so it can be tested. An inline `node -e` through
// PowerShell silently eats the "$" anchor of a regex, so testing it from the
// shell reports failures that do not exist -- the parser has to be its own file.

export const MESES = {
  enero: 1, ene: 1, feb: 2, febrero: 2, mar: 3, marzo: 3, abr: 4, abril: 4,
  may: 5, mayo: 5, jun: 6, junio: 6, jul: 7, julio: 7, ago: 8, agosto: 8,
  set: 9, sept: 9, sep: 9, septiembre: 9, setiembre: 9,
  oct: 10, octubre: 10, nov: 11, noviembre: 11, dic: 12, diciembre: 12,
};

// Calendar validation. The batch contained "2026/30/02" -- a real read of a
// real photo, and an impossible date. Rejecting it is the whole point: a rolled
// date looks like ordinary data in a dd/mm column and nothing downstream can
// tell it was invented.
const DIAS = [31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

function valida(y, mo, d) {
  if (mo < 1 || mo > 12) return false;
  const max = mo === 2 && !((y % 4 === 0 && y % 100 !== 0) || y % 400 === 0) ? 28 : DIAS[mo - 1];
  return d >= 1 && d <= max;
}

export function normFecha(raw) {
  // Trailing periods and stray punctuation show up constantly: "23/04/2026.",
  // "03-SEP-2026.", "2. Octubre - 2026.". Clean before matching, not after.
  const s = String(raw ?? '').replace(/[.,]+$/, '').replace(/\s+/g, ' ').trim();
  if (!s) return { value: null, note: 'vacio' };

  // "15 de Septiembre 2026" -> "15 Septiembre 2026". Strip the connector as a
  // standalone token BEFORE matching: folding it into the separator class leaves
  // no separator between "de" and the month name, so the match fails anyway.
  const limpio = s.replace(/\bde\b/gi, ' ').replace(/\s+/g, ' ').trim();

  // Month as a word, three shapes seen in the batch:
  //   "22-Septiembre-2026"   "24 Septiembre 2026"   "29 Sep de 2026"
  // A named month removes the dd/mm ambiguity entirely, because there is no
  // month number left to swap with the day. Missing this is not a cosmetic
  // error: an unparsed date is indistinguishable from a blank form.
  const conMes = limpio.match(
    /^(\d{1,2})\s*[-/. ]+\s*([a-zA-ZñÑ]+)\s*[-/. ]+\s*(\d{4})$/i,
  );
  if (conMes) {
    const mo = MESES[conMes[2].toLowerCase()];
    const d = Number(conMes[1]);
    const y = Number(conMes[3]);
    if (mo && valida(y, mo, d)) {
      return {
        value: `${String(d).padStart(2, '0')}/${String(mo).padStart(2, '0')}/${conMes[3]}`,
        note: 'mes en texto, normalizado',
      };
    }
  }

  const num = s.match(/^(\d{1,2})\s*[-/.]\s*(\d{1,2})\s*[-/.]\s*(\d{2,4})$/);
  // A date we cannot parse is NOT passed through raw. "2026-06-02" is ISO with
  // the day inverted and "2026/30/02" does not exist -- both would land in a
  // dd/mm/aaaa column looking like ordinary data, and nothing downstream could
  // tell they were never parsed. An unreadable or impossible date blocks.
  if (!num) return { value: null, note: `NO CONVERTIBLE a dd/mm/aaaa: "${s}"` };

  let [, d, mo, y] = num;
  y = y.length === 2 ? `20${y}` : y;
  const D = Number(d);
  const M = Number(mo);
  const Y = Number(y);
  if (!valida(Y, M, D)) return { value: null, note: `fecha inexistente: "${s}"` };
  return {
    value: `${String(D).padStart(2, '0')}/${String(M).padStart(2, '0')}/${y}`,
    note: d !== num[1] || mo !== num[2] || y !== num[3] ? 'formato normalizado' : '',
  };
}