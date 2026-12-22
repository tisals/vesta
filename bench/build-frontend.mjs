#!/usr/bin/env node
// build-frontend.mjs -- derive the miniapp front from .plantilla.html.
//
// This is a MINIAPP, not a microapp. The difference that matters:
//   a microapp  is ONE self-contained .html that works by double-click
//   a miniapp   is served by its backend, reads its data from an API, and
//                lives inside public/ next to the PHP that serves it
//
// The house standard still applies to the STYLES: the template's two canonical
// <style> blocks become tokens.css and layout.css, and the app's own CSS is a
// third file. The template itself is never modified.
//
// The template's 7 canonical regions do not have to be byte-identical the way
// they do for a microapp -- a miniapp has its own build. What does NOT change:
// the palette, the tokens, and the fact that the canonical file is the source
// of truth.

import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const SKILL = resolve(HERE, '..', '..', '.opencode', 'skills', 'estandar-ui-ux-micro-apps');
const TPL = join(SKILL, '.plantilla.html');
const PUB = resolve(HERE, '..', 'backend', 'public');

const tpl = await readFile(TPL, 'utf8');
const styles = [...tpl.matchAll(/<style>([\s\S]*?)<\/style>/g)];
if (styles.length < 2) {
  console.error(`la plantilla tiene ${styles.length} bloques <style>, se esperaban 2`);
  process.exit(1);
}

await mkdir(join(PUB, 'css'), { recursive: true });
await mkdir(join(PUB, 'js'), { recursive: true });

await writeFile(join(PUB, 'css', 'tokens.css'), `/* Derivado de .plantilla.html -- no editar a mano. */\n${styles[0][1].trim()}\n`, 'utf8');
await writeFile(join(PUB, 'css', 'layout.css'), `/* Derivado de .plantilla.html -- no editar a mano. */\n${styles[1][1].trim()}\n`, 'utf8');

// The token names below are the TEMPLATE's, not the ones I invented the first
// time (--accent, --text-dim, --border, --warn, --danger do not exist here and
// silently render as nothing). The palette gate only checks hex values, so a
// wrong token name passes the gate and still looks broken.
const APP_CSS = `/* CSS de la app. Solo tokens de la plantilla: nada de colores inventados. */
.hint { color: var(--text-muted); font-size: 0.85rem; margin: 0 0 var(--gap-sm); }
.badge {
  display: inline-block; padding: 1px 8px; border-radius: 999px;
  font-size: 0.72rem; font-weight: var(--font-weight-semibold);
  letter-spacing: 0.01em; border: 1px solid transparent;
}
.badge--asignado {
  color: var(--status-success); background: var(--status-success-bg);
  border-color: var(--status-success);
}
.badge--decidir {
  color: var(--status-warning); background: var(--status-warning-bg);
  border-color: var(--status-warning);
}
.badge--sinar {
  color: var(--status-danger); background: var(--status-danger-bg);
  border-color: var(--status-danger);
}
.mono { font-family: var(--font-mono); font-size: var(--font-size-mono); }
td.num input {
  width: 5.5rem; text-align: right; padding: 4px 8px;
  border: 1px solid var(--surface-border); border-radius: var(--radius-sm);
  background: var(--surface-card); color: var(--text-primary);
  font: inherit; font-variant-numeric: tabular-nums;
}
td.num input:focus { outline: 2px solid var(--color-enfasis); outline-offset: 1px; }
td.num input.dudoso { border-color: var(--status-warning); background: var(--status-warning-bg); }
td.num input.editado { border-color: var(--status-success); background: var(--status-success-bg); }
.aviso {
  border: 1px solid var(--status-warning); background: var(--status-warning-bg);
  color: var(--text-primary); border-radius: var(--radius-sm);
  padding: 10px 12px; margin-bottom: var(--gap-md); font-size: 0.88rem;
}
.aviso[hidden] { display: none; }
`;
await writeFile(join(PUB, 'css', 'app.css'), APP_CSS, 'utf8');

// The page itself is app code and lives in backend/public/index.html, written
// by hand. Only the STYLES are derived from the template, because only those
// have to stay in sync with the standard.
console.log(`front -> ${PUB}`);
console.log('  css/tokens.css  css/layout.css  css/app.css   (derivados de la plantilla)');

console.log(`front -> ${PUB}`);
console.log('  css/tokens.css  css/layout.css  css/app.css  index.html  js/app.js');