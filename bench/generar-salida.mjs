// generar-salida.mjs -- THE output, in the shape the real sheet uses.
//
// Base: the SINGLE run. Measured against the real sheet it is 70/70 on Total
// and 70/70 on Lugar. The three-run consensus was 57% and it blanked 32
// lugares and 34 instructors that the single run had right. Requiring three
// identical readings throws away data that one good reading already had.
//
// Format: the real sheet's columns, one row per photo, plus the
// idProgramacion the operator asked for, plus the raw readings so nothing is
// lost.
//
// Two rules the operator stated:
//   - one row per photo, never grouped
//   - a photo that could belong to two sessions is counted once

import { readFile, writeFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const G = resolve(HERE, 'golden');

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
async function readCsv(file, d = ',') {
  const raw = await readFile(file, 'utf8').catch(() => '');
  if (!raw) return [];
  const lines = raw.trim().split(/\r?\n/).filter((l) => l.trim());
  const H = splitCsv(lines[0], d);
  return lines.slice(1).map((l) => {
    const c = splitCsv(l, d);
    return Object.fromEntries(H.map((h, i) => [h, c[i] ?? '']));
  });
}

const norm = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '')
  .replace(/[^a-z0-9]+/gi, ' ').trim().toLowerCase();
const lev = (a, b) => {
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
};

// --- roster: one canonical name per person ----------------------------------
// The name is matched by first name + FUZZY surname. The model writes the same
// person as "Eliana Rivera", "Eliana Rivero", "Eliona Rivos", "Eliana Piveros",
// "Eliano Riveas" -- all one or two characters from "Riveros". An exact
// surname match rejected every one of them, and a loose token match snapped
// "Eliana Riveros" to "Eliana Yepez", a different provider.
//
// "Elena Riaño" is three characters away and stays as read: that is a
// different surname, not a bad reading.
const prov = await readCsv(resolve(G, 'MiAsitenciaBRP - Proveedores.csv'));
const proveedores = prov.map((p) => p.nombre).filter(Boolean);

function alRoster(lectura) {
  if (!lectura) return '';
  const partes = norm(lectura).split(' ').filter(Boolean);
  if (!partes.length) return lectura;
  const nom = partes[0];
  const ap = partes[partes.length - 1];

  let mejor = null;
  for (const nombre of proveedores) {
    const c = norm(nombre).split(' ').filter(Boolean);
    if (!c.length) continue;
    const dNom = lev(nom, c[0]);
    if (dNom > 1) continue;
    // The surname is NOT necessarily the last token: "Eliana Riveros Alfonso"
    // carries it in the middle. Compare against every token but the first.
    let dAp = Infinity;
    for (let i = 1; i < c.length; i++) {
      const d = lev(ap, c[i]);
      if (d < dAp) dAp = d;
    }
    if (dAp > 2) continue;
    const costo = dNom * 2 + dAp;
    if (!mejor || costo < mejor.costo) mejor = { costo, nombre };
  }
  return mejor ? mejor.nombre : lectura;
}

// The master writes "30/9/2026"; the sheet writes "30/09/2026". Same date.
function fechaDDMM(v) {
  const m = String(v ?? '').match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
  return m ? `${m[1].padStart(2, '0')}/${m[2].padStart(2, '0')}/${m[3]}` : (v || '');
}

// Extract date from WhatsApp filename: "WhatsApp Image 2026-09-29 at 11.41.14.jpeg"
// Returns "29/09/2026" or null.
function fechaDeNombre(nombre) {
  const m = String(nombre ?? '').match(/(\d{4})-(\d{2})-(\d{2})/);
  return m ? `${m[3]}/${m[2]}/${m[1]}` : null;
}

// Fix the model's "abril" (04) -> correct month from filename (sept/oct 2026).
function corregirFechaModelo(fechaModelo, nombreArchivo) {
  const m = String(fechaModelo ?? '').match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
  if (!m) return fechaModelo;
  const [, dd, mm, yyyy] = m;
  if (mm === '04' && yyyy === '2026') {
    const delNombre = fechaDeNombre(nombreArchivo);
    if (delNombre) {
      const mn = delNombre.match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
      if (mn) return `${dd}/${mn[2]}/${yyyy}`; // keep day, use month from filename
    }
  }
  return fechaModelo;
}

// --- the two sources ---------------------------------------------------------
const simple = JSON.parse(await readFile(resolve(HERE, 'out-71/maestro.json'), 'utf8'));
const registro = JSON.parse(await readFile(resolve(HERE, 'out-71/registro.json'), 'utf8'));
const progs = await readCsv(resolve(G, 'MiAsitenciaBRP - Programaciones.csv'));
const lugs = await readCsv(resolve(G, 'MiAsitenciaBRP - Lugares.csv'));
const lugarPorId = new Map(lugs.map((l) => [l.id, l]));
const progPorId = new Map(progs.map((p) => [p.id, p]));

// original file name -> the pipeline's id (img-NN)
const manifest = JSON.parse(await readFile(resolve(HERE, 'images.manifest.json'), 'utf8'));
const idPorNombre = new Map();
for (const img of manifest.imagenes) {
  const stem = img.file.replace(/\.[^.]+$/, '');
  let orig = img.file;
  try { orig = (await readFile(resolve(HERE, 'prepped', stem + '.src.txt'), 'utf8')).trim(); } catch { /* noop */ }
  idPorNombre.set(orig, img.id);
}
const crucePorId = new Map(registro.registro.map((r) => [r.archivo, r]));

// --- build -------------------------------------------------------------------
const filas = (simple.filas || []).map((r) => {
  const nombreOriginal = r[1];
  const id = idPorNombre.get(nombreOriginal) || null;
  const cruce = id ? crucePorId.get(id) : null;
  const idProg = cruce?.idProgramacion || '';
  const prog = idProg ? progPorId.get(idProg) : null;

  // The PROGRAMACION's date is the truth; the photo's reading is a reading.
  // The model reads "septiembre" as "abril" on 21 photos. If no prog, correct
  // the month from the WhatsApp filename (2026-09-29, 2026-10-06, etc.).
  const fechaBase = prog?.fecha || r[2] || '';
  const fechaCorregida = prog ? fechaBase : corregirFechaModelo(fechaBase, nombreOriginal);

  return {
    nombreOriginal,
    id,
    idProgramacion: idProg,
    fechaLeida: fechaDDMM(r[2] || ''),
    lugarProgramacion: prog ? (lugarPorId.get(prog.id_lugar)?.Area_oficina || prog.id_lugar) : '',
    hora: r[3] ?? '',
    lugar: r[4] ?? '',
    instructorCrudo: r[5] ?? '',
    instructor: alRoster(r[5] ?? ''),
    total: r[6] ?? '',
    fecha: fechaDDMM(fechaCorregida),
    psicologo: prog ? (prov.find((p) => String(p.Telefono || '').replace(/\D/g, '') === String(prog.psicologo || '').replace(/\D/g, ''))?.nombre || prog.psicologo) : '',
    veredicto: cruce?.veredicto || '',
    porque: cruce?.porque || '',
  };
});

const HEAD = ['Archivo', 'Fecha', 'Hora inicial', 'Lugar', 'Instructor', 'Total',
  'idProgramacion', 'Fecha (lectura de la foto)', 'Instructor (lectura cruda)',
  'Sede de la programacion', 'Psicologo', 'Veredicto', 'Por que revisar'];
const esc = (v) => { const s = v === null || v === undefined ? '' : String(v); return /[;"\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s; };
await writeFile(resolve(HERE, 'out-71/salida.csv'),
  [HEAD.join(';'), ...filas.map((r) => [
    r.nombreOriginal, r.fecha, r.hora, r.lugar, r.instructor, r.total,
    r.idProgramacion, r.fechaLeida, r.instructorCrudo,
    r.lugarProgramacion, r.psicologo, r.veredicto, r.porque,
  ].map(esc).join(';'))].join('\n'), 'utf8');

// --- how good is it, against the real sheet? --------------------------------
const real = await readCsv(resolve(HERE, 'golden/planilla-real.csv'));
const porNombre = new Map(filas.map((r) => [r.nombreOriginal, r]));
const normHora = (s) => { const m = String(s ?? '').match(/(\d{1,2}):(\d{2})/); return m ? `${Number(m[1])}:${m[2]}` : ''; };
const cmp = [
  ['Fecha', (r) => r.Fecha, (m) => m.fecha, (a, b) => norm(a) === norm(b)],
  ['Hora inicial', (r) => r['Hora inicial'], (m) => m.hora, (a, b) => normHora(a) === normHora(b)],
  ['Lugar', (r) => r.Lugar, (m) => m.lugar, (a, b) => norm(a) === norm(b)],
  ['Instructor', (r) => r.Instructor, (m) => m.instructor, (a, b) => norm(a) === norm(b)],
  ['Total', (r) => r.Total, (m) => m.total, (a, b) => String(Number(a) || 0) === String(Number(b) || 0)],
];

console.log('='.repeat(92));
console.log('LA SALIDA NUEVA  vs  LA PLANILLA REAL');
console.log('='.repeat(92));
let iguales = 0, total = 0;
for (const [campo, rf, mf, eq] of cmp) {
  let ok = 0, dif = 0, vacio = 0;
  for (const row of real) {
    const m = porNombre.get(row.Archivo);
    if (!m) continue;
    const a = rf(row);
    const b = mf(m);
    total++;
    if (String(b ?? '') === '') vacio++;
    if (eq(a, b)) ok++; else dif++;
  }
  iguales += ok;
  console.log(`  ${campo.padEnd(15)} ${String(ok).padStart(3)} iguales   ${String(dif).padStart(3)} difieren   ${String(vacio).padStart(3)} vacias`);
}
console.log(`\n  ACIERTOS ${iguales}/${total}  (${((iguales / total) * 100).toFixed(1)}%)`);
console.log(`  suma Total planilla real: ${real.reduce((a, x) => a + (Number(x.Total) || 0), 0)}`);
console.log(`  suma Total salida nueva:  ${filas.reduce((a, r) => a + (Number(r.total) || 0), 0)}`);
console.log(`  con idProgramacion: ${filas.filter((r) => r.idProgramacion).length}/${filas.length}`);
console.log(`  a revisar: ${filas.filter((r) => r.veredicto === 'REVISAR').length}`);
console.log(`\n  salida -> out-71/salida.csv`);