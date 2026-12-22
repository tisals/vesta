#!/usr/bin/env node
// психологos.mjs -- can the instructor's name be resolved to a document number?
//
// Programaciones.psicologo is a document number (e.g. 3115837742). The photos
// carry the instructor's NAME. If a name resolves to a document number through
// the Empleados table, that becomes a join key that does not depend on the
// model reading the name correctly -- and the name is exactly the field we
// measured at 22 spellings for one person.

import { readFile, readdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { readCsv, iso, norm } from './maestra-io.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const G = resolve(HERE, 'golden');
const files = await readdir(G);
const csv = (re) => join(G, files.find((f) => re.test(f)) || '');

const emps = await readCsv(csv(/Empleados/i));
const progs = await readCsv(csv(/Programaciones/i));

const psic = [...new Set(progs.map((p) => p.psicologo).filter(Boolean))];
console.log(`psicologos distintos en Programaciones: ${psic.length}\n`);

for (const d of psic) {
  const hits = emps.filter((e) => e.Cedula === d);
  const nombres = hits.length
    ? hits.slice(0, 3).map((h) => `${h.Nombre_completo} [eval ${(h.evaluacion_id || '').slice(0, 8)}]`).join('  |  ')
    : 'NO ESTA en la tabla Empleados';
  console.log(`  ${d.padEnd(12)} -> ${nombres}`);
}

console.log('\nempleados cuyo nombre contiene "eliana":');
emps.filter((e) => /eliana/i.test(e.Nombre_completo || '')).slice(0, 8)
  .forEach((e) => console.log(`  ${String(e.Cedula).padEnd(12)} ${e.Nombre_completo}  eval=${e.evaluacion_id}`));

// How many distinct people does the model read as "Eliana Riveros"-ish?
const payload = JSON.parse(await readFile(resolve(HERE, 'out-71/maestro.json'), 'utf8'));
const instr = payload.filas.map((r) => r[5]).filter(Boolean);
const comoRiveros = instr.filter((i) => norm(i).replace(/[^a-z]/g, '').startsWith('elianariver'));
console.log(`\nlecturas del instructor que empiezan por "elianariver": ${comoRiveros.length} de ${instr.length}`);
console.log(`  distintos: ${new Set(comoRiveros.map(norm)).size}`);