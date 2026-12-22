#!/usr/bin/env node
// estabilidad.mjs -- how much of the extraction survives three runs of the
// same photo?
//
// The MiniMax API pins temperature to 1 and top_p to 0.95 with no override, so
// three runs of one photo are three independent samples. What agrees across all
// three is usable. What does not is not.
//
// This is the number that decides what the app is allowed to write by itself.

import { readdir, readFile } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const DIR = resolve(HERE, process.argv[2] || 'out-3x');

const by = new Map();
for (const f of await readdir(DIR)) {
  const m = f.match(/^(img-\d+)\..*?\.r(\d)\.merged\.json$/);
  if (!m) continue;
  const j = JSON.parse(await readFile(join(DIR, f), 'utf8'));
  if (!by.has(m[1])) by.set(m[1], []);
  by.get(m[1]).push({
    r: m[2],
    total: j._conteo?.filas_llenas ?? null,
    fecha: j.sesion?.fecha?.value ?? null,
    hora: j.sesion?.hora_inicial?.value ?? null,
    lugar: j.sesion?.lugar?.value ?? null,
    instructor: j.sesion?.instructor?.value ?? null,
  });
}

const uniq = (a) => new Set(a.map((x) => (x === null ? '(null)' : String(x).trim().toLowerCase()))).size;

const CAMPOS = ['total', 'fecha', 'hora', 'lugar', 'instructor'];
const cuenta = {};
const ejemplos = {};
for (const c of CAMPOS) {
  cuenta[c] = { igual: 0, difiere: 0, ejemplos: [] };
}

for (const [id, rs] of by) {
  rs.sort((a, b) => a.r - b.r);
  for (const c of CAMPOS) {
    const vals = rs.map((x) => x[c]);
    if (uniq(vals) === 1) {
      cuenta[c].igual++;
    } else {
      cuenta[c].difiere++;
      if (cuenta[c].ejemplos.length < 12) {
        cuenta[c].ejemplos.push(`${id}  ${vals.map((v) => (v === null ? 'null' : v)).join('  /  ')}`);
      }
    }
  }
}

const total = by.size;
console.log('='.repeat(92));
console.log(`ESTABILIDAD EN 3 REPETICIONES  ·  ${total} fotos`);
console.log('='.repeat(92));
for (const c of CAMPOS) {
  const k = cuenta[c];
  const pct = Math.round((k.igual / total) * 100);
  console.log(`  ${c.padEnd(12)} coincide en las 3: ${String(k.igual).padStart(3)}/${total}  (${pct}%)` +
    `   difiere: ${String(k.difiere).padStart(3)}`);
}

console.log('\nMUESTRAS DE INESTABILIDAD');
for (const c of CAMPOS) {
  if (!cuenta[c].ejemplos.length) continue;
  console.log(`\n  ${c}:`);
  for (const e of cuenta[c].ejemplos) console.log(`    ${e}`);
}

// What would survive if we only trust what all three runs agree on?
const establesTotal = [...by.entries()].filter(([, rs]) => {
  const ts = rs.map((x) => x.total);
  return uniq(ts) === 1 && ts[0] !== null;
});
console.log(`\n${'-'.repeat(92)}`);
console.log(`  fotos con Total estable en las 3: ${establesTotal.length}/${total}`);
console.log(`  asistentes que se sostienen con ese filtro: ` +
  `${establesTotal.reduce((a, [, rs]) => a + (rs[0].total || 0), 0)}`);
const totalBruto = [...by.values()].reduce((a, rs) => a + Math.max(...rs.map((x) => x.total || 0)), 0);
console.log(`  asistentes si se toma el MAXIMO de cada foto: ${totalBruto}`);
const totalMin = [...by.values()].reduce((a, rs) => a + Math.min(...rs.map((x) => x.total || 0)), 0);
console.log(`  asistentes si se toma el MINIMO de cada foto: ${totalMin}`);