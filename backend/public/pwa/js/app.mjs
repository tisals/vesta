/* ============================================================================
   PWA de lectura BRP — módulo de la app

   Lo que hace: pide a la API de solo lectura y pinta. No calcula cobertura ni
   niveles de riesgo: si la API dice null, la pantalla dice "Sin dato". Un
   cero inventado se lee como "no vino nadie", que es una afirmación distinta
   y falsa.

   Las funciones puras se exportan para poder probarlas sin navegador
   (tests/js/app.test.mjs); el arranque de la interfaz solo ocurre si hay
   documento.
   ============================================================================ */

const SIN_DATO = 'Sin dato';
const SIN_CIUDAD = '(Sin ciudad)';

// --------------------------------------------------------------- funciones --

/**
 * Resuelve la base de la API contra la URL del documento.
 *
 * Acepta las tres formas útiles: absoluta con esquema
 * ('https://host/api'), relativa a la raíz ('/api') y relativa al documento
 * ('./api').
 */
export function resolverApiBase(base, href) {
  if (base === null || base === undefined) return '';
  const texto = String(base).trim();
  if (texto === '') return '';
  if (/^[a-z][a-z0-9+.-]*:\/\//i.test(texto)) return texto.replace(/\/+$/, '');
  try {
    return new URL(texto, href).href.replace(/\/+$/, '');
  } catch {
    return '';
  }
}

/** Arma la URL de un endpoint descartando los filtros vacíos. */
export function construirUrl(base, endpoint, params) {
  const partes = [];
  const entradas = params && typeof params === 'object' ? Object.entries(params) : [];
  for (const [clave, valor] of entradas) {
    if (valor === null || valor === undefined || valor === '') continue;
    partes.push(`${encodeURIComponent(clave)}=${encodeURIComponent(valor)}`);
  }
  const raiz = String(base).replace(/\/+$/, '');
  const url = `${raiz}/${endpoint}`;
  return partes.length > 0 ? `${url}?${partes.join('&')}` : url;
}

/** Porcentaje con coma decimal. Un null es "Sin dato", nunca 0. */
export function formatearPorcentaje(valor) {
  if (valor === null || valor === undefined) return SIN_DATO;
  const numero = typeof valor === 'number' ? valor : Number(valor);
  if (!Number.isFinite(numero)) return SIN_DATO;
  return `${numero.toFixed(1).replace('.', ',')} %`;
}

/** Entero con separador de miles. Determinista: no depende del locale. */
export function formatearEntero(valor) {
  if (valor === null || valor === undefined) return SIN_DATO;
  const numero = typeof valor === 'number' ? valor : Number(valor);
  if (!Number.isFinite(numero)) return SIN_DATO;
  const signo = numero < 0 ? '-' : '';
  const digitos = String(Math.trunc(Math.abs(numero)));
  return signo + digitos.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

/**
 * Normaliza el payload de `/api/cobertura`. Todo lo que no vino queda en null
 * o en lista vacía: la pantalla distingue "no hay dato" de "hay cero".
 */
export function normalizarCobertura(payload) {
  const esObjeto = (v) => v && typeof v === 'object' && !Array.isArray(v);
  const p = esObjeto(payload) ? payload : {};
  const numero = (v) => (typeof v === 'number' && Number.isFinite(v) ? v : null);
  const lista = (v) => (Array.isArray(v) ? v : []);

  const meta = esObjeto(p.meta) ? p.meta : {};
  const cobertura = esObjeto(p.cobertura) ? p.cobertura : {};
  const denominadores = esObjeto(p.denominadores) ? p.denominadores : {};
  const totales = esObjeto(p.totales) ? p.totales : {};
  const estado = esObjeto(p.estadoProceso) ? p.estadoProceso : {};
  const fuentes = esObjeto(p.fuentes) ? p.fuentes : {};
  const resultados = esObjeto(fuentes.resultados) ? fuentes.resultados : {};
  const filas = typeof resultados.filas === 'number' && Number.isFinite(resultados.filas)
    ? resultados.filas
    : 0;

  return {
    meta: {
      recibidos: numero(meta.recibidos),
      aplicadas: numero(meta.aplicadas),
      anuladas: numero(meta.anuladas),
      sinDiligencia: numero(meta.sinDiligencia),
      retirados: numero(meta.retirados),
      faltantes: numero(meta.faltantes),
    },
    cobertura: {
      oficial: numero(cobertura.oficial),
      bruta: numero(cobertura.bruta),
      asistencia: numero(cobertura.asistencia),
    },
    denominadores: {
      oficial: numero(denominadores.oficial),
      bruta: numero(denominadores.bruta),
      asistencia: numero(denominadores.asistencia),
    },
    totales: {
      asistentes: numero(totales.asistentes),
    },
    porDia: lista(p.porDia),
    porMunicipio: lista(p.porMunicipio),
    porGrupo: lista(p.porGrupo),
    notas: lista(p.notas),
    estadoProceso: {
      corteAsistencia: estado.corteAsistencia ?? null,
      tabulacion: estado.tabulacion ?? null,
      cierreRetiros: estado.cierreRetiros ?? null,
    },
    fuentes: {
      resultados: {
        filas,
        actualizadoEn: resultados.actualizadoEn ?? null,
      },
    },
    hayTabulacion: filas > 0,
  };
}

/** Clave de la copia local. Lleva usuario y evaluación, nunca uno solo. */
export function claveCache(usuario, evaluacion) {
  return `brp_cache_${usuario}_${evaluacion}`;
}

/** La copia local se purga cuando cambia el usuario (o desaparece). */
export function debePurgar(usuarioAnterior, usuarioActual) {
  if (usuarioAnterior === null || usuarioAnterior === undefined) return false;
  if (usuarioActual === null || usuarioActual === undefined) return true;
  return usuarioAnterior !== usuarioActual;
}

/** Etiqueta legible de una fila de municipio. */
export function etiquetaCiudad(fila) {
  if (!fila || !fila.codigo) return SIN_CIUDAD;
  return fila.nombre || SIN_CIUDAD;
}

/** '2026-10-01' o '2026-10-01T08:30:00' → '01/10/2026'. */
export function fechaCorta(iso) {
  if (iso === null || iso === undefined || iso === '') return SIN_DATO;
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(iso));
  if (!m) return SIN_DATO;
  return `${m[3]}/${m[2]}/${m[1]}`;
}

// ------------------------------------------------------------------ interfaz --

if (typeof document !== 'undefined') {
  iniciar();
}

function iniciar() {
  const $ = (sel) => document.querySelector(sel);
  const estado = {
    evaluaciones: [],
    evaluacion: '',
    filtros: {},
    datos: null,
    cargando: false,
  };

  const apiBase = () => resolverApiBase(
    (window.APP_CONFIG && window.APP_CONFIG.apiBase) || './api',
    window.location.href,
  );

  async function pedir(endpoint, params) {
    const url = construirUrl(apiBase(), endpoint, params);
    let respuesta;
    try {
      respuesta = await fetch(url, { headers: { Accept: 'application/json' } });
    } catch {
      throw new Error('No hay conexión con la API. Revisá la red o la URL de config.js.');
    }
    const texto = await respuesta.text();
    let datos;
    try {
      datos = JSON.parse(texto);
    } catch {
      /*
       * Un HTML con 200 es el síntoma de una apiBase equivocada: el server
       * respondió el index de la app en lugar de la API. Decir eso ahorra la
       * media hora de sospechar del backend.
       */
      const pista = respuesta.ok
        ? ` La URL ${url} devolvió HTML, no JSON: revisá apiBase en config.js.`
        : '';
      throw new Error(`La API no devolvió JSON (HTTP ${respuesta.status}).${pista}`);
    }
    if (!respuesta.ok || datos.ok === false) {
      throw new Error(datos.error || `La API respondió HTTP ${respuesta.status}.`);
    }
    return datos;
  }

  // ------------------------------------------------------------- pestañas --

  const tabs = Array.from(document.querySelectorAll('.tab'));
  const paneles = Array.from(document.querySelectorAll('.panel'));

  function activar(nombre) {
    for (const tab of tabs) {
      const activo = tab.dataset.tab === nombre;
      tab.setAttribute('aria-selected', activo ? 'true' : 'false');
    }
    for (const panel of paneles) {
      panel.dataset.activo = panel.id === `panel-${nombre}` ? 'true' : 'false';
    }
    if (window.history && window.history.replaceState) {
      window.history.replaceState(null, '', `#${nombre}`);
    }
  }

  for (const tab of tabs) {
    tab.addEventListener('click', () => activar(tab.dataset.tab));
  }

  const hash = (window.location.hash || '').replace('#', '');
  if (tabs.some((t) => t.dataset.tab === hash)) activar(hash);

  // ----------------------------------------------------------- evaluación --

  async function cargarEvaluaciones() {
    const datos = await pedir('evaluaciones', {});
    estado.evaluaciones = Array.isArray(datos.evaluaciones) ? datos.evaluaciones : [];
    const select = $('#f-evaluacion');
    select.textContent = '';

    if (estado.evaluaciones.length === 0) {
      const opcion = document.createElement('option');
      opcion.value = '';
      opcion.textContent = 'Sin evaluaciones';
      select.append(opcion);
      mostrarAviso('La fuente no tiene evaluaciones cargadas.');
      return;
    }

    for (const evaluacion of estado.evaluaciones) {
      const opcion = document.createElement('option');
      opcion.value = evaluacion.id;
      const partes = [evaluacion.entidad || evaluacion.descripcion || evaluacion.id];
      if (evaluacion.anno) partes.push(evaluacion.anno);
      opcion.textContent = partes.join(' · ');
      select.append(opcion);
    }

    const conGente = estado.evaluaciones.find((e) => e.activos > 0) || estado.evaluaciones[0];
    select.value = conGente.id;
    estado.evaluacion = conGente.id;
    marcarInsignia('#insignia-fuente', datos.fuente ? `fuente: ${datos.fuente}` : '');
  }

  // -------------------------------------------------------------- filtros --

  function leerFiltros() {
    const valor = (sel) => ($(sel).value || '').trim();
    const filtros = {
      entidad: valor('#f-entidad'),
      ciudad: valor('#f-ciudad'),
      dimension: valor('#f-dimension') || 'Area_1',
      desde: valor('#f-desde'),
      hasta: valor('#f-hasta'),
    };
    for (const clave of Object.keys(filtros)) {
      if (filtros[clave] === '') delete filtros[clave];
    }
    return filtros;
  }

  function resumenFiltros() {
    const partes = [];
    if (estado.filtros.entidad) partes.push(`entidad: ${estado.filtros.entidad}`);
    if (estado.filtros.ciudad) partes.push(`ciudad: ${estado.filtros.ciudad}`);
    if (estado.filtros.desde || estado.filtros.hasta) {
      partes.push(`periodo: ${estado.filtros.desde || 'inicio'} → ${estado.filtros.hasta || 'hoy'}`);
    }
    if (estado.filtros.dimension) partes.push(`grupo: ${estado.filtros.dimension}`);
    $('#resumen-filtros').textContent = partes.join(' · ');
  }

  async function cargarCobertura() {
    if (!estado.evaluacion || estado.cargando) return;
    estado.cargando = true;
    try {
      const datos = await pedir('cobertura', { evaluacion: estado.evaluacion, ...estado.filtros });
      estado.datos = datos;
      ocultarAviso();
      pintar(datos);
    } catch (error) {
      mostrarAviso(error.message, true);
    } finally {
      estado.cargando = false;
    }
  }

  // --------------------------------------------------------------- pintar --

  function marcarInsignia(sel, texto) {
    const nodo = $(sel);
    if (!nodo) return;
    nodo.textContent = texto;
    nodo.hidden = !texto;
  }

  function mostrarAviso(texto, esError = false) {
    const aviso = $('#aviso-cobertura');
    aviso.textContent = texto;
    aviso.classList.toggle('error', esError);
    aviso.hidden = false;
  }

  function ocultarAviso() {
    $('#aviso-cobertura').hidden = true;
  }

  function pintar(payload) {
    const vm = normalizarCobertura(payload);
    const corte = vm.estadoProceso.corteAsistencia;

    $('#kpi-asistencia').textContent = formatearPorcentaje(vm.cobertura.asistencia);
    $('#kpi-asistencia').classList.toggle('sin-dato', vm.cobertura.asistencia === null);
    $('#kpi-asistencia-detalle').textContent = vm.denominadores.asistencia === null
      ? 'Sin denominador'
      : `${formatearEntero(vm.totales.asistentes)} de ${formatearEntero(vm.denominadores.asistencia)} activos`;

    pintarKpi('#kpi-oficial', '#kpi-oficial-detalle', vm.cobertura.oficial, 'Necesita meta y retiros del cliente');
    pintarKpi('#kpi-bruta', '#kpi-bruta-detalle', vm.cobertura.bruta, 'Necesita la meta del cliente');

    $('#kpi-asistentes').textContent = formatearEntero(vm.totales.asistentes);
    $('#kpi-asistentes').classList.toggle('sin-dato', vm.totales.asistentes === null);
    $('#kpi-asistentes-detalle').textContent = corte
      ? `Corte de asistencia: ${fechaCorta(corte)}`
      : 'Sin registros de asistencia';

    marcarInsignia('#insignia-corte', corte ? `corte ${fechaCorta(corte)}` : '');
    $('#pie-fuente').textContent = payload?.fuente ? `Fuente: ${payload.fuente}` : '';
    $('#pie-actualizado').textContent = vm.fuentes.resultados.actualizadoEn
      ? `Tabulación: ${fechaCorta(vm.fuentes.resultados.actualizadoEn)}`
      : 'Tabulación: sin fecha';

    pintarHistograma(vm.porDia);
    pintarCiudades(vm.porMunicipio);
    pintarGrupos(vm.porGrupo);
    pintarNotas(vm.notas);
    refrescarCiudades(vm.porMunicipio);
    resumenFiltros();
  }

  function pintarKpi(valorSel, detalleSel, valor, explicacion) {
    const nodo = $(valorSel);
    nodo.textContent = valor === null ? 'Sin dato' : formatearPorcentaje(valor);
    nodo.classList.toggle('sin-dato', valor === null);
    $(detalleSel).textContent = valor === null ? explicacion : 'Sobre el denominador declarado';
  }

  function pintarHistograma(porDia) {
    const contenedor = $('#histograma');
    contenedor.textContent = '';
    if (!Array.isArray(porDia) || porDia.length === 0) {
      const vacio = document.createElement('div');
      vacio.className = 'vacio';
      vacio.textContent = 'Sin asistencias en el periodo.';
      contenedor.append(vacio);
      return;
    }

    const maximo = Math.max(...porDia.map((d) => Number(d.conteo) || 0), 1);
    for (const dia of porDia) {
      const columna = document.createElement('div');
      columna.className = 'barra-dia';
      columna.title = `${fechaCorta(dia.fecha)}: ${formatearEntero(dia.conteo)}`;

      const conteo = document.createElement('span');
      conteo.className = 'conteo';
      conteo.textContent = formatearEntero(dia.conteo);

      const relleno = document.createElement('div');
      relleno.className = 'relleno';
      const proporcion = (Number(dia.conteo) || 0) / maximo;
      relleno.style.height = `${Math.max(proporcion * 100, 2)}%`;

      const etiqueta = document.createElement('span');
      etiqueta.className = 'etiqueta';
      etiqueta.textContent = fechaCorta(dia.fecha).slice(0, 5);

      columna.append(conteo, relleno, etiqueta);
      contenedor.append(columna);
    }
  }

  function celdas(fila, valores) {
    const tr = document.createElement('tr');
    for (const [indice, valor] of valores.entries()) {
      const td = document.createElement('td');
      if (indice > 0) td.className = 'num';
      td.textContent = valor;
      tr.append(td);
    }
    return tr;
  }

  function pintarCiudades(porMunicipio) {
    const cuerpo = document.querySelector('#tabla-ciudad tbody');
    cuerpo.textContent = '';
    if (!Array.isArray(porMunicipio) || porMunicipio.length === 0) {
      cuerpo.append(filaVacia(5, 'Sin ciudades con maestra en el filtro.'));
      return;
    }
    for (const fila of porMunicipio) {
      cuerpo.append(celdas(fila, [
        etiquetaCiudad(fila),
        fila.forma || '—',
        formatearEntero(fila.maestros),
        formatearEntero(fila.asistentes),
        formatearPorcentaje(fila.cobertura),
      ]));
    }
  }

  function pintarGrupos(porGrupo) {
    const cuerpo = document.querySelector('#tabla-grupo tbody');
    cuerpo.textContent = '';
    if (!Array.isArray(porGrupo) || porGrupo.length === 0) {
      cuerpo.append(filaVacia(4, 'Sin grupos con maestra en el filtro.'));
      return;
    }
    for (const fila of porGrupo) {
      cuerpo.append(celdas(fila, [
        fila.grupo || '—',
        formatearEntero(fila.maestra),
        formatearEntero(fila.asistentes),
        formatearPorcentaje(fila.cobertura),
      ]));
    }
  }

  function filaVacia(columnas, texto) {
    const tr = document.createElement('tr');
    const td = document.createElement('td');
    td.colSpan = columnas;
    td.className = 'vacio';
    td.textContent = texto;
    tr.append(td);
    return tr;
  }

  function pintarNotas(notas) {
    const lista = $('#notas');
    lista.textContent = '';
    if (!Array.isArray(notas) || notas.length === 0) {
      $('#bloque-notas').hidden = true;
      return;
    }
    $('#bloque-notas').hidden = false;
    for (const nota of notas) {
      const li = document.createElement('li');
      li.textContent = nota;
      lista.append(li);
    }
  }

  /** El selector de ciudad se llena con lo que la API devolvió, sin inventar. */
  function refrescarCiudades(porMunicipio) {
    const select = $('#f-ciudad');
    const actual = select.value;
    const codigos = new Set();
    for (const fila of porMunicipio || []) {
      if (fila.codigo && !codigos.has(fila.codigo)) codigos.add(fila.codigo);
    }
    if (codigos.size === 0) return;

    const previos = new Set(Array.from(select.options).map((o) => o.value));
    for (const fila of porMunicipio) {
      if (!fila.codigo || previos.has(fila.codigo)) continue;
      const opcion = document.createElement('option');
      opcion.value = fila.codigo;
      opcion.textContent = etiquetaCiudad(fila);
      select.append(opcion);
      previos.add(fila.codigo);
    }
    select.value = actual;
  }

  // ---------------------------------------------------------------- cableado --

  $('#btn-aplicar').addEventListener('click', () => {
    estado.evaluacion = $('#f-evaluacion').value || estado.evaluacion;
    estado.filtros = leerFiltros();
    cargarCobertura();
  });

  $('#btn-limpiar').addEventListener('click', () => {
    $('#f-entidad').value = '';
    $('#f-ciudad').value = '';
    $('#f-desde').value = '';
    $('#f-hasta').value = '';
    $('#f-dimension').value = 'Area_1';
    estado.filtros = leerFiltros();
    cargarCobertura();
  });

  $('#f-evaluacion').addEventListener('change', () => {
    estado.evaluacion = $('#f-evaluacion').value;
    estado.filtros = leerFiltros();
    cargarCobertura();
  });

  (async () => {
    try {
      await cargarEvaluaciones();
      estado.filtros = leerFiltros();
      await cargarCobertura();
    } catch (error) {
      mostrarAviso(error.message, true);
    }
  })();

  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('./sw.js').catch(() => {});
    });
  }
}
