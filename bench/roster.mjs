#!/usr/bin/env node
// roster.mjs -- the closed sets.
//
// The two fields that failed hardest -- instructor and place -- are not free
// text. They come from a catalogue:
//
//   instructor -> Proveedores (name), keyed by Telefono, which is exactly what
//                 Programaciones.psicologo stores. That is why the 18
//                 "psychologist ids" never matched anything in Empleados: they
//                 are phone numbers.
//   place      -> Lugares (Area_oficina) for the evaluation.
//
// With a closed set the model does not have to spell anything: it picks. The
// readings that were "Eliana Riveas / Eliana Rivera / Eliana Riveras" all
// collapse onto "Eliana Riveros Alfonso".

import { readFile, readdir, writeFile } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { readCsv, iso, norm } from './maestra-io.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const G = resolve(HERE, 'golden');
const EVAL = '8f90ad9f';

const files = await readdir(G);
const csv = (re) => join(G, files.find((f) => re.test(f)) || '');

/** The Proveedores export starts with junk lines before the real header. */
async function readProveedores(file) {
  const raw = await readFile(file, 'utf8');
  const lines = raw.split(/\r?\n/);
  const hIdx = lines.findIndex((l) => /^\s*\+?\s*Email\s*,/i.test(l));
  if (hIdx === -1) throw new Error('no se encontro el header de Proveedores');
  const clean = lines.slice(hIdx).filter((l) => l.trim());
  const delim = ',';
  const H = clean[0].replace(/^\s*\+?\s*/, '').split(delim).map((s) => s.trim());
  const out = [];
  for (const l of clean.slice(1)) {
    const c = [];
    let cur = '';
    let q = false;
    for (const ch of l) {
      if (q) { if (ch === '"') q = false; else cur += ch; }
      else if (ch === '"') q = true;
      else if (ch === delim) { c.push(cur); cur = ''; }
      else cur += ch;
    }
    c.push(cur);
    out.push(Object.fromEntries(H.map((h, i) => [h, (c[i] ?? '').trim()])));
  }
  return out;
}

function lev(a, b) {
  if (a === b) return 0;
  if (!a.length) return b.length;
  if (!b.length) return a.length;
  let prev = Array.from({ length: b.length + 1 }, (_, i) => i);
  for (let i = 1; i <= a.length; i++) {
    const cur = [i];
    for (let j = 1; j <= b.length; j++) {
      cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
    }
    prev = cur;
  }
  return prev[b.length];
}

/** Similarity of two names: token overlap first, then edit distance. */
function similitud(a, b) {
  const pa = norm(a);
  const pb = norm(b);
  if (!pa || !pb) return 0;
  if (pa === pb) return 1;
  const ta = new Set(pa.split(' ').filter((w) => w.length > 2));
  const tb = new Set(pb.split(' ').filter((w) => w.length > 2));
  let comunes = 0;
  for (const w of ta) if (tb.has(w)) comunes++;
  const jaccard = comunes / Math.max(1, new Set([...ta, ...tb]).size);
  const dist = lev(pa, pb) / Math.max(pa.length, pb.length);
  return Math.max(jaccard, 1 - dist);
}

const proveedores = await readProveedores(csv(/Proveedores/i));
const lugares = await readCsv(csv(/Lugares/i));
const progs = await readCsv(csv(/Programaciones/i));

// Proveedores keyed by phone == Programaciones.psicologo
const porTelefono = new Map();
for (const p of proveedores) {
  const tel = (p.Telefono || '').replace(/\D/g, '');
  if (tel) porTelefono.set(tel, p);
}

console.log('='.repeat(92));
console.log('ROSTER DE PROVEEDORES  (psicologo = Telefono)');
console.log('='.repeat(92));
const psicologos = [...new Set(progs.map((p) => p.psicologo).filter(Boolean))];
let resueltos = 0;
for (const d of psicologos) {
  const p = porTelefono.get(String(d).replace(/\D/g, ''));
  if (p) resueltos++;
  console.log(`  ${String(d).padEnd(12)} -> ${p ? p.nombre : 'NO EN PROVEEDORES'}`);
}
console.log(`\n  ${resueltos}/${psicologos.length} psicologos resueltos por telefono`);

const misLugares = lugares.filter((l) => (l.evaluacion_id || '').toLowerCase() === EVAL);
console.log(`\n  lugares de la evaluacion ${EVAL}: ${misLugares.length}`);
for (const l of misLugares) {
  console.log(`    ${l.id}  ${l.Area_oficina}  ciudad=${l.Ciudad}`);
}

// --- how well would a closed set have matched the readings? ---------------
const payload = JSON.parse(await readFile(resolve(HERE, process.argv[2] || 'out-3x/consenso.json'), 'utf8'));
const arr = Array.isArray(payload.filas) ? payload.filas : Object.values(payload);
const lecturasInstr = arr.map((r) => (Array.isArray(r) ? r[5] : r.sesion?.instructor)).filter(Boolean);
const lecturasLugar = arr.map((r) => (Array.isArray(r) ? r[4] : r.sesion?.lugar)).filter(Boolean);

function mejor(candidatos, lectura) {
  let b = null;
  for (const c of candidatos) {
    const s = similitud(lectura, c);
    if (!b || s > b.s) b = { s, c };
  }
  return b;
}

const nombresProveedor = proveedores.map((p) => p.nombre).filter(Boolean);
const nombresLugar = misLugares.map((l) => l.Area_oficina).filter(Boolean);

for (const [etiqueta, lecturas, candidatos] of [
  ['INSTRUCTOR', lecturasInstr, nombresProveedor],
  ['LUGAR', lecturasLugar, nombresLugar],
]) {
  let exacto = 0;
  let cercano = 0;
  const flojos = [];
  for (const l of lecturas) {
    const b = mejor(candidatos, l);
    if (b.s >= 0.98) exacto++;
    else if (b.s >= 0.6) cercano++;
    else flojos.push(`${l}  ->  ${b.c} (${b.s.toFixed(2)})`);
  }
  console.log(`\n${etiqueta}: ${lecturas.length} lecturas contra ${candidatos.length} candidatos`);
  console.log(`  coincidencia exacta      ${exacto}`);
  console.log(`  coincidencia razonable   ${cercano}`);
  console.log(`  sin coincidencia         ${flojos.length}`);
  for (const f of flojos.slice(0, 8)) console.log(`    ${f}`);
}

const roster = {
  generado: new Date().toISOString(),
  evaluacion: EVAL,
  proveedores: proveedores.map((p) => ({
    telefono: p.Telefono, cc: p.CC, nombre: p.nombre, email: p.Email,
  })),
  lugares: misLugares.map((l) => ({
    id: l.id, nombre: l.Area_oficina, ciudad: l.Ciudad, direccion: l.address,
  })),
};
await writeFile(resolve(HERE, 'roster.json'), JSON.stringify(roster, null, 2));
console.log(`\nroster -> ${resolve(HERE, 'roster.json')}`);