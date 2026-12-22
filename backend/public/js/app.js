/**
 * app.js — el frente del cruce (legacy, v1).
 *
 * El operador decide MIRANDO el papel: cada fila es una foto de lista de
 * asistencia y el nombre del archivo abre esa foto. Los KPI y la tabla salen
 * de api/cruce, que devuelve una fila por foto.
 *
 * El HTML y este archivo son de la misma generación: index.html define
 * tabla/tbody, in-1..in-4, los KPI y los botones; acá no se busca ningún otro
 * id. Un test lo verifica, porque el frente se rompió exactamente por eso.
 *
 * Las funciones puras se exportan por module.exports para probarlas en node;
 * en el navegador el archivo se carga como script clásico y arranca solo.
 */
(function () {
  'use strict';

  var ETIQUETA = { 'atada': 'Atada', 'sin-atar': 'Sin atar', 'por-decidir': 'Por decidir' };
  var OPCION_ESTADO = { 'Atadas': 'atada', 'Sin atar': 'sin-atar', 'Por decidir': 'por-decidir' };

  function texto(v) {
    return v === null || v === undefined ? '' : String(v);
  }

  /** Escapa para HTML: sirve para texto y para atributos. */
  function esc(v) {
    return texto(v)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  /**
   * URL de la foto: solo rutas del propio origen. Un esquema (javascript:) o
   * una ruta protocol-relative (//otro) no se ponen en un href.
   */
  function urlFoto(v) {
    var s = texto(v).trim();
    if (s === '' || s.indexOf('//') === 0 || /^[a-z][a-z0-9+.-]*:/i.test(s)) {
      return '';
    }
    return s;
  }

  /**
   * Estado del cruce de una fila, según la acción que decidió el pipeline:
   * ASIGNADO / SIN ATAR / DECIDIR. Una acción que no se conoce se resuelve por
   * el dato duro: si tiene o no programación.
   */
  function clasificar(fila) {
    var accion = texto(fila && fila.accion).trim().toUpperCase();
    if (accion === 'ASIGNADO') return 'atada';
    if (accion === 'SIN ATAR') return 'sin-atar';
    if (accion === 'DECIDIR') return 'por-decidir';
    return texto(fila && fila.idProgramacion).trim() !== '' ? 'atada' : 'sin-atar';
  }

  /** Los cuatro filtros se combinan con Y. */
  function filtrar(registro, filtros) {
    var f = filtros || {};
    var busqueda = texto(f.texto).trim().toLowerCase();
    var id = texto(f.idProgramacion).trim();
    var sede = texto(f.sede).trim().toLowerCase();
    var estado = OPCION_ESTADO[f.estado] || null;

    return (registro || []).filter(function (fila) {
      if (id !== '' && texto(fila.idProgramacion).trim() !== id) return false;
      if (sede !== '' && texto(fila.lugarProgramacion).toLowerCase().indexOf(sede) === -1) return false;
      if (estado !== null && clasificar(fila) !== estado) return false;
      if (busqueda !== '') {
        var heno = [fila.archivo, fila.idProgramacion, fila.lugar].map(texto).join(' ').toLowerCase();
        if (heno.indexOf(busqueda) === -1) return false;
      }
      return true;
    });
  }

  function contar(registro) {
    var c = { fotos: 0, atadas: 0, sinAtar: 0, porDecidir: 0, revisar: 0 };
    (registro || []).forEach(function (fila) {
      c.fotos++;
      var clase = clasificar(fila);
      if (clase === 'atada') c.atadas++;
      else if (clase === 'sin-atar') c.sinAtar++;
      else c.porDecidir++;
      if (texto(fila.veredicto).trim().toUpperCase() === 'REVISAR') c.revisar++;
    });
    return c;
  }

  function fechaCorte(v) {
    var m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(texto(v));
    return m ? m[3] + '/' + m[2] + '/' + m[1] + ' ' + m[4] + ':' + m[5] + ' UTC' : texto(v);
  }

  /**
   * Arranca el frente contra un documento y un cliente de API. Los dos entran
   * por parámetro para poder probarlo sin navegador.
   */
  function iniciar(doc, pedir) {
    var D = null;
    var edits = {};

    function el(id) { return doc.getElementById(id); }
    function set(id, v) { var e = el(id); if (e) e.textContent = v; }

    function aviso(mensaje, malo) {
      var a = el('aviso');
      if (!a) return;
      a.hidden = !mensaje;
      a.textContent = mensaje || '';
      a.style.borderColor = malo ? 'var(--status-danger)' : 'var(--status-warning)';
    }

    function filtros() {
      return {
        texto: el('in-1').value,
        idProgramacion: el('in-2').value,
        sede: el('in-3').value,
        estado: el('in-4').value,
      };
    }

    function filaHtml(fila) {
      var clase = clasificar(fila);
      var revisar = texto(fila.veredicto).trim().toUpperCase() === 'REVISAR';
      var motivo = texto(fila.porque) || texto(fila.motivo);
      var href = urlFoto(fila.fotoUrl);
      var archivo = esc(fila.archivo);
      var editado = edits[fila.archivo] !== undefined;
      var total = editado
        ? edits[fila.archivo]
        : (fila.total === null || fila.total === undefined ? '' : fila.total);

      return '<tr>' +
        '<td>' + (href ? '<a href="' + esc(href) + '" target="_blank" rel="noopener">' + archivo + '</a>' : archivo) + '</td>' +
        '<td>' + esc(fila.idProgramacion) + '</td>' +
        '<td title="' + esc(motivo) + '">' + esc(ETIQUETA[clase]) + (revisar ? ' · REVISAR' : '') + '</td>' +
        '<td>' + esc(fila.fecha) + '</td>' +
        '<td class="num">' + esc(fila.hora) + '</td>' +
        '<td>' + esc(fila.lugar) + '</td>' +
        '<td>' + esc(fila.psicologo) + '</td>' +
        '<td class="num"><input type="number" min="0" step="1" data-edit="' + esc(fila.archivo) + '" value="' + esc(total) + '"' + (editado ? ' class="editado"' : '') + '></td>' +
        '<td class="num">' + esc(fila.confianza) + '</td>' +
        '</tr>';
    }

    function pintar() {
      if (!D) return;
      var registro = D.registro || [];
      var c = contar(registro);

      set('kpi-fotos', c.fotos);
      set('kpi-atadas', c.atadas);
      set('kpi-sinar', c.sinAtar);
      set('kpi-asistentes', (D.resumen && D.resumen.total_bruto) || 0);
      set('tabla-resumen',
        c.fotos + ' filas · ' + c.atadas + ' atadas · ' + c.sinAtar + ' sin atar · ' +
        c.porDecidir + ' por decidir · ' + c.revisar + ' requieren revisión');

      var visibles = filtrar(registro, filtros());
      el('tbody').innerHTML = visibles.map(filaHtml).join('');
      set('tabla-nota',
        visibles.length === 0 ? 'Ninguna fila coincide con los filtros.'
          : visibles.length < registro.length ? 'Mostrando ' + visibles.length + ' de ' + registro.length + '.'
          : '');
      set('footer-meta',
        'Corte ' + fechaCorte(D.generado) + ' · evaluación ' + texto(D.evaluacion) + ' · ' + texto(D.origen));
    }

    function cargar() {
      return pedir('api/cruce').then(function (d) {
        if (d && d.error) {
          aviso('No se pudo cargar el cruce: ' + d.error, true);
          return;
        }
        D = d;
        edits = {};
        aviso('');
        pintar();
      }).catch(function (e) {
        aviso('No se pudo cargar el cruce: ' + e.message, true);
      });
    }

    el('in-1').addEventListener('input', pintar);
    el('in-2').addEventListener('input', pintar);
    el('in-3').addEventListener('input', pintar);
    el('in-4').addEventListener('change', pintar);

    /* El total es lo único editable: es lo que el operador corrige a mano. */
    el('tbody').addEventListener('input', function (e) {
      var t = e.target;
      if (t && t.dataset && t.dataset.edit) {
        edits[t.dataset.edit] = t.value;
        t.classList.add('editado');
      }
    });

    el('btn-guardar').addEventListener('click', function () {
      var registro = (D && D.registro) || [];
      var correcciones = [];
      registro.forEach(function (p) {
        if (edits[p.archivo] !== undefined && Number(edits[p.archivo]) !== Number(p.total || 0)) {
          correcciones.push({
            id: p.idProgramacion,
            archivo: p.archivo,
            totalAnterior: p.total,
            totalCorregido: edits[p.archivo],
          });
        }
      });
      if (!correcciones.length) {
        aviso('No hay correcciones para guardar.');
        return;
      }
      pedir('api/correcciones', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ correcciones: correcciones, registro: registro }),
      })
        .then(function (d) {
          if (d.error) { aviso('Error guardando: ' + d.error, true); return; }
          aviso('Guardado: ' + d.correcciones + ' correccion(es) en la pestaña ' + d.tab + '.');
        })
        .catch(function (e) { aviso('Error guardando: ' + e.message, true); });
    });

    el('btn-push').addEventListener('click', function () {
      pedir('api/push', { method: 'POST' })
        .then(function (d) {
          if (d.error) { aviso('Error subiendo: ' + d.error, true); return; }
          aviso('Cruce subido: ' + d.filas + ' filas en la pestaña ' + d.tab + '.');
        })
        .catch(function (e) { aviso('Error subiendo: ' + e.message, true); });
    });

    cargar();
  }

  function pedirConFetch(url, opciones) {
    return fetch(url, opciones).then(function (r) {
      return r.text().then(function (t) {
        try {
          return JSON.parse(t);
        } catch (e) {
          throw new Error('La API no devolvió JSON (HTTP ' + r.status + ').');
        }
      });
    });
  }

  var api = {
    esc: esc,
    urlFoto: urlFoto,
    clasificar: clasificar,
    filtrar: filtrar,
    contar: contar,
    iniciar: iniciar,
  };

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = api;
  }

  if (typeof document !== 'undefined') {
    var arrancar = function () { iniciar(document, pedirConFetch); };
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', arrancar);
    } else {
      arrancar();
    }
  }
})();
