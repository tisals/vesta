/**
 * El front legacy de public/ tiene que ser JavaScript, no PHP.
 *
 * public/js/app.js se sirve tal cual al navegador. Si arranca con '<?php' el
 * parser de JavaScript corta en el primer '<', el script nunca corre y el
 * dashboard queda en cero SIN un solo error de red: todos los recursos
 * responden 200. Un 200 con HTML adentro es el peor tipo de falla, porque no
 * aparece en la pestaña de red.
 *
 * Run: node --test tests/js/legacy.test.mjs
 */

import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const raiz = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const app = path.join(raiz, 'public/js/app.js');

test('public/js/app.js es JavaScript válido', () => {
  const fuente = readFileSync(app, 'utf8');
  assert.ok(!fuente.startsWith('<?php'), 'el archivo no arranca con una etiqueta de PHP');
  assert.doesNotThrow(
    () => execFileSync(process.execPath, ['--check', app], { stdio: 'pipe' }),
    'node --check lo acepta',
  );
});
