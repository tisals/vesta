#!/usr/bin/env node
// run.mjs — staged benchmark driver.
//
// Why three stages instead of one call:
//
// The MiniMax API pins temperature to 1 and top_p to 0.95, so there is no knob
// for sampling noise -- --repeats exists for that reason.
//
// A single monolithic extraction call spent 23,016 of 24,577 completion tokens
// on reasoning before writing a single field. That works on a good photo and
// silently returns nothing on a bad one, because the truncation point is
// random. Splitting into count -> header -> rows makes each stage cheap, gives
// each its own budget, and makes a late-stage failure cost you only the late
// stage. You still land the row count and the session metadata.

import { spawn } from 'node:child_process';
import { readdir, mkdir, readFile, writeFile } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadEnv, requireKey } from './env.mjs';

loadEnv();

const HERE = dirname(fileURLToPath(import.meta.url));

function arg(flag, fallback) {
  const i = process.argv.indexOf(flag);
  return i !== -1 && process.argv[i + 1] ? process.argv[i + 1] : fallback;
}
const REPEATS = Number(arg('--repeats', '3'));
const MODELS = arg('--models', 'MiniMax-M3').split(',').map((s) => s.trim()).filter(Boolean);
const DETAIL = arg('--detail', 'high');
const EFFORT = arg('--reasoning-effort', '');
const NO_THINK = process.argv.includes('--no-think');
// Images are independent, so they run concurrently. Measured stage-2 latency is
// ~60 s, so 71 images sequential is ~74 min; the same batch at concurrency 6 is
// ~15 min. Stages WITHIN one image stay sequential -- stage 3 needs the row
// numbers that stage 1 produces.
const CONCURRENCY = Math.max(1, Number(arg('--concurrency', '5')));
const OUT = resolve(arg('--out', join(HERE, 'out')));
const STAGES = arg('--stages', '1,2,3').split(',').map((s) => s.trim());
const PREPPED = resolve(arg('--prepped', join(HERE, 'prepped')));
const GOLDEN = resolve(arg('--golden', join(HERE, 'golden')));


const STAGE_FILE = {
  1: { file: 'stages/1-conteo.md', slot: '1-conteo' },
  2: { file: 'stages/2-encabezado.md', slot: '2-encabezado' },
  3: { file: 'stages/3-asistentes.md', slot: '3-asistentes' },
};

function node(args) {
  return new Promise((res, rej) => {
    // shell:false on purpose. With shell:true, cmd.exe splits the arguments on
    // spaces and "D:\sitios desarrollo\..." becomes two broken tokens -- the
    // repo path contains a space, so every stage fails with a useless message.
    const c = spawn('node', args, { cwd: HERE, env: process.env, stdio: ['ignore', 'pipe', 'pipe'] });
    let out = '', err = '';
    c.stdout.on('data', (d) => (out += d));
    c.stderr.on('data', (d) => (err += d));
    c.on('close', (code) => {
      if (code === 0) return res(out);
      const lines = `${err}${out}`.trim().split('\n').filter(Boolean);
      rej(new Error(lines.find((l) => l.includes('Error')) || lines[0] || `exit ${code}`));
    });
  });
}

const ALL_IMAGES = (await readdir(PREPPED)).filter((f) => /\.(jpg|jpeg|png)$/i.test(f)).sort();

// Every test photo is from 14:xx on 2026-10-09, so the hour in the file name
// cannot identify one. The WhatsApp timestamp sorts them correctly
// (at-14-23-17 < at-14-24-00 < at-14-24-28 < at-14-25-36), so the id is the
// position in that order, not anything parsed out of the name.
const stampOf = (f) => f.replace(/\.[^.]+$/, '').match(/at-([\d-]+)$/)?.[1] || 'unknown';
const MANIFEST = ALL_IMAGES.map((f, i) => ({
  id: `img-${String(i + 1).padStart(2, '0')}`,
  file: f,
  stamp: stampOf(f),
}));

const images = (await readdir(PREPPED)).filter((f) => /\.(jpg|jpeg|png)$/i.test(f)).sort();
const idOf = (f) => MANIFEST.find((m) => m.file === f)?.id
  || `img-${String(ALL_IMAGES.indexOf(f) + 1).padStart(2, '0')}`;

{
  const only = arg('--only', '');
  const want = only.split(',').map((s) => s.trim().replace(/^img-/, '')).filter(Boolean);
  if (want.length) {
    const keep = MANIFEST.filter((m) => want.includes(m.id.replace('img-', ''))).map((m) => m.file);
    for (let i = images.length - 1; i >= 0; i--) if (!keep.includes(images[i])) images.splice(i, 1);
  }
}

if (!images.length) {
  console.error(`no hay imagenes para procesar. manifiesto: ${MANIFEST.map((m) => m.id).join(', ')}`);
  process.exit(2);
}
requireKey('MINIMAX_API_KEY');

await mkdir(OUT, { recursive: true });
await writeFile(join(HERE, 'images.manifest.json'),
  JSON.stringify({ generado: new Date().toISOString(), imagenes: MANIFEST }, null, 2));
const report = { repeats: REPEATS, detail: DETAIL, models: MODELS, stages: STAGES,
  manifest: MANIFEST, runs: [], errors: [] };
const S = (n, m = 0) => `${n}`.padEnd(m);

async function processOne(model, img) {
  {
    const id = idOf(img);
    const goldenPath = join(GOLDEN, `${id}.json`);
    let golden = null;
    try { golden = JSON.parse(await readFile(goldenPath, 'utf8')); } catch { /* optional */ }

    for (let r = 1; r <= REPEATS; r++) {
      const tag = `${id}.${model}.r${r}`;
      const merged = { archivo: id, formulario: {}, sesion: {}, asistentes: [], notas_generales: [] };
      const stageStats = {};
      let numeros = null;

      process.stdout.write(`  ${S(tag, 30)} `);

      for (const st of STAGES) {
        const cfg = STAGE_FILE[st];
        if (!cfg) continue;
        const exPath = join(OUT, `${tag}.${cfg.slot}.extract.json`);
        const hint = st === '3' && numeros
          ? `Rows to extract: ${numeros.join(', ')}. Read exactly these rows.`
          : '';

        try {
          const extra = ['extract.mjs', '--image', join(PREPPED, img), '--id', id,
            '--model', model, '--detail', DETAIL, '--prompt', cfg.file,
            '--slot', cfg.slot, '--out', exPath];
          if (EFFORT) extra.push('--reasoning-effort', EFFORT);
          if (NO_THINK) extra.push('--no-think');
          if (hint) extra.push('--hint', hint);
          await node(extra);

          const raw = JSON.parse(await readFile(exPath, 'utf8'));
          stageStats[cfg.slot] = { ms: raw.elapsed_ms, usage: raw.usage, ok: !raw.error };
          const p = raw.parsed || {};

          if (st === '1') {
            numeros = Array.isArray(p.numeros) && p.numeros.length
              ? p.numeros
              : (Number(p.filas_llenas) > 0
                ? Array.from({ length: Number(p.filas_llenas) }, (_, i) => i + 1)
                : null);
            merged._conteo = p;
          } else if (st === '2') {
            merged.formulario = p.formulario || {};
            merged.sesion = p.sesion || {};
          } else if (st === '3') {
            merged.asistentes = p.asistentes || [];
          }
        } catch (e) {
          stageStats[cfg.slot] = { ok: false, error: String(e.message).slice(0, 200) };
          report.errors.push({ tag, stage: cfg.slot, error: String(e.message).slice(0, 300) });
        }
      }

      const mergedPath = join(OUT, `${tag}.merged.json`);
      await writeFile(mergedPath, JSON.stringify(merged, null, 2));

      // Stage-1 verdict is reported on its own: the row count is the number the
      // operator needs first, and it is the cheapest call in the pipeline.
      const conteo = merged._conteo
        ? `conteo=${merged._conteo.filas_llenas} filas [${merged._conteo.numeros?.join(',') || '-'}]`
        : 'conteo=FALLO';

      if (!golden) { console.log(`${conteo} (sin golden)`); continue; }

      try {
        const scPath = join(OUT, `${tag}.score.json`);
        await node(['score.mjs', '--golden', goldenPath, '--extracted', mergedPath, '--json', scPath]);
        const j = JSON.parse(await readFile(scPath, 'utf8'));
        report.runs.push({ tag, model, id, repeat: r, stages: stageStats, ...j.summary });
        console.log(
          `${conteo}  ok=${S(j.summary.correct, 3)}/${S(j.summary.fields_answered, 3)}` +
          ` inv=${S(j.summary.hallucinations, 2)} mal=${S(j.summary.wrong, 2)} ` +
          `abst=${S(j.summary.abstained_correctly, 2)} ` +
          `| filas g=${j.summary.rows_golden} m=${j.summary.rows_extracted}`,
        );
      } catch (e) {
        console.log(`${conteo} SCORE FAIL: ${e.message}`);
        report.errors.push({ tag, stage: 'score', error: String(e.message).slice(0, 300) });
      }
    }
  }
}

// --- worker pool: images are independent, stages within an image are not -----
const JOBS = [];
for (const model of MODELS) for (const img of images) JOBS.push({ model, img });

let done = 0;
await Promise.all(
  Array.from({ length: Math.min(CONCURRENCY, JOBS.length) }, async (_, worker) => {
    for (let i = worker; i < JOBS.length; i += CONCURRENCY) {
      await processOne(JOBS[i].model, JOBS[i].img);
      done++;
    }
  }),
);
console.log(`\n${done}/${JOBS.length} combinaciones procesadas`);

// --- aggregate ---------------------------------------------------------------
const agg = {};
for (const run_ of report.runs) {
  const a = (agg[run_.model] ||= { runs: 0, correct: 0, answered: 0, wrong: 0, misses: 0,
    abstained: 0, halluc: 0, critHalluc: 0, critWrong: 0, rowsGolden: 0, rowsExtracted: 0, cal: {}, ms: {} });
  a.runs++;
  for (const k of ['correct', 'answered', 'wrong', 'misses', 'abstained_correctly',
    'hallucinations', 'critical_hallucinations', 'critical_wrong',
    'rows_golden', 'rows_extracted']) a[k] += run_[k];
  for (const [c, v] of Object.entries(run_.calibration || {})) {
    const t = (a.cal[c] ||= { total: 0, right: 0, invented: 0 });
    t.total += v.total; t.right += v.right; t.invented += v.invented;
  }
  for (const [s, v] of Object.entries(run_.stages || {})) {
    a.ms[s] = a.ms[s] || { n: 0, total: 0 };
    if (v.ms) { a.ms[s].n++; a.ms[s].total += v.ms; }
  }
}

const pct = (n, d) => (d ? `${((n / d) * 100).toFixed(1)}%` : 'n/a');
console.log(`\n${'='.repeat(92)}\nAGREGADO  (${REPEATS} repeticiones x ${images.length} imagenes x modelos: ${MODELS.join(', ')})\n${'='.repeat(92)}`);
for (const [model, a] of Object.entries(agg)) {
  console.log(`\n${model}`);
  console.log(`  precision       ${a.correct}/${a.answered}   ${pct(a.correct, a.answered)}`);
  console.log(`  INVENTADOS      ${a.halluc}   (criticos ${a.critHalluc})    <- la metrica que decide`);
  console.log(`  equivocados     ${a.wrong}`);
  console.log(`  no leidos       ${a.misses}`);
  console.log(`  se abstuvo ok   ${a.abstained}`);
  console.log(`  filas detectadas golden=${a.rowsGolden} modelo=${a.rowsExtracted}`);
  console.log('  calibracion (confianza declarada vs realidad):');
  for (const [c, t] of Object.entries(a.cal)) {
    const r = t.total ? `${((t.right / t.total) * 100).toFixed(0)}%` : 'n/a';
    console.log(`    ${S(c, 16)} ${S(`${t.right}/${t.total}`, 10)} aciertos=${S(r, 5)} invento=${t.invented}`);
  }
  console.log('  costo por etapa (ms promedio):');
  for (const [s, v] of Object.entries(a.ms)) {
    if (v.n) console.log(`    ${S(s, 18)} ${Math.round(v.total / v.n)}`);
  }
}
console.log(`${'='.repeat(92)}\n`);

await writeFile(join(OUT, 'report.json'), JSON.stringify({ ...report, agg }, null, 2));
console.log(`report -> ${join(OUT, 'report.json')}`);
if (report.errors.length) {
  console.log(`\n${report.errors.length} error(es):`);
  for (const e of report.errors) console.log(`  ${e.tag} [${e.stage}] ${e.error.split('\n')[0]}`);
}