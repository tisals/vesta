#!/usr/bin/env node
// score-csv.mjs — score the Maestro row against human truth.
//
// Ground truth: golden/Registro.csv, transcribed by a person from the paper.
// One CSV row per attendee, so a session spans N rows.
//
// The CSV's own Archivo column is not reliable: for img-01 the transcriber wrote
// 14.23.17, 14.23.18 ... 14.23.23, which is one photo and not seven. So sessions
// are grouped by (Fecha, Hora, Lugar, Instructor) and the earliest Archivo in
// the group is taken as the session's photo name.
//
// Only the Maestro fields are scored. Detalle document numbers were measured at
// 1/7 correct and are a separate, human-verified problem.

import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';

function arg(flag, fallback) {
  const i = process.argv.indexOf(flag);
  return i !== -1 && process.argv[i + 1] ? process.argv[i + 1] : fallback;
}

const CSV = arg('--csv', 'golden/Registro.csv');
const PAYLOAD = arg('--payload');

const M = ['Archivo', 'Fecha', 'Hora inicial', 'Lugar', 'Instructor', 'Total'];

const text = await readFile(resolve(CSV), 'utf8');
const lines = text.split(/\r?\n/).filter((l) => l.trim());
const head = lines[0].split(';').map((s) => s.trim());
const rows = lines.slice(1).map((l) => {
  const c = l.split(';');
  return Object.fromEntries(head.map((h, i) => [h, (c[i] ?? '').trim()]));
});

const idx = (name) => head.indexOf(name);

// --- group into sessions -----------------------------------------------------
const sessions = new Map();
for (const r of rows) {
  const key = ['Fecha', 'Hora inicial', 'Lugar', 'Instructor'].map((k) => r[k]).join('|');
  if (!sessions.has(key)) sessions.set(key, { ...pick(r), archivo: r[head[0]] });
  const s = sessions.get(key);
  const a = r[head[0]];
  if (a < s.archivo) s.archivo = a;      // earliest wins over the synthetic .18-.23
}

function pick(r) {
  return {
    Fecha: r.Fecha,
    Hora: r['Hora inicial'],
    Lugar: r.Lugar,
    Instructor: r.Instructor,
    Total: Number(r.Total),
  };
}

const truth = [...sessions.values()];
console.log(`\nCSV: ${rows.length} filas -> ${truth.length} sesiones`);
for (const t of truth) {
  console.log(`  ${t.archivo.padEnd(48)} ${t.Fecha}  ${t.Hora.padEnd(6)} ${String(t.Lugar).padEnd(24)} Total=${t.Total}`);
}

if (!PAYLOAD) {
  console.log('\npaso --payload <maestro-*.json> para comparar');
  process.exit(0);
}

const p = JSON.parse(await readFile(resolve(PAYLOAD), 'utf8'));
const TRUTH = {
  // Archivo carries the .jpeg the app emits; the CSV has none
  'WhatsApp Image 2026-10-09 at 14.23.17': { ...truth[0] },
};
void TRUTH;

// Match a produced row to a session by its photo name, ignoring the extension.
const keyOf = (a) => String(a || '').replace(/\.jpe?g$/i, '').trim();
const truthByName = new Map(truth.map((t) => [keyOf(t.archivo), t]));

const norm = (v) => String(v ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '')
  .replace(/\s+/g, ' ').trim().toLowerCase();

console.log(`\n${'='.repeat(92)}\nCOMPARACION MAESTRO\n${'='.repeat(92)}`);

let exact = 0, total = 0;
const misses = [];

for (const row of p.filas || []) {
  const [archivo, fecha, hora, lugar, instructor, tot] = row;
  const t = truthByName.get(keyOf(archivo));

  if (!t) {
    misses.push({ archivo, campo: 'Archivo', app: archivo, real: '(sin sesion con ese nombre)' });
    total++;
    console.log(`\n${archivo}\n  sin sesion equivalente en el CSV`);
    continue;
  }

  console.log(`\n${archivo}`);
  const checks = [
    ['Fecha', fecha, t.Fecha],
    ['Hora inicial', hora, t.Hora],
    ['Lugar', lugar, t.Lugar],
    ['Instructor', instructor, t.Instructor],
    ['Total', String(tot), String(t.Total)],
  ];
  for (const [campo, app, real] of checks) {
    total++;
    const ok = norm(app) === norm(real);
    if (ok) { exact++; console.log(`  OK   ${campo.padEnd(14)}${app}`); }
    else {
      misses.push({ archivo, campo, app, real });
      console.log(`  DIFF ${campo.padEnd(14)}app="${app}"  real="${real}"`);
    }
  }
  // cross-check: does the produced total match the rows the CSV has for this session?
  const filasReal = rows.filter((r) => ['Fecha', 'Hora inicial', 'Lugar', 'Instructor']
    .map((k) => r[k]).join('|') === [t.Fecha, t.Hora, t.Lugar, t.Instructor].join('|')).length;
  if (Number(tot) !== filasReal) {
    console.log(`  AVISO Total=${tot} pero el CSV tiene ${filasReal} filas para esta sesion`);
  }
}

console.log(`\n${'='.repeat(92)}`);
console.log(`  Maestro exacto: ${exact}/${total}  (${((exact / total) * 100).toFixed(1)}%)`);
if (misses.length) {
  console.log('\n  Desaciertos:');
  for (const m of misses) console.log(`    ${m.archivo.padEnd(46)} ${m.campo.padEnd(14)} app="${m.app}"  real="${m.real}"`);
}
console.log('='.repeat(92));