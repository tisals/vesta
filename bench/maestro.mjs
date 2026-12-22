#!/usr/bin/env node
// maestro.mjs — build the Maestro report rows.
//
// The Detalle rows are not machine-reliable: measured against human truth on
// img-01, handwritten document numbers came out 1/7 correct at 2800 px and
// 2/7 at 4200 px. Raising resolution bought one extra digit. Those rows are a
// draft that a human must verify.
//
// The Maestro row is the opposite, and it is the part the report is built from.
// Measured on img-01 against human truth: fecha, hora, lugar, instructor and
// total all read correctly. The failure mode was never the VALUE -- it was the
// FORMAT. The model wrote 02-10-2026 and 9.05; the sheet wants 02/10/2026 and
// 9:05. Those two characters are invisible to a spot check and would have
// sorted and displayed wrong in the report.
//
// So this file does not try to be clever. It locks the five fields to the
// exact shape the destination column uses and refuses anything it cannot map.

import { readFile, writeFile, mkdir, readdir } from 'node:fs/promises';
import { dirname, resolve, basename, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { normFecha } from './fecha.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
function arg(flag, fallback) {
  const i = process.argv.indexOf(flag);
  return i !== -1 && process.argv[i + 1] ? process.argv[i + 1] : fallback;
}
const MULTI = process.argv.includes('--multi');

const COLS = ['idProgramacion', 'Archivo', 'Fecha', 'Hora inicial', 'Lugar', 'Instructor', 'Total'];

const issues = [];
const flag = (lvl, where, msg) => issues.push({ level: lvl, where, msg });

// --- programacion id ----------------------------------------------------------
// A virtual session is not a place. The 71 photos collapse into 43
// programaciones, and the evidence is unambiguous: the group 23/09/2026 @ 9:00
// holds 6 photos whose Lugar reads Sincelejo, Cartagena, La Molina 821,
// Valledupar, Chapinote and Plaza -- one session, six branches.
//
// So the grouping key is (fecha, hora) and NOTHING else. Lugar is the branch of
// the people in that photo, and Instructor varies too when several psychologists
// take attendance on the same session.
//
// The id is derived, not invented, so it is stable across runs and can be
// pasted straight into the master list.
function idProgramacion(fecha, hora) {
  if (!fecha || !hora) return null;
  const f = String(fecha).match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
  const h = String(hora).match(/^(\d{1,2}):(\d{2})$/);
  if (!f || !h) return null;
  return `PROG-${f[3]}${f[2]}${f[1]}-${h[1].padStart(2, '0')}${h[2]}`;
}

// --- normalisers -------------------------------------------------------------

// normFecha lives in fecha.mjs: it is the one piece of this file with enough
// edge cases ("15 de Septiembre 2026", "2026-06-02") to deserve its own tests,
// and an inline `node -e` through PowerShell eats the "$" anchor of a regex,
// which makes a shell-based test report failures that do not exist.

// The model returns "9.05", "09:05", "9:05 AM", "9:05 a.m.". The sheet wants
// "9:05". AM/PM is dropped to match the column, but flagged, because dropping
// it loses information and a PM session written as AM is a real error.
function normHora(raw) {
  const s = String(raw ?? '').trim().toLowerCase().replace(/\./g, ':');
  if (!s) return { value: null, note: 'vacio' };
  const mer = s.match(/\b(am|a\.m\.|pm|p\.m\.)\b/);
  const m = s.match(/(\d{1,2})\s*:\s*(\d{2})/);
  if (!m) return { value: null, note: `no reconocible como hora: "${raw}"` };
  const h = Number(m[1]);
  const mi = Number(m[2]);
  if (h > 23 || mi > 59) return { value: null, note: `hora fuera de rango: "${raw}"` };
  return {
    value: `${h}:${String(mi).padStart(2, '0')}`,
    note: mer ? `se descarto "${mer[1]}"` : (m[1] !== String(h) || s !== `${h}:${String(mi).padStart(2, '0')}` ? 'formato normalizado' : ''),
  };
}

const clean = (raw) => {
  const s = String(raw ?? '').replace(/\s+/g, ' ').trim();
  return s || null;
};

// Module scope, not per-image: the whole point is to collect every distinct
// office across the batch. Scoped inside buildOne it dies with each image and
// the summary has nothing to print.
const unknown = new Map();   // raw office name -> { veces, fotos }
// --- per-image build ---------------------------------------------------------
async function buildOne(file) {
  const doc = JSON.parse(await readFile(resolve(file), 'utf8'));
  const s = doc.sesion || {};
  const val = (k) => (s[k] ? s[k].value : null);

  const id = doc.archivo;
  const archivo = arg('--archivo') || sourceOf(id)
    || basename(file).replace(/\.merged\.json$/, '').split('.')[0];
  const fecha = normFecha(val('fecha'));
  const hora = normHora(val('hora_inicial'));

  const totalDetectado = Number.isFinite(doc._conteo?.filas_llenas) ? doc._conteo.filas_llenas : null;
  const extraidos = (doc.asistentes || []).length;
  const lugar = normLugar(val('lugar'));

  // An unknown office blocks the WRITE but not the REVIEW. At 71 images with an
// empty oficinas.json, blocking everything produces no output at all -- you
// cannot build the canonical list from a list you were never allowed to see.
// So by default it is "revisar" and every unknown is collected in
// oficinas_pendientes; --strict restores the block.
const STRICT = process.argv.includes('--strict');


if (lugar.note.startsWith('OFICINA NO RECONOCIDA')) {
    const raw = lugar.note.match(/"(.+)"/)?.[1] || '';
    const rec = unknown.get(raw) || { veces: 0, fotos: [] };
    rec.veces++;
    if (rec.fotos.length < 4) rec.fotos.push(archivo);
    unknown.set(raw, rec);
    flag(STRICT ? 'bloqueante' : 'revisar', `${archivo}.Lugar`, lugar.note);
  } else if (lugar.note) {
    flag('revisar', `${archivo}.Lugar`, lugar.note);
  }

  if (totalDetectado !== null && extraidos && totalDetectado !== extraidos) {
    flag('aviso', archivo,
      `Total=${totalDetectado} pero la etapa 3 devolvio ${extraidos} filas`);
  }
  if (fecha.note === 'vacio' || fecha.note?.startsWith('NO CONVERTIBLE') || fecha.note?.startsWith('dia/mes')) {
    flag('bloqueante', `${archivo}.Fecha`, fecha.note);
  } else if (fecha.note === 'formato normalizado' || fecha.note === 'mes en texto, normalizado') {
    flag('revisar', `${archivo}.Fecha`, `${fecha.note} a dd/mm/aaaa`);
  }
  if (hora.note === 'vacio' || hora.note?.startsWith('no reconocible')) {
    flag('bloqueante', `${archivo}.Hora inicial`, hora.note);
  } else if (hora.note?.includes('descarto')) {
    flag('revisar', `${archivo}.Hora inicial`,
      `se descarto el meridiano (${hora.note}) — la columna no lo admite`);
  }

  for (const [k, v] of [['Lugar', lugar.value], ['Instructor', clean(val('instructor'))]]) {
    if (!v) flag('bloqueante', `${archivo}.${k}`, 'vacio');
  }
  if (totalDetectado === null) flag('bloqueante', `${archivo}.Total`, 'la etapa 1 no devolvio conteo');

  const progId = idProgramacion(fecha.value, hora.value);
  if (!progId) {
    flag('bloqueante', `${archivo}.idProgramacion`,
      'sin fecha o sin hora legibles: la foto no se puede atar a ninguna programacion');
  }

  return {
    row: [progId, archivo, fecha.value, hora.value, lugar.value, clean(val('instructor')), totalDetectado],
    fecha_note: fecha.note || '',
    hora_note: hora.note || '',
    lugar_note: lugar.note || '',
  };
}

// Flags that take NO value. Without this list, the parser eats the first
// positional after --multi as if it were the flag's value, and one image
// silently disappears from the report.
const BOOLEAN_FLAGS = new Set(['--multi']);

function positionals() {
  const argv = process.argv.slice(2);
  const out = [];
  for (let i = 0; i < argv.length; i++) {
    if (argv[i].startsWith('--')) {
      if (!BOOLEAN_FLAGS.has(argv[i])) i++;   // skip its value
      continue;
    }
    out.push(argv[i]);
  }
  return out;
}

// The destination column carries the original photo name, one row per image.
// It comes from the sidecar prep.ps1 writes, because the sanitised name cannot
// be reversed: "WhatsApp Image ... (1).jpeg" becomes "...--1-.jpg".
let SOURCE = new Map();
try {
  const prepped = resolve(HERE, 'prepped');
  for (const f of await readdir(prepped)) {
    if (!f.endsWith('.src.txt')) continue;
    SOURCE.set(f.replace(/\.src\.txt$/, ''), (await readFile(join(prepped, f), 'utf8')).trim());
  }
} catch { /* sidecars optional */ }

// run.mjs stores the id it assigned (img-NN); images.manifest.json maps that id
// to the prepped file name; the sidecar holds the original name. Three lookups,
// none of them a guess. --archivo still wins for one-off runs.
const manifest = new Map();
try {
  const man = JSON.parse(await readFile(resolve(HERE, 'images.manifest.json'), 'utf8'));
  for (const m of man.imagenes || []) manifest.set(m.id, m.file.replace(/\.[^.]+$/, ''));
} catch { /* manifest optional */ }

const sourceOf = (id) => SOURCE.get(manifest.get(id) || '') || null;

const inputs = MULTI ? positionals().filter((a) => a.endsWith('.json')) : [arg('--merged')];

// Canonical office names. The report is grouped by office, so "CC ALTAVISTA"
// and "CC Altavista" in the same table split one office into two in a pivot.
// That is not cosmetic -- it is the thing that makes the report wrong.
//
// An office that is not on the list is flagged, because an unrecognised office
// is exactly what you find out about after you already sent the report.
let OFICINAS = null;
const ofiFile = arg('--oficinas');
if (ofiFile) {
  try {
    const raw = JSON.parse(await readFile(resolve(ofiFile), 'utf8'));
    OFICINAS = new Map(Object.entries(raw).map(([k, v]) => [norm(k), v]));
  } catch (e) {
    console.warn(`no se pudo leer --oficinas (${e.message}); el Lugar queda sin normalizar`);
  }
}

function norm(s) {
  return String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '')
    .replace(/[^a-z0-9]+/gi, ' ').trim().toLowerCase();
}

function normLugar(raw) {
  const v = clean(raw);
  if (!v || !OFICINAS) return { value: v, note: '' };
  const canon = OFICINAS.get(norm(v));
  if (canon) return { value: canon, note: canon === v ? '' : `normalizado a "${canon}"` };
  return { value: v, note: `OFICINA NO RECONOCIDA: "${v}"` };
}

if (!inputs.length || !inputs[0]) {
  console.error('usage: node maestro.mjs --merged <merged.json> [--archivo <nombre>]');
  console.error('       node maestro.mjs --multi <merged.json> [...]');
  process.exit(2);
}

const built = [];
for (const f of inputs) built.push(await buildOne(f));

const blocking = issues.filter((i) => i.level === 'bloqueante');

console.log(`\n${'='.repeat(92)}\nMAESTRO${MULTI ? `  (${built.length} formas)` : ''}\n${'='.repeat(92)}`);
console.log(COLS.map((c) => c.padEnd(c === 'Lugar' || c === 'Instructor' ? 24 : 12)).join(''));
for (const b of built) {
  console.log(b.row.map((v, i) => String(v ?? '(vacio)').padEnd(COLS[i] === 'Lugar' || COLS[i] === 'Instructor' ? 24 : 12)).join(''));
}

if (issues.length) {
  console.log(`\nHALLAZGOS (${issues.length})`);
  const shown = issues.slice(0, 25);
  for (const i of shown) console.log(`  [${i.level.padEnd(9)}] ${i.where.padEnd(28)} ${i.msg}`);
  if (issues.length > shown.length) console.log(`  ... y ${issues.length - shown.length} mas`);
} else console.log('\nHALLAZGOS  ninguno');

if (unknown.size) {
  console.log(`\n${'='.repeat(92)}\nOFICINAS SIN CANONIZAR (${unknown.size} distintas) — esto es lo que hay que resolver\n${'='.repeat(92)}`);
  for (const [nombre, r] of [...unknown.entries()].sort((a, b) => b[1].veces - a[1].veces)) {
    console.log(`  ${String(r.veces).padStart(3)}x  ${nombre}`);
    console.log(`        ${r.fotos.join('\n        ')}`);
  }
}

const payload = {
  generado: new Date().toISOString(),
  columnas: COLS,
  filas: built.map((b) => b.row),
  escribible: blocking.length === 0,
  // Distinct office names as the photos wrote them. This is the list you have
  // to canonicalise before an "all offices" report can be trusted: the same
  // office arrives as "oficina Plaza imperial", "Oficina Plaza Imperial" and
  // "Plaza Imperial", and a pivot counts each as a different one.
  oficinas_pendientes: [...unknown.entries()]
    .sort((a, b) => b[1].veces - a[1].veces)
    .map(([nombre, r]) => ({ nombre, veces: r.veces, fotos: r.fotos })),
  notas: built.flatMap((b) => [b.fecha_note, b.hora_note, b.lugar_note].filter(Boolean)
    .map((n) => ({ fila: b.row[0], nota: n }))),
  issues,
};
console.log(`\n-> ${payload.escribible ? 'ESCRIBIBLE' : `BLOQUEADO (${blocking.length})`}`);

const out = arg('--out');
if (out) {
  await mkdir(dirname(resolve(out)), { recursive: true });
  await writeFile(resolve(out), JSON.stringify(payload, null, 2));
  console.log(`payload -> ${out}`);
}

// Sheet-ready: same ";" separator and column order as the destination table, so
// it pastes straight into Google Sheets and splits into the right columns.
const csvOut = arg('--csv-out');
if (csvOut) {
  const esc = (v) => {
    const s = v === null || v === undefined ? '' : String(v);
    return /[;"\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
  };
  const lines = [COLS.join(';'),
    ...payload.filas.map((r) => r.map(esc).join(';'))];
  await writeFile(resolve(csvOut), lines.join('\n'), 'utf8');
  console.log(`csv -> ${csvOut}  (${payload.filas.length} filas, pegable en Sheets)`);
}

// One row per programacion. With 71 photos and 43 sessions, "which sessions are
// still missing" has to be a filter, not a read through 71 rows.
const csvProg = arg('--csv-programaciones');
if (csvProg) {
  const esc = (v) => {
    const s = v === null || v === undefined ? '' : String(v);
    return /[;"\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
  };
  const g = new Map();
  for (const r of payload.filas) {
    if (!r[0]) continue;
    if (!g.has(r[0])) g.set(r[0], { id: r[0], fecha: r[2], hora: r[3], fotos: 0, total: 0, lugares: new Set() });
    const e = g.get(r[0]);
    e.fotos++;
    e.total += Number(r[6]) || 0;
    if (r[4]) e.lugares.add(r[4]);
  }
  const head = ['idProgramacion', 'Fecha', 'Hora inicial', 'Fotos', 'Total asistentes', 'Sucursales', 'N sucursales'];
  const out = [head.map(esc).join(';')];
  for (const e of [...g.values()].sort((a, b) => a.id.localeCompare(b.id))) {
    out.push([e.id, e.fecha, e.hora, e.fotos, e.total,
      [...e.lugares].join(' | '), e.lugares.size].map(esc).join(';'));
  }
  await writeFile(resolve(csvProg), out.join('\n'), 'utf8');
  console.log(`programaciones -> ${csvProg}  (${g.size} sesiones)`);
}

if (!payload.escribible) process.exitCode = 1;
