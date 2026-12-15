// cual-base.mjs -- which of my outputs is closest to the real sheet?
//
// Three candidates:
//   consensus  the 3-run vote: a field is kept only if all three runs agree
//   simple     one run, as extracted
//   mayor      the value the most runs agreed on (ties broken by the run that
//              produced a value at all)
//
// The real sheet is the yardstick. 71 rows, one per photo.

import { readFile, writeFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));

const norm = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '')
  .replace(/\s+/g, ' ').trim().toLowerCase();
const normHora = (s) => {
  const m = String(s ?? '').match(/(\d{1,2}):(\d{2})/);
  return m ? `${Number(m[1])}:${m[2]}` : '';
};

// --- the real sheet ---------------------------------------------------------
const txt = await readFile(resolve(HERE, 'golden/planilla-real.csv'), 'utf8');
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
const lines = txt.trim().split(/\r?\n/);
const H = splitCsv(lines[0], ',');
const real = lines.slice(1).map((l) => {
  const c = splitCsv(l, ',');
  return Object.fromEntries(H.map((h, i) => [h, c[i] ?? '']));
});

// --- my three candidates -----------------------------------------------------
const manifest = JSON.parse(await readFile(resolve(HERE, 'images.manifest.json'), 'utf8'));
const originalDe = new Map();
for (const img of manifest.imagenes) {
  const stem = img.file.replace(/\.[^.]+$/, '');
  try {
    originalDe.set(img.id, (await readFile(resolve(HERE, 'prepped', stem + '.src.txt'), 'utf8')).trim());
  } catch { originalDe.set(img.id, img.file); }
}

const simple = JSON.parse(await readFile(resolve(HERE, 'out-71/maestro.json'), 'utf8'));
const consensus = JSON.parse(await readFile(resolve(HERE, 'out-3x/consenso.json'), 'utf8'));

// the three runs, to take a majority
const runs = new Map();   // id -> [r1, r2, r3]
for (const f of await (await import('node:fs/promises')).readdir(resolve(HERE, 'out-3x'))) {
  const m = f.match(/^(img-\d+)\..*?\.r(\d)\.merged\.json$/);
  if (!m) continue;
  const j = JSON.parse(await readFile(resolve(HERE, 'out-3x', f), 'utf8'));
  if (!runs.has(m[1])) runs.set(m[1], []);
  runs.get(m[1]).push({
    fecha: j.sesion?.fecha?.value ?? null,
    hora: j.sesion?.hora_inicial?.value ?? null,
    lugar: j.sesion?.lugar?.value ?? null,
    instructor: j.sesion?.instructor?.value ?? null,
    total: j._conteo?.filas_llenas ?? null,
  });
}
for (const rs of runs.values()) rs.sort((a, b) => 0);

function mayor(rs, campo) {
  const conValor = rs.map((r) => r[campo]).filter((v) => v !== null && v !== undefined && v !== '');
  if (!conValor.length) return null;
  const m = new Map();
  for (const v of conValor) {
    const k = norm(v);
    if (!m.has(k)) m.set(k, { v, n: 0 });
    m.get(k).n++;
  }
  const top = [...m.values()].sort((a, b) => b.n - a.n)[0];
  // a tie: prefer the shortest value, which in practice is the one that was
  // read cleanly rather than a garbled expansion
  const empatados = [...m.values()].filter((x) => x.n === top.n);
  if (empatados.length > 1) {
    empatados.sort((a, b) => String(a.v).length - String(b.v).length);
  }
  return empatados[0].v;
}

function medir(nombre, obtener) {
  const campos = ['Fecha', 'Hora inicial', 'Lugar', 'Instructor', 'Total'];
  const acc = {};
  for (const c of campos) acc[c] = { igual: 0, difiere: 0, vacio: 0 };
  let suma = 0;
  for (const row of real) {
    const mio = obtener(row.Archivo);
    if (!mio) continue;
    suma += Number(mio.total) || 0;
    for (const c of campos) {
      const rv = c === 'Hora inicial' ? normHora(row[c]) : (c === 'Total' ? String(Number(row[c]) || 0) : norm(row[c]));
      const mv = c === 'Hora inicial' ? normHora(mio.hora) : (c === 'Total' ? String(Number(mio.total) || 0) : norm(mio[c === 'Lugar' ? 'lugar' : c === 'Instructor' ? 'instructor' : c.toLowerCase()]));
      if (mv === '') acc[c].vacio++;
      if (rv === mv) acc[c].igual++; else acc[c].difiere++;
    }
  }
  const totalCampos = real.length * campos.length;
  const totalIgual = campos.reduce((a, c) => a + acc[c].igual, 0);
  return { nombre, acc, suma, aciertos: totalIgual, totalCampos, pct: (totalIgual / totalCampos) * 100 };
}

const porIdSimple = new Map();
for (const r of simple.filas || []) {
  const orig = originalDe.get(r[1]) || r[1];
  porIdSimple.set(orig, { fecha: r[2], hora: r[3], lugar: r[4], instructor: r[5], total: r[6] });
}
const porIdConsenso = new Map();
for (const [id, p] of Object.entries(consensus)) {
  const orig = originalDe.get(id) || id;
  porIdConsenso.set(orig, {
    fecha: p.sesion?.fecha ?? null, hora: p.sesion?.hora_inicial ?? null,
    lugar: p.sesion?.lugar ?? null, instructor: p.sesion?.instructor ?? null,
    total: p._conteo?.filas_llenas ?? null,
  });
}
const porIdMayor = new Map();
for (const [id, rs] of runs) {
  const orig = originalDe.get(id) || id;
  porIdMayor.set(orig, {
    fecha: mayor(rs, 'fecha'), hora: mayor(rs, 'hora'), lugar: mayor(rs, 'lugar'),
    instructor: mayor(rs, 'instructor'), total: mayor(rs, 'total'),
  });
}

const res = [
  medir('consenso (3/3 exacto)', (n) => porIdConsenso.get(n)),
  medir('simple (1 corrida)', (n) => porIdSimple.get(n)),
  medir('mayor (voto)', (n) => porIdMayor.get(n)),
];

console.log('='.repeat(96));
console.log('CUAL BASE DE DATOS SE PARECE MAS A LA PLANILLA REAL');
console.log('='.repeat(96));
console.log(`  la planilla real suma Total = ${real.reduce((a, x) => a + (Number(x.Total) || 0), 0)}`);
console.log('');
for (const r of res) {
  console.log(`  ${r.nombre.padEnd(24)} aciertos ${String(r.aciertos).padStart(3)}/${r.totalCampos}  (${r.pct.toFixed(1)}%)   suma Total = ${r.suma}`);
  for (const c of ['Fecha', 'Hora inicial', 'Lugar', 'Instructor', 'Total']) {
    const a = r.acc[c];
    console.log(`      ${c.padEnd(14)} igual ${String(a.igual).padStart(3)}   difiere ${String(a.difiere).padStart(3)}   vacio mio ${String(a.vacio).padStart(3)}`);
  }
  console.log('');
}

// the best one, exported in the real sheet's format
const mejor = res.slice().sort((a, b) => b.pct - a.pct)[0];
console.log(`  MEJOR: ${mejor.nombre}  (${mejor.pct.toFixed(1)}%)`);
