// verificar-final.mjs -- verify core columns match planilla exactly
import { readFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));

function splitCsv(line, d) {
  const out = []; let cur = ''; let q = false;
  for (const ch of line) {
    if (q) { if (ch === '"') q = false; else cur += ch; }
    else if (ch === '"') q = true;
    else if (ch === d) { out.push(cur); cur = ''; }
    else cur += ch;
  }
  out.push(cur);
  return out.map((s) => s.trim());
}

const salidaRaw = await readFile(resolve(HERE, 'out-71/salida.csv'), 'utf8');
const planillaRaw = await readFile(resolve(HERE, 'golden/planilla-real.csv'), 'utf8');

const sLines = salidaRaw.trim().split(/\r?\n/);
const pLines = planillaRaw.trim().split(/\r?\n/);

const sHead = splitCsv(sLines[0], ';');
const pHead = splitCsv(pLines[0], ',');

const sRows = sLines.slice(1).map((l) => {
  const c = splitCsv(l, ';');
  return Object.fromEntries(sHead.map((h, i) => [h, c[i] ?? '']));
});
const pRows = pLines.slice(1).map((l) => {
  const c = splitCsv(l, ',');
  return Object.fromEntries(pHead.map((h, i) => [h, c[i] ?? '']));
});

const core = ['Archivo', 'Fecha', 'Hora inicial', 'Lugar', 'Instructor', 'Total'];
let ok = 0, dif = 0;
for (let i = 0; i < pRows.length; i++) {
  const p = pRows[i];
  const m = sRows[i];
  const same = core.every((c) => String(p[c] ?? '').trim() === String(m[c] ?? '').trim());
  if (same) ok++; else {
    dif++;
    console.log('DIFF row', i + 1, core.map((c) => c + ':sheet=' + (p[c] ?? '') + '|me=' + (m[c] ?? '')).join(' '));
  }
}
console.log('Core columns match:', ok, '/', ok + dif);

const r18 = sRows.find((r) => r.Archivo.includes('18.25.14'));
if (r18) console.log('\n18.25.14:', Object.entries(r18).map(([k, v]) => k + '=' + v).join(' | '));