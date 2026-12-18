#!/usr/bin/env node
// cruzar-programaciones.mjs
//
// Rules from the operator:
//   1. d08e6ced is the virtual place ("AvVillas-virtual", Teams).
//   2. A programacion's attendance is the SUM of its photos.
//   3. Do NOT filter by estado. Sheets arrive partially from different cities,
//      and even estado 9 (closed) sessions can still receive photos.
//   4. All photos are Sep-Oct 2026. Snap hours to the real session hour
//      (9:01 -> 9:00) but keep the raw reading -- no information is lost.
//
// Node reads the CSVs as UTF-8; PowerShell's Import-Csv mangles the accented
// characters ("Bogot" instead of "Bogota"), which is why the place names looked
// broken earlier.

import { readFile, readdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const G = resolve(HERE, 'golden');
const EVAL = '8f90ad9f';
const TOL_MIN = 15;                 // 9:05 -> 9:00, 9:01 -> 9:00
const RANGO = { desde: '2026-09-01', hasta: '2026-10-31' };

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

async function readCsv(file) {
  const raw = await readFile(file, 'utf8').catch(() => '');
  if (!raw) return [];
  const first = raw.split(/\r?\n/)[0];
  const delim = (first.match(/;/g) || []).length > (first.match(/,/g) || []).length ? ';' : ',';
  const lines = raw.split(/\r?\n/).filter((l) => l.trim());
  const H = splitCsv(lines[0], delim);
  return lines.slice(1).map((l) => {
    const c = splitCsv(l, delim);
    return Object.fromEntries(H.map((h, i) => [h, c[i] ?? '']));
  });
}

const files = await readdir(G);
const csv = (re) => join(G, files.find((f) => re.test(f)) || '');

const progs = await readCsv(csv(/Programaciones/i));
const lugares = await readCsv(csv(/Lugares/i));
const asis = await readCsv(csv(/Asistencias/i));
const payload = JSON.parse(await readFile(resolve(HERE, 'out-71/maestro.json'), 'utf8'));

// --- helpers ----------------------------------------------------------------
const iso = (f) => {
  const m = String(f || '').match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
  return m ? `${m[3]}-${m[2]}-${m[1]}` : null;
};
const hhmm = (h) => {
  const m = String(h || '').match(/^(\d{1,2}):(\d{2})/);
  return m ? { h: Number(m[1]), m: Number(m[2]) } : null;
};
const mins = (t) => t.h * 60 + t.m;
const fmt = (n) => `${String(Math.floor(n / 60)).padStart(2, '0')}:${String(n % 60).padStart(2, '0')}`;
const norm = (s) => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '')
  .replace(/[^a-z0-9]+/gi, ' ').trim().toLowerCase();

// --- master ------------------------------------------------------------------
const suyas = progs.filter((p) => (p.id_evaluacion || '').toLowerCase() === EVAL);
const conAsistencia = new Set(asis.map((a) => a.Id_programacion));
const misLugares = new Map(lugares.filter((l) => (l.evaluacion_id || '').toLowerCase() === EVAL)
  .map((l) => [l.id, l]));

const horasMaestra = [...new Set(suyas.map((p) => hhmm(p.Hora_Inicio)).filter(Boolean)
  .map(mins))].sort((a, b) => a - b);

console.log('='.repeat(96));
console.log(`EVALUACION ${EVAL}  ·  ${suyas.length} programaciones  ·  ${misLugares.size} lugares`);
console.log('='.repeat(96));
console.log(`  horas que existen en la maestra: ${horasMaestra.map(fmt).join(', ')}`);
console.log(`  estados presentes: ${[...new Set(suyas.map((p) => p.Estado))].sort().join(', ')}`);
console.log(`  rango de fechas: ${[...new Set(suyas.map((p) => iso(p.fecha)))].filter(Boolean).sort()[0]} -> ` +
  `${[...new Set(suyas.map((p) => iso(p.fecha)))].filter(Boolean).sort().pop()}`);

// --- our side ----------------------------------------------------------------
const fueraDeRango = [];
const sinHora = [];
const nuestras = new Map();

for (const r of payload.filas) {
  const f = iso(r[2]);
  const t = hhmm(r[3]);
  if (!f || !t) { sinHora.push(r); continue; }
  if (f < RANGO.desde || f > RANGO.hasta) {
    fueraDeRango.push({ archivo: r[1], fecha: r[2], hora: r[3] });
    continue;
  }
  // snap to the nearest real session hour, keep the raw reading
  let mejor = null;
  for (const hm of horasMaestra) {
    const d = Math.abs(hm - mins(t));
    if (d <= TOL_MIN && (mejor === null || d < mejor.d)) mejor = { d, hm };
  }
  const clave = `${f} ${mejor ? fmt(mejor.hm) : fmt(mins(t))}`;
  if (!nuestras.has(clave)) nuestras.set(clave, { snapped: mejor !== null, fotos: [] });
  nuestras.get(clave).fotos.push({
    archivo: r[1], lugar: r[4], total: Number(r[6]) || 0,
    horaLeida: r[3], sinSnap: mejor === null,
  });
}

console.log(`\nNuestras fotos: ${payload.filas.length}`);
console.log(`  descartadas por fecha fuera de sep-oct 2026: ${fueraDeRango.length}`);
console.log(`  sin fecha u hora legible: ${sinHora.length}`);
console.log(`  grupos tras ajustar la hora: ${nuestras.size}`);

// --- the join ----------------------------------------------------------------
const porProg = new Map();
for (const p of suyas) {
  const f = iso(p.fecha);
  const t = hhmm(p.Hora_Inicio);
  if (!f || !t) continue;
  const k = `${f} ${fmt(mins(t))}`;
  porProg.set(k, [...(porProg.get(k) || []), p]);
}

console.log('\n' + '='.repeat(96));
console.log('PROGRAMACIONES DE LA MAESTRA');
console.log('='.repeat(96));
console.log('id        fecha         hora    estado lugar        con foto  total  Rowas');

// When two programaciones share a (fecha, hora), the naive join hands the same
// photos to BOTH and reports the same attendance twice. On 23/09 09:00 that
// produced 45 attendees for a closed CC-salitre session AND 45 for the open
// virtual one -- 90 people out of 6 photos.
//
// The tie-break uses the signal we already trust: several DIFFERENT cities at
// the same time means one virtual session, so the photos belong to the virtual
// programacion and the physical one gets nothing.
const esVirtual = (p) => norm(misLugares.get(p.id_lugar)?.Area_oficina || '').includes('virtual');

let conFoto = 0;
let sinFoto = 0;
let totalMaestra = 0;
let totalNuestro = 0;
const faltantes = [];

for (const [k, progsK] of [...porProg.entries()].sort()) {
  const g = nuestras.get(k);
  const suma = g ? g.fotos.reduce((a, x) => a + x.total, 0) : 0;
  const ciudades = g ? new Set(g.fotos.map((f) => norm(f.lugar))).size : 0;

  let ganador = null;
  if (g) {
    if (progsK.length === 1) ganador = progsK[0];
    else if (ciudades > 1 && progsK.some(esVirtual)) {
      ganador = progsK.find(esVirtual);
      console.log(`  ** ${k}: ${progsK.length} programaciones a la misma hora y las fotos son de ` +
        `${ciudades} lugares distintos -> se asignan solo a la virtual`);
    } else {
      console.log(`  ?? ${k}: ${progsK.length} programaciones a la misma hora, ` +
        `${ciudades} lugar(es) en las fotos -> NO SE PUEDE DECIDIR`);
    }
  }

  for (const p of progsK) {
    const lg = misLugares.get(p.id_lugar);
    const mio = Boolean(g) && (!ganador || p.id === ganador.id);
    if (mio) { conFoto++; totalNuestro += suma; }
    else if (!g) { sinFoto++; faltantes.push({ p, k }); }
    totalMaestra += 1;

    console.log(
      `${p.id.padEnd(9)} ${p.fecha.padEnd(12)} ${k.slice(11).padEnd(7)} ` +
      `${p.Estado.padEnd(6)} ${(lg ? lg.Area_oficina : p.id_lugar).slice(0, 12).padEnd(12)} ` +
      `${mio ? 'SI' : 'NO '}      ${String(mio ? suma : 0).padStart(4)}   ${conAsistencia.has(p.id) ? 'si' : 'NO'}`,
    );
  }
}

console.log('\n' + '-'.repeat(96));
console.log(`  programaciones con foto: ${conFoto}   sin foto: ${sinFoto}`);
console.log(`  asistentes segun nuestras fotos: ${totalNuestro}`);

console.log(`\nFALTAN FOTOS (${faltantes.length}):`);
for (const { p, k } of faltantes) {
  const lg = misLugares.get(p.id_lugar);
  console.log(`  ${p.id}  ${p.fecha} ${k.slice(11)}  estado=${p.Estado}  ${lg ? lg.Area_oficina : p.id_lugar}` +
    `${conAsistencia.has(p.id) ? '   [ya tiene asistencia cargada]' : ''}`);
}

if (fueraDeRango.length) {
  console.log(`\nDESCARTADAS por fecha fuera de rango (${fueraDeRango.length}):`);
  for (const x of fueraDeRango) console.log(`  ${x.fecha} ${x.hora}  ${String(x.archivo).slice(0, 46)}`);
}

// --- our photos with no master ------------------------------------------------
console.log('\nNUESTRAS FOTOS SIN PROGRAMACION QUE LAS RESPALDE:');
let huerf = 0;
for (const [k, g] of [...nuestras.entries()].sort()) {
  if (!porProg.has(k)) {
    huerf += g.fotos.length;
    console.log(`  ${k}  (${g.fotos.length} foto(s), ${g.fotos.reduce((a, x) => a + x.total, 0)} asistentes)` +
      `${g.snapped ? '' : '   [hora sin ajuste]'}`);
  }
}
console.log(`  total: ${huerf} fotos`);