#!/usr/bin/env node
// consensus.mjs -- agreement AFTER normalisation, and the payload built from it.
//
// String equality is the wrong metric. The three runs of one photo usually
// disagree about FORM ("24-09-2026" vs "24/09/2026", "9:00 AM" vs "9:00 A.M.",
// "AV. Villas - Mosquera" vs "Av Villas - Mosquera"), not about VALUE.
//
// Normalise first, then compare. What survives that is what the app may write
// by itself; what does not goes to the human.

import { readdir, readFile, writeFile } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { normFecha } from './fecha.mjs';

const HERE = dirname(fileURLToPath(import.meta.url));
const DIR = resolve(HERE, process.argv[2] || 'out-3x');
const OUT = resolve(HERE, process.argv[3] || 'out-3x/consenso.json');

/** Case, accent and punctuation folded. */
const plano = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '')
  .replace(/[^a-z0-9]+/gi, ' ').trim().toLowerCase();

/** Levenshtein, capped: the strings are short and the cost is irrelevant here. */
function lev(a, b) {
  if (a === b) return 0;
  if (!a.length) return b.length;
  if (!b.length) return a.length;
  let prev = Array.from({ length: b.length + 1 }, (_, i) => i);
  for (let i = 1; i <= a.length; i++) {
    const cur = [i];
    for (let j = 1; j <= b.length; j++) {
      cur[j] = Math.min(
        prev[j] + 1,
        cur[j - 1] + 1,
        prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1),
      );
    }
    prev = cur;
  }
  return prev[b.length];
}

/** Same value written differently? */
const mismoValor = (a, b) => {
  if (a === null || b === null) return a === b;
  const pa = plano(a);
  const pb = plano(b);
  if (pa === pb) return true;
  const tol = Math.max(1, Math.round(Math.max(pa.length, pb.length) * 0.2));
  return lev(pa, pb) <= tol;
};

const normHora = (s) => {
  const m = String(s ?? '').match(/(\d{1,2})\s*[:.]\s*(\d{2})/);
  return m ? `${Number(m[1])}:${m[2]}` : null;
};

const by = new Map();
for (const f of await readdir(DIR)) {
  const m = f.match(/^(img-\d+)\..*?\.r(\d)\.merged\.json$/);
  if (!m) continue;
  const j = JSON.parse(await readFile(join(DIR, f), 'utf8'));
  if (!by.has(m[1])) by.set(m[1], []);
  by.get(m[1]).push({
    r: Number(m[2]),
    total: j._conteo?.filas_llenas ?? null,
    fecha: j.sesion?.fecha?.value ?? null,
    hora: j.sesion?.hora_inicial?.value ?? null,
    lugar: j.sesion?.lugar?.value ?? null,
    instructor: j.sesion?.instructor?.value ?? null,
    sesion: j.sesion || {},
  });
}

const CAMPOS = ['total', 'fecha', 'hora', 'lugar', 'instructor'];
// The year is provably unreliable -- the model produced 2020, 2022 and 2024
// for photos taken in 2026 -- and the join coerces it to 2026 anyway. So two
// runs that agree on DAY and MONTH agree on the date that matters, even if
// they disagree on the year. Comparing the full string threw away eight photos
// whose date was actually solid.
const diaMes = (s) => {
  const v = normFecha(s).value;
  return v ? v.slice(5) : null;      // "mm-dd"
};

const coincide = {
  total: (a, b) => a === b,
  fecha: (a, b) => diaMes(a) === diaMes(b),
  hora: (a, b) => normHora(a) === normHora(b),
  lugar: mismoValor,
  instructor: mismoValor,
};

const cuenta = {};
for (const c of CAMPOS) cuenta[c] = { igual: 0, difiere: 0, ejemplos: [] };

const payload = {};
for (const [id, rs] of by) {
  rs.sort((a, b) => a.r - b.r);
  const out = { archivo: id, formulario: {}, sesion: {}, _confianza: {} };

  for (const c of CAMPOS) {
    const vals = rs.map((x) => x[c]);
    const cmp = coincide[c];
    const ok = cmp(vals[0], vals[1]) && cmp(vals[1], vals[2]);
    if (ok) {
      cuenta[c].igual++;
    } else {
      cuenta[c].difiere++;
      if (cuenta[c].ejemplos.length < 10) {
        cuenta[c].ejemplos.push(`${id}  ${vals.map((v) => (v === null ? 'null' : v)).join('  /  ')}`);
      }
    }
  }

  // build the value: use the first run, but only if all three agree
  const primera = rs[0];
  const totalOk = rs.every((x) => x.total === primera.total);
  const fechaOk = rs.every((x) => diaMes(x.fecha) === diaMes(primera.fecha));
  const horaOk = rs.every((x) => normHora(x.hora) === normHora(primera.hora));
  const lugarOk = rs.every((x) => mismoValor(x.lugar, primera.lugar));
  const instrOk = rs.every((x) => mismoValor(x.instructor, primera.instructor));

  out._conteo = totalOk
    ? { filas_llenas: primera.total, numeros: Array.from({ length: primera.total }, (_, i) => i + 1) }
    : { filas_llenas: null, numeros: [], _inestable: true };
  out.sesion = {
    fecha: fechaOk ? (normFecha(primera.fecha).value || null) : null,
    hora_inicial: horaOk ? normHora(primera.hora) : null,
    lugar: lugarOk ? primera.lugar : null,
    instructor: instrOk ? primera.instructor : null,
  };
  out._confianza = { total: totalOk, fecha: fechaOk, hora: horaOk, lugar: lugarOk, instructor: instrOk };
  payload[id] = out;
}

const n = by.size;
console.log('='.repeat(92));
console.log(`CONSENSO EN 3 REPETICIONES, normalizado  ·  ${n} fotos`);
console.log('='.repeat(92));
for (const c of CAMPOS) {
  const k = cuenta[c];
  console.log(`  ${c.padEnd(12)} coincide: ${String(k.igual).padStart(3)}/${n}  ` +
    `(${String(Math.round((k.igual / n) * 100)).padStart(3)}%)   difiere: ${String(k.difiere).padStart(3)}`);
}

console.log('\nAUN INESTABLES:');
for (const c of CAMPOS) {
  if (!cuenta[c].ejemplos.length) continue;
  console.log(`\n  ${c}:`);
  for (const e of cuenta[c].ejemplos) console.log(`    ${e}`);
}

await writeFile(OUT, JSON.stringify(payload, null, 2));
console.log(`\nconsenso -> ${OUT}`);

// what survives as trustworthy
const confiables = Object.values(payload);
const conTotal = confiables.filter((p) => p._confianza.total).length;
const conFecha = confiables.filter((p) => p._confianza.fecha).length;
const conLugar = confiables.filter((p) => p._confianza.lugar).length;
const conInstr = confiables.filter((p) => p._confianza.instructor).length;
console.log(`\n${'-'.repeat(92)}`);
console.log(`  fotos con Total confiable:    ${conTotal}/${n}`);
console.log(`  fotos con Fecha confiable:    ${conFecha}/${n}`);
console.log(`  fotos con Lugar confiable:    ${conLugar}/${n}`);
console.log(`  fotos con Instructor confiable:${conInstr}/${n}`);
console.log(`  asistentes con Total confiable: ` +
  `${confiables.filter((p) => p._confianza.total).reduce((a, p) => a + (p._conteo.filas_llenas || 0), 0)}`);