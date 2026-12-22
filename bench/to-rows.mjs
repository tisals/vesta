#!/usr/bin/env node
// to-rows.mjs — turn an extraction into the exact two rows the spreadsheet wants.
//
// Destination schema (client-defined):
//
//   Maestro   fecha · hora · lugar · instructor · total_pruebas     (1 row per session)
//   Detalle   Numero · nombre · Documento · cargo · [firma] · [correo] · Forma
//                      ^ firma and correo are never written — not representable
//                        and unreadable respectively
//
// This file produces both:
//   review  — structured, with confidence + note per field, for the operator table
//   rows    — 2D arrays, exactly what sheets.values.append expects
//
// And it enforces the rule the whole design exists for: **it refuses to emit a
// write payload while any critical field is unresolved.** A wrong cedula in a
// legal record is worse than an empty cell a human fills in three seconds, so
// the code does not get a vote about whether the operator had time.

import { readFile, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';

function arg(flag, fallback) {
  const i = process.argv.indexOf(flag);
  return i !== -1 && process.argv[i + 1] ? process.argv[i + 1] : fallback;
}

const MERGED = arg('--merged');
if (!MERGED) {
  console.error('usage: node to-rows.mjs --merged <merged.json> [--out <file>] [--allow-unresolved]');
  process.exit(2);
}
const ALLOW = process.argv.includes('--allow-unresolved');

const doc = JSON.parse(await readFile(resolve(MERGED), 'utf8'));

// Optional: agreement across repeated runs of the same photo. This catches the
// errors the model has no idea it made -- if it flips between readings, the
// value is unstable even when it claimed "alta".
const CONSENSUS = arg('--consensus', '');
let consensus = null;
if (CONSENSUS) {
  try {
    const c = JSON.parse(await readFile(resolve(CONSENSUS), 'utf8'));
    consensus = c.images?.[doc.archivo]?.fields || null;
    if (consensus) {
      const n = Object.values(consensus).filter((f) => f.agreement !== 'unanime').length;
      console.log(`consensus: ${n} campo(s) inestables entre corridas -> forzados a revision`);
    }
  } catch (e) {
    console.warn(`no se pudo leer --consensus (${e.message}); se sigue sin el`);
  }
}

//Agreement states, worst first. Anything that is not unanimous goes to review,
// and a disputed identity field is treated as unread rather than guessed.
const AGREE_LEVEL = {
  disputado: 'bloqueante',
  intermitente: 'bloqueante',
  mayoria: 'revisar',
  'todos-vacios': 'aviso',
};
const agree = (p) => consensus?.[p]?.agreement || null;
const agreeNote = (p) => {
  const f = consensus?.[p];
  return f?.distinct ? `variantes: ${JSON.stringify(f.distinct)}` : '';
};

const val = (o, k) => (o && o[k] ? o[k].value : null);
const conf = (o, k) => (o && o[k] ? o[k].confidence : null);
const note = (o, k) => (o && o[k] ? o[k].note || '' : '');

const issues = [];
const flag = (level, where, msg) => issues.push({ level, where, msg });

// --- Maestro -----------------------------------------------------------------
const s = doc.sesion || {};
const conteo = doc._conteo || {};

// total_pruebas <- filas_llenas. This is the single assumption in the mapping:
// the client calls it "total pruebas" and the operator asked for "el total de
// registros" on the sheet. If it turns out to mean something else, this is the
// one line to change.
const total = Number.isFinite(conteo.filas_llenas) ? conteo.filas_llenas : null;

const maestro = {
  fecha: val(s, 'fecha'),
  hora: val(s, 'hora_inicial'),
  lugar: val(s, 'lugar'),
  instructor: val(s, 'instructor'),
  total_pruebas: total,
};

for (const [k, v] of Object.entries(maestro)) {
  if (v === null || v === '') flag('bloqueante', `maestro.${k}`, 'vacio — no se puede escribir la fila');
}

// The stage-1 count is the one number the operator needs first, and it is also
// the cheapest call in the pipeline -- so check it is stable across runs.
{
  const p = 'conteo.filas_llenas';
  const a = agree(p);
  if (a && a !== 'unanime') flag(AGREE_LEVEL[a] || 'revisar', `maestro.total_pruebas`,
    `conteo inestable entre corridas (${a}) ${agreeNote(p)}`);
}

if (total !== null && Array.isArray(doc.asistentes) && doc.asistentes.length
  && total !== doc.asistentes.length) {
  flag('aviso', 'maestro.total_pruebas',
    `la etapa 1 conto ${total} filas pero la etapa 3 devolvio ${doc.asistentes.length}`);
}

// --- Detalle -----------------------------------------------------------------
const DET_COLS = ['No.', 'nombre', 'Documento', 'cargo', 'Forma'];

const detalle = (doc.asistentes || []).map((a, i) => {
  const num = Number.isFinite(Number(a.no)) ? Number(a.no) : i + 1;

  const documento = val(a, 'documento');
  const nombre = val(a, 'nombre');

  if (documento === null) {
    flag('bloqueante', `detalle[${num}].documento`, `sin leer${note(a, 'documento') ? ` — ${note(a, 'documento')}` : ''}`);
  } else if (!/^\d+$/.test(String(documento).trim())) {
    flag('bloqueante', `detalle[${num}].documento`,
      `no es solo digitos: "${documento}"${note(a, 'documento') ? ` — ${note(a, 'documento')}` : ''}`);
  } else if (String(documento).length < 6) {
    // Not fatal: the form really does carry short numbers. But say so out loud.
    flag('aviso', `detalle[${num}].documento`, `solo ${String(documento).length} digitos`);
  }

  if (nombre === null) flag('bloqueante', `detalle[${num}].nombre`, 'sin leer');

  // Unstable across runs is treated the same as unread for identity fields:
  // we would rather hand the operator an empty cell than a coin flip.
  for (const f of ['nombre', 'documento', 'cargo', 'forma']) {
    const p = `asistentes[${num}].${f}`;
    const a = agree(p);
    const level = a ? (AGREE_LEVEL[a] || 'revisar') : null;
    if (!level) continue;
    const identity = f === 'nombre' || f === 'documento';
    const eff = level === 'bloqueante' && identity ? 'bloqueante' : (level === 'bloqueante' ? 'revisar' : level);
    flag(eff, p, `inestable entre corridas (${a}) ${agreeNote(p)}`.trim());
  }

  for (const f of ['nombre', 'documento', 'cargo', 'forma']) {
    if (conf(a, f) === 'baja') {
      flag('revisar', `detalle[${num}].${f}`, `confianza baja — ${note(a, f) || 'sin nota'}`);
    }
  }

  return {
    No: num,
    nombre,
    Documento: documento,
    cargo: val(a, 'cargo'),
    Forma: val(a, 'forma'),
    _conf: { nombre: conf(a, 'nombre'), documento: conf(a, 'documento'),
      cargo: conf(a, 'cargo'), forma: conf(a, 'forma') },
    _notes: Object.fromEntries(
      ['nombre', 'documento', 'cargo', 'forma']
        .filter((f) => note(a, f)).map((f) => [f, note(a, f)]),
    ),
  };
});

// --- gate --------------------------------------------------------------------
const blocking = issues.filter((i) => i.level === 'bloqueante');
const writable = blocking.length === 0;

const payload = {
  archivo: doc.archivo,
  generado: new Date().toISOString(),
  writable,
  motivo_bloqueo: blocking.map((b) => `${b.where}: ${b.msg}`),
  hojas: {
    Maestro: { columnas: ['fecha', 'hora', 'lugar', 'instructor', 'total_pruebas'],
      rows: [[maestro.fecha, maestro.hora, maestro.lugar, maestro.instructor, maestro.total_pruebas]] },
    Detalle: { columnas: DET_COLS, rows: detalle.map((d) => [d.No, d.nombre, d.Documento, d.cargo, d.Forma]) },
  },
  review: { maestro, detalle },
  issues,
};

// --- report ------------------------------------------------------------------
const mark = writable ? 'ESCRIBIBLE' : 'BLOQUEADO';
console.log(`\n${'='.repeat(78)}\n${doc.archivo}  ->  ${mark}\n${'='.repeat(78)}`);
console.log('\nMAESTRO  (1 fila)');
console.log(`  fecha ........... ${maestro.fecha ?? '(vacio)'}`);
console.log(`  hora ............ ${maestro.hora ?? '(vacio)'}`);
console.log(`  lugar ........... ${maestro.lugar ?? '(vacio)'}`);
console.log(`  instructor ...... ${maestro.instructor ?? '(vacio)'}`);
console.log(`  total_pruebas ... ${maestro.total_pruebas ?? '(vacio)'}`);
console.log(`\nDETALLE  (${detalle.length} filas)  No. | nombre | Documento | cargo | Forma`);
for (const d of detalle) {
  console.log(
    `  ${String(d.No).padStart(3)} | ${String(d.nombre ?? '-').padEnd(24).slice(0, 24)} | ` +
    `${String(d.Documento ?? '—').padEnd(12)} | ${String(d.cargo ?? '-').padEnd(14).slice(0, 14)} | ` +
    `${String(d.Forma ?? '-').padEnd(4)} | ${Object.entries(d._conf)
      .filter(([, v]) => v !== 'alta').map(([k, v]) => `${k}:${v}`).join(' ') || ''}`,
  );
}

if (issues.length) {
  console.log(`\nHALLAZGOS (${issues.length})`);
  for (const i of issues) console.log(`  [${i.level.padEnd(9)}] ${i.where.padEnd(26)} ${i.msg}`);
} else {
  console.log('\nHALLAZGOS  ninguno');
}

console.log(
  writable
    ? '\n-> payload listo. Todo campo critico esta resuelto.\n'
    : `\n-> NO se escribe todavia. ${blocking.length} campo(s) critico(s) sin resolver.\n` +
      `   El operador los completa en la tabla de revision y se vuelve a correr.\n`,
);

const out = arg('--out');
if (out) { await writeFile(resolve(out), JSON.stringify(payload, null, 2)); console.log(`payload -> ${out}`); }

if (!writable && !ALLOW) process.exitCode = 1;