// check-abril.mjs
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

const raw = await readFile(resolve(HERE, 'out-71/salida.csv'), 'utf8');
const lines = raw.trim().split(/\r?\n/);
const H = splitCsv(lines[0], ';');
const rows = lines.slice(1).map((l) => {
  const c = splitCsv(l, ';');
  return Object.fromEntries(H.map((h, i) => [h, c[i] ?? '']));
});

const abriles = rows.filter((r) => r.Fecha && r.Fecha.includes('/04/'));
console.log('Fechas con mes 04 (abril):', abriles.length);
if (abriles.length) abriles.forEach((r) => console.log('  ' + r.Archivo.slice(0, 40) + ' -> ' + r.Fecha));
else console.log('  NINGUNA - todo sept/oct 2026');