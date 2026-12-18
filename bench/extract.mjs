#!/usr/bin/env node
// extract.mjs — one vision call to MiniMax against the TIS GO-001 form.
//
// Contract verified against https://platform.minimax.io/docs/api-reference/text-openai-api
//   POST {BASE}/chat/completions   Authorization: Bearer $MINIMAX_API_KEY
//   image input = content part {type:"image_url", image_url:{url, detail}}
//   detail: low | default | high
//   success envelope: base_resp.status_code === 0
//
// Nothing here is guessed. Where the public docs leave a parameter position
// ambiguous, the flag defaults to OFF and says so.

import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { readFileSync } from 'node:fs';
import { basename, dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadEnv, requireKey } from './env.mjs';

loadEnv();

// fileURLToPath, not new URL().pathname: the repo path contains spaces and
// would arrive percent-encoded.
const HERE = dirname(fileURLToPath(import.meta.url));

function arg(flag, fallback) {
  const i = process.argv.indexOf(flag);
  return i !== -1 && process.argv[i + 1] ? process.argv[i + 1] : fallback;
}
const has = (flag) => process.argv.includes(flag);

const BASE = arg('--base', process.env.MINIMAX_BASE_URL || 'https://api.minimax.io/v1');
const MODEL = arg('--model', 'MiniMax-M3');
const DETAIL = arg('--detail', 'high');
const MAX_TOKENS = Number(arg('--max-tokens', '32000'));
const EFFORT = arg('--reasoning-effort', '');
const IMAGE = arg('--image', '');
const OUT = arg('--out', '');
const ID = arg('--id', IMAGE ? basename(IMAGE).replace(/\.[^.]+$/, '') : '');
const PROMPT = resolve(HERE, arg('--prompt', 'prompt.md'));
const SLOT = arg('--slot', '');           // 1-conteo | 2-encabezado | 3-asistentes
const HINT = arg('--hint', '');           // e.g. "filas a leer: 1,2,3,4,5,6,7,8"

// Thinking. Measured on these forms: 94% of the completion tokens were
// reasoning, ~600 tokens of JSON out for ~18,000 tokens of deliberation.
// Across 100 photos that is the single biggest lever in the pipeline.
//
// MiniMax-M3 accepts thinking:{type:"disabled"} and answers directly.
// MiniMax-M3.1-Flash always thinks and returns 400 if disabled, so we refuse
// the combination rather than silently sending something that errors.
const NO_THINK = process.argv.includes('--no-think');
if (NO_THINK && MODEL.startsWith('MiniMax-M3.1-Flash')) {
  throw new Error('--no-think no es valido para MiniMax-M3.1-Flash (siempre piensa)');
}

// max_long_side_pixel is documented as existing but its exact position inside
// the request is NOT shown in the public examples. Off by default; opt in with
// --max-long-side and we send it inside image_url.
const MAX_LONG_SIDE = has('--max-long-side') ? Number(arg('--max-long-side', '2400')) : null;

const RETRIES = Number(arg('--retries', '2'));

// The API pins temperature to 1 and top_p to 0.95; there is no way to lower
// sampling noise. Repeat runs are the only way to see stability.

function dataUrl(path) {
  const ext = path.split('.').pop().toLowerCase();
  const mime = ext === 'png' ? 'image/png' : ext === 'webp' ? 'image/webp' : 'image/jpeg';
  const b64 = readFileSync(path).toString('base64');
  return `data:${mime};base64,${b64}`;
}

function stripFences(text) {
  let t = text.trim();
  t = t.replace(/^<think>[\s\S]*?<\/think>/gi, '');      // thinking inline
  t = t.replace(/^```(?:json)?\s*/i, '').replace(/\s*```$/, '');
  t = t.replace(/<think>[\s\S]*?<\/think>/gi, '');       // thinking anywhere
  return t.trim();
}

function parseJsonLoose(text) {
  const t = stripFences(text);
  if (!t) {
    throw new Error(
      `content was entirely <think> block (no final answer). raw_len=${text.length} :: ` +
      `tail=${JSON.stringify(text.slice(-300))}`,
    );
  }
  try { return JSON.parse(t); } catch { /* fall through to brace scan */ }
  const start = t.indexOf('{');
  const end = t.lastIndexOf('}');
  if (start === -1 || end === -1 || end <= start) {
    throw new Error(
      `no JSON object in ${t.length} chars :: head=${JSON.stringify(t.slice(0, 200))}`,
    );
  }
  return JSON.parse(t.slice(start, end + 1));
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function callOnce(prompt, imagePath, file) {
  const started = Date.now();

  // reasoning_effort is documented as effective for MiniMax-M3.1-Flash only.
  // Sending it to MiniMax-M3 is not documented as supported, so we withhold it.
  const body = {
    model: MODEL,
    messages: [{
      role: 'user',
      content: [
        {
          type: 'text',
          text: `${prompt}\n\n---\n\`archivo\` for this extraction: \`${ID}\`` +
            (HINT ? `\n${HINT}` : ''),
        },
        { type: 'image_url', image_url: { url: dataUrl(imagePath), detail: DETAIL } },
      ],
    }],
    max_completion_tokens: MAX_TOKENS,
  };

  if (EFFORT) {
    if (!MODEL.startsWith('MiniMax-M3.1-Flash')) {
      throw new Error(
        `--reasoning-effort is only valid for MiniMax-M3.1-Flash, got ${MODEL}`,
      );
    }
    body.reasoning_effort = EFFORT;
  }
  if (NO_THINK) body.thinking = { type: 'disabled' };
  if (MAX_LONG_SIDE) body.messages[0].content[1].image_url.max_long_side_pixel = MAX_LONG_SIDE;

  const res = await fetch(`${BASE}/chat/completions`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Authorization: `Bearer ${process.env.MINIMAX_API_KEY || ''}`,
    },
    body: JSON.stringify(body),
  });

  const text = await res.text();
  let json;
  try { json = JSON.parse(text); } catch {
    throw new Error(`HTTP ${res.status} non-JSON body (${text.slice(0, 300)})`);
  }

  const base = json.base_resp || {};
  if (!res.ok || (base.status_code !== undefined && base.status_code !== 0)) {
    throw new Error(
      `HTTP ${res.status} base_resp=${base.status_code} ${base.status_msg || ''} :: ${text.slice(0, 300)}`,
    );
  }

  const choice = json.choices?.[0];
  const content = choice?.message?.content ?? '';
  const reasoning = choice?.message?.reasoning_content ?? '';

  // Thinking tokens bill against max_completion_tokens. On MiniMax-M3 thinking
  // is on by default and cannot be dialled down with reasoning_effort, so a
  // generous image detail can consume the whole budget and leave content empty.
  if (!content.trim()) {
    throw new Error(
      `empty content · finish_reason=${choice?.finish_reason} ` +
      `reasoning_chars=${reasoning.length} completion_tokens=${json.usage?.completion_tokens} ` +
      `prompt_tokens=${json.usage?.prompt_tokens} :: ` +
      `reasoning tail=${JSON.stringify(reasoning.slice(-200))}`,
    );
  }

  const parsed = parseJsonLoose(content);

  return {
    model: MODEL,
    detail: DETAIL,
    thinking: NO_THINK ? 'disabled' : 'on',
    max_long_side: MAX_LONG_SIDE,
    slot: SLOT || basename(PROMPT),
    image: imagePath,
    elapsed_ms: Date.now() - started,
    usage: json.usage || null,
    finish_reason: choice?.finish_reason || null,
    reasoning_chars: (choice?.message?.reasoning_content || '').length,
    raw: content,
    parsed,
    error: null,
  };
}

async function main() {
  if (!IMAGE) {
    console.error('usage: node extract.mjs --image <file> [--id <id>] [--prompt <file>] [--slot <name>] [--hint <text>] [--model <id>] [--detail low|default|high] [--out <file>]');
    process.exit(2);
  }
  requireKey('MINIMAX_API_KEY');

  const prompt = await readFile(PROMPT, 'utf8');
  const imgPath = resolve(IMAGE);

  let last;
  for (let attempt = 0; attempt <= RETRIES; attempt++) {
    try {
      const r = await callOnce(prompt, imgPath, attempt);
      if (OUT) {
        await mkdir(dirname(resolve(OUT)), { recursive: true });
        await writeFile(resolve(OUT), JSON.stringify(r, null, 2));
      }
      console.log(`ok ${ID} ${MODEL} ${r.elapsed_ms}ms ${JSON.stringify(r.usage)}`);
      return;
    } catch (err) {
      last = err;
      if (attempt < RETRIES) await sleep(1000 * 2 ** attempt);   // 1s, 2s
    }
  }

  const failure = {
    model: MODEL, detail: DETAIL, image: imgPath,
    elapsed_ms: null, usage: null, raw: '', parsed: null, error: String(last),
  };
  if (OUT) {
    await mkdir(dirname(resolve(OUT)), { recursive: true });
    await writeFile(resolve(OUT), JSON.stringify(failure, null, 2));
  }
  console.error(`FAIL ${ID} ${MODEL} :: ${last}`);
  process.exit(1);
}

main();