#!/usr/bin/env node
// build-review-app.mjs -- derive the review table from .plantilla.html.
//
// The template is the source of truth. This script copies it whole, replaces the
// 38 placeholders, swaps the example <main> for the review UI, puts the logic in
// render(), and defines the APP_HOOKS the skeleton calls. The canonical file is
// never modified.
//
// The data ships as review-data.js (a plain script assigning a global) because
// the app is opened by double-click, where fetch() of a local file is blocked.

import { readFile, writeFile } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const SKILL = resolve(HERE, '..', '..', '.opencode', 'skills', 'estandar-ui-ux-micro-apps');
const TPL = join(SKILL, '.plantilla.html');
const OUT = resolve(HERE, '..', 'asistencia-review', 'index.html');

let html = await readFile(TPL, 'utf8');
const antes = html.length;

// --- 1. the 38 placeholders --------------------------------------------------
const REEMPLAZOS = {
  '{{si}}': 'AB',
  '{{nombre}}': 'Control de Asistencias',
  '{{desc}}': 'Listas de asistencia en papel contra la planta maestra de programaciones',
  '{{ver}}': 'v1',
  '{{prefijo}}': 'asb',
  '{{formatos}}': '.json',
  '{{extensiones}}': '.json',
  '{{marca}}': 'AvVillas',
  '{{empresa}}': 'AvVillas',
  '{{proyecto}}': 'BRP',
  '{{tit_entrada}}': 'Filtros',
  '{{tit_salida}}': 'Programaciones',
  '{{etq1}}': 'Buscar',
  '{{etq2}}': 'Fecha desde',
  '{{etq3}}': 'Fecha hasta',
  '{{etq4}}': 'Sede',
  '{{etq5}}': 'Estado',
  '{{opc1}}': 'Todos',
  '{{opc2}}': 'Solo pendientes (6 y 7)',
  '{{etq6}}': 'Psicólogo',
  '{{etq7}}': 'Sede exacta',
  '{{etq8}}': 'Mín. asistentes',
  '{{val}}': '',
  '{{kpi1}}': 'Para cargar',
  '{{kpi2}}': 'Sin foto',
  '{{kpi3}}': 'Fecha dudosa',
  '{{kpi4}}': 'Asistentes verificados',
  '{{kpi_val}}': '0',
  '{{col1}}': 'Programación',
  '{{col2}}': 'Sede',
  '{{col3}}': 'Psicólogo',
  '{{coln4}}': 'Fecha',
  '{{coln5}}': 'Hora',
  '{{coln6}}': 'Estado',
  '{{coln7}}': 'Fotos',
  '{{coln8}}': 'Total',
  '{{coln9}}': 'Confianza',
  '{{coln10}}': 'Días',
};

for (const [k, v] of Object.entries(REEMPLAZOS)) {
  html = html.split(k).join(v);
}

// The template's instructional header comment contains the literal "{{...}}"
// as an example of the syntax. Every existing micro-app in the repo has zero
// "{{" -- they dropped that comment. The gate strips comments, so this is not
// about passing the gate; it is about the house rule.
{
  const i = html.indexOf('<!--', html.indexOf('</title>'));
  const j = i === -1 ? -1 : html.indexOf('-->', i);
  if (i !== -1 && j !== -1) html = html.slice(0, i) + html.slice(j + 3);
}

const sobrantes = html.match(/\{\{[^}]*\}\}/g);
if (sobrantes) {
  console.error(`quedaron placeholders sin reemplazar: ${[...new Set(sobrantes)].join(', ')}`);
  process.exit(1);
}

// --- 2. the review <main> ----------------------------------------------------
// The example main is replaced wholesale; the gate ignores <main> by design.
// The standard classes (card, grid-4, kpi, table-container, field) are kept.
const MAIN = `  <main>
    <section class="grid-4" style="margin-bottom: var(--gap-lg);">
      <div class="card kpi">
        <div class="kpi-label">Para cargar</div>
        <div class="kpi-value" id="kpi-cargar">0</div>
      </div>
      <div class="card kpi kpi--b">
        <div class="kpi-label">Sin foto</div>
        <div class="kpi-value" id="kpi-sinfoto">0</div>
      </div>
      <div class="card kpi kpi--c">
        <div class="kpi-label">Fecha dudosa</div>
        <div class="kpi-value" id="kpi-dudosa">0</div>
      </div>
      <div class="card kpi kpi--d">
        <div class="kpi-label">Asistentes verificados</div>
        <div class="kpi-value" id="kpi-asistentes">0</div>
      </div>
    </section>

    <section class="card" style="margin-bottom: var(--gap-lg);">
      <h2>Filtros</h2>
      <div class="grid-4">
        <div class="field">
          <label for="in-1">Buscar</label>
          <input type="text" id="in-1" value="" placeholder="id, sede o foto">
        </div>
        <div class="field">
          <label for="in-2">Fecha desde</label>
          <input type="text" id="in-2" value="" placeholder="dd/mm/aaaa">
        </div>
        <div class="field">
          <label for="in-3">Fecha hasta</label>
          <input type="text" id="in-3" value="" placeholder="dd/mm/aaaa">
        </div>
        <div class="field">
          <label for="in-4">Sede</label>
          <input type="text" id="in-4" value="" placeholder="parte del nombre">
        </div>
        <div class="field">
          <label for="in-5">Estado</label>
          <select id="in-5">
            <option>Todos</option>
            <option>Solo pendientes (6 y 7)</option>
          </select>
        </div>
        <div class="field">
          <label for="in-6">Psicólogo</label>
          <input type="text" id="in-6" value="" placeholder="parte del nombre">
        </div>
        <div class="field">
          <label for="in-7">Mín. asistentes</label>
          <input type="text" id="in-7" value="" placeholder="0">
        </div>
        <div class="field">
          <label for="in-8">Solo con foto</label>
          <input type="text" id="in-8" value="" placeholder="si / no">
        </div>
      </div>
    </section>

    <section class="card" style="margin-bottom: var(--gap-lg);">
      <h2>Programaciones</h2>
      <p class="hint" id="tabla-resumen"></p>
      <div class="table-container">
        <table id="tabla-programaciones">
          <thead>
            <tr>
              <th>Programación</th><th>Sede</th><th>Psicólogo</th>
              <th class="num">Fecha</th>
              <th class="num">Hora</th>
              <th class="num">Estado</th>
              <th class="num">Fotos</th>
              <th class="num">Total</th>
              <th class="num">Confianza</th>
              <th class="num">Días</th>
            </tr>
          </thead>
          <tbody id="tbody-programaciones"></tbody>
        </table>
      </div>
      <div class="hint" id="tabla-nota"></div>
    </section>

    <section class="card">
      <h2>Fotos sin atar</h2>
      <p class="hint">Estas no pudieron cruzarse con ninguna programación. Cada una necesita una mirada contra el papel.</p>
      <div class="table-container">
        <table id="tabla-sinatar">
          <thead>
            <tr>
              <th>Foto</th><th>Motivo</th>
              <th class="num">Asistentes</th>
            </tr>
          </thead>
          <tbody id="tbody-sinatar"></tbody>
        </table>
      </div>
    </section>
  </main>`;

const mainRe = /<main>[\s\S]*?<\/main>/;
if (!mainRe.test(html)) {
  console.error('no se encontro el <main> de la plantilla');
  process.exit(1);
}
html = html.replace(mainRe, MAIN);

// --- 3. the app CSS: a THIRD <style>, after the two canonical ones ----------
const CSS = `
  <style>
    /* CSS de la app. Solo tokens de la plantilla: nada de colores inventados. */
    .hint { color: var(--text-dim); font-size: 0.85rem; margin: 0 0 var(--gap-sm); }
    .badge {
      display: inline-block; padding: 1px 7px; border-radius: 999px;
      font-size: 0.72rem; font-weight: 600; letter-spacing: 0.01em;
      border: 1px solid var(--border);
    }
    .badge--cargar { color: var(--accent); border-color: var(--accent); }
    .badge--buscar  { color: var(--danger); border-color: var(--danger); }
    .badge--ok     { color: var(--text-dim); }
    .badge--dudosa { color: var(--warn); border-color: var(--warn); }
    .mono { font-family: ui-monospace, "SFMono-Regular", Menlo, monospace; font-size: 0.8rem; }
    td.num input {
      width: 5.5rem; text-align: right; padding: 4px 8px;
      border: 1px solid var(--border); border-radius: 6px;
      background: var(--surface); color: var(--text);
      font: inherit; font-variant-numeric: tabular-nums;
    }
    td.num input:focus { outline: 2px solid var(--accent); outline-offset: 1px; }
    td.num input.dudoso { border-color: var(--warn); background: var(--warn-bg, transparent); }
    td.num input.editado { border-color: var(--accent); }
    .fotos { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 4px; }
    .foto-pill {
      font-size: 0.7rem; padding: 1px 6px; border-radius: 5px;
      border: 1px solid var(--border); color: var(--text-dim);
    }
    .foto-pill b { color: var(--text); font-weight: 600; }
  </style>`;

// after the second canonical <style>
const styles = [...html.matchAll(/<style>([\s\S]*?)<\/style>/g)];
if (styles.length < 2) {
  console.error(`se esperaban 2 bloques <style>, hay ${styles.length}`);
  process.exit(1);
}
const second = styles[1];
const insertAt = second.index + second[0].length;
html = html.slice(0, insertAt) + CSS + html.slice(insertAt);

// --- 4. the data script, before the main script -----------------------------
// A <script src> is ignored by the gate ("los <script src=...> se ignoran a
// proposito"), so the data file does not disturb any canonical region.
//
// Insert by index, not by replacing "<script>\n": the template uses CRLF, so a
// literal match against LF silently inserts nothing.
{
  const sinSrc = [...html.matchAll(/<script(?![^>]*\bsrc=)[^>]*>/g)];
  const ultimo = sinSrc[sinSrc.length - 1];
  if (!ultimo) {
    console.error('no se encontro el <script> principal');
    process.exit(1);
  }
  const at = ultimo.index;
  html = html.slice(0, at) + '<script src="review-data.js"></script>\n' + html.slice(at);
}

// --- 5. render() and the APP_HOOKS -----------------------------------------
const APPJS = `
function render() {
  var D = window.REVIEW_DATA || { resumen: {}, programaciones: [], sinAtar: [] };
  var q = function (id) { var e = document.getElementById(id); return e ? e.value.trim() : ''; };
  var texto = q('in-1').toLowerCase();
  var desde = q('in-2');
  var hasta = q('in-3');
  var sede = q('in-4').toLowerCase();
  var estado = q('in-5');
  var psic = q('in-6').toLowerCase();
  var minA = parseInt(q('in-7'), 10);
  var soloFoto = q('in-8').toLowerCase();

  var edits = window.__edits || (window.__edits = {});

  var dentro = function (p) {
    if (texto) {
      var heno = (p.id + ' ' + p.lugar + ' ' + p.psicologo + ' ' +
        (p.fotos || []).map(function (f) { return f.archivo; }).join(' ')).toLowerCase();
      if (heno.indexOf(texto) === -1) return false;
    }
    if (desde && p.fecha < desde) return false;
    if (hasta && p.fecha > hasta) return false;
    if (sede && (p.lugar || '').toLowerCase().indexOf(sede) === -1) return false;
    if (psic && (p.psicologo || '').toLowerCase().indexOf(psic) === -1) return false;
    if (estado.indexOf('pendientes') !== -1 && !(p.estado === '6' || p.estado === '7')) return false;
    if (!isNaN(minA) && (edits[p.id] !== undefined ? edits[p.id] : p.total) < minA) return false;
    if (soloFoto) {
      var tiene = (p.fotos || []).length > 0;
      if (soloFoto === 'si' && !tiene) return false;
      if (soloFoto === 'no' && tiene) return false;
    }
    return true;
  };

  var r = D.resumen || {};
  var set = function (id, v) { var e = document.getElementById(id); if (e) e.textContent = v; };
  set('kpi-cargar', r.para_cargar || 0);
  set('kpi-sinfoto', r.sin_foto || 0);
  set('kpi-dudosa', r.con_fecha_dudosa || 0);
  set('kpi-asistentes', r.asignados || 0);

  var tb = document.getElementById('tbody-programaciones');
  var hoy = new Date();
  var filas = (D.programaciones || []).filter(dentro).sort(function (a, b) {
    if (a.accion !== b.accion) {
      var orden = { 'CARGAR ASISTENCIA': 0, 'DECIDIR SESION': 1, 'revisar-estado': 2, 'BUSCAR FOTO': 3, ok: 4 };
      // ?? and not ||: orden['CARGAR ASISTENCIA'] is 0, and 0 || 9 is 9 -- which sent the
      // most urgent rows to the BOTTOM.
      return (orden[a.accion] ?? 9) - (orden[b.accion] ?? 9);
    }
    return (a.fecha || '') < (b.fecha || '') ? 1 : -1;
  });

  var html2 = '';
  var suma = 0;
  filas.forEach(function (p) {
    var val = edits[p.id] !== undefined ? edits[p.id] : (p.total || 0);
    suma += val;
    var cls = p.accion === 'CARGAR ASISTENCIA' ? 'badge--cargar'
      : p.accion === 'BUSCAR FOTO' ? 'badge--buscar'
      : p.accion === 'DECIDIR SESION' ? 'badge--dudosa' : 'badge--ok';
    // The confidence is per FIELD of the photo, and only the Total is stable
    // across the three runs. The field is f.confianza.total, not a flat flag.
    var conFotos = p.fotos || [];
    var conf = conFotos.length
      ? Math.round((conFotos.filter(function (f) { return f.confianza && f.confianza.total; }).length / conFotos.length) * 100)
      : null;
    var dias = '';
    var f = (p.fecha || '').split('/');
    if (f.length === 3) {
      var d = new Date(Number(f[2]), Number(f[1]) - 1, Number(f[0]));
      if (!isNaN(d.getTime())) {
        var diff = Math.floor((hoy - d) / 86400000);
        dias = diff >= 0 ? diff : '';
      }
    }
    var pills = (p.fotos || []).map(function (x) {
      var ok = x.confianza && x.confianza.total;
      return '<span class="foto-pill"' + (ok ? '' : ' style="border-color:var(--warn)"') + '>' +
        '<b>' + (x.total || 0) + '</b> ' + (x.lugar || 'sin sede').slice(0, 24) + '</span>';
    }).join('');
    html2 += '<tr>' +
      '<td><span class="mono">' + p.id + '</span><br><span class="badge ' + cls + '">' +
        p.accion + '</span>' + (pills ? '<div class="fotos">' + pills + '</div>' : '') + '</td>' +
      '<td>' + (p.lugar || '') + '</td>' +
      '<td>' + (p.psicologo || '') + '</td>' +
      '<td class="num">' + (p.fecha || '') + '</td>' +
      '<td class="num">' + (p.hora || '') + '</td>' +
      '<td class="num">' + (p.estado || '') + '</td>' +
      '<td class="num">' + (p.fotos || []).length + '</td>' +
      '<td class="num"><input type="number" min="0" data-prog="' + p.id + '" value="' + val +
        '"' + (p.total === 0 ? ' class="dudoso"' : '') + '></td>' +
      '<td class="num">' + (conf === null ? '-' : conf + '%') + '</td>' +
      '<td class="num">' + dias + '</td>' +
      '</tr>';
  });
  if (tb) tb.innerHTML = html2 || '<tr><td colspan="10">Sin programaciones para estos filtros.</td></tr>';

  var st = document.getElementById('tbody-sinatar');
  var sh = '';
  (D.sinAtar || []).forEach(function (x) {
    sh += '<tr><td class="mono">' + (x.foto || '') + '</td><td>' + (x.motivo || '') +
      '</td><td class="num">' + (x.total || 0) + '</td></tr>';
  });
  if (st) st.innerHTML = sh || '<tr><td colspan="3">Ninguna.</td></tr>';

  var res = document.getElementById('tabla-resumen');
  if (res) {
    res.textContent = filas.length + ' de ' + (D.programaciones || []).length +
      ' programaciones · ' + suma + ' asistentes en la vista';
  }
  var nota = document.getElementById('tabla-nota');
  if (nota) {
    nota.innerHTML = 'El <b>Total</b> es el único campo con 3 de 3 corridas de acuerdo (90% de las fotos). ' +
      'Editable: corregí el número y usá <b>Guardar</b> para bajar el JSON con tus correcciones.';
  }
}

window.__edits = {};

APP_HOOKS.collectOutput = function () {
  var D = window.REVIEW_DATA || { programaciones: [] };
  var edits = window.__edits || {};
  var corregidas = [];
  (D.programaciones || []).forEach(function (p) {
    if (edits[p.id] !== undefined && Number(edits[p.id]) !== (p.total || 0)) {
      corregidas.push({ id: p.id, totalAnterior: p.total, totalCorregido: Number(edits[p.id]) });
    }
  });
  return {
    data: {
      evaluacion: D.evaluacion,
      generado: D.generado,
      resumen: D.resumen,
      correcciones: corregidas,
      programaciones: (D.programaciones || []).map(function (p) {
        return {
          id: p.id, fecha: p.fecha, hora: p.hora, estado: p.estado,
          lugar: p.lugar, psicologo: p.psicologo, accion: p.accion,
          total: edits[p.id] !== undefined ? Number(edits[p.id]) : (p.total || 0),
          fotos: p.fotos || [],
        };
      }),
    },
  };
};

APP_HOOKS.applyOutput = function (o) {
  var d = (o && o.data) || {};
  window.__edits = {};
  (d.programaciones || []).forEach(function (p) {
    if (p.total !== undefined) window.__edits[p.id] = Number(p.total);
  });
  if (d.programaciones) window.REVIEW_DATA.programaciones = d.programaciones;
  render();
};

APP_HOOKS.clearState = function () {
  window.__edits = {};
  render();
};

document.addEventListener('input', function (e) {
  var t = e.target;
  if (t && t.dataset && t.dataset.prog) {
    window.__edits[t.dataset.prog] = Number(t.value);
    t.classList.add('editado');
  }
});
`;

const renderRe = /function render\(\) \{[^\n]*\}/;
if (!renderRe.test(html)) {
  console.error('no se encontro "function render() {" en la plantilla');
  process.exit(1);
}
html = html.replace(renderRe, APPJS.trimStart());

await writeFile(OUT, html, 'utf8');
console.log(`index.html -> ${OUT}`);
console.log(`  ${antes} -> ${html.length} bytes`);
const queda = html.match(/\{\{[^}]*\}\}/g);
console.log(`  placeholders restantes: ${queda ? [...new Set(queda)].join(', ') : '0'}`);