// generar-salida-final.mjs -- THE FINAL OUTPUT
// Base: the PUBLISHED Google Sheet (golden/planilla-real.csv) -- IMMUTABLE truth.
// I only ADD columns: idProgramacion, raw readings, verdict.
// NO normalization, NO correction, NO inference on the sheet's values.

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

// --- the two sources ---------------------------------------------------------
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

// proveedores for psicologo lookup
const prov = await readCsv(resolve(G, 'MiAsitenciaBRP - Proveedores.csv'));

// --- THE SHEET: immutable base -----------------------------------------------
const sheet = await readCsv(resolve(G, 'planilla-real.csv')); // Archivo,Fecha,Hora inicial,Lugar,Instructor,Total

const filas = sheet.map((row) => {
  const id = idPorNombre.get(row.Archivo) || null;
  const cruce = id ? crucePorId.get(id) : null;
  const idProg = cruce?.idProgramacion || '';
  const prog = idProg ? progPorId.get(idProg) : null;

  return {
    ...row, // Archivo, Fecha, Hora inicial, Lugar, Instructor, Total -- EXACTOS de la planilla
    idProgramacion: idProg,
    'Fecha (lectura de la foto)': cruce?.fecha || '',
    'Instructor (lectura cruda)': cruce?.instructor || '',
    'Sede de la programacion': prog ? (lugarPorId.get(prog.id_lugar)?.Area_oficina || prog.id_lugar) : '',
    Psicologo: prog ? (prov.find((p) => String(p.Telefono || '').replace(/\D/g, '') === String(prog.psicologo || '').replace(/\D/g, ''))?.nombre || prog.psicologo) : '',
    Veredicto: cruce?.veredicto || '',
    'Por que revisar': cruce?.porque || '',
  };
});

const HEAD = [
  'Archivo', 'Fecha', 'Hora inicial', 'Lugar', 'Instructor', 'Total',
  'idProgramacion', 'Fecha (lectura de la foto)', 'Instructor (lectura cruda)',
  'Sede de la programacion', 'Psicologo', 'Veredicto', 'Por que revisar'
];
const esc = (v) => { const s = v === null || v === undefined ? '' : String(v); return /[;"\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s; };
await writeFile(resolve(HERE, 'out-71/salida.csv'),
  [HEAD.join(';'), ...filas.map((r) => HEAD.map((h) => esc(r[h] ?? '')).join(';'))].join('\n'), 'utf8');

console.log('='.repeat(80));
console.log('SALIDA FINAL - planilla publicada + columnas extra');
console.log('='.repeat(80));
console.log(`Filas: ${filas.length}`);
console.log(`Con idProgramacion: ${filas.filter((r) => r.idProgramacion).length}/${filas.length}`);
console.log(`Veredicto OK: ${filas.filter((r) => r.Veredicto === 'OK').length}`);
console.log(`Veredicto REVISAR: ${filas.filter((r) => r.Veredicto === 'REVISAR').length}`);
console.log('');
console.log('out-71/salida.csv listo.');