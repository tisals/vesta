/**
 * El Service Worker cachea SOLO el shell. Nunca una respuesta de la API: los
 * datos son por cliente y una copia en el cache del navegador puede servirse de
 * una sesión a otra en el mismo dispositivo.
 *
 * sw.js es un script clásico de Service Worker (no un módulo), así que no se
 * puede importar: se verifica su estructura.
 *
 * Run: node --test tests/js/
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const raiz = join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'public', 'pwa');
const sw = readFileSync(join(raiz, 'sw.js'), 'utf8');

test('el shell precacheado no incluye nada de la API', () => {
  const bloque = sw.match(/const SHELL = \[([\s\S]*?)\];/);
  assert.ok(bloque, 'sw.js declara la lista SHELL');
  const entradas = bloque[1]
    .split(',')
    .map((s) => s.trim())
    .filter(Boolean)
    .map((s) => s.replace(/^['"]|['"]$/g, ''));
  assert.ok(entradas.length > 0, 'el shell no está vacío');
  for (const e of entradas) {
    assert.ok(!e.includes('api'), `el shell no puede incluir ${e}`);
    assert.ok(e.startsWith('./'), `las rutas del shell son relativas a la raíz: ${e}`);
  }
});

test('el shell incluye el documento, la config y el módulo de la app', () => {
  const bloque = sw.match(/const SHELL = \[([\s\S]*?)\];/);
  const texto = bloque[1];
  for (const archivo of ['./index.html', './config.js', './js/app.mjs', './manifest.json']) {
    assert.ok(texto.includes(archivo), `falta ${archivo} en el shell`);
  }
});

test('el fetch corta antes de tocar la API', () => {
  assert.match(sw, /url\.origin !== self\.location\.origin/, 'ignora lo que no es del mismo origen');
  assert.match(sw, /['"]\/api\/['"]/, 'ignora explícitamente las rutas /api/');
  assert.match(sw, /method !== 'GET'/, 'solo cachea GET');
});

test('la estrategia es network-first con fallback a caché', () => {
  const orden = sw.indexOf('fetch(');
  const fallback = sw.indexOf('caches.match(');
  assert.ok(orden > -1 && fallback > orden, 'primero la red, después la caché');
  /* Se escribe con cache.put(): caches.put() no existe en CacheStorage. */
  assert.match(sw, /\.put\(/, 'guarda la respuesta fresca del shell');
});

test('el fetch del shell ignora la caché HTTP del navegador', () => {
  /*
   * Sin `cache: 'reload'`, el fetch del SW respeta la caché HTTP del
   * navegador y puede devolver un app.mjs viejo: el shell se queda viejo sin
   * que se note (y el menu de Administracion, por ejemplo, nunca aparece).
   */
  assert.match(sw, /cache:\s*'reload'/, 'el shell se pide a la red, sin caché HTTP');
});
