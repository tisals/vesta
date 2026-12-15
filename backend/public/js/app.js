<?php
/**
 * app.js -- the miniapp front.
 *
 * TWO TABLES, like the Appsheet app it replaces:
 *   Programaciones  the master rows, with the images that support each one
 *   Imagenes        one row per photo, with the basic data and the FK
 *
 * The operator decides by LOOKING at the paper, so clicking a row opens the
 * photo next to its extracted data. And the first thing the screen has to say
 * is which photos need a human and why -- that is the `veredicto`, not a
 * column of percentages to interpret.
 *
 * The data comes from the API, not from a global in a sibling file: this is a
 * miniapp, served by the PHP that also owns the Sheets credential.
 */

(function () {
  var D = null;
  var edits = {};
  var vista = 'imagenes';
  var filtro = 'revisar';
  var seleccionada = null;

  function q(id) { var e = document.getElementById(id); return e ? e.value.trim() : ''; }
  function set(id, v) { var e = document.getElementById(id); if (e) e.textContent = v; }

  function aviso(texto, malo) {
    var a = document.getElementById('aviso');
    if (!a) return;
    a.hidden = !texto;
    a.textContent = texto || '';
    a.style.borderColor = malo ? 'var(--status-danger)' : 'var(--status-warning)';
  }

  function esc(s) {
    return String(s === null || s === undefined ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  }

  function imagenes() { return (D && D.registro) || []; }

  function sesionDe(idProg) {
    var rs = imagenes().filter(function (r) { return r.idProgramacion === idProg; });
    return {
      fotos: rs.length,
      total: rs.reduce(function (a, r) { return a + (Number(r.total) || 0); }, 0),
      revisar: rs.filter(function (r) { return r.veredicto === 'REVISAR'; }).length,
      lugares: rs.map(function (r) { return r.lugar; }).filter(Boolean),
    };
  }

  /** Programaciones: the master, with what the photos say about each. */
  function tablaProgramaciones() {
    var porId = new Map();
    imagenes().forEach(function (r) {
      if (!r.idProgramacion) return;
      if (!porId.has(r.idProgramacion)) porId.set(r.idProgramacion, []);
      porId.get(r.idProgramacion).push(r);
    });

    var texto = q('p-buscar').toLowerCase();
    var soloRevisar = document.getElementById('p-revisar').checked;

    var html = '';
    var n = 0;
    porId.forEach(function (rs, idProg) {
      var primero = rs[0];
      var p = primero.estadoProgramacion || '';
      var rev = rs.filter(function (r) { return r.veredicto === 'REVISAR'; }).length;
      if (soloRevisar && rev === 0) return;
      var heno = (idProg + ' ' + primero.lugarProgramacion + ' ' + primero.psicologo).toLowerCase();
      if (texto && heno.indexOf(texto) === -1) return;
      n++;
      var total = rs.reduce(function (a, r) { return a + (Number(r.total) || 0); }, 0);
      html += '<tr data-prog="' + esc(idProg) + '" class="fila-prog" style="cursor:pointer">'
        + '<td class="mono">' + esc(idProg) + '</td>'
        + '<td>' + esc(primero.fecha) + '</td>'
        + '<td class="num">' + esc(primero.hora) + '</td>'
        + '<td>' + esc(primero.lugarProgramacion) + '</td>'
        + '<td>' + esc(primero.psicologo) + '</td>'
        + '<td class="num">' + p + '</td>'
        + '<td class="num">' + rs.length + '</td>'
        + '<td class="num">' + total + '</td>'
        + '<td class="num">' + (rev ? '<span class="badge badge--decidir">' + rev + ' a revisar</span>' : '0') + '</td>'
        + '</tr>';
    });

    var tb = document.getElementById('tbody-programaciones');
    if (tb) tb.innerHTML = html || '<tr><td colspan="9">Sin programaciones.</td></tr>';
    set('p-resumen', n + ' programaciones · ' + imagenes().length + ' fotos');
  }

  /** Imagenes: one row per photo, with the FK and the verdict. */
  function tablaImagenes() {
    var texto = q('i-buscar').toLowerCase();
    var html = '';
    var n = 0;
    var sumas = { revisar: 0, ok: 0 };

    imagenes().forEach(function (r) {
      if (r.veredicto === 'REVISAR') sumas.revisar++; else sumas.ok++;
      if (filtro === 'revisar' && r.veredicto !== 'REVISAR') return;
      if (filtro === 'ok' && r.veredicto !== 'OK') return;
      var heno = (r.archivo + ' ' + (r.idProgramacion || '') + ' ' + (r.lugar || '') + ' ' +
        (r.instructor || '')).toLowerCase();
      if (texto && heno.indexOf(texto) === -1) return;
      n++;
      var val = edits[r.archivo] !== undefined ? edits[r.archivo] : (r.total === null ? '' : r.total);
      var cls = r.veredicto === 'OK' ? 'badge--asignado' : 'badge--decidir';
      html += '<tr data-archivo="' + esc(r.archivo) + '" class="fila-img" style="cursor:pointer">'
        + '<td><img class="thumb" src="' + esc(r.fotoUrl) + '" alt="" loading="lazy"></td>'
        + '<td class="mono">' + esc(r.archivo) + '</td>'
        + '<td class="mono">' + esc(r.idProgramacion || '—') + '</td>'
        + '<td><span class="badge ' + cls + '">' + esc(r.veredicto) + '</span></td>'
        + '<td>' + esc(r.fecha) + '</td>'
        + '<td class="num">' + esc(r.hora) + '</td>'
        + '<td>' + esc(r.lugar) + '</td>'
        + '<td>' + esc(r.instructor) + '</td>'
        + '<td class="num"><input type="number" min="0" data-edit="' + esc(r.archivo) + '" value="'
          + esc(val) + '"' + (r.confianza === 'si' ? '' : ' class="dudoso"') + '></td>'
        + '<td class="hint">' + esc(r.porque || '') + '</td>'
        + '</tr>';
    });

    var tb = document.getElementById('tbody-imagenes');
    if (tb) tb.innerHTML = html || '<tr><td colspan="10">Sin fotos.</td></tr>';
    set('i-resumen', n + ' fotos · ' + sumas.revisar + ' a revisar · ' + sumas.ok + ' ok');
  }

  /** The photo, big, next to what was read from it. */
  function abrir(archivo) {
    var r = imagenes().filter(function (x) { return x.archivo === archivo; })[0];
    if (!r) return;
    var d = document.getElementById('detalle');
    d.hidden = false;
    d.innerHTML =
      '<div class="detalle-cabecera">'
      + '<strong class="mono">' + esc(r.archivo) + '</strong>'
      + '<span class="badge ' + (r.veredicto === 'OK' ? 'badge--asignado' : 'badge--decidir') + '">'
      + esc(r.veredicto) + '</span>'
      + '<button id="detalle-cerrar" class="cerrar" aria-label="Cerrar">&times;</button></div>'
      + '<div class="detalle-cuerpo">'
      + '<img class="detalle-foto" src="' + esc(r.fotoUrl) + '" alt="foto de la lista de asistencia">'
      + '<dl class="detalle-datos">'
      + '<dt>idProgramacion</dt><dd class="mono">' + esc(r.idProgramacion || '—') + '</dd>'
      + '<dt>Fecha</dt><dd>' + esc(r.fecha || '—') + '</dd>'
      + '<dt>Hora</dt><dd>' + esc(r.hora || '—') + '</dd>'
      + '<dt>Lugar en la foto</dt><dd>' + esc(r.lugar || '—') + '</dd>'
      + '<dt>Instructor</dt><dd>' + esc(r.instructor || '—') + '</dd>'
      + '<dt>Psicólogo de la sesión</dt><dd>' + esc(r.psicologo || '—') + '</dd>'
      + '<dt>Sede de la sesión</dt><dd>' + esc(r.lugarProgramacion || '—') + '</dd>'
      + '<dt>Total leído</dt><dd>' + esc(r.total === null ? '—' : r.total) + '</dd>'
      + '<dt>Por qué hay que revisarla</dt><dd>' + esc(r.porque || r.motivo || '—') + '</dd>'
      + '</dl></div>';
    document.getElementById('detalle-cerrar').addEventListener('click', function () {
      d.hidden = true;
    });
  }

  function render() {
    if (!D) return;
    var r = D.resumen || {};
    set('kpi-fotos', imagenes().length);
    set('kpi-atadas', imagenes().filter(function (x) { return x.idProgramacion; }).length);
    set('kpi-revisar', imagenes().filter(function (x) { return x.veredicto === 'REVISAR'; }).length);
    set('kpi-asistentes', r.total_bruto || 0);

    document.querySelectorAll('[data-vista]').forEach(function (b) {
      b.classList.toggle('activo', b.dataset.vista === vista);
    });
    document.getElementById('panel-imagenes').hidden = vista !== 'imagenes';
    document.getElementById('panel-programaciones').hidden = vista !== 'programaciones';

    if (vista === 'imagenes') tablaImagenes(); else tablaProgramaciones();
  }

  function cargar() {
    fetch('api/cruce')
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.error) { aviso('No se pudo cargar el cruce: ' + d.error, true); return; }
        D = d;
        render();
      })
      .catch(function (e) { aviso('No se pudo cargar el cruce: ' + e.message, true); });
  }

  document.addEventListener('input', function (e) {
    var t = e.target;
    if (t && t.dataset && t.dataset.edit) {
      edits[t.dataset.edit] = Number(t.value);
      t.classList.add('editado');
      return;
    }
    render();
  });

  document.addEventListener('click', function (e) {
    var f = e.target.closest('.fila-img');
    if (f && e.target.tagName !== 'INPUT') { abrir(f.dataset.archivo); return; }
    var p = e.target.closest('.fila-prog');
    if (p) {
      vista = 'imagenes';
      filtro = 'todas';
      document.getElementById('i-buscar').value = '';
      var sel = document.getElementById('filtro-velo');
      if (sel) sel.value = 'todas';
      render();
      var rs = imagenes().filter(function (x) { return x.idProgramacion === p.dataset.prog; });
      if (rs.length) { abrir(rs[0].archivo); }
      return;
    }
  });

  document.getElementById('btn-guardar').addEventListener('click', function () {
    var correcciones = [];
    imagenes().forEach(function (p) {
      if (edits[p.archivo] !== undefined && Number(edits[p.archivo]) !== Number(p.total || 0)) {
        correcciones.push({
          id: p.idProgramacion, archivo: p.archivo,
          totalAnterior: p.total, totalCorregido: edits[p.archivo],
        });
      }
    });
    if (!correcciones.length) { aviso('No hay correcciones para guardar.'); return; }
    fetch('api/correcciones', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ correcciones: correcciones, registro: imagenes() }),
    })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.error) { aviso('Error guardando: ' + d.error, true); return; }
        aviso('Guardado: ' + d.correcciones + ' correccion(es) en la pestana Correcciones.');
      })
      .catch(function (e) { aviso('Error guardando: ' + e.message, true); });
  });

  document.getElementById('btn-push').addEventListener('click', function () {
    fetch('api/push', { method: 'POST' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.error) { aviso('Error subiendo: ' + d.error, true); return; }
        aviso('Cruce subido: ' + d.filas + ' filas en la pestana ' + d.tab + '.');
      })
      .catch(function (e) { aviso('Error subiendo: ' + e.message, true); });
  });

  document.querySelectorAll('[data-vista]').forEach(function (b) {
    b.addEventListener('click', function () { vista = b.dataset.vista; render(); });
  });
  var velo = document.getElementById('filtro-velo');
  if (velo) velo.addEventListener('change', function () { filtro = velo.value; render(); });

  cargar();
})();
