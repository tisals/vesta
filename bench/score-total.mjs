#!/usr/bin/env node
// score-total.mjs — how good is the Total column?
//
// Total comes from stage 1, which is the cheapest call in the pipeline and the
// only one that survives --no-think. If the number the report is built around is
// unreliable, nothing else matters. So it gets measured against human truth on
// its own rather than as one more field inside a Maestreo average.

import { readFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
function arg(flag, fallback) {
  const i = process.argv.indexOf(flag);
  return i !== -1 && process.argv[i + 1] ? process.argv[i + 1] : fallback;
}

const payload = JSON.parse(await readFile(resolve(arg('--payload', 'out-71/maestro.json')), 'utf8'));
const csv = (await readFile(resolve(arg('--csv', 'golden/Registro.csv')), 'utf8'))
  .trim().split(/\r?\n/);

const H = csv[0].split(';');
const rows = csv.slice(1).map((l) => {
  const c = l.split(';');
  return Object.fromEntries(H.map((h, i) => [h, (c[i] || '').trim()]));
});

// One session per (Fecha, Hora, Lugar, Instructor), but the join to the produced
// rows has to be on the PHOTO, not on those values: the transcriber wrote
// "CC plaza Doradal" where the model wrote "CC Plaza Doral", and "Eliana Riveros"
// where the model wrote "Eliana Rivera". Joining on a field the model is known to
// get wrong counts its error twice.
//
// The photo name is the only key both sides agree on. For img-01 the CSV invents
// sequential names (.17 .18 ... .23) for one single photo, so the earliest name
// in the group is the real one.
const normName = (s) => String(s || '')
  .replace(/\s*\(\d+\)\s*$/, '')
  .replace(/\.jpe?g$/i, '')
  .trim();

const ses = new Map();
for (const r of rows) {
  const k = [r.Fecha, r['Hora inicial'], r.Lugar, r.Instructor].join('|');
  if (!ses.has(k)) ses.set(k, { archivo: normName(r[H[0]]), total: Number(r.Total), filas: 0 });
  const s = ses.get(k);
  s.filas++;
  if (normName(r[H[0]]) < s.archivo) s.archivo = normName(r[H[0]]);
}

const realByPhoto = new Map([...ses.values()].map((s) => [s.archivo, s]));

console.log('='.repeat(84));
console.log('TOTAL contra verdad humana (Registro.csv)');
console.log('='.repeat(84));

let ok = 0;
let n = 0;
for (const f of payload.filas) {
  const t = realByPhoto.get(normName(f[0]));
  if (!t) continue;
  n++;
  const hit = Number(f[5]) === t.total;
  if (hit) ok++;
  console.log(`  ${hit ? 'OK  ' : 'DIFF'}  app=${String(f[5]).padEnd(4)} real=${String(t.total).padEnd(4)}` +
    `  ${String(f[0]).slice(0, 46)}`);
}
if (!n) {
  console.log('  sin coincidencias. app:');
  for (const f of payload.filas.slice(0, 5)) console.log(`    ${normName(f[0])}`);
  console.log('  csv:');
  for (const k of realByPhoto.keys()) console.log(`    ${k}`);
}
console.log(`\n  exactos: ${ok}/${n}`);

console.log('\n' + '='.repeat(84));
console.log('DISTRIBUCION en las 71 fotos');
console.log('='.repeat(84));
const dist = new Map();
for (const f of payload.filas) {
  const v = Number(f[5]);
  dist.set(v, (dist.get(v) || 0) + 1);
}
for (const [k, v] of [...dist.entries()].sort((a, b) => a[0] - b[0])) {
  console.log(`  Total=${String(k).padEnd(3)} -> ${String(v).padStart(3)} fotos`);
}
console.log(`  suma = ${payload.filas.reduce((a, r) => a + (Number(r[5]) || 0), 0)} asistentes`);

// A zero on a photographed form is far more likely a failed read than a real
// session with nobody in it, so it gets called out instead of averaged in.
const ceros = payload.filas.filter((f) => Number(f[5]) === 0);
if (ceros.length) {
  console.log(`\n  ATENCION: ${ceros.length} foto(s) con Total=0`);
  for (const c of ceros) console.log(`    ${c[0]}`);
}