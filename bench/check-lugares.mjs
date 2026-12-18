// check-lugares.mjs -- why did lugarProgramacion come out empty?
import { readFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const G = resolve(HERE, 'golden');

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
const raw = await readFile(resolve(G, 'MiAsitenciaBRP - Lugares.csv'), 'utf8');
const lines = raw.trim().split(/\r?\n/);
const H = splitCsv(lines[0], ',');
console.log('header:', H.join(' | '));
console.log('lineas:', lines.length - 1);

const filas = lines.slice(1).map((l, i) => {
  const c = splitCsv(l, ',');
  return { n: i + 2, obj: Object.fromEntries(H.map((h, k) => [h, c[k] ?? ''])), nCols: c.length };
});

const desalineadas = filas.filter((f) => f.nCols !== H.length);
console.log(`\nfilas con cantidad de columnas distinta a ${H.length}: ${desalineadas.length}`);
for (const d of desalineadas.slice(0, 6)) {
  console.log(`  linea ${d.n}: ${d.nCols} columnas  id=${d.obj.id}  Area="${d.obj.Area_oficina}"`);
}

const porId = new Map();
for (const f of filas) {
  if (!porId.has(f.obj.id)) porId.set(f.obj.id, []);
  porId.get(f.obj.id).push(f);
}
const repetidos = [...porId.entries()].filter(([, v]) => v.length > 1);
console.log(`\nids repetidos en Lugares: ${repetidos.length}`);
for (const [id, v] of repetidos.slice(0, 8)) {
  console.log(`  ${id} x${v.length}:`);
  for (const f of v) console.log(`      linea ${f.n}  Area="${f.obj.Area_oficina}"  ciudad=${f.obj.Ciudad}  eval=${f.obj.evaluacion_id}`);
}

const t = porId.get('92d24c36');
console.log(`\n92d24c36 -> ${t ? t.map((f) => `linea ${f.n} Area="${f.obj.Area_oficina}"`).join(' | ') : 'NO ESTA'}`);
const idsSinArea = filas.filter((f) => !f.obj.Area_oficina);
console.log(`filas sin Area_oficina: ${idsSinArea.length}`);
for (const f of idsSinArea.slice(0, 8)) console.log(`  linea ${f.n} id=${f.obj.id} nCols=${f.nCols}`);
