#!/usr/bin/env node
// generar-informe.mjs -- EL INFORME. Overdue, so it comes first.
//
// One row per programacion of the evaluation: when, where, who, how many
// people, and WHICH branches the photos came from. For a virtual session the
// branches are the interesting part -- that is what "el informe de todas estas
// oficinas" means: which offices sent people to which session.
//
// Also a second view: the offices, with how many sessions and how many people
// each one contributed.

import { readFile, writeFile } from 'node:fs/promises';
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
  const lines = raw.split(/\r?\n/).filter((l) => l.trim());
  const H = splitCsv(lines[0], d);
  return lines.slice(1).map((l) => {
    const c = splitCsv(l, d);
    return Object.fromEntries(H.map((h, i) => [h, c[i] ?? '']));
  });
}

const EVAL = '8f90ad9f';
const prog = await readCsv(resolve(G, 'MiAsitenciaBRP - Programaciones.csv'));
const lug = await readCsv(resolve(G, 'MiAsitenciaBRP - Lugares.csv'));
const prov = await readCsv(resolve(G, 'MiAsitenciaBRP - Proveedores.csv'), ',');
const asis = await readCsv(resolve(G, 'MiAsitenciaBRP - Asistencias.csv'));
const registro = JSON.parse(await readFile(resolve(HERE, 'out-71/registro.json'), 'utf8'));

const lugarPorId = new Map(lug.map((l) => [l.id, l]));
const provPorTel = new Map(prov.map((p) => [String(p.Telefono || '').replace(/\D/g, ''), p.nombre]));
const conAsistencia = new Set(asis.map((a) => a.Id_programacion));

const mias = prog.filter((p) => (p.id_evaluacion || '').toLowerCase() === EVAL);
const porProg = new Map();
for (const r of registro.registro) {
  if (!r.idProgramacion) continue;
  if (!porProg.has(r.idProgramacion)) porProg.set(r.idProgramacion, []);
  porProg.get(r.idProgramacion).push(r);
}

const esc = (v) => { const s = v === null || v === undefined ? '' : String(v); return /[;"\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s; };

const filas = [];
const porOficina = new Map();

for (const p of mias) {
  const rs = porProg.get(p.id) || [];
  const lugar = lugarPorId.get(p.id_lugar);
  const nombreLugar = lugar?.Area_oficina || p.id_lugar;
  const total = rs.reduce((a, r) => a + (Number(r.total) || 0), 0);
  const revisar = rs.filter((r) => r.veredicto === 'REVISAR').length;
  const sucursales = [...new Set(rs.map((r) => r.lugar).filter(Boolean))];
  const offices = [...new Set(sucursales.map((s) => String(s).trim()))];

  // The office of the SESSION is not the office of the PEOPLE. A virtual
  // session at AvVillas-virtual draws people from six branches, and the
  // report is about those branches.
  const esVirtual = norm(nombreLugar).includes('virtual');
  const estado = p.Estado;
  const pendiente = (estado === '6' || estado === '7') && !conAsistencia.has(p.id);

  let accion = 'ok';
  if (pendiente && rs.length) accion = 'CARGAR ASISTENCIA';
  else if (pendiente) accion = 'BUSCAR FOTO';
  else if (!conAsistencia.has(p.id) && rs.length) accion = 'revisar';

  filas.push([
    p.id,
    p.fecha,
    (String(p.Hora_Inicio || '').match(/^(\d{1,2}:\d{2})/) || ['', ''])[1],
    estado,
    nombreLugar,
    esVirtual ? 'virtual' : 'presencial',
    provPorTel.get(String(p.psicologo || '').replace(/\D/g, '')) || p.psicologo || '',
    rs.length,
    total,
    revisar,
    accion,
    conAsistencia.has(p.id) ? 'si' : 'NO',
    offices.join(' · '),
  ]);

  for (const o of offices) {
    if (!porOficina.has(o)) porOficina.set(o, { sesiones: new Set(), asistentes: 0, fotos: 0 });
    const e = porOficina.get(o);
    e.sesiones.add(p.id);
    for (const r of rs) {
      if (String(r.lugar || '').trim() === o) { e.asistentes += Number(r.total) || 0; e.fotos++; }
    }
  }
}

const HEAD = ['idProgramacion', 'fecha', 'hora', 'estado', 'sede', 'modalidad', 'psicologo',
  'fotos', 'total', 'aRevisar', 'accion', 'asistenciaCargada', 'sucursalesQueEnviaron'];
filas.sort((a, b) => {
  const o = { 'CARGAR ASISTENCIA': 0, 'BUSCAR FOTO': 1, revisar: 2, ok: 3 };
  const d = (o[a[10]] ?? 9) - (o[b[10]] ?? 9);
  return d !== 0 ? d : String(a[1]).localeCompare(String(b[1]));
});
await writeFile(resolve(HERE, 'out-71/informe-programaciones.csv'),
  [HEAD.join(';'), ...filas.map((r) => r.map(esc).join(';'))].join('\n'), 'utf8');

// --- por oficina -------------------------------------------------------------
const HEAD_OF = ['sucursal', 'sesiones', 'fotos', 'asistentes'];
const filasOf = [...porOficina.entries()]
  .map(([o, e]) => [o, e.sesiones.size, e.fotos, e.asistentes])
  .sort((a, b) => b[3] - a[3]);
await writeFile(resolve(HERE, 'out-71/informe-oficinas.csv'),
  [HEAD_OF.join(';'), ...filasOf.map((r) => r.map(esc).join(';'))].join('\n'), 'utf8');

// --- version legible ---------------------------------------------------------
const porAccion = (a) => filas.filter((r) => r[10] === a);
const totalSesiones = filas.length;
const totalAsistentes = filas.reduce((a, r) => a + r[8], 0);

const md = [];
md.push('# Informe de programaciones — evaluacion ' + EVAL);
md.push('');
md.push(`Generado: ${new Date().toLocaleString('es-CO')}`);
md.push('');
md.push('## Resumen');
md.push('');
md.push(`- Programaciones de la evaluacion: **${totalSesiones}**`);
md.push(`- Asistentes respaldados por foto: **${totalAsistentes}**`);
md.push(`- Con foto lista para cargar: **${porAccion('CARGAR ASISTENCIA').length}**`);
md.push(`- Sin foto, hay que conseguirla: **${porAccion('BUSCAR FOTO').length}**`);
md.push(`- Ya tiene asistencia cargada: **${filas.filter((r) => r[11] === 'si').length}**`);
md.push('');
md.push('## Programaciones con foto lista para cargar');
md.push('');
md.push('| idProgramacion | fecha | hora | sede | psicologo | fotos | asistentes | sucursales |');
md.push('|---|---|---|---|---|---|---|---|');
for (const r of porAccion('CARGAR ASISTENCIA')) {
  md.push(`| ${r[0]} | ${r[1]} | ${r[2]} | ${r[4]} | ${r[6]} | ${r[7]} | ${r[8]} | ${r[12] || '—'} |`);
}
md.push('');
md.push('## Sin foto: hay que conseguirla');
md.push('');
md.push('| idProgramacion | fecha | hora | sede | psicologo | estado |');
md.push('|---|---|---|---|---|---|');
for (const r of porAccion('BUSCAR FOTO')) {
  md.push(`| ${r[0]} | ${r[1]} | ${r[2]} | ${r[4]} | ${r[6]} | ${r[3]} |`);
}
md.push('');
md.push('## Oficinas que enviaron gente');
md.push('');
md.push('| sucursal | sesiones | fotos | asistentes |');
md.push('|---|---|---|---|');
for (const r of filasOf) md.push(`| ${r[0]} | ${r[1]} | ${r[2]} | ${r[3]} |`);
md.push('');
await writeFile(resolve(HERE, 'out-71/informe.md'), md.join('\n'), 'utf8');

console.log(`informe-programaciones.csv  ${filas.length} programaciones`);
console.log(`informe-oficinas.csv        ${filasOf.length} sucursales`);
console.log(`informe.md                  version legible`);
console.log('');
console.log(`  CARGAR ASISTENCIA  ${porAccion('CARGAR ASISTENCIA').length}`);
console.log(`  BUSCAR FOTO        ${porAccion('BUSCAR FOTO').length}`);
console.log(`  ya tiene asistencia ${filas.filter((r) => r[11] === 'si').length}`);
console.log(`  asistentes respaldados por foto: ${totalAsistentes}`);

function norm(s) {
  return String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
}
