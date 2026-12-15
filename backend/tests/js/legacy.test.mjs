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
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const front = require('../../public/js/app.js');

const raiz = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const app = path.join(raiz, 'public/js/app.js');
const html = readFileSync(path.join(raiz, 'public/index.html'), 'utf8');

test('public/js/app.js es JavaScript válido', () => {
  const fuente = readFileSync(app, 'utf8');
  assert.ok(!fuente.startsWith('<?php'), 'el archivo no arranca con una etiqueta de PHP');
  assert.doesNotThrow(
    () => execFileSync(process.execPath, ['--check', app], { stdio: 'pipe' }),
    'node --check lo acepta',
  );
});

// --------------------------------------------------------------------------
/*
 * El HTML y el JS tienen que ser de la misma generación.
 *
 * El frente de / se rompió exactamente por esto: app.js buscaba panel-imagenes,
 * tbody-programaciones, i-buscar y otros seis ids que index.html no define, y
 * el dashboard pintaba los KPI y moría con "Cannot set properties of null".
 * Este control es estático y no necesita navegador.
 */
const fuenteJs = readFileSync(app, 'utf8');
const idsHtml = [...html.matchAll(/id="([^"]+)"/g)].map((m) => m[1]);

test('todo id que busca app.js existe en index.html', () => {
  const idsJs = [...fuenteJs.matchAll(/(?:\bgetElementById|\bel)\('([^']+)'\)/g)].map((m) => m[1]);
  assert.ok(idsJs.length > 0, 'el JS busca ids por nombre');
  const faltan = [...new Set(idsJs)].filter((id) => !idsHtml.includes(id));
  assert.deepEqual(faltan, [], 'ids que el JS busca y el HTML no define');
  assert.equal(/querySelector/.test(fuenteJs), false, 'sin querySelector: este control cubre todas las búsquedas');
});

// --------------------------------------------------------------------------
/* Lógica pura: el estado del cruce sale de la acción que decidió el pipeline. */

const FILAS = [
  { archivo: 'img-36', idProgramacion: 'df9f7b38', accion: 'ASIGNADO', fecha: '30/09/2026', hora: '9:10', lugar: 'Oficina EAN 426', lugarProgramacion: 'AvVillas-virtual', psicologo: 'Eliana Riveros Alfonso', total: 1, confianza: 'si', veredicto: 'OK', porque: '', motivo: '', fotoUrl: 'foto/img-36' },
  { archivo: 'img-60', idProgramacion: '', accion: 'DECIDIR', fecha: '21/09/2026', hora: '', lugar: 'Bogota', lugarProgramacion: '', psicologo: '', total: 10, confianza: 'si', veredicto: 'REVISAR', porque: 'tiene 3 sesiones y la hora no ubica en ninguna', motivo: '', fotoUrl: 'foto/img-60' },
  { archivo: 'img-61', idProgramacion: '', accion: 'SIN ATAR', fecha: '22/09/2026', hora: '7:00', lugar: 'Medellin', lugarProgramacion: '', psicologo: '', total: 4, confianza: 'si', veredicto: 'OK', porque: '', motivo: '', fotoUrl: 'foto/img-61' },
  { archivo: 'img-03', idProgramacion: 'dd2bc1b2', accion: 'ASIGNADO', fecha: '22/09/2026', hora: '8:00', lugar: 'AV. Villas - Mosquera', lugarProgramacion: 'AvVillas Mosquera', psicologo: 'Claudia Patricia Vergara Ospina', total: null, confianza: 'no', veredicto: 'REVISAR', porque: 'el conteo no coincidio en las 3 corridas', motivo: '', fotoUrl: 'foto/img-03' },
];
const SIN_FILTROS = { texto: '', idProgramacion: '', sede: '', estado: 'Todos' };

test('clasificar usa la acción de la fila', () => {
  assert.equal(front.clasificar({ accion: 'ASIGNADO', idProgramacion: 'x' }), 'atada');
  assert.equal(front.clasificar({ accion: 'SIN ATAR', idProgramacion: '' }), 'sin-atar');
  assert.equal(front.clasificar({ accion: 'DECIDIR', idProgramacion: '' }), 'por-decidir');
  assert.equal(front.clasificar({ accion: 'NUEVA', idProgramacion: 'x' }), 'atada', 'acción desconocida con programación: atada');
  assert.equal(front.clasificar({ accion: 'NUEVA', idProgramacion: '' }), 'sin-atar', 'acción desconocida sin programación: sin atar');
});

test('filtrar sin filtros devuelve todas las filas', () => {
  assert.equal(front.filtrar(FILAS, SIN_FILTROS).length, FILAS.length);
  assert.equal(front.filtrar(FILAS, {}).length, FILAS.length);
  assert.deepEqual(front.filtrar(null, SIN_FILTROS), []);
});

test('filtrar por idProgramacion es exacto', () => {
  const r = front.filtrar(FILAS, { ...SIN_FILTROS, idProgramacion: 'df9f7b38' });
  assert.deepEqual(r.map((f) => f.archivo), ['img-36']);
  assert.equal(front.filtrar(FILAS, { ...SIN_FILTROS, idProgramacion: 'df9f7b3' }).length, 0, 'un prefijo no matchea');
});

test('filtrar por sede es parcial e insensible a mayúsculas', () => {
  const r = front.filtrar(FILAS, { ...SIN_FILTROS, sede: 'avvillas' });
  assert.deepEqual(r.map((f) => f.archivo).sort(), ['img-03', 'img-36']);
  assert.equal(front.filtrar(FILAS, { ...SIN_FILTROS, sede: 'Mosquera' }).length, 1);
});

test('filtrar por estado del cruce', () => {
  const de = (estado) => front.filtrar(FILAS, { ...SIN_FILTROS, estado }).map((f) => f.archivo);
  assert.deepEqual(de('Atadas'), ['img-36', 'img-03']);
  assert.deepEqual(de('Sin atar'), ['img-61']);
  assert.deepEqual(de('Por decidir'), ['img-60']);
  assert.equal(de('Todos').length, 4);
});

test('filtrar por texto busca en archivo, idProgramacion y lugar', () => {
  const de = (texto) => front.filtrar(FILAS, { ...SIN_FILTROS, texto }).map((f) => f.archivo);
  assert.deepEqual(de('IMG-36'), ['img-36']);
  assert.deepEqual(de('dd2bc1b2'), ['img-03']);
  assert.deepEqual(de('medellin'), ['img-61']);
  assert.deepEqual(de('EAN'), ['img-36']);
});

test('los filtros se combinan con Y', () => {
  const r = front.filtrar(FILAS, { texto: 'img', idProgramacion: '', sede: 'mosquera', estado: 'Atadas' });
  assert.deepEqual(r.map((f) => f.archivo), ['img-03']);
});

test('contar resume el registro', () => {
  assert.deepEqual(front.contar(FILAS), { fotos: 4, atadas: 2, sinAtar: 1, porDecidir: 1, revisar: 2 });
  assert.deepEqual(front.contar([]), { fotos: 0, atadas: 0, sinAtar: 0, porDecidir: 0, revisar: 0 });
});

test('urlFoto solo acepta rutas del propio origen', () => {
  assert.equal(front.urlFoto('foto/img-36'), 'foto/img-36');
  assert.equal(front.urlFoto('/foto/img-36'), '/foto/img-36');
  assert.equal(front.urlFoto('javascript:alert(1)'), '');
  assert.equal(front.urlFoto('//evil.example/x'), '');
  assert.equal(front.urlFoto(''), '');
  assert.equal(front.urlFoto(null), '');
});

test('esc escapa los cinco caracteres peligrosos', () => {
  assert.equal(front.esc('<b>&"\''), '&lt;b&gt;&amp;&quot;&#39;');
  assert.equal(front.esc(null), '');
  assert.equal(front.esc(10), '10');
});

// --------------------------------------------------------------------------
/*
 * El cableado: iniciar() corre contra un DOM armado con los ids REALES de
 * index.html. Si el JS pide un id que el HTML no define, getElementById
 * devuelve null y el test revienta — que es el bug que se está arreglando.
 */
function nodo(id) {
  const oyentes = {};
  return {
    id,
    value: '',
    textContent: '',
    innerHTML: '',
    hidden: true,
    style: {},
    dataset: {},
    classList: { add() {}, remove() {}, toggle() {} },
    addEventListener(tipo, fn) { (oyentes[tipo] ||= []).push(fn); },
    disparar(tipo, evento = {}) { for (const fn of oyentes[tipo] || []) fn({ target: this, ...evento }); },
  };
}

function crearDoc() {
  const nodos = {};
  for (const id of idsHtml) nodos[id] = nodo(id);
  return { nodos, getElementById(id) { return nodos[id] ?? null; } };
}

const CRUCE = {
  generado: '2026-10-23T21:42:50.984Z',
  evaluacion: '8f90ad9f',
  origen: 'out-71/registro.json',
  resumen: { total_bruto: 400 },
  registro: FILAS,
};

const esperar = () => new Promise((r) => setTimeout(r, 0));

async function arrancar(cruce = CRUCE) {
  const doc = crearDoc();
  const llamadas = [];
  const pedir = (url, opciones) => {
    llamadas.push({ url, opciones });
    if (url === 'api/cruce') return Promise.resolve(cruce);
    if (url === 'api/correcciones') return Promise.resolve({ ok: true, correcciones: 1, tab: 'Correcciones' });
    if (url === 'api/push') return Promise.resolve({ ok: true, filas: 71, tab: 'Cruce' });
    return Promise.reject(new Error('url inesperada: ' + url));
  };
  front.iniciar(doc, pedir);
  await esperar();
  return { doc, n: doc.nodos, llamadas };
}

const filasDe = (n) => (n.tbody.innerHTML.match(/<tr>/g) || []).length;

test('iniciar pinta KPIs y tabla', async () => {
  const { n, llamadas } = await arrancar();
  assert.deepEqual(llamadas.map((l) => l.url), ['api/cruce']);
  assert.equal(String(n['kpi-fotos'].textContent), '4');
  assert.equal(String(n['kpi-atadas'].textContent), '2');
  assert.equal(String(n['kpi-sinar'].textContent), '1');
  assert.equal(String(n['kpi-asistentes'].textContent), '400');
  assert.equal(filasDe(n), 4);
  assert.match(n['tabla-resumen'].textContent, /4 filas/);
  assert.match(n['tabla-resumen'].textContent, /2 requieren revisión/);
  assert.match(n['footer-meta'].textContent, /8f90ad9f/);
  assert.equal(n.aviso.hidden, true);
});

test('los filtros re-pintan la tabla', async () => {
  const { n } = await arrancar();
  n['in-2'].value = 'df9f7b38';
  n['in-2'].disparar('input');
  assert.equal(filasDe(n), 1);
  assert.match(n.tbody.innerHTML, /img-36/);

  n['in-2'].value = '';
  n['in-2'].disparar('input');
  n['in-4'].value = 'Sin atar';
  n['in-4'].disparar('change');
  assert.equal(filasDe(n), 1);
  assert.match(n.tbody.innerHTML, /img-61/);
  assert.match(n['tabla-nota'].textContent, /Mostrando 1 de 4/);

  n['in-1'].value = 'no-existe';
  n['in-1'].disparar('input');
  assert.equal(filasDe(n), 0);
  assert.match(n['tabla-nota'].textContent, /Ninguna fila coincide/);
});

test('Guardar sin ediciones no llama a la API', async () => {
  const { n, llamadas } = await arrancar();
  n['btn-guardar'].disparar('click');
  await esperar();
  assert.equal(llamadas.length, 1, 'solo la carga inicial');
  assert.match(n.aviso.textContent, /No hay correcciones para guardar/);
  assert.equal(n.aviso.hidden, false);
});

test('Guardar con una edición manda una corrección', async () => {
  const { n, llamadas } = await arrancar();
  n.tbody.disparar('input', {
    target: { value: '7', dataset: { edit: 'img-36' }, classList: { add() {} } },
  });
  n['btn-guardar'].disparar('click');
  await esperar();
  assert.equal(llamadas.length, 2);
  assert.equal(llamadas[1].url, 'api/correcciones');
  assert.equal(llamadas[1].opciones.method, 'POST');
  const cuerpo = JSON.parse(llamadas[1].opciones.body);
  assert.deepEqual(cuerpo.correcciones, [
    { id: 'df9f7b38', archivo: 'img-36', totalAnterior: 1, totalCorregido: '7' },
  ]);
  assert.equal(cuerpo.registro.length, 4);
  assert.match(n.aviso.textContent, /Guardado: 1 correccion/);
});

test('Subir a Sheets hace POST a api/push', async () => {
  const { n, llamadas } = await arrancar();
  n['btn-push'].disparar('click');
  await esperar();
  assert.equal(llamadas[1].url, 'api/push');
  assert.equal(llamadas[1].opciones.method, 'POST');
  assert.match(n.aviso.textContent, /Cruce subido: 71 filas/);
});

test('un error de la API se muestra en el aviso', async () => {
  const { n } = await arrancar({ error: 'falta bench/out-71/registro.json' });
  assert.match(n.aviso.textContent, /No se pudo cargar el cruce: falta bench/);
  assert.equal(n.aviso.hidden, false);
  assert.equal(filasDe(n), 0);
});

test('la tabla escapa el contenido de las filas', async () => {
  const { n } = await arrancar({
    ...CRUCE,
    registro: [{
      archivo: '<img src=x onerror=alert(1)>',
      idProgramacion: '"><script>x</script>',
      accion: 'ASIGNADO',
      lugar: 'a & b',
      lugarProgramacion: '',
      veredicto: 'OK',
      total: 1,
      confianza: 'si',
      fotoUrl: 'javascript:alert(1)',
    }],
  });
  assert.equal(/<img|<script/.test(n.tbody.innerHTML), false, 'no hay etiquetas inyectadas');
  assert.match(n.tbody.innerHTML, /&lt;img/);
  assert.equal(/javascript:/.test(n.tbody.innerHTML), false, 'el href no lleva un esquema ejecutable');
});
