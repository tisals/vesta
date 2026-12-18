#!/usr/bin/env node
// reconciliar-csv.mjs -- where did the attendees go, seen from the CSV itself.
//
// The sheet totals less than the photos. Every attendee has to be in exactly
// one bucket, and the arithmetic has to close.

import { readFile } from 'node:fs/promises';
import { dirname, resolve, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));

const csv = await readFile(resolve(HERE, 'out-71/accionable.csv'), 'utf8');
const lines = csv.trim().split(/\r?\n/);
const H = lines[0].split(';');
const rows = lines.slice(1).map((l) => {
  const c = [];
  let cur = '';
  let q = false;
  for (const ch of l) {
    if (q) { if (ch === '"') q = false; else cur += ch; }
    else if (ch === '"') q = true;
    else if (ch === ';') { c.push(cur); cur = ''; }
    else cur += ch;
  }
  c.push(cur);
  return Object.fromEntries(H.map((h, i) => [h, c[i] ?? '']));
});
const ix = (n) => H.indexOf(n);

const sum = (rs, col) => rs.reduce((a, r) => a + (Number(r[col]) || 0), 0);

const conFoto = rows.filter((r) => Number(r.fotos) > 0);
const sinFoto = rows.filter((r) => Number(r.fotos) === 0);

console.log('='.repeat(88));
console.log('RECONCILIACION DESDE EL CSV');
console.log('='.repeat(88));
console.log(`  filas en el CSV ......... ${rows.length}`);
console.log(`  suma de la columna total  ${sum(rows, 'total')}`);
console.log(`  filas con fotos .......... ${conFoto.length}`);
console.log(`  filas sin fotos .......... ${sinFoto.length}`);

console.log('\n  por accion:');
const porAccion = new Map();
for (const r of rows) {
  if (!porAccion.has(r.accion)) porAccion.set(r.accion, []);
  porAccion.get(r.accion).push(r);
}
for (const [a, rs] of porAccion) {
  console.log(`    ${a.padEnd(22)} ${String(rs.length).padStart(3)} filas   ` +
    `${String(sum(rs, 'total')).padStart(4)} asistentes   ` +
    `${String(sum(rs, 'fotos')).padStart(3)} fotos`);
}

console.log('\n  por estado de la programacion:');
const porEstado = new Map();
for (const r of rows) {
  if (!porEstado.has(r.estado)) porEstado.set(r.estado, []);
  porEstado.get(r.estado).push(r);
}
for (const [e, rs] of [...porEstado.entries()].sort()) {
  console.log(`    estado ${String(e).padEnd(3)}          ${String(rs.length).padStart(3)} filas   ` +
    `${String(sum(rs, 'total')).padStart(4)} asistentes`);
}

console.log('\n  confianza de las que tienen foto:');
const conf = new Map();
for (const r of conFoto) {
  const c = r.confianza || '(vacia)';
  if (!conf.has(c)) conf.set(c, { filas: 0, asistentes: 0 });
  const e = conf.get(c);
  e.filas++;
  e.asistentes += Number(r.total) || 0;
}
for (const [c, e] of [...conf.entries()].sort()) {
  console.log(`    ${c.padEnd(10)} ${String(e.filas).padStart(3)} filas   ${String(e.asistentes).padStart(4)} asistentes`);
}

const review = JSON.parse(await readFile(resolve(HERE, 'out-71/review.json'), 'utf8'));
const r = review.resumen;
console.log('\n' + '-'.repeat(88));
console.log('  las 4 sumas del pipeline:');
console.log(`    total bruto de las 71 fotos ...... ${r.total_asistentes_bruto}`);
console.log(`    asignados a una programacion ..... ${r.asignados}`);
console.log(`    ambiguos ........................ ${r.ambiguos}`);
console.log(`    sin fecha confiable .............. ${r.sin_fecha}`);
console.log(`    fecha fuera de rango ............. ${r.fuera_de_rango}`);
const suma = r.asignados + r.ambiguos + r.sin_fecha + r.fuera_de_rango;
console.log(`    suma ............................ ${suma}   ${suma === r.total_asistentes_bruto ? 'CUADRA' : 'NO CUADRA'}`);
console.log(`    fotos sin atar (no contadas) .... ${review.sinAtar.length}`);

console.log('\n  las 12 para cargar:');
const cargar = porAccion.get('CARGAR ASISTENCIA') || [];
for (const x of cargar) {
  console.log(`    ${x.idProgramacion.padEnd(10)} ${x.fecha.padEnd(12)} ` +
    `${String(x.total).padStart(3)} asistentes  conf=${String(x.confianza).padEnd(5)} ` +
    `${x.sucursales.slice(0, 52)}`);
}
console.log(`    ${'SUMA'.padEnd(10)} ${''.padEnd(12)} ${String(sum(cargar, 'total')).padStart(3)} asistentes`);