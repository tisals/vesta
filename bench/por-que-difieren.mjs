// por-que-difieren.mjs -- look at the actual differences, field by field.
// A string comparison says "Eliana Riveros" != "Eliana Riveros Alfonso", which
// is the same person wearing a longer name.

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
async function readCsv(file, d = ',') {
  const raw = await readFile(file, 'utf8');
  const lines = raw.trim().split(/\r?\n/).filter((l) => l.trim());
  const H = splitCsv(lines[0], d);
  return lines.slice(1).map((l) => {
    const c = splitCsv(l, d);
    return Object.fromEntries(H.map((h, i) => [h, c[i] ?? '']));
  });
}
const norm = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '')
  .replace(/[^a-z0-9]+/gi, ' ').trim().toLowerCase();

const real = await readCsv(resolve(HERE, 'golden/planilla-real.csv'));
const salida = await readCsv(resolve(HERE, 'out-71/salida.csv'), ';');
const porNombre = new Map(salida.map((s) => [s.Archivo, s]));

console.log('FECHA: diferencias');
console.log('-'.repeat(92));
let n = 0;
for (const row of real) {
  const m = porNombre.get(row.Archivo);
  if (!m) continue;
  if (norm(row.Fecha) !== norm(m.Fecha)) {
    n++;
    if (n <= 18) console.log(`  ${row.Archivo.slice(0, 34).padEnd(36)} real="${row.Fecha}"  mio="${m.Fecha}"  (leida="${m['Fecha (lectura de la foto)']}")  prog=${m.idProgramacion || '-'}`);
  }
}
console.log(`  total diferencias de fecha: ${n}`);

console.log('\nINSTRUCTOR: diferencias');
console.log('-'.repeat(92));
let m2 = 0;
let mismoPersona = 0;
for (const row of real) {
  const m = porNombre.get(row.Archivo);
  if (!m) continue;
  if (norm(row.Instructor) !== norm(m.Instructor)) {
    m2++;
    // same person? the surname matches and the first name is a prefix
    const ra = norm(row.Instructor).split(' ');
    const ma = norm(m.Instructor).split(' ');
    const coincide = ra.length && ma.length && ra[0] === ma[0]
      && (ra[1] === ma[1] || (ma[1] || '').startsWith(ra[1] || '~'));
    if (coincide) mismoPersona++;
    if (m2 <= 12) console.log(`  ${row.Archivo.slice(0, 30).padEnd(32)} real="${row.Instructor}"  mio="${m.Instructor}"  ${coincide ? '(misma persona)' : ''}`);
  }
}
console.log(`  total diferencias: ${m2}   de las cuales es la MISMA persona con otro nombre: ${mismoPersona}`);
console.log(`  diferencias REALES (distinta persona): ${m2 - mismoPersona}`);
