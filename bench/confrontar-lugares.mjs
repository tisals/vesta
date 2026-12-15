#!/usr/bin/env node
// confrontar-lugares.mjs -- the master's place names against the place names
// the photos actually contain, side by side.
//
// The fuzzy matcher found almost no overlap. Either the two vocabularies are
// genuinely different, or the matcher is too weak to see an obvious pairing.
// Printing them together is the only way to tell which.

import { readFile, readdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { readCsv, norm } from './maestra-io.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const G = resolve(HERE, 'golden');
const EVAL = '8f90ad9f';

const files = await readdir(G);
const csv = (re) => join(G, files.find((f) => re.test(f)) || '');
const lugares = await readCsv(csv(/Lugares/i));
const misLugares = lugares.filter((l) => (l.evaluacion_id || '').toLowerCase() === EVAL);

const payload = JSON.parse(await readFile(resolve(HERE, process.argv[2] || 'out-3x/consenso.json'), 'utf8'));
const arr = Array.isArray(payload.filas) ? payload.filas : Object.values(payload);
const lecturas = arr.map((r) => (Array.isArray(r) ? r[4] : r.sesion?.lugar)).filter(Boolean);

const cuenta = new Map();
for (const l of lecturas) {
  const k = String(l).trim();
  cuenta.set(k, (cuenta.get(k) || 0) + 1);
}

console.log('=== LO QUE DICEN LAS FOTOS (' + cuenta.size + ' lugares distintos) ===');
const ord = [...cuenta.entries()].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0]));
for (const [l, n] of ord) console.log(`  ${String(n).padStart(2)}x  ${l}`);

console.log(`\n=== LO QUE DICE EL MAESTRO (${misLugares.length} lugares de ${EVAL}) ===`);
for (const l of misLugares) {
  console.log(`  ${l.id}  ${l.Area_oficina}   [ciudad ${l.Ciudad}]  ${(l.address || '').slice(0, 46)}`);
}

// Which master place names appear as words inside the photo readings?
console.log('\n=== COINCIDENCIA POR PALABRA (maestro dentro de la foto) ===');
for (const l of misLugares) {
  const palabras = norm(l.Area_oficina)
    .replace(/\bav ?villas\b/g, '').replace(/\boficina\b/g, '').replace(/\bvirtual\b/g, '')
    .split(' ').filter((w) => w.length > 3 && !['cc', 'ceo', 'principal'].includes(w));
  if (!palabras.length) continue;
  const hallados = [];
  for (const [lectura] of ord) {
    const t = norm(lectura);
    if (palabras.some((w) => t.includes(w))) hallados.push(lectura);
  }
  if (hallados.length) {
    console.log(`  ${l.Area_oficina.padEnd(28)} <- ${hallados.map((h) => `"${h}"`).join(', ')}`);
  }
}