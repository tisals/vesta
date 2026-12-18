// pendientes.mjs -- programaciones sin fotos y fotos sin programacion
import { readFile } from 'node:fs/promises';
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

const registro = JSON.parse(await readFile(resolve(HERE, 'out-71/registro.json'), 'utf8'));
const progs = await readCsv(resolve(G, 'MiAsitenciaBRP - Programaciones.csv'));
const lugs = await readCsv(resolve(G, 'MiAsitenciaBRP - Lugares.csv'));
const lugarPorId = new Map(lugs.map((l) => [l.id, l.Area_oficina]));

// fotos con idProgramacion
const conProg = new Set(registro.registro.filter(r => r.idProgramacion).map(r => r.idProgramacion));

// programaciones que tienen fotos
console.log('=== PROGRAMACIONES CON FOTOS (' + conProg.size + ') ===');
for (const id of [...conProg].sort()) {
  const p = progs.find(x => x.id === id);
  if (p) console.log(`  ${id}  ${p.fecha} ${String(p.Hora_Inicio).slice(0,5)}  ${lugarPorId.get(p.id_lugar) || p.id_lugar}  psic=${p.psicologo}  est=${p.Estado}`);
}

// programaciones SIN fotos (estado 9 o 6 - con asistencia esperada)
console.log('\n=== PROGRAMACIONES SIN FOTOS (estado 9 o 6) ===');
const sinFoto = progs.filter(p => !conProg.has(p.id) && (p.Estado === '9' || p.Estado === '6'));
console.log(`Total: ${sinFoto.length}`);
for (const p of sinFoto) {
  console.log(`  ${p.id}  ${p.fecha} ${String(p.Hora_Inicio).slice(0,5)}  ${lugarPorId.get(p.id_lugar) || p.id_lugar}  psic=${p.psicologo}  est=${p.Estado}  eval=${p.id_evaluacion}`);
}

// fotos SIN programacion
console.log('\n=== FOTOS SIN PROGRAMACION (19) ===');
const sinProg = registro.registro.filter(r => !r.idProgramacion);
for (const r of sinProg) {
  console.log(`  ${r.archivo}  ${r.fecha} ${r.hora}  ${r.lugar}  inst="${r.instructor}"  total=${r.total}  ver=${r.veredicto}`);
}