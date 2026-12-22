#!/usr/bin/env node
// reconciliar.mjs -- where did every single attendee go?
//
// 447 was the raw sum of the Total column over all 71 photos. 237 is what got
// assigned to a programacion. The difference must be accounted for exactly --
// every attendee in one bucket, no rounding, no hand-waving.

import { readFile, readdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const G = resolve(HERE, 'golden');
const EVAL = '8f90ad9f';
const TOL = 15;
const RANGO = { desde: '2026-09-01', hasta: '2026-10-31' };
const COERCION_ANO = !process.argv.includes('--sin-coercion');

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
  const d = (first.match(/;/g) || []).length > (first.match(/,/g) || []).length ? ';' : ',';
  const lines = raw.split(/\r?\n/).filter((l) => l.trim());
  const H = splitCsv(lines[0], d);
  return lines.slice(1).map((l) => {
    const c = splitCsv(l, d);
    return Object.fromEntries(H.map((h, i) => [h, c[i] ?? '']));
  });
}
const iso = (f) => { const m = String(f || '').match(/^(\d{2})\/(\d{2})\/(\d{4})$/); return m ? `${m[3]}-${m[2]}-${m[1]}` : null; };
const hhmm = (h) => { const m = String(h || '').match(/^(\d{1,2}):(\d{2})/); return m ? Number(m[1]) * 60 + Number(m[2]) : null; };
const fmt = (n) => `${String(Math.floor(n / 60)).padStart(2, '0')}:${String(n % 60).padStart(2, '0')}`;
const norm = (s) => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/gi, ' ').trim().toLowerCase();

const files = await readdir(G);
const csv = (re) => join(G, files.find((f) => re.test(f)) || '');
const progs = await readCsv(csv(/Programaciones/i));
const lugares = await readCsv(csv(/Lugares/i));
const asis = await readCsv(csv(/Asistencias/i));
const payload = JSON.parse(await readFile(resolve(HERE, 'out-71/maestro.json'), 'utf8'));

const lugarPorId = new Map(lugares.map((l) => [l.id, l]));
const conAsistencia = new Set(asis.map((a) => a.Id_programacion));
const suyas = progs.filter((p) => (p.id_evaluacion || '').toLowerCase() === EVAL);
const esVirtual = (p) => norm(lugarPorId.get(p.id_lugar)?.Area_oficina || '').includes('virtual');

const horasMaestra = [...new Set(suyas.map((p) => hhmm(p.Hora_Inicio)).filter((h) => h !== null))].sort((a, b) => a - b);

// every master slot of this evaluation
const porSlot = new Map();
for (const p of suyas) {
  const f = iso(p.fecha); const t = hhmm(p.Hora_Inicio);
  if (!f || t === null) continue;
  const k = `${f} ${fmt(t)}`;
  if (!porSlot.has(k)) porSlot.set(k, []);
  porSlot.get(k).push(p);
}

// every master slot of ANY evaluation (for the "no session at all" bucket)
const porSlotTodas = new Map();
for (const p of progs) {
  const f = iso(p.fecha); const t = hhmm(p.Hora_Inicio);
  if (!f || t === null) continue;
  const k = `${f} ${fmt(t)}`;
  if (!porSlotTodas.has(k)) porSlotTodas.set(k, []);
  porSlotTodas.get(k).push(p);
}

const B = {
  ASIGNADO: { fotos: 0, asistentes: 0, filas: [] },
  AMBIGUO: { fotos: 0, asistentes: 0, filas: [] },
  SIN_SESION_EN_MAESTRA: { fotos: 0, asistentes: 0, filas: [] },
  SIN_FECHA_O_HORA: { fotos: 0, asistentes: 0, filas: [] },
  FECHA_FUERA_DE_RANGO: { fotos: 0, asistentes: 0, filas: [] },
};

for (const r of payload.filas) {
  const total = Number(r[6]) || 0;
  let f = iso(r[2]);
  const t = hhmm(r[3]);

  if (!f || t === null) {
    B.SIN_FECHA_O_HORA.fotos++; B.SIN_FECHA_O_HORA.asistentes += total;
    B.SIN_FECHA_O_HORA.filas.push(`${r[1]}  fecha=${r[2] || '-'} hora=${r[3] || '-'} total=${total}`);
    continue;
  }
  if (f < RANGO.desde || f > RANGO.hasta) {
    if (COERCION_ANO && /^\d{4}-\d{2}-\d{2}$/.test(f)) {
      const f2 = `2026${f.slice(4)}`;
      if (f2 >= RANGO.desde && f2 <= RANGO.hasta) f = f2;
      else {
        B.FECHA_FUERA_DE_RANGO.fotos++; B.FECHA_FUERA_DE_RANGO.asistentes += total;
        B.FECHA_FUERA_DE_RANGO.filas.push(`${r[1]}  ${r[2]} total=${total}`);
        continue;
      }
    } else {
      B.FECHA_FUERA_DE_RANGO.fotos++; B.FECHA_FUERA_DE_RANGO.asistentes += total;
      B.FECHA_FUERA_DE_RANGO.filas.push(`${r[1]}  ${r[2]} total=${total}`);
      continue;
    }
  }

  let mejor = null;
  for (const hm of horasMaestra) {
    const d = Math.abs(hm - t);
    if (d <= TOL && (!mejor || d < mejor.d)) mejor = { d, hm };
  }
  const k = `${f} ${fmt(mejor ? mejor.hm : t)}`;
  const ps = porSlot.get(k);

  if (!ps) {
    // no session of this evaluation. Does ANY other evaluation have one?
    const otras = porSlotTodas.get(k) || [];
    B.SIN_SESION_EN_MAESTRA.fotos++; B.SIN_SESION_EN_MAESTRA.asistentes += total;
    B.SIN_SESION_EN_MAESTRA.filas.push(`${r[1]}  ${r[2]} ${r[3]} -> ${k} total=${total}` +
      (otras.length ? `  (en otra evaluacion: ${otras.length})` : '  (no existe en ninguna evaluacion)'));
    continue;
  }

  if (ps.length === 1) {
    B.ASIGNADO.fotos++; B.ASIGNADO.asistentes += total;
    continue;
  }

  const ciudades = new Set();
  for (const rr of payload.filas) {
    const ff = iso(rr[2]);
    if (!ff) continue;
    let hh = hhmm(rr[3]);
    if (hh === null) continue;
    let mm = null;
    for (const hm2 of horasMaestra) { const d = Math.abs(hm2 - hh); if (d <= TOL && (!mm || d < mm.d)) mm = { d, hm: hm2 }; }
    if (`${ff} ${fmt(mm ? mm.hm : hh)}` === k) ciudades.add(norm(rr[4]));
  }

  if (ciudades.size > 1 && ps.some(esVirtual)) {
    B.ASIGNADO.fotos++; B.ASIGNADO.asistentes += total;
  } else {
    B.AMBIGUO.fotos++; B.AMBIGUO.asistentes += total;
    B.AMBIGUO.filas.push(`${r[1]}  ${r[2]} ${r[3]} -> ${k} total=${total} (${ps.length} programaciones, ${ciudades.size} lugar(es))`);
  }
}

const totalBruto = payload.filas.reduce((a, r) => a + (Number(r[6]) || 0), 0);
console.log('='.repeat(94));
console.log('RECONCILIACION DE ASISTENTES');
console.log('='.repeat(94));
console.log(`  total bruto de las 71 fotos: ${totalBruto}\n`);
let acum = 0;
for (const [k, v] of Object.entries(B)) {
  acum += v.asistentes;
  console.log(`  ${k.padEnd(24)} ${String(v.fotos).padStart(3)} fotos  ${String(v.asistentes).padStart(4)} asistentes`);
}
console.log(`  ${'SUMA'.padEnd(24)} ${String(payload.filas.length).padStart(3)} fotos  ${String(acum).padStart(4)} asistentes`);
console.log(`\n  cuadra: ${acum === totalBruto ? 'SI' : 'NO (' + acum + ' vs ' + totalBruto + ')'}`);

for (const [k, v] of Object.entries(B)) {
  if (!v.filas.length || k === 'ASIGNADO') continue;
  console.log(`\n${k}:`);
  for (const f of v.filas) console.log(`  ${f}`);
}