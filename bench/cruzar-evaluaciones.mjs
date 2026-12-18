#!/usr/bin/env node
// cruzar-evaluaciones.mjs
//
// The operator's rule: presencial happens only in Bogota and Cali. Everything
// else is virtual.
//
// That reframes the master: id_lugar alone does not tell you the modality, and
// the 35 orphan photos need to be looked for across ALL evaluaciones, not just
// 8f90ad9f.

import { readFile, readdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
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
async function readCsv(file) {
  const raw = (await readFile(file, 'utf8').catch(() => ''));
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
const iso = (f) => { const m = String(f || '').match(/^(\d{2})\/(\d{2})\/(\d{4})$/); return m ? `${m[3]}-${m[2]}-${m[1]}` : null; };
const hhmm = (h) => { const m = String(h || '').match(/^(\d{1,2}):(\d{2})/); return m ? `${m[1].padStart(2, '0')}:${m[2]}` : null; };
const norm = (s) => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/gi, ' ').trim().toLowerCase();

const files = await readdir(G);
const csv = (re) => join(G, files.find((f) => re.test(f)) || '');
const progs = await readCsv(csv(/Programaciones/i));
const lugares = await readCsv(csv(/Lugares/i));
const payload = JSON.parse(await readFile(resolve(HERE, 'out-71/maestro.json'), 'utf8'));

const lugarPorId = new Map(lugares.map((l) => [l.id, l]));

// DANE codes. Presencial = Bogota (11001) and Cali (76001).
const DANE_PRESENCIAL = new Set(['11001', '76001']);

console.log('='.repeat(94));
console.log('LUGARES por modalidad (regla: presencial solo Bogota y Cali)');
console.log('='.repeat(94));
const porEval = new Map();
for (const p of progs) {
  const ev = (p.id_evaluacion || '').toLowerCase();
  const lg = lugarPorId.get(p.id_lugar);
  const ciudad = lg ? String(lg.Ciudad || '').trim() : '';
  const fisico = DANE_PRESENCIAL.has(ciudad);
  const virtual = norm(lg?.Area_oficina || '').includes('virtual');
  if (!porEval.has(ev)) porEval.set(ev, { total: 0, fisico: 0, virtual: 0, otros: 0, ciudades: new Set() });
  const e = porEval.get(ev);
  e.total++;
  if (virtual) e.virtual++;
  else if (fisico) { e.fisico++; e.ciudades.add(ciudad); }
  else { e.otros++; e.ciudades.add(`${ciudad}/${lg?.Area_oficina || '?'}`); }
}
for (const [ev, e] of [...porEval.entries()].sort((a, b) => b[1].total - a[1].total)) {
  console.log(`  ${ev}  total=${String(e.total).padStart(3)}  fisico(Bogota/Cali)=${String(e.fisico).padStart(3)}  virtual=${String(e.virtual).padStart(3)}  otros=${e.otros}`);
}

// --- orphan dates, searched across ALL evaluaciones ---------------------------
const SIN_RANGO = { desde: '2026-09-01', hasta: '2026-10-31' };
const TOL = 15;
const mins = (s) => { const m = String(s).match(/^(\d{1,2}):(\d{2})/); return m ? Number(m[1]) * 60 + Number(m[2]) : null; };
const fmt = (n) => `${String(Math.floor(n / 60)).padStart(2, '0')}:${String(n % 60).padStart(2, '0')}`;

const horasPorEval = new Map();
for (const p of progs) {
  const ev = (p.id_evaluacion || '').toLowerCase();
  const t = mins(p.Hora_Inicio);
  if (t === null) continue;
  if (!horasPorEval.has(ev)) horasPorEval.set(ev, new Set());
  horasPorEval.get(ev).add(t);
}

console.log('\n' + '='.repeat(94));
console.log('FOTOS SIN RESPALDO EN 8f90ad9f  --  buscas en TODAS las evaluaciones');
console.log('='.repeat(94));

const idxTodas = new Map();   // `${fecha} ${hora}` -> [programaciones]
for (const p of progs) {
  const f = iso(p.fecha); const t = hhmm(p.Hora_Inicio);
  if (!f || !t) continue;
  if (f < SIN_RANGO.desde || f > SIN_RANGO.hasta) continue;
  const k = `${f} ${t}`;
  if (!idxTodas.has(k)) idxTodas.set(k, []);
  idxTodas.get(k).push(p);
}

let halladas = 0;
let perdido = 0;
for (const r of payload.filas) {
  const f = iso(r[2]); const t = hhmm(r[3]);
  if (!f || !t || f < SIN_RANGO.desde || f > SIN_RANGO.hasta) continue;
  const tmin = mins(r[3]);
  const candidatas = idxTodas.get(`${f} ${t}`);
  if (candidatas) continue;                      // ya cubierta en el cruce principal
  // buscar la hora mas cercana en cualquier evaluacion, +-15 min
  let mejor = null;
  for (const [k, ps] of idxTodas) {
    if (!k.startsWith(f)) continue;
    for (const p of ps) {
      const d = Math.abs(mins(p.Hora_Inicio) - tmin);
      if (d <= TOL && (!mejor || d < mejor.d)) mejor = { d, p };
    }
  }
  if (mejor) {
    halladas++;
    const ev = (mejor.p.id_evaluacion || '').toLowerCase();
    const lg = lugarPorId.get(mejor.p.id_lugar);
    console.log(`  ${String(r[0]).slice(0, 44).padEnd(46)} ${r[2]} ${r[3]}  ->  eval=${ev}  lugar=${lg?.Area_oficina || '?'}  estado=${mejor.p.id_evaluacion === '8f90ad9f' ? '?' : 'OTRA'}`);
  } else {
    perdido++;
    console.log(`  ${String(r[0]).slice(0, 44).padEnd(46)} ${r[2]} ${r[3]}  ->  SIN NINGUNA programacion en ninguna evaluacion`);
  }
}
console.log(`\n  recuperadas en otra evaluacion: ${halladas}`);
console.log(`  sin respaldo en ninguna parte:   ${perdido}`);