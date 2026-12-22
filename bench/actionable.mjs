#!/usr/bin/env node
// actionable.mjs -- the deliverable.
//
// One row per programacion of 8f90ad9f, saying what still has to be done with
// it. Everything joins on (fecha, hora) because a virtual session is not a
// place; the hour is snapped to the nearest real session hour because the model
// reads 9:01 / 9:03 / 9:05 for what is printed as 9:00.

import { readFile, writeFile, readdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const G = resolve(HERE, 'golden');
const EVAL = '8f90ad9f';
const TOL = 15;
const RANGO = { desde: '2026-09-01', hasta: '2026-10-31' };
// Operator's call: every photo is from 2026. --sin-coercion turns this off.
// Declared before the loop that reads it -- a const used earlier than its
// declaration is a ReferenceError, not an undefined value.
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
const esPresencial = (p) => ['11001', '76001'].includes(String(lugarPorId.get(p.id_lugar)?.Ciudad || '').trim());

const horasMaestra = [...new Set(suyas.map((p) => hhmm(p.Hora_Inicio)).filter((h) => h !== null))].sort((a, b) => a - b);

// our photos, snapped
const nuestras = new Map();
const fueraRango = [];
const coercionados = [];
for (const r of payload.filas) {
  let f = iso(r[2]);
  const t = hhmm(r[3]);
  if (!f || t === null) continue;
  if (f < RANGO.desde || f > RANGO.hasta) {
    // The operator states every photo is from 2026. The model demonstrably
    // misreads the YEAR -- it produced 2020 and 2022 for photos taken in
    // September 2026 -- while the day and month read fine. Coercing the year is
    // safer than discarding the photo, but every rewrite is recorded so the
    // operator can see exactly what changed.
    if (COERCION_ANO && /^\d{4}-\d{2}-\d{2}$/.test(f)) {
      const f2 = `2026${f.slice(4)}`;
      if (f2 >= RANGO.desde && f2 <= RANGO.hasta) {
        coercionados.push({ archivo: r[1], leido: r[2], queda: f2 });
        f = f2;
      } else {
        fueraRango.push({ archivo: r[1], fecha: r[2] });
        continue;
      }
    } else {
      fueraRango.push({ archivo: r[1], fecha: r[2] });
      continue;
    }
  }
  let mejor = null;
  for (const hm of horasMaestra) {
    const d = Math.abs(hm - t);
    if (d <= TOL && (!mejor || d < mejor.d)) mejor = { d, hm };
  }
  const k = `${f} ${fmt(mejor ? mejor.hm : t)}`;
  if (!nuestras.has(k)) nuestras.set(k, []);
  nuestras.get(k).push({
    archivo: r[1], lugar: r[4], total: Number(r[6]) || 0,
    horaLeida: r[3], fechaLeida: r[2],
  });
}

const porSlot = new Map();
for (const p of suyas) {
  const f = iso(p.fecha); const t = hhmm(p.Hora_Inicio);
  if (!f || t === null) continue;
  const k = `${f} ${fmt(t)}`;
  if (!porSlot.has(k)) porSlot.set(k, []);
  porSlot.get(k).push(p);
}

const esc = (v) => { const s = v === null || v === undefined ? '' : String(v); return /[;"\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s; };
const HEAD = ['id', 'fecha', 'hora', 'estado', 'lugar', 'modality', 'accion', 'fotos', 'total', 'asistenciaCargada', 'pendiente'];

const filas = [];
for (const [k, ps] of [...porSlot.entries()].sort()) {
  const g = nuestras.get(k);
  const ciudades = g ? new Set(g.map((f) => norm(f.lugar))).size : 0;

  let ganador = null;
  let ambiguo = false;
  if (g) {
    if (ps.length === 1) {
      ganador = ps[0];
    } else if (ciudades > 1 && ps.some(esVirtual)) {
      ganador = ps.find(esVirtual);
      console.log(`  ** ${k}: ${ps.length} programaciones a la misma hora, fotos de ${ciudades}` +
        ` lugares distintos -> solo la virtual`);
    } else {
      // Which one owns the photos is undecidable here. Assigning to ALL of them
      // is how 8 attendees turn into 24; assigning to none hides real work.
      // Report it, never guess it.
      ambiguo = true;
      console.log(`  ?? ${k}: ${ps.length} programaciones a la misma hora y ${ciudades} lugar(es)` +
        ` en las fotos -> AMBIGUO, hay que decidir`);
    }
  }

  for (const p of ps) {
    const lg = lugarPorId.get(p.id_lugar);
    const mio = Boolean(g) && !ambiguo && (!ganador || p.id === ganador.id);
    const yaEsta = conAsistencia.has(p.id);
    const suma = mio ? g.reduce((a, x) => a + x.total, 0) : 0;

    let accion;
    if (ambiguo) accion = 'DECIDIR SESION';
    else if (mio && !yaEsta && (p.Estado === '6' || p.Estado === '7')) accion = 'CARGAR ASISTENCIA';
    else if (mio && !yaEsta) accion = 'revisar-estado';
    else if (mio && yaEsta) accion = 'ok';
    else if (yaEsta) accion = 'ok';
    else accion = 'BUSCAR FOTO';

    filas.push([
      p.id, p.fecha, k.slice(11), p.Estado, lg?.Area_oficina || p.id_lugar,
      esVirtual(p) ? 'virtual' : esPresencial(p) ? 'presencial' : 'FUERA-BOGOTI-CALI',
      accion, mio ? g.length : 0, suma, yaEsta ? 'si' : 'NO',
      !yaEsta ? (p.Estado === '6' || p.Estado === '7' ? 'si' : 'no') : 'no',
    ]);
  }
}

filas.sort((a, b) => (b[6] > a[6] ? 1 : b[6] < a[6] ? -1 : a[1].localeCompare(b[1])));
const out = [HEAD.join(';'), ...filas.map((r) => r.map(esc).join(';'))];
await writeFile(resolve(HERE, 'out-71/accionable.csv'), out.join('\n'), 'utf8');

const cuenta = (a) => filas.filter((r) => r[6] === a).length;
console.log(`accionable.csv  ·  ${filas.length} programaciones de ${EVAL}`);
console.log(`  CARGAR ASISTENCIA  ${cuenta('CARGAR ASISTENCIA')}`);
console.log(`  DECIDIR SESION     ${cuenta('DECIDIR SESION')}`);
console.log(`  BUSCAR FOTO        ${cuenta('BUSCAR FOTO')}`);
console.log(`  revisar-estado     ${cuenta('revisar-estado')}`);
console.log(`  ok                 ${cuenta('ok')}`);
console.log(`\n  fotos descartadas por fecha fuera de sep-oct 2026: ${fueraRango.length}`);
if (coercionados.length) {
  console.log(`\n  FECHA REESCRITA de 2026 (${coercionados.length}) — el modelo leyo mal el ano:`);
  for (const c of coercionados) {
    console.log(`    ${String(c.leido).padEnd(11)} -> ${c.queda}   ${String(c.archivo).slice(0, 44)}`);
  }
}
if (fueraRango.length) {
  console.log(`\n  DESCARTADAS (${fueraRango.length}):`);
  for (const f of fueraRango) console.log(`    ${f.fecha}  ${String(f.archivo).slice(0, 46)}`);
}

console.log('\nCARGAR ASISTENCIA:');
for (const r of filas.filter((x) => x[6] === 'CARGAR ASISTENCIA')) {
  console.log(`  ${r[0]}  ${r[1]} ${r[2]}  ${String(r[4]).padEnd(26)} ${String(r[8]).padStart(3)} asistentes  (${r[9]})`);
}

const fuera = filas.filter((r) => r[5] === 'FUERA-BOGOTI-CALI');
console.log(`\nLUGARES fuera de Bogota/Cali y no marcados virtual (${fuera.length}):`);
for (const r of fuera) console.log(`  ${r[4]}`);
