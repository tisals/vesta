/**
 * El manifiesto tiene que dejar la PWA instalable desde iPhone: standalone,
 * íconos 192/512 con maskable, y el theme_color de los tokens de la paleta.
 *
 * Run: node --test tests/js/
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const raiz = join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'public', 'pwa');
const manifiesto = JSON.parse(readFileSync(join(raiz, 'manifest.json'), 'utf8'));

/* Los 10 primitivos del manual de marca + la extensión de modo oscuro. */
const PALETA = new Set([
  '#009188', '#004843', '#AFFFF9',
  '#B35524', '#7D3A19', '#EBB89D',
  '#0070C0', '#333333', '#F5F5F5', '#FFFFFF',
  '#020617',
]);

test('la app se instala como standalone desde la raíz del subdominio', () => {
  assert.equal(manifiesto.display, 'standalone');
  assert.equal(manifiesto.start_url, './');
  assert.equal(manifiesto.scope, './');
  assert.equal(manifiesto.lang, 'es');
});

test('los colores del manifiesto salen de la paleta', () => {
  assert.ok(PALETA.has(manifiesto.theme_color.toUpperCase()), `theme_color fuera de paleta: ${manifiesto.theme_color}`);
  assert.ok(PALETA.has(manifiesto.background_color.toUpperCase()), `background_color fuera de paleta: ${manifiesto.background_color}`);
});

test('hay íconos 192 y 512, y al menos uno maskable', () => {
  const tamanos = manifiesto.icons.map((i) => i.sizes);
  assert.ok(tamanos.includes('192x192'), 'falta el ícono de 192');
  assert.ok(tamanos.includes('512x512'), 'falta el ícono de 512');
  assert.ok(
    manifiesto.icons.some((i) => (i.purpose || '').includes('maskable')),
    'falta un ícono maskable',
  );
});

test('todos los íconos declarados existen en el bundle', () => {
  for (const icono of manifiesto.icons) {
    const ruta = join(raiz, icono.src.replace(/^\.\//, ''));
    assert.ok(existsSync(ruta), `falta el archivo ${icono.src}`);
  }
});

test('el index.html declara los meta de iOS y el manifiesto', () => {
  const html = readFileSync(join(raiz, 'index.html'), 'utf8');
  assert.match(html, /rel="manifest"\s+href="\.\/manifest\.json"/, 'el manifiesto se linkea relativo');
  assert.match(html, /name="apple-mobile-web-app-capable"\s+content="yes"/, 'falta apple-mobile-web-app-capable');
  assert.match(html, /rel="apple-touch-icon"/, 'falta apple-touch-icon');
  assert.match(html, /name="theme-color"/, 'falta theme-color');
});

test('el index.html carga config.js antes que el módulo de la app', () => {
  const html = readFileSync(join(raiz, 'index.html'), 'utf8');
  const config = html.indexOf('config.js');
  const app = html.indexOf('js/app.mjs');
  assert.ok(config > -1, 'no se carga config.js');
  assert.ok(app > -1, 'no se carga js/app.mjs');
  assert.ok(config < app, 'config.js tiene que cargarse antes que app.mjs');
});

test('el bundle no depende de rutas absolutas ni de un CDN', () => {
  const html = readFileSync(join(raiz, 'index.html'), 'utf8');
  assert.ok(!/src="\/[^"]*"/.test(html), 'hay un src absoluto a la raíz del sitio');
  assert.ok(!/href="\/[^"]*"/.test(html), 'hay un href absoluto a la raíz del sitio');
  assert.ok(!/https?:\/\/(?!tecnoinnsoft\.com)/.test(html.replace(/<!--[\s\S]*?-->/g, '')), 'hay un recurso externo');
});

test('el grupo Aplicación se sirve oculto (fail-closed) y Administración también', () => {
  const html = readFileSync(join(raiz, 'index.html'), 'utf8');
  assert.match(
    html,
    /<div class="nav-grupo" data-grupo="asistencia" hidden>/,
    'el grupo Aplicación se sirve oculto: el JS solo lo muestra si el servidor lo autoriza',
  );
  assert.match(
    html,
    /<div class="nav-grupo" data-grupo="admin"[^>]*hidden>/,
    'el grupo Administración se sirve oculto (solo admin)',
  );
  assert.match(
    html,
    /data-modulo="asistencia" hidden/,
    'el botón Aplicación del menú móvil también se sirve oculto',
  );
});

test('la información de la sesión vive en un menú desplegable, no en el header', () => {
  const html = readFileSync(join(raiz, 'index.html'), 'utf8');
  const header = html.slice(html.indexOf('<header'), html.indexOf('</header>'));

  assert.match(header, /id="btn-usuario"/, 'el header tiene el botón de usuario (avatar)');
  assert.match(header, /id="panel-usuario"/, 'y su panel desplegable');

  /* El panel lleva lo que el owner pidió: rol, correo, fechas y salir. */
  const panel = html.slice(html.indexOf('id="panel-usuario"'), html.indexOf('id="panel-usuario"') + 1200);
  assert.match(panel, /id="usuario-rol"/, 'el rol va en el menú');
  assert.match(panel, /id="usuario-correo"/, 'el correo va en el menú');
  assert.match(panel, /id="usuario-fechas"/, 'las fechas de actualización van en el menú');
  assert.match(panel, /id="btn-salir"/, 'el cierre de sesión va en el menú');

  /* Y el header no los tiene sueltos. */
  assert.ok(!/id="usuario-correo"[^>]*>\s*<\/span>\s*<span[^>]*id="usuario-rol"/.test(header),
    'el header no muestra el correo y el rol sueltos');
  assert.ok(!/id="btn-salir"[^>]*>Salir</.test(header),
    'el botón de salir no queda en el header');
});

test('el atributo hidden gana: nada se muestra aunque tenga display', () => {
  const css = readFileSync(join(raiz, 'css', 'estilos.css'), 'utf8');
  assert.match(
    css,
    /\[hidden\]\s*\{\s*display:\s*none\s*!important/,
    'sin esto, un panel con display: flex queda siempre visible (el menú de usuario abierto solo)',
  );
});

test('el buscador de la sesión se puede cerrar y volver a abrir', () => {
  const html = readFileSync(join(raiz, 'index.html'), 'utf8');
  assert.match(html, /id="btn-emp-cerrar-busqueda"/, 'hay botón para cerrar la búsqueda');
  assert.match(html, /id="btn-emp-abrir-busqueda"/, 'y uno para volver a abrirla');
});
