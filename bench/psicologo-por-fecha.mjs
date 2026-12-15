#!/usr/bin/env node
// psicologo-por-fecha.mjs -- who ran each session?
//
// The operator: "todas las virtuales estan a nombre de Eliana Riveros".
// Programaciones.psicologo is a document number. The photos carry the
// instructor's NAME. If every virtual session belongs to the same
// psychologist, then on a date with several programaciones the instructor
// decides which one owns the photos -- and the photos are the only place the
// name appears.

import { readdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { readCsv, iso, norm } from './maestra-io.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const G = resolve(HERE, 'golden');
const files = await readdir(G);
const csv = (re) => join(G, files.find((f) => re.test(f)) || '');

const progs = await readCsv(csv(/Programaciones/i));
const lugares = await readCsv(csv(/Lugares/i));
const lugarPorId = new Map(lugares.map((l) => [l.id, l]));
const esVirtual = (p) => norm(lugarPorId.get(p.id_lugar)?.Area_oficina || '').includes('virtual');

const fechasAmbiguas = process.argv.slice(2).filter((a) => !a.startsWith('--'));
const objetivo = fechasAmbiguas.length
  ? progs.filter((p) => fechasAmbiguas.includes(iso(p.fecha)))
  : progs.filter((p) => (p.id_evaluacion || '').toLowerCase() === '8f90ad9f');

const porFecha = new Map();
for (const p of objetivo) {
  const f = iso(p.fecha);
  if (!f) continue;
  if (!porFecha.has(f)) porFecha.set(f, []);
  porFecha.get(f).push(p);
}

console.log('FECHAS CON MAS DE UNA PROGRAMACION EN 8f90ad9f\n');
for (const [f, ps] of [...porFecha.entries()].sort()) {
  if (ps.length < 2) continue;
  const psicos = new Set(ps.map((p) => p.psicologo));
  console.log(`${f}   ${ps.length} programaciones   psicologos distintos: ${psicos.size}`);
  for (const p of ps) {
    console.log(`    ${p.id}  ${String(p.Estado).padEnd(2)}  psicologo=${p.psicologo}  ` +
      `${esVirtual(p) ? 'VIRTUAL' : 'fisico '}  ${lugarPorId.get(p.id_lugar)?.Area_oficina || p.id_lugar}`);
  }
  console.log('');
}

console.log('--- psicologo por modalidad (toda la evaluacion) ---');
const porPsi = new Map();
for (const p of objetivo) {
  const k = `${p.psicologo}|${esVirtual(p) ? 'virtual' : 'fisico'}`;
  porPsi.set(k, (porPsi.get(k) || 0) + 1);
}
for (const [k, v] of [...porPsi.entries()].sort()) {
  const [psi, mod] = k.split('|');
  console.log(`  ${psi.padEnd(12)} ${mod.padEnd(8)} ${v} programaciones`);
}