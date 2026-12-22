#!/usr/bin/env node
// resolver-lugares.mjs -- the raw place ids that do not resolve.
//
// 5c61e4ac, b61593b7, eeacaacc... appear as id_lugar on programaciones but are
// not in the Lugares table for this evaluation. Are they in the table AT ALL?
// If they are, they resolve. If they are not, the reference is broken and the
// session cannot be classified as physical or virtual.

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
const idsUsados = [...new Set(progs.map((p) => p.id_lugar).filter(Boolean))];
const huerfanos = idsUsados.filter((id) => !lugarPorId.has(id));

console.log(`id_lugar referenciados: ${idsUsados.length}`);
console.log(`   resuelven en Lugares: ${idsUsados.length - huerfanos.length}`);
console.log(`   SIN resolver:          ${huerfanos.length}`);
console.log(`\n${huerfanos.join('\n')}\n`);

console.log('--- las programaciones que usan esos lugares sin resolver ---');
for (const id of huerfanos) {
  const ps = progs.filter((p) => p.id_lugar === id);
  const evs = [...new Set(ps.map((p) => p.id_evaluacion))];
  console.log(`\n  ${id}   (${ps.length} programaciones, evaluaciones: ${evs.join(', ')})`);
  for (const p of ps.slice(0, 6)) {
    console.log(`      ${p.id}  ${p.fecha}  ${String(p.Hora_Inicio).padEnd(9)} psicologo=${p.psicologo} estado=${p.Estado} eval=${p.id_evaluacion}`);
  }
}

console.log('\n--- Lugares: cuales son de la evaluacion 8f90ad9f ---');
for (const l of lugares.filter((x) => (x.evaluacion_id || '').toLowerCase() === '8f90ad9f')) {
  console.log(`  ${l.id}  ${l.Area_oficina}  ciudad=${l.Cidad}  ${norm(l.Area_oficina).includes('virtual') ? 'VIRTUAL' : 'fisico'}`);
}