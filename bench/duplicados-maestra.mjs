// duplicados-maestra.mjs -- the operator said a photo is "repetida en dos
// sesiones". Check the master for the same id, and for two rows that are the
// same session with different places.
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
const L = await readCsv(resolve(G, 'MiAsitenciaBRP - Lugares.csv'));
const lm = new Map(L.map((x) => [x.id, x.Area_oficina]));

const porId = new Map();
for (const p of P) {
  if (!porId.has(p.id)) porId.set(p.id, []);
  porId.get(p.id).push(p);
}
const idsRepetidos = [...porId.entries()].filter(([, v]) => v.length > 1);
console.log(`programaciones: ${P.length}   ids distintos: ${porId.size}`);
console.log(`ids repetidos: ${idsRepetidos.length}`);
for (const [id, v] of idsRepetidos.slice(0, 10)) {
  console.log(`  ${id} x${v.length}`);
  for (const p of v) console.log(`      ${p.fecha} ${String(p.Hora_Inicio).slice(0, 5)} ${lm.get(p.id_lugar) || p.id_lugar} psic=${p.psicologo} eval=${p.id_evaluacion} estado=${p.Estado}`);
}

// same date+hour+psychologist, different place -> the same session twice
console.log('\nMISMA fecha+hora+psicologo, dos o mas sedes:');
const g = new Map();
for (const p of P) {
  const k = `${p.fecha}|${String(p.Hora_Inicio).slice(0, 5)}|${p.psicologo}|${p.id_evaluacion}`;
  if (!g.has(k)) g.set(k, []);
  g.get(k).push(p);
}
let n = 0;
for (const [k, v] of g) {
  if (v.length > 1) {
    n++;
    if (n <= 12) {
      console.log(`  ${k}`);
      for (const p of v) console.log(`      ${p.id}  ${lm.get(p.id_lugar) || p.id_lugar}  estado=${p.Estado}`);
    }
  }
}
console.log(`  total grupos con la misma sesion en varias sedes: ${n}`);

// which place does the programacion 'dd2bc1b2' carry, and how many rows share its id_lugar?
const dd = P.find((p) => p.id === 'dd2bc1b2');
if (dd) {
  console.log(`\ndd2bc1b2 -> id_lugar=${dd.id_lugar}  Area="${lm.get(dd.id_lugar)}"  filas con ese id: ${P.filter((p) => p.id_lugar === dd.id_lugar).length}`);
}
