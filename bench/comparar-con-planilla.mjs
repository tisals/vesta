// comparar-con-planilla.mjs -- my output against the REAL sheet.
//
// The published sheet is the output from yesterday and the format the operator
// says is right: ONE ROW PER PHOTO. It is 71 rows, so it is also the ground
// truth for every field.
//
//   2PACX-1vSAa9LP4UBv28-d-CMNcR09hw1_WM9fCmnh6Kx52rUjZ_kXX3ekTu8qlRKiIAV2h2Rp3eM2PljOrGq0

import { readFile, writeFile } from 'node:fs/promises';
import { dirname, resolve, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const PUB = '2PACX-1vSAa9LP4UBv28-d-CMNcR09hw1_WM9fCmnh6Kx52rUjZ_kXX3ekTu8qlRKiIAV2h2Rp3eM2PljOrGq0';

// 1. the real sheet
const r = await fetch(`https://docs.google.com/spreadsheets/d/e/${PUB}/pub?gid=0&single=true&output=csv`);
const txt = await r.text();
await writeFile(resolve(HERE, 'golden/planilla-real.csv'), txt, 'utf8');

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

// 2. my output
const registro = JSON.parse(await readFile(resolve(HERE, 'out-71/registro.json'), 'utf8'));

// 3. the map from my id to the ORIGINAL file name
const manifest = JSON.parse(await readFile(resolve(HERE, 'images.manifest.json'), 'utf8'));
const originalDe = new Map();
for (const img of manifest.imagenes) {
  const stem = img.file.replace(/\.[^.]+$/, '');
  try {
    const s = await readFile(resolve(HERE, 'prepped', stem + '.src.txt'), 'utf8');
    originalDe.set(img.id, s.trim());
  } catch {
    originalDe.set(img.id, img.file);
  }
}
const mioPorNombre = new Map();
for (const r2 of registro.registro) {
  const orig = originalDe.get(r2.archivo) || r2.archivo;
  mioPorNombre.set(orig, r2);
}

// 4. compare
const norm = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '')
  .replace(/\s+/g, ' ').trim().toLowerCase();
const normHora = (s) => {
  const m = String(s ?? '').match(/(\d{1,2}):(\d{2})/);
  return m ? `${Number(m[1])}:${m[2]}` : '';
};

const campos = ['Fecha', 'Hora inicial', 'Lugar', 'Instructor', 'Total'];
const res = {};
for (const c of campos) res[c] = { igual: 0, difiere: 0, vacioReal: 0, vacioMio: 0 };
const detalle = [];

for (const row of real) {
  const nombre = row.Archivo;
  const mio = mioPorNombre.get(nombre);
  if (!mio) { detalle.push({ nombre, campo: '(sin fila propia)', real: '—', mio: '—' }); continue; }

  for (const c of campos) {
    const rv = c === 'Hora inicial' ? normHora(row[c]) : (c === 'Total' ? String(Number(row[c]) || 0) : norm(row[c]));
    const mv = c === 'Hora inicial' ? normHora(mio[c === 'Hora inicial' ? 'hora' : c]) : (c === 'Total' ? String(Number(mio.total) || 0) : norm(mio[c === 'Lugar' ? 'lugar' : c === 'Instructor' ? 'instructor' : c.toLowerCase()]));
    if (rv === '' ) { res[c].vacioReal++; }
    else if (mv === '') { res[c].vacioMio++; }
    if (rv === mv) res[c].igual++;
    else {
      res[c].difiere++;
      detalle.push({ nombre: nombre.slice(0, 34), campo: c, real: row[c], mio: c === 'Total' ? mio.total : (c === 'Hora inicial' ? mio.hora : mio[c === 'Lugar' ? 'lugar' : c === 'Instructor' ? 'instructor' : c.toLowerCase()]) });
    }
  }
}

console.log('='.repeat(92));
console.log('MI SALIDA  vs  LA PLANILLA REAL (71 filas, una por foto)');
console.log('='.repeat(92));
console.log(`  filas en la planilla: ${real.length}`);
console.log(`  suma Total planilla:   ${real.reduce((a, x) => a + (Number(x.Total) || 0), 0)}`);
console.log(`  suma Total mia:        ${registro.registro.reduce((a, x) => a + (Number(x.total) || 0), 0)}`);
console.log(`  filas donde NO tengo la foto: ${detalle.filter((d) => d.campo === '(sin fila propia)').length}`);
console.log('');
console.log('  campo            igual    difiere   (vacias: real / mio)');
for (const c of campos) {
  const s = res[c];
  console.log(`  ${c.padEnd(16)}${String(s.igual).padStart(3)}      ${String(s.difiere).padStart(3)}      (${s.vacioReal} / ${s.vacioMio})`);
}

console.log('\n  DIFERENCIAS (primeras 30):');
for (const d of detalle.slice(0, 30)) {
  console.log(`  ${d.nombre.padEnd(36)} ${d.campo.padEnd(14)} real="${d.real}"  mio="${d.mio}"`);
}
await writeFile(resolve(HERE, 'out-71/diferencias-planilla.json'), JSON.stringify(detalle, null, 2), 'utf8');
console.log(`\n  detalle completo -> out-71/diferencias-planilla.json (${detalle.length} diferencias)`);