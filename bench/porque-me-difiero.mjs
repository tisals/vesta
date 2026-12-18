// porque-me-difiero.mjs -- for every field that differs, show THREE values:
// the real sheet, my RAW reading, and what I finally wrote.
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
  .replace(/\s+/g, ' ').trim().toLowerCase();

const real = await readCsv(resolve(HERE, 'golden/planilla-real.csv'));
const salida = await readCsv(resolve(HERE, 'out-71/salida.csv'), ';');
const porNombre = new Map(salida.map((s) => [s.Archivo, s]));

console.log('INSTRUCTOR: donde yo quedo vacio, que tiene la planilla');
console.log('-'.repeat(100));
let vacios = 0;
for (const row of real) {
  const m = porNombre.get(row.Archivo);
  if (!m) continue;
  if (!m.Instructor && row.Instructor) {
    vacios++;
    console.log(`  ${row.Archivo.slice(0, 32).padEnd(34)} planilla="${row.Instructor}"  cruda="${m['Instructor (lectura cruda)']}"  final="${m.Instructor}"`);
  }
}
console.log(`  TOTAL con instructor vacio en mi salida: ${vacios}`);

console.log('\nINSTRUCTOR: donde la planilla esta vacia y yo no');
for (const row of real) {
  const m = porNombre.get(row.Archivo);
  if (!m) continue;
  if (!row.Instructor && m.Instructor) {
    console.log(`  ${row.Archivo.slice(0, 32).padEnd(34)} planilla=""  cruda="${m['Instructor (lectura cruda)']}"  final="${m.Instructor}"`);
  }
}

console.log('\nFECHA: diferencias');
console.log('-'.repeat(100));
let dif = 0;
for (const row of real) {
  const m = porNombre.get(row.Archivo);
  if (!m) continue;
  if (norm(row.Fecha) !== norm(m.Fecha)) {
    dif++;
    if (dif <= 22) {
      console.log(`  ${row.Archivo.slice(0, 30).padEnd(32)} planilla="${row.Fecha}"  cruda="${m['Fecha (lectura de la foto)']}"  final="${m.Fecha}"  prog=${m.idProgramacion || '-'}`);
    }
  }
}
console.log(`  TOTAL diferencias de fecha: ${dif}`);

console.log('\nRESUMEN DE LA PLANILLA REAL');
const cnt = (f) => real.filter((r) => !r[f]).length;
console.log(`  filas: ${real.length}`);
console.log(`  sin Fecha: ${cnt('Fecha')}   sin Hora: ${cnt('Hora inicial')}   sin Lugar: ${cnt('Lugar')}   sin Instructor: ${cnt('Instructor')}`);