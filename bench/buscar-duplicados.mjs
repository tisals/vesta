// buscar-duplicados.mjs -- where is a photo counted twice?

import { readFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));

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

const txt = await readFile(resolve(HERE, 'golden/planilla-real.csv'), 'utf8');
const lines = txt.trim().split(/\r?\n/);
const H = splitCsv(lines[0], ',');
const real = lines.slice(1).map((l) => {
  const c = splitCsv(l, ',');
  return Object.fromEntries(H.map((h, i) => [h, c[i] ?? '']));
});

console.log('='.repeat(88));
console.log('LA PLANILLA REAL: nombres repetidos');
console.log('='.repeat(88));
const cuenta = new Map();
for (const r of real) cuenta.set(r.Archivo, (cuenta.get(r.Archivo) || 0) + 1);
const rep = [...cuenta.entries()].filter(([, n]) => n > 1);
console.log(`  filas: ${real.length}   nombres distintos: ${cuenta.size}`);
if (!rep.length) console.log('  ningun nombre repetido');
for (const [n, c] of rep) {
  console.log(`  ${c}x  ${n}`);
  for (const r of real.filter((x) => x.Archivo === n)) {
    console.log(`      fecha=${r.Fecha} hora=${r['Hora inicial']} lugar=${r.Lugar} inst=${r.Instructor} total=${r.Total}`);
  }
}

const registro = JSON.parse(await readFile(resolve(HERE, 'out-71/registro.json'), 'utf8'));
console.log('\n' + '='.repeat(88));
console.log('MIS DATOS: la foto 18.25.14 y sus vecinas');
console.log('='.repeat(88));
const manifest = JSON.parse(await readFile(resolve(HERE, 'images.manifest.json'), 'utf8'));
const originalDe = new Map();
for (const img of manifest.imagenes) {
  const stem = img.file.replace(/\.[^.]+$/, '');
  try { originalDe.set(img.id, (await readFile(resolve(HERE, 'prepped', stem + '.src.txt'), 'utf8')).trim()); }
  catch { originalDe.set(img.id, img.file); }
}
for (const r of registro.registro) {
  const orig = originalDe.get(r.archivo) || r.archivo;
  if (orig.includes('18.25.14') || r.fecha === '22/09/2026' || (r.instructor || '').toLowerCase().includes('claudia')) {
    console.log(`  ${r.archivo}  ${orig.slice(0, 46)}`);
    console.log(`      prog=${r.idProgramacion || '-'}  fecha=${r.fecha} hora=${r.hora} lugar=${r.lugar}`);
    console.log(`      total=${r.total}  veredicto=${r.veredicto}  inst="${r.instructor}"  psicologo="${r.psicologo}"`);
  }
}
