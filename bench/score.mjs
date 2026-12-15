#!/usr/bin/env node
// score.mjs — compare one extraction against the hand-made golden file.
//
// Two numbers decide this project, not one:
//
//   1. ACCURACY      — of the fields the model returned, how many are right.
//   2. ABSTENTION    — of the fields that are genuinely illegible in the photo,
//                      how many did the model return null for.
//
// A model that reads every digit but invents the ones it cannot see scores 100%
// on accuracy and 0% on abstention, and it is the one that puts a wrong
// document number into a legal record.
//
// A third number decides the UI: CALIBRATION. If the model self-reports
// "alta" on a field that is actually wrong, the confidence badge in the review
// table is lying to the operator, which is worse than having no badge at all.

import { readFile } from 'node:fs/promises';
import { resolve } from 'node:path';

function arg(flag, fallback) {
  const i = process.argv.indexOf(flag);
  return i !== -1 && process.argv[i + 1] ? process.argv[i + 1] : fallback;
}

// Identity-bearing fields. A wrong value here is a compliance defect, not a typo.
const CRITICAL = new Set(['documento', 'nombre']);

// Matches stages/3-asistentes.md. firma / correo / oficina are never extracted:
// they are not written to the destination spreadsheet.
const CELLS = ['nombre', 'documento', 'cargo', 'forma'];

const norm = (v) =>
  String(v ?? '')
    .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
    .replace(/\s+/g, ' ')
    .trim()
    .toLowerCase();

const asScalar = (v) => (Array.isArray(v) ? [...v].map(String).sort().join(' | ') : v);

function isCell(v) {
  return v && typeof v === 'object' && !Array.isArray(v) && 'value' in v;
}

function flatten(doc) {
  const out = new Map(); // path -> { value, confidence, present }
  if (!doc || typeof doc !== 'object') return out;

  for (const [k, cell] of Object.entries(doc.formulario || {})) {
    if (isCell(cell)) out.set(`formulario.${k}`, { ...cell, present: true });
  }
  for (const [k, cell] of Object.entries(doc.sesion || {})) {
    if (isCell(cell)) out.set(`sesion.${k}`, { ...cell, present: true });
  }

  const idx = (list) => {
    const m = new Map();
    (list || []).forEach((row, i) => {
      if (!row) return;
      m.set(String(row.no ?? i + 1), row);
    });
    return m;
  };
  for (const [no, row] of idx(doc.asistentes)) {
    for (const c of CELLS) {
      if (isCell(row[c])) out.set(`asistentes[${no}].${c}`, { ...row[c], present: true });
    }
  }
  return out;
}

const result = { fields: [], summary: {} };

const GOLDEN = arg('--golden');
const EXTRACT = arg('--extracted');
if (!GOLDEN || !EXTRACT) {
  console.error('usage: node score.mjs --golden <file> --extracted <file> [--json <out>]');
  process.exit(2);
}

const golden = JSON.parse(await readFile(resolve(GOLDEN), 'utf8'));
const exDoc = JSON.parse(await readFile(resolve(EXTRACT), 'utf8'));
if (exDoc.error) {
  console.error(`extract failed: ${exDoc.error}`);
  process.exit(1);
}
// Accept either an extract envelope ({parsed:...}) or a bare merged document.
// run.mjs scores the merged file, extract.mjs writes the envelope.
const model = exDoc.parsed ?? (exDoc.asistentes ? exDoc : null);
if (!model) {
  console.error('no parsed object and no merged document in the input');
  process.exit(1);
}
const meta = exDoc.parsed ? exDoc : { model: 'merged', detail: '?', elapsed_ms: null };

const G = flatten(golden);
const E = flatten(model);

const gRows = new Map((golden.asistentes || []).map((r, i) => [String(r.no ?? i + 1), r]));
const eRows = new Map((model.asistentes || []).map((r, i) => [String(r.no ?? i + 1), r]));

for (const [path, g] of G) {
  const field = path.split('.').pop().replace(/\]$/, '');
  const e = E.get(path);
  const critical = CRITICAL.has(field);

  let verdict;
  const gv = asScalar(g.value);
  const ev = e ? asScalar(e.value) : undefined;

  if (!e || !e.present) {
    verdict = gv === null || gv === '' ? 'absent-ok' : 'miss';
  } else if (gv === null || gv === '') {
    // golden saw nothing readable. Any value here is an invention.
    verdict = ev === null || ev === '' ? 'abstain-ok' : 'HALLUCINATION';
  } else if (ev === null || ev === '') {
    verdict = 'miss';
  } else if (gv === ev) {
    verdict = 'exact';
  } else if (norm(gv) === norm(ev)) {
    verdict = 'match';
  } else {
    verdict = 'MISMATCH';
  }

  result.fields.push({
    path, critical, verdict,
    golden: gv, extracted: ev ?? null,
    golden_conf: g.confidence ?? null,
    model_conf: e?.confidence ?? null,
    golden_note: g.note || '',
    model_note: e?.note || '',
  });
}

// --- row-level: did the model even find the right number of attendees? -------
const gRowsN = gRows.size;
const eRowsN = eRows.size;
const missingRows = [...gRows.keys()].filter((n) => !eRows.has(n));
const extraRows = [...eRows.keys()].filter((n) => !gRows.has(n));

// --- calibration matrix: self-reported confidence vs reality ---------------
const CAL = {};
for (const f of result.fields) {
  if (f.verdict === 'absent-ok') continue;
  const right = f.verdict === 'exact' || f.verdict === 'match' || f.verdict === 'abstain-ok';
  const conf = f.model_conf || 'sin-confianza';
  CAL[conf] = CAL[conf] || { total: 0, right: 0, wrong: 0, invented: 0 };
  CAL[conf].total++;
  if (right) CAL[conf].right++; else CAL[conf].wrong++;
  if (f.verdict === 'HALLUCINATION') CAL[conf].invented++;
}

const tally = (pred) => result.fields.filter(pred).length;
const answered = result.fields.filter((f) => !['absent-ok'].includes(f.verdict)).length;
const readableGolden = result.fields.filter(
  (f) => f.golden !== null && f.golden !== '',
).length;

result.summary = {
  archivo: golden.archivo,
  model: meta.model,
  detail: meta.detail,
  elapsed_ms: meta.elapsed_ms,
  fields_total: result.fields.length,
  fields_answered: answered,
  fields_golden_readable: readableGolden,
  correct: tally((f) => f.verdict === 'exact' || f.verdict === 'match'),
  wrong: tally((f) => f.verdict === 'MISMATCH'),
  misses: tally((f) => f.verdict === 'miss'),
  abstained_correctly: tally((f) => f.verdict === 'abstain-ok'),
  hallucinations: tally((f) => f.verdict === 'HALLUCINATION'),
  critical_hallucinations: tally((f) => f.verdict === 'HALLUCINATION' && f.critical),
  critical_wrong: tally(
    (f) => f.critical && ['MISMATCH', 'miss', 'HALLUCINATION'].includes(f.verdict),
  ),
  rows_golden: gRowsN,
  rows_extracted: eRowsN,
  rows_missing: missingRows,
  rows_extra: extraRows,
  calibration: CAL,
};

// --- console -----------------------------------------------------------------
const pad = (s, n) => String(s).padEnd(n);
const MARK = {
  exact: 'OK      ', match: 'ok~     ', MISMATCH: 'MAL     ',
  HALLUCINATION: 'INVENTO ', miss: 'FALTA   ', 'abstain-ok': 'abstuvo ',
  'absent-ok': 'sin celda',
};

console.log(`\n${'='.repeat(96)}`);
console.log(`${result.summary.archivo}  ·  ${result.summary.model}  ·  detail=${result.summary.detail}  ·  ${result.summary.elapsed_ms}ms`);
console.log('='.repeat(96));
for (const f of result.fields) {
  const star = f.critical ? '*' : ' ';
  console.log(
    `${star}${MARK[f.verdict]} ${pad(f.path, 30)} g=${JSON.stringify(f.golden)} m=${JSON.stringify(f.extracted)}` +
    `  [mconf=${f.model_conf || '-'}]` +
    (f.model_note ? `  ${f.model_note}` : ''),
  );
}

const s = result.summary;
const pct = (n, d) => (d ? `${((n / d) * 100).toFixed(1)}%` : 'n/a');
console.log(`\n${'-'.repeat(96)}`);
console.log(`  campos totales        ${s.fields_total}`);
console.log(`  correctos             ${s.correct}/${s.fields_answered}   (${pct(s.correct, s.fields_answered)})`);
console.log(`  INVENTADOS            ${s.hallucinations}   <- lo mas grave (${s.critical_hallucinations} en campos criticos)`);
console.log(`  equivocados           ${s.wrong}`);
console.log(`  no leidos (miss)      ${s.misses}`);
console.log(`  se abstuvo bien       ${s.abstained_correctly}`);
console.log(`  filas  golden=${s.rows_golden} modelo=${s.rows_extracted} faltantes=[${s.rows_missing}] sobrantes=[${s.rows_extra}]`);
console.log('\n  calibracion (confianza declarada vs realidad):');
for (const [c, v] of Object.entries(CAL)) {
  console.log(`    ${pad(c, 16)} ${pad(`${v.right}/${v.total}`, 10)} right=${pad(v.wrong, 5)} invento=${v.invented}`);
}
console.log(`${'-'.repeat(96)}\n`);

const jsonOut = arg('--json');
if (jsonOut) {
  const { writeFile } = await import('node:fs/promises');
  await writeFile(resolve(jsonOut), JSON.stringify(result, null, 2));
  console.log(`score -> ${jsonOut}`);
}