#!/usr/bin/env node
// explorar-maestra.mjs -- what the three master tables actually contain,
// BEFORE asking the operator anything about them.

import { readFile, readdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const G = resolve(HERE, 'golden');

function parse(name) {
  const txt = readFileSync ? null : null;   // placeholder, ver abajo
  return null;
}

async function readCsv(file) {
  const raw = await readFile(file, 'utf8');
  const first = raw.split(/\r?\n/)[0];
  const delim = (first.match(/;/g) || []).length > (first.match(/,/g) || []).length ? ';' : ',';
  const lines = raw.split(/\r?\n/).filter((l) => l.trim());
  const H = splitCsv(lines[0], delim);
  return lines.slice(1).map((l) => {
    const c = splitCsv(l, delim);
    return Object.fromEntries(H.map((h, i) => [h, c[i] ?? '']));
  });
}

function splitCsv(line, d) {
  const out = [];
  let cur = '';
  let q = false;
  for (const ch of line) {
    if (q) {
      if (ch === '"') q = false; else cur += ch;
    } else if (ch === '"') q = true;
    else if (ch === d) { out.push(cur); cur = ''; }
    else cur += ch;
  }
  out.push(cur);
  return out.map((s) => s.trim());
}

const files = await readdir(G);
const find = (re) => files.find((f) => re.test(f));

const progFile = join(G, find(/Programaciones/i));
const emplFile = join(G, find(/Empleados/i));
const asistFile = join(G, find(/Asistencias/i));

const progs = await readCsv(progFile);
const emps = await readCsv(emplFile);
const asis = await readCsv(asistFile);

const dist = (rows, key) => {
  const m = new Map();
  for (const r of rows) { const v = r[key] || '(vacio)'; m.set(v, (m.get(v) || 0) + 1); }
  return [...m.entries()].sort((a, b) => b[1] - a[1]);
};

console.log('='.repeat(80));
console.log('PROGRAMACIONES:', progs.length, 'registros');
console.log('='.repeat(80));
console.log('\nid_evaluacion:');
for (const [k, v] of dist(progs, 'id_evaluacion')) console.log(`  ${String(v).padStart(4)}x  ${k}`);
console.log('\nEstado:');
for (const [k, v] of dist(progs, 'Estado')) console.log(`  ${String(v).padStart(4)}x  ${k}`);

const fechas = progs.map((p) => p.fecha).filter(Boolean).sort();
console.log(`\nrango de fechas: ${fechas[0]}  ->  ${fechas[fechas.length - 1]}`);

console.log(`\nlugares distintos: ${new Set(progs.map((p) => p.id_lugar)).size}`);

console.log('\n' + '='.repeat(80));
console.log('EMPLEADOS:', emps.length, 'registros');
console.log('='.repeat(80));
console.log('\nevaluacion_id:');
for (const [k, v] of dist(emps, 'evaluacion_id').slice(0, 8)) console.log(`  ${String(v).padStart(5)}x  ${k}`);
console.log(`\ncedulas unicas: ${new Set(emps.map((e) => e.Cedula)).size}`);

console.log('\n' + '='.repeat(80));
console.log('ASISTENCIAS:', asis.length, 'registros');
console.log('='.repeat(80));
console.log('\nId_programacion distintos:', new Set(asis.map((a) => a.Id_programacion)).size);
console.log('columnas con 8f90ad9f en el nombre:',
  Object.keys(asis[0] || {}).filter((k) => k.includes('8f90ad9f')).join(', ') || '(ninguna)');

const evalMasista = '8f90ad9f';
console.log(`\n=== filtrando por ${evalMasista} ===`);
const progsF = progs.filter((p) => (p.id_evaluacion || '').toLowerCase().includes(evalMasista));
const empsF = emps.filter((e) => (e.evaluacion_id || '').toLowerCase().includes(evalMasista));
console.log(`  programaciones: ${progsF.length}`);
console.log(`  empleados:      ${empsF.length}`);
if (progsF.length) {
  console.log('  estados:', [...new Set(progsF.map((p) => p.Estado))].sort().join(', '));
  const ff = progsF.map((p) => p.fecha).sort();
  console.log(`  rango: ${ff[0]} -> ${ff[ff.length - 1]}`);
  const pend = progsF.filter((p) => p.Estado === '6' || p.Estado === '7');
  console.log(`  en estado 6 o 7: ${pend.length}`);
}