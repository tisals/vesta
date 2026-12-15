// sesame-dia.mjs -- the master for 22/09, to understand "repetida en dos sesiones".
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
  const raw = await readFile(file, 'utf8');
  const lines = raw.trim().split(/\r?\n/);
  const H = splitCsv(lines[0], d);
  return lines.slice(1).map((l) => {
    const c = splitCsv(l, d);
    return Object.fromEntries(H.map((h, i) => [h, c[i] ?? '']));
  });
}

const P = await readCsv(resolve(G, 'MiAsitenciaBRP - Programaciones.csv'));
const LG = await readCsv(resolve(G, 'MiAsitenciaBRP - Lugares.csv'));
const lm = new Map(LG.map((x) => [x.id, x.Area_oficina]));

const dia = process.argv[2] || '22/09/2026';
const delDia = P.filter((x) => {
  const f = x.fecha.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
  if (!f) return false;
  const iso = `${f[3]}-${String(f[2]).padStart(2, '0')}-${String(f[1]).padStart(2, '0')}`;
  return iso === dia;
});

console.log(`PROGRAMACIONES DEL ${dia}`);
console.log('-'.repeat(96));
for (const p of delDia) {
  console.log(`  ${p.id.padEnd(10)} ${String(p.Hora_Inicio).slice(0, 5).padEnd(6)} ` +
    `${String(lm.get(p.id_lugar) || p.id_lugar).padEnd(26)} psic=${String(p.psicologo).padEnd(11)} estado=${p.Estado}`);
}

console.log('\nMISMO dia + hora + psicologo, dos o mas sedes:');
const g = new Map();
for (const p of delDia) {
  const k = `${String(p.Hora_Inicio).slice(0, 5)} psic=${p.psicologo}`;
  if (!g.has(k)) g.set(k, []);
  g.get(k).push(`${p.id} ${lm.get(p.id_lugar) || p.id_lugar}`);
}
letFound:
for (const [k, v] of g) {
  if (v.length > 1) console.log(`  ${k}  ->  ${v.join('   |   ')}`);
}
if (![...g.values()].some((v) => v.length > 1)) console.log('  (ninguno)');

console.log('\nEl MISMO dia, hora y psicologo en DISTINTA evaluacion:');
const todas = P.filter((x) => {
  const f = x.fecha.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/);
  if (!f) return false;
  return `${f[3]}-${String(f[2]).padStart(2, '0')}-${String(f[1]).padStart(2, '0')}` === dia;
});
const g2 = new Map();
for (const p of todas) {
  const k = `${String(p.Hora_Inicio).slice(0, 5)} psic=${p.psicologo}`;
  if (!g2.has(k)) g2.set(k, []);
  g2.get(k).push(`${p.id} [${p.id_evaluacion}] ${lm.get(p.id_lugar) || p.id_lugar}`);
}
for (const [k, v] of g2) {
  if (v.length > 1) console.log(`  ${k}  ->  ${v.join('   |   ')}`);
}
