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

import { colorDeNivel, etiquetaDeNivel, DIMENSIONES_GAUGE, NIVELES } from './baremos.mjs';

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
    entidades: lista(p.entidades).map((e) => String(e || '').trim()).filter((e) => e !== ''),
    filtrosDisponibles: (p.filtrosDisponibles && typeof p.filtrosDisponibles === 'object') ? p.filtrosDisponibles : {},
  };
}

/**
 * Normaliza el payload de `/api/resultados`. Igual que con cobertura: lo que
 * no vino queda en null, y un puntaje vacío es "Sin dato", nunca 0.
 */
export function normalizarResultados(payload) {
  const esObjeto = (v) => v && typeof v === 'object' && !Array.isArray(v);
  const p = esObjeto(payload) ? payload : {};
  const numero = (v) => (typeof v === 'number' && Number.isFinite(v) ? v : null);
  const texto = (v) => (v === null || v === undefined ? '' : String(v));
  const listaDe = (v) => (Array.isArray(v) ? v : []);

  const normalizarGauge = (g) => {
    if (!esObjeto(g)) return null;
    const baremo = esObjeto(g.baremo) ? g.baremo : {};
    return {
      puntaje: numero(g.puntaje),
      nivel: typeof g.nivel === 'string' && g.nivel !== '' ? g.nivel : null,
      fueraDeRango: g.fueraDeRango === true,
      baremo: {
        limites: listaDe(baremo.limites).map(numero).filter((v) => v !== null),
        etiquetas: listaDe(baremo.etiquetas).map(texto),
        fuente: typeof baremo.fuente === 'string' ? baremo.fuente : null,
        pendiente: baremo.pendiente === true,
      },
    };
  };

  const filas = listaDe(p.filas)
    .filter(esObjeto)
    .map((fila) => {
      const gauges = {};
      if (esObjeto(fila.gauges)) {
        for (const [clave, g] of Object.entries(fila.gauges)) {
          const normalizado = normalizarGauge(g);
          if (normalizado) gauges[clave] = normalizado;
        }
      }
      return {
        grupo: texto(fila.grupo),
        dimension: texto(fila.dimension),
        participantesA: numero(fila.participantesA),
        participantesB: numero(fila.participantesB),
        aplicadas: numero(fila.aplicadas),
        maestra: numero(fila.maestra),
        inactivos: numero(fila.inactivos),
        cobertura: numero(fila.cobertura),
        fecha: texto(fila.fecha),
        gauges,
      };
    });

  return {
    entidades: listaDe(p.entidades).map(texto).filter((d) => d !== ''),
    dimensiones: listaDe(p.dimensiones).map(texto).filter((d) => d !== ''),
    filas,
    notas: listaDe(p.notas).map(texto).filter((t) => t !== ''),
  };
}

/** Filas de una dimensión de la tabulación. Sin dimensión, todas. */
export function filasDeDimension(vm, dimension) {
  const filas = vm && Array.isArray(vm.filas) ? vm.filas : [];
  if (!dimension) return filas;
  return filas.filter((f) => f.dimension === dimension);
}

/** La fila de un grupo dentro de una dimensión, o null si no está tabulada. */
export function filaPorGrupo(filas, dimension, grupo) {
  const lista = Array.isArray(filas) ? filas : [];
  return lista.find((f) => f.dimension === dimension && f.grupo === grupo) || null;
}

/** Puntaje con coma decimal. Un null es "Sin dato", nunca 0. */
export function formatearPuntaje(valor) {
  if (valor === null || valor === undefined) return SIN_DATO;
  const numero = typeof valor === 'number' ? valor : Number(valor);
  if (!Number.isFinite(numero)) return SIN_DATO;
  return numero.toFixed(1).replace('.', ',');
}

/**
 * Umbral de cobertura de la evaluación, si la hoja lo define.
 *
 * La columna `Meta` de `Evaluaciones` viene vacía en la mayoría de las
 * evaluaciones: en ese caso NO hay umbral y la cobertura se muestra sin
 * veredicto. Un 80 de relleno haría ver "bien" o "mal" una cobertura contra
 * un objetivo que nadie definió.
 */
/**
 * Aviso de alcance: que diga por que no hay datos.
 *
 * Sin clientes asignados, la app no muestra una tabla vacia sin explicación:
 * dice que falta la asignación. Y si el CRM no se pudo consultar, dice eso.
 */
export function avisoDeAlcance(alcance) {
  if (!alcance || typeof alcance !== 'object') return null;
  const nits = Array.isArray(alcance.nits) ? alcance.nits : [];
  if (nits.length > 0) return null;
  if (alcance.error) {
    return `No se pudo resolver tu alcance de cliente: ${alcance.error}`;
  }
  const sinCliente = Array.isArray(alcance.sin_cliente) ? alcance.sin_cliente : [];
  if (sinCliente.length > 0) {
    return 'Tu usuario tiene entidades en el CRM que no son clientes de este proceso: no hay datos que mostrar.';
  }
  return 'No tienes clientes asignados en el CRM: no hay datos que mostrar.';
}

export function umbralMeta(evaluacion) {
  if (!evaluacion || typeof evaluacion !== 'object') return null;
  const meta = evaluacion.meta;
  if (typeof meta !== 'number' || !Number.isFinite(meta) || meta <= 0) return null;
  return meta;
}

/**
 * Cuántos de la maestra todavía no asiste.
 *
 * Si falta alguno de los dos números, el resultado es null ("Sin dato"):
 * restar con `|| 0` convertía un dato ausente en "0 faltantes", que se lee
 * como cobertura completa.
 */
export function faltantesDe(maestra, asistentes) {
  const m = typeof maestra === 'number' && Number.isFinite(maestra) ? maestra : null;
  const a = typeof asistentes === 'number' && Number.isFinite(asistentes) ? asistentes : null;
  if (m === null || a === null) return null;
  return Math.max(0, m - a);
}

/** Texto normalizado para buscar: minúsculas y sin tildes. */
function normalizarBusqueda(texto) {
  return String(texto ?? '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .trim();
}

/**
 * Filtra las filas de la maestra por cédula, nombre y cargo.
 *
 * Cada filtro es "contiene" y se combinan entre sí: la cédula se compara solo
 * con sus dígitos (así "10.01" encuentra 1001), y nombre y cargo sin distinguir
 * mayúsculas ni tildes.
 */
export function filtrarMaestra(filas, filtros = {}) {
  const lista = Array.isArray(filas) ? filas : [];
  const cedula = String(filtros.cedula ?? '').replace(/\D+/g, '');
  const nombre = normalizarBusqueda(filtros.nombre);
  const cargo = normalizarBusqueda(filtros.cargo);
  return lista.filter((fila) => {
    if (cedula !== '') {
      const digitos = String(fila.cedula ?? '').replace(/\D+/g, '');
      if (!digitos.includes(cedula)) return false;
    }
    if (nombre !== '' && !normalizarBusqueda(fila.nombre_completo).includes(nombre)) return false;
    if (cargo !== '' && !normalizarBusqueda(fila.cargo).includes(cargo)) return false;
    return true;
  });
}

/** Los metadatos de la maestra: total, activos, inactivos y cuántos asistieron. */
export function resumenMaestra(filas) {
  const lista = Array.isArray(filas) ? filas : [];
  let activos = 0;
  let asistieron = 0;
  for (const fila of lista) {
    if (String(fila.activo ?? '') === '1') activos++;
    if (String(fila.estado_asistencia ?? '') === 'Aplicó') asistieron++;
  }
  return {
    total: lista.length,
    activos,
    inactivos: lista.length - activos,
    asistieron,
  };
}

/**
 * Evaluación que abre la app: la de mayor maestra. La primera de la lista con
 * gente era una evaluación chica (41 activos) y la tabulación vigente —que no
 * trae evaluacion_id— se cruzaba contra ella: 2823 aplicadas / 41 = 6885,4 %.
 */
export function evaluacionPorDefecto(evaluaciones) {
  const lista = Array.isArray(evaluaciones) ? evaluaciones : [];
  if (lista.length === 0) return null;
  let mejor = lista[0];
  for (const evaluacion of lista) {
    const activos = typeof evaluacion?.activos === 'number' ? evaluacion.activos : 0;
    const mejorActivos = typeof mejor?.activos === 'number' ? mejor.activos : 0;
    if (activos > mejorActivos) mejor = evaluacion;
  }
  return mejor;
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

/**
 * Totales A/B para el detalle de los indicadores.
 *
 * La tabla por ciudad es UNA fila por ciudad (la Forma no se muestra), pero el
 * desglose A/B sigue haciendo falta: el backend lo manda dentro de la fila
 * (`formas`). El payload viejo, que traía una fila por ciudad y Forma, también
 * se entiende, así que un front cacheado no rompe los indicadores.
 *
 * @param {Array<{forma?:string, formas?:Array<{forma?:string, maestros?:number, asistentes?:number}>}>} porMunicipio
 */
export function totalesPorForma(porMunicipio) {
  const totales = { maestraA: 0, maestraB: 0, asistA: 0, asistB: 0 };
  for (const fila of porMunicipio || []) {
    if (!fila) continue;
    const detalles = Array.isArray(fila.formas) && fila.formas.length > 0
      ? fila.formas
      : [{ forma: fila.forma, maestros: fila.maestros, asistentes: fila.asistentes }];
    for (const detalle of detalles) {
      if (!detalle) continue;
      const forma = String(detalle.forma || '').toUpperCase();
      const maestros = Number(detalle.maestros) || 0;
      const asistentes = Number(detalle.asistentes) || 0;
      if (forma === 'A') {
        totales.maestraA += maestros;
        totales.asistA += asistentes;
      } else if (forma === 'B') {
        totales.maestraB += maestros;
        totales.asistB += asistentes;
      }
    }
  }
  return totales;
}

/** '2026-10-01' o '2026-10-01T08:30:00' → '01/10/2026'. */
export function fechaCorta(iso) {
  if (iso === null || iso === undefined || iso === '') return SIN_DATO;
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(iso));
  if (!m) return SIN_DATO;
  return `${m[3]}/${m[2]}/${m[1]}`;
}

/**
 * Visibilidad del menú y roles a partir de la respuesta de /api/me.
 *
 * `/api/me` devuelve la identidad ANIDADA y los roles YA RESUELTOS:
 *   { sso, identidad: { usuario: { email, rol_id, rol_nombre }, tenants, permisos },
 *     alcance: { nits, sin_cliente, sin_crm, error }, roles: {...} }
 *
 * Los roles del servidor mandan: el front NO vuelve a adivinar si el usuario
 * es cliente o admin (repetir esa heurística fue lo que dejó el menú de
 * Aplicación a la vista de todo el mundo). Si el servidor no manda `roles`
 * (backend viejo en caché), el front falla cerrado: no muestra el menú.
 *
 * También acepta la forma plana antigua ({ correo, rol }) por compatibilidad.
 */
/**
 * El item "Renovar acceso a la hoja" y su aviso.
 *
 * Con un **service account** no hay token de persona que renovar: el item se
 * esconde (dejarlo seria mandarlo a un flujo que ya no aplica).
 *
 * Con **OAuth**, si el token esta por vencer se avisa: Google lo caduca a los
 * 7 dias cuando la pantalla de consentimiento esta en modo Pruebas, y sin
 * aviso la app se caia un dia con un 500.
 *
 * @param {object|null} salud respuesta de /api/salud
 * @param {boolean} esSuperAdmin
 */
export function avisoTokenGoogle(salud, esSuperAdmin) {
  const s = salud && typeof salud === 'object' ? salud : {};
  const modo = String(s.modo ?? '').trim();
  const conOauth = modo !== 'service account';
  const dias = typeof s.refresh_expira_en === 'number' ? s.refresh_expira_en : null;
  const porVencer = dias !== null && dias <= 7;
  return {
    mostrarItem: Boolean(esSuperAdmin) && conOauth,
    mostrarAviso: Boolean(esSuperAdmin) && conOauth && porVencer,
    texto: dias === 0
      ? 'El acceso a la hoja ya vencio: autoriza de nuevo.'
      : (dias === null ? '' : `El acceso a la hoja vence en ${dias} ${dias === 1 ? 'dia' : 'dias'}: autoriza de nuevo.`),
  };
}

export function visibilidadRoles(me) {
  const m = me && typeof me === 'object' ? me : {};
  const id = m.identidad && typeof m.identidad === 'object' ? m.identidad : null;
  const alc = m.alcance && typeof m.alcance === 'object' ? m.alcance : {};
  const servidor = m.roles && typeof m.roles === 'object' ? m.roles : null;
  const usuario = (id && id.usuario && typeof id.usuario === 'object' ? id.usuario : null)
    || (id && (id.correo || id.email || id.rol || id.role) ? id : {});
  const rolObj = usuario.rol && typeof usuario.rol === 'object' ? usuario.rol : null;

  const norm = (valor) => String(valor ?? '')
    .trim()
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '');

  const correo = String(usuario.correo || usuario.email || alc.correo || '').trim().toLowerCase();
  const rolId = Number(usuario.rol_id ?? usuario.role_id ?? rolObj?.id ?? 0) || 0;
  const rolNombre = String(
    usuario.rol_nombre
    ?? rolObj?.nombre
    ?? rolObj?.name
    ?? (typeof usuario.rol === 'string' ? usuario.rol : '')
    ?? ''
  ).trim();
  const rol = norm(rolNombre);
  const permisos = Array.isArray(id?.permisos) ? id.permisos.map(String) : [];

  const local = m.sso === false;

  /* Lo que dice el servidor manda; la heurística solo entra si no hay `roles`. */
  const esAdmin = servidor && typeof servidor.esAdmin === 'boolean'
    ? servidor.esAdmin
    : (local
      || rolId === 1
      || rol.includes('admin')
      || rol.startsWith('super')
      || correo.startsWith('admin@')
      || permisos.includes('*'));
  const esCliente = servidor && typeof servidor.esCliente === 'boolean'
    ? servidor.esCliente
    : (!esAdmin && (rolId === 5 || rol.includes('cliente')));
  /*
   * El SUPER ADMIN (el que administra la app de verdad, no la líder del
   * programa): es el unico que ve las acciones de infraestructura.
   *
   * Si el servidor no dice nada (front nuevo contra server viejo), se usa el
   * rol EN LA APP (`rolEnLaApp`), que es el que manda: el global viene vacío.
   */
  const rolEnLaApp = String((servidor && servidor.rolEnLaApp) || '').trim();
  const rolApp = norm(rolEnLaApp);
  const esSuperAdmin = servidor && typeof servidor.esSuperAdmin === 'boolean'
    ? servidor.esSuperAdmin
    : (local
      || rolApp === 'admin'
      || rolApp === 'superadmin'
      || rolApp === 'administrador de app'
      || rol === 'admin'
      || rol === 'superadmin'
      || rol === 'administrador de app'
      || rolId === 1
      || correo.startsWith('admin@')
      || permisos.includes('*'));
  const esLider = servidor && typeof servidor.esLider === 'boolean'
    ? servidor.esLider
    : (esAdmin || rolId === 6 || rol.includes('lider'));
  /*
   * El "es psicólogo" también lo resuelve el servidor: el rol puede venir
   * en el bundle del CRM (rol.nombre / apps[].rol) y no en
   * `usuario.rol_nombre`, y desde el front no se ve. Si el front lo adivinaba,
   * el dashboard del psicólogo le mostraba las pestañas que debía ocultar.
   */
  const esPsicologo = servidor && typeof servidor.esPsicologo === 'boolean'
    ? servidor.esPsicologo
    : (esLider || rolId === 7 || rol.includes('psicolog'));
  const rolConocido = servidor && typeof servidor.rolConocido === 'boolean'
    ? servidor.rolConocido
    : (rolId > 0 || rol !== '');
  const rolTexto = servidor && typeof servidor.rolTexto === 'string' ? servidor.rolTexto : '';

  /*
   * El menú de Aplicación (la fase de campo) solo se muestra si el servidor
   * lo autoriza. Sin esa respuesta: fail-closed (no se muestra). En local,
   * sin SSO, se muestra para poder trabajar.
   */
  const puedeVerAplicacion = servidor
    ? (typeof servidor.puedeVerAplicacion === 'boolean' ? servidor.puedeVerAplicacion : false)
    : local;

  return {
    correo,
    rolId,
    rolNombre,
    rol,
    esAdmin,
    esSuperAdmin,
    esLider,
    esPsicologo,
    esCliente,
    rolConocido,
    rolTexto,
    puedeVerAplicacion,
    mostrarAsistencia: puedeVerAplicacion,
    sesion: !!(id || correo !== ''),
  };
}

// ------------------------------------------------------------- programaciones --

/**
 * '10/01/2026 08:00' → '2026-01-10'.
 *
 * La hoja trae dd/mm/yyyy y el filtro de fechas usa inputs de tipo date
 * (yyyy-mm-dd): sin esta traducción no se puede comparar.
 */
export function fechaIso(valor) {
  const m = /^(\d{1,2})\/(\d{1,2})\/(\d{4})/.exec(String(valor ?? '').trim());
  if (!m) return null;
  return `${m[3]}-${m[2].padStart(2, '0')}-${m[1].padStart(2, '0')}`;
}

/**
 * Las programaciones que se ven, según la vista y los filtros.
 *
 *   vista 'activas'     → pendientes y en proceso (lo que hay que hacer)
 *   vista 'finalizadas' → las que ya se cerraron (consulta)
 *
 * Los filtros son de evaluación y de rango de fechas. Una programación sin
 * fecha legible no aparece cuando se filtra por fecha: no se inventa.
 */
export function filtrarProgramaciones(lista, opciones) {
  const l = Array.isArray(lista) ? lista : [];
  const o = opciones && typeof opciones === 'object' ? opciones : {};
  const vista = o.vista === 'finalizadas' ? 'finalizadas' : 'activas';
  const evaluacion = String(o.evaluacion ?? '').trim();
  const desde = String(o.desde ?? '').trim();
  const hasta = String(o.hasta ?? '').trim();

  return l.filter((p) => {
    const item = p && typeof p === 'object' ? p : {};
    const finalizada = String(item.estado ?? '') === 'Cerrada';
    if (vista === 'activas' && finalizada) return false;
    if (vista === 'finalizadas' && !finalizada) return false;

    if (evaluacion !== '' && String(item.evaluacionId ?? '') !== evaluacion) return false;

    if (desde !== '' || hasta !== '') {
      const iso = fechaIso(item.fecha);
      if (!iso) return false;
      if (desde !== '' && iso < desde) return false;
      if (hasta !== '' && iso > hasta) return false;
    }
    return true;
  });
}

/**
 * Una fecha para mostrar: acepta ISO ('2026-12-15') y la que trae la hoja
 * ('15/12/2026'). Si no se entiende, "Sin dato": no se inventa una fecha.
 */
export function fechaLegible(valor) {
  const texto = String(valor ?? '').trim();
  if (texto === '') return SIN_DATO;
  if (/^\d{4}-\d{1,2}-\d{1,2}/.test(texto)) return fechaCorta(texto);
  if (/^\d{1,2}\/\d{1,2}\/\d{4}/.test(texto)) return texto;
  return SIN_DATO;
}

/**
 * Las iniciales del avatar, a partir del nombre o del correo.
 *
 * "Jaime Novoa" → "JN"; "direccion.tis@gmail.com" → "D". Nunca inventa: sin
 * nada, no hay iniciales.
 */
export function inicialesDe(valor) {
  const texto = String(valor ?? '').trim();
  if (texto === '') return '';
  const palabras = texto.split(/\s+/).filter(Boolean);
  if (palabras.length === 0) return '';
  if (palabras.length === 1) {
    const palabra = palabras[0];
    return (palabra[0] || '').toUpperCase();
  }
  return (
    (palabras[0][0] || '') + (palabras[palabras.length - 1][0] || '')
  ).toUpperCase();
}

// ------------------------------------------------------------------ sincronizar --
/**
 * Qué falta para poder sincronizar contra la tabulación.
 *
 * Devuelve el mensaje de error, o null cuando está todo. No inventa: sin
 * programación destino no hay evaluación contra la que cruzar, y sin hoja no
 * hay tabulación.
 */
export function validarSincronizacion(campos) {
  const c = campos && typeof campos === 'object' ? campos : {};
  const sheetId = String(c.sheetId ?? '').trim();
  const programacionId = String(c.programacionId ?? '').trim();
  if (sheetId === '') return 'Falta el ID de la hoja de tabulación.';
  if (programacionId === '') return 'Elige la programación destino.';
  return null;
}

/**
 * El resumen de la sincronización, listo para pintar.
 *
 * Un contador que no vino se muestra como "Sin dato": nunca 0, porque 0
 * significa "no se actualizó nada" y "no vino" es otra cosa.
 */
export function formatearResumenSincronizacion(payload) {
  const p = payload && typeof payload === 'object' ? payload : {};
  const n = (v) => formatearEntero(typeof v === 'number' && Number.isFinite(v) ? v : null);
  const items = [
    { rotulo: 'Tabulados leídos', valor: n(p.tabulados) },
    { rotulo: 'Empleados a actualizar', valor: n(p.actualizadosEmp) },
    { rotulo: 'Fecha asignada', valor: n(p.fechaAsignada) },
    { rotulo: 'Inactivos', valor: n(p.inactivados) },
    { rotulo: 'Asistencias nuevas', valor: n(p.nuevasAsistencias) },
  ];
  return {
    titulo: p.dryRun === false ? 'Sincronización aplicada' : 'Vista previa (no se escribió nada)',
    items,
    lineas: items.map((i) => `${i.rotulo}: ${i.valor}`),
    detalles: Array.isArray(p.detalles) ? p.detalles.map((d) => String(d)) : [],
  };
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
    resultadosVm: null,
    cargandoResultados: false,
    alcance: null,
    identidad: null,
    roles: null,
    progVista: 'activas',
    progFiltros: { evaluacion: '', desde: '', hasta: '' },
    /** La maestra de empleados: la puede abrir el equipo (admin, super admin o lider). */
    puedeVerMaestra: false,
    maestraEvaluacion: '',
    maestraFilas: [],
    maestraFiltros: { cedula: '', nombre: '', cargo: '' },
    busquedaEmpleados: '',
    busquedaCerrada: false,
    campoPsicologo: false,
    fechas: { corte: null, tabulacion: null, cierreRetiros: null, resultados: null },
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
      throw new Error('No hay conexión con la API. Revisa la red o la URL de config.js.');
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
        ? ` La URL ${url} devolvió HTML, no JSON: revisa apiBase en config.js.`
        : '';
      throw new Error(`La API no devolvió JSON (HTTP ${respuesta.status}).${pista}`);
    }
    if (!respuesta.ok || datos.ok === false) {
      /*
       * 401 con loginUrl: la sesión venció o nunca hubo. La app lleva al
       * login en vez de mostrar un error pelado que no dice qué hacer.
       */
      if (respuesta.status === 401 && datos.loginUrl) {
        window.location.href = datos.loginUrl;
        throw new Error('Sesión vencida: lleva al inicio de sesión.');
      }
      throw new Error(datos.error || `La API respondió HTTP ${respuesta.status}.`);
    }
    return datos;
  }

  const btnTema = $('#btn-tema');
  const aplicarTema = (tema) => {
    document.documentElement.dataset.tema = tema;
    if (btnTema) btnTema.textContent = tema === 'oscuro' ? '☀ Claro' : '🌙 Oscuro';
    try { localStorage.setItem('brp_tema', tema); } catch {}
  };
  let temaInicial = 'claro';
  try {
    temaInicial = localStorage.getItem('brp_tema')
      || (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'oscuro' : 'claro');
  } catch {}
  aplicarTema(temaInicial);
  btnTema?.addEventListener('click', () => {
    aplicarTema(document.documentElement.dataset.tema === 'oscuro' ? 'claro' : 'oscuro');
  });

  // ------------------------------------------------------------- pestañas --

  const tabs = Array.from(document.querySelectorAll('.tab[data-tab]'));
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
    if (nombre === 'resultados' && !estado.resultadosVm) {
      cargarResultados();
    }
    if (nombre === 'evaluaciones') {
      pintarEvaluacionesCards();
    }
    if (nombre === 'asistencia') {
      $('#bloque-sesion').hidden = true;
      $('#bloque-programaciones').hidden = false;
      poblarFiltroProgEvaluacion();
      if (!estado.programaciones) cargarProgramaciones();
    }
    if (nombre === 'sincronizar') {
      cargarProgramacionesSync();
    }
  }

  for (const tab of tabs) {
    tab.addEventListener('click', () => activar(tab.dataset.tab));
  }

  const navEl = document.querySelector('.tabs');
  for (const btnRaiz of document.querySelectorAll('.nav-raiz-btn')) {
    btnRaiz.addEventListener('click', () => {
      if (navEl) navEl.dataset.modulo = btnRaiz.dataset.modulo;
    });
  }
  $('#btn-nav-volver')?.addEventListener('click', () => {
    if (navEl) delete navEl.dataset.modulo;
    const sesionEl = $('#bloque-sesion');
    const progEl = $('#bloque-programaciones');
    if (sesionEl && progEl && !sesionEl.hidden) {
      sesionEl.hidden = true;
      progEl.hidden = false;
    }
  });

  const hash = (window.location.hash || '').replace('#', '');
  if (tabs.some((t) => t.dataset.tab === hash)) activar(hash);

  // ----------------------------------------------------------- evaluación --

  async function cargarEvaluaciones(refrescar = false) {
    let datos = await pedir('evaluaciones', refrescar ? { refrescar: '1' } : {});
    let lista = Array.isArray(datos.evaluaciones) ? datos.evaluaciones : [];

    /*
     * Catálogo vacío: puede ser que el alcance de la sesión esté viejo (el
     * CRM cambió y el usuario no ha vuelto a entrar). Se refresca el alcance
     * una vez y se reintenta; si sigue vacío, es que de verdad no hay.
     */
    if (lista.length === 0) {
      try {
        await enviar('alcance/refrescar', {});
        datos = await pedir('evaluaciones', refrescar ? { refrescar: '1' } : {});
        lista = Array.isArray(datos.evaluaciones) ? datos.evaluaciones : [];
      } catch {
        /* Sin permiso o sin token: se sigue con lo que había. */
      }
    }

    estado.evaluaciones = lista;
    const select = $('#f-evaluacion');
    select.textContent = '';

    if (estado.evaluaciones.length === 0) {
      const opcion = document.createElement('option');
      opcion.value = '';
      opcion.textContent = 'Sin evaluaciones';
      select.append(opcion);
      mostrarAviso('No hay evaluaciones cargadas para tu alcance.');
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

    const porDefecto = evaluacionPorDefecto(estado.evaluaciones) || estado.evaluaciones[0];
    select.value = porDefecto.id;
    estado.evaluacion = porDefecto.id;
    // La fuente del dato va en el pie de la app, no en el header.
  }

  // -------------------------------------------------------------- filtros --

  function leerFiltros() {
    const valor = (sel) => ($(sel)?.value || '').trim();
    const filtros = {
      entidad: valor('#f-entidad'),
      ciudad: valor('#f-ciudad'),
      region: valor('#f-region'),
      area_1: valor('#f-area-1'),
      area_2: valor('#f-area-2'),
      area_3: valor('#f-area-3'),
      area_4: valor('#f-area-4'),
      cargo: valor('#f-cargo'),
      dimension: 'Area_1',
      desde: valor('#f-desde'),
      hasta: valor('#f-hasta'),
    };
    for (const clave of Object.keys(filtros)) {
      if (filtros[clave] === '') delete filtros[clave];
    }
    return filtros;
  }

  function resumenFiltros() {
    const el = $('#resumen-filtros');
    if (!el) return;
    const partes = [];
    if (estado.filtros.entidad) partes.push(`entidad: ${estado.filtros.entidad}`);
    if (estado.filtros.ciudad) partes.push(`ciudad: ${estado.filtros.ciudad}`);
    if (estado.filtros.desde || estado.filtros.hasta) {
      partes.push(`periodo: ${estado.filtros.desde || 'inicio'} → ${estado.filtros.hasta || 'hoy'}`);
    }
    el.textContent = partes.join(' · ');
  }

  /** Quién soy y a qué clientes tengo acceso. Con 401, el login. */
  async function cargarAlcance() {
    try {
      const me = await pedir('me');
      estado.alcance = me.alcance || null;
      estado.identidad = me.identidad || null;
      estado.roles = me.roles || null;
      pintarUsuario(estado.identidad, estado.roles);
      const aviso = avisoDeAlcance(estado.alcance);
      if (aviso) {
        mostrarAviso(aviso, true);
        return false;
      }
      return true;
    } catch (error) {
      // Sin SSO configurado, /api/me responde 200 con sso:false: no hay aviso.
      return true;
    }
  }

  /**
   * El menú de usuario: nombre, correo, rol, fechas de actualización y salir.
   *
   * El header queda con lo compacto (estado, tema, refrescar) y el avatar
   * abre el resto. "Sin rol" es información: si el CRM no resolvió el rol,
   * se dice, en vez de dejar el vacío.
   */
  function pintarUsuario(identidad, roles) {
    const botonUsuario = $('#btn-usuario');
    const boton = $('#btn-salir');
    const usuario = identidad?.usuario || {};
    const correo = String(usuario.email || '').trim();
    const nombre = String(usuario.nombre || usuario.name || '').trim();
    const haySesion = correo !== '';

    if (botonUsuario) {
      botonUsuario.hidden = !haySesion;
      const nodo = $('#usuario-iniciales');
      if (nodo) nodo.textContent = inicialesDe(nombre || correo) || '?';
      botonUsuario.title = haySesion ? `Sesión de ${nombre || correo}` : 'Sin sesión';
    }
    if (boton) {
      boton.hidden = !haySesion;
    }

    const nodoNombre = $('#usuario-nombre');
    if (nodoNombre) nodoNombre.textContent = nombre || (haySesion ? 'Sesión sin nombre' : 'Sin sesión');
    const nodoCorreo = $('#usuario-correo');
    if (nodoCorreo) nodoCorreo.textContent = correo;

    const rolTexto = String(roles?.rolTexto || '').trim();
    const nodoRol = $('#usuario-rol');
    if (nodoRol) nodoRol.textContent = rolTexto || 'Sin rol';
    const nodoDetalle = $('#usuario-rol-detalle');
    if (nodoDetalle) {
      const partes = [];
      const enLaApp = String(roles?.rolEnLaApp || '').trim();
      const global = String(roles?.rolGlobal || '').trim();
      if (enLaApp && enLaApp !== rolTexto) partes.push(`en la app: ${enLaApp}`);
      if (global && global !== rolTexto) partes.push(`global: ${global}`);
      nodoDetalle.textContent = partes.join(' · ');
      nodoDetalle.hidden = partes.length === 0;
    }

    pintarFechasUsuario();
  }

  /** Las fechas de actualización del proceso, dentro del menú de usuario. */
  function pintarFechasUsuario() {
    const lista = $('#usuario-fechas');
    if (!lista) return;
    const fechas = estado.fechas || {};
    /*
     * Solo el CORTE de asistencia: las otras fechas (tabulación, cierre de
     * retiros, resultados) se mostraban en el menu y en las insignias del
     * header, y para todos los roles eran ruido (muchas veces "Sin dato").
     */
    const filas = [
      ['Corte de asistencia', fechas.corte],
    ];
    lista.textContent = '';
    for (const [rotulo, valor] of filas) {
      const li = document.createElement('li');
      const nombre = document.createElement('span');
      nombre.textContent = rotulo;
      const fecha = document.createElement('span');
      fecha.className = 'fecha';
      fecha.textContent = fechaLegible(valor);
      li.append(nombre, fecha);
      lista.append(li);
    }
  }

  function abrirMenuUsuario(abrir) {
    const panel = $('#panel-usuario');
    const boton = $('#btn-usuario');
    if (!panel) return;
    panel.hidden = !abrir;
    if (boton) boton.setAttribute('aria-expanded', abrir ? 'true' : 'false');
  }

  async function cargarCobertura(refrescar = false) {
    if (!estado.evaluacion || estado.cargando) return;
    estado.cargando = true;
    try {
      const datos = await pedir('cobertura', {
        evaluacion: estado.evaluacion,
        ...estado.filtros,
        ...(refrescar ? { refrescar: '1' } : {}),
      });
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

    const { maestraA, maestraB, asistA, asistB } = totalesPorForma(vm.porMunicipio);

    const elMaestra = $('#kpi-maestra');
    if (elMaestra) {
      elMaestra.textContent = formatearEntero(vm.denominadores.asistencia);
      elMaestra.classList.toggle('sin-dato', vm.denominadores.asistencia === null);
    }
    const elMaestraDet = $('#kpi-maestra-detalle');
    if (elMaestraDet) {
      elMaestraDet.textContent = `A: ${formatearEntero(maestraA)} | B: ${formatearEntero(maestraB)}`;
    }

    $('#kpi-asistentes').textContent = formatearEntero(vm.totales.asistentes);
    $('#kpi-asistentes').classList.toggle('sin-dato', vm.totales.asistentes === null);
    $('#kpi-asistentes-detalle').textContent = `A: ${formatearEntero(asistA)} | B: ${formatearEntero(asistB)}`;

    const cobGauge = $('#gauge-cobertura-cob');
    if (cobGauge) {
      cobGauge.textContent = '';
      const cobVal = typeof vm.cobertura.asistencia === 'number' ? vm.cobertura.asistencia : null;
      const cobTexto = cobVal !== null ? formatearPorcentaje(cobVal) : SIN_DATO;
      const evActual = (estado.evaluaciones || []).find((e) => e.id === estado.evaluacion);
      const metaVal = umbralMeta(evActual);
      const colorCob = cobVal === null
        ? '#c9d3d2'
        : (metaVal === null ? '#009188' : (cobVal >= metaVal ? '#004843' : '#b45309'));
      cobGauge.append(crearSvgGauge({
        segmentos: [{ desde: 0, hasta: 100, color: colorCob }],
        valor: cobVal,
        maximo: 100,
        textoCentro: cobTexto,
        subtitulo: '% COBERTURA',
        meta: metaVal,
      }));
    }

    $('#pie-fuente').textContent = payload?.fuente ? `Fuente: ${payload.fuente}` : '';

    /* La fecha del corte vive en el menu de usuario, no en el header. */
    estado.fechas.corte = corte || null;
    pintarFechasUsuario();

    pintarHistograma(vm.porDia);
    pintarCiudades(vm.porMunicipio);
    pintarGrupos(vm.porGrupo);
    poblarEntidades('#f-entidad', vm.entidades);
    poblarEntidades('#f-region', vm.filtrosDisponibles.region || []);
    poblarEntidades('#f-area-1', vm.filtrosDisponibles.area_1 || []);
    poblarEntidades('#f-area-2', vm.filtrosDisponibles.area_2 || []);
    poblarEntidades('#f-area-3', vm.filtrosDisponibles.area_3 || []);
    poblarEntidades('#f-area-4', vm.filtrosDisponibles.area_4 || []);
    poblarEntidades('#f-cargo', vm.filtrosDisponibles.cargo || []);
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

  function urlFaltantesCsv(extra = {}) {
    const params = {
      evaluacion: estado.evaluacion || '',
      ...(estado.filtros || {}),
      ...extra,
    };
    return construirUrl(apiBase(), 'faltantes', params);
  }

  function ordenarLista(lista, orden, extractor) {
    if (!orden || !orden.col) return lista;
    const dir = orden.dir === 'asc' ? 1 : -1;
    return [...lista].sort((a, b) => {
      const va = extractor(a, orden.col);
      const vb = extractor(b, orden.col);
      if (typeof va === 'number' && typeof vb === 'number') return (va - vb) * dir;
      if (va === null || va === undefined) return 1;
      if (vb === null || vb === undefined) return -1;
      return String(va).localeCompare(String(vb), 'es', { numeric: true }) * dir;
    });
  }

  function pintarCiudades(porMunicipio) {
    estado.ultimasCiudades = porMunicipio || [];
    const cuerpo = document.querySelector('#tabla-ciudad tbody');
    cuerpo.textContent = '';
    if (!Array.isArray(porMunicipio) || porMunicipio.length === 0) {
      cuerpo.append(filaVacia(5, 'Sin ciudades con maestra en el filtro.'));
      return;
    }
    const ordenadas = ordenarLista(porMunicipio, estado.ordenCiudad, (f, col) => {
      if (col === 'ciudad') return etiquetaCiudad(f);
      return f[col] ?? null;
    });
    for (const fila of ordenadas) {
      const tr = celdas(fila, [
        etiquetaCiudad(fila),
        formatearEntero(fila.maestros),
        formatearEntero(fila.asistentes),
        formatearPorcentaje(fila.cobertura),
      ]);
      const tdCsv = document.createElement('td');
      tdCsv.className = 'num faltan-celda';
      const faltan = faltantesDe(fila.maestros, fila.asistentes);
      const spanNum = document.createElement('span');
      spanNum.textContent = formatearEntero(faltan);
      const link = document.createElement('a');
      link.className = 'btn-csv-icon';
      link.innerHTML = '<svg viewBox="0 0 16 16" width="14" height="14" fill="currentColor" aria-hidden="true"><path d="M8 1a.75.75 0 0 1 .75.75v7.19l2.22-2.22a.75.75 0 1 1 1.06 1.06l-3.5 3.5a.75.75 0 0 1-1.06 0l-3.5-3.5a.75.75 0 1 1 1.06-1.06l2.22 2.22V1.75A.75.75 0 0 1 8 1ZM2.75 13.5a.75.75 0 0 0 0 1.5h10.5a.75.75 0 0 0 0-1.5H2.75Z"/></svg>';
      link.title = `Descargar faltantes de ${etiquetaCiudad(fila)}`;
      /*
       * La fila es la ciudad entera (ya no viene partida por Forma), así que
       * el CSV se baja con todas las formas de esa ciudad.
       */
      link.href = urlFaltantesCsv({
        ciudad: fila.codigo || '(Sin ciudad)',
      });
      tdCsv.append(spanNum, link);
      tr.append(tdCsv);
      cuerpo.append(tr);
    }
  }

  function pintarGrupos(porGrupo) {
    estado.ultimosGrupos = porGrupo || [];
    const cuerpo = document.querySelector('#tabla-grupo tbody');
    cuerpo.textContent = '';
    if (!Array.isArray(porGrupo) || porGrupo.length === 0) {
      cuerpo.append(filaVacia(5, 'Sin grupos con maestra en el filtro.'));
      return;
    }
    const ordenadas = ordenarLista(porGrupo, estado.ordenGrupo, (f, col) => f[col] ?? null);
    for (const fila of ordenadas) {
      const tr = celdas(fila, [
        fila.grupo || '—',
        formatearEntero(fila.maestra),
        formatearEntero(fila.asistentes),
        formatearPorcentaje(fila.cobertura),
      ]);
      const tdCsv = document.createElement('td');
      tdCsv.className = 'num faltan-celda';
      const faltan = faltantesDe(fila.maestra, fila.asistentes);
      const spanNum = document.createElement('span');
      spanNum.textContent = formatearEntero(faltan);
      const link = document.createElement('a');
      link.className = 'btn-csv-icon';
      link.innerHTML = '<svg viewBox="0 0 16 16" width="14" height="14" fill="currentColor" aria-hidden="true"><path d="M8 1a.75.75 0 0 1 .75.75v7.19l2.22-2.22a.75.75 0 1 1 1.06 1.06l-3.5 3.5a.75.75 0 0 1-1.06 0l-3.5-3.5a.75.75 0 1 1 1.06-1.06l2.22 2.22V1.75A.75.75 0 0 1 8 1ZM2.75 13.5a.75.75 0 0 0 0 1.5h10.5a.75.75 0 0 0 0-1.5H2.75Z"/></svg>';
      link.title = `Descargar faltantes de ${fila.grupo || 'grupo'}`;
      link.href = urlFaltantesCsv({
        dimension: 'Area_1',
        grupo: fila.grupo || '',
      });
      tdCsv.append(spanNum, link);
      tr.append(tdCsv);
      cuerpo.append(tr);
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

  /** El selector de ciudad se llena con lo que la API devolvió, sin inventar. */
  function poblarEntidades(selectSel, entidades, incluirTodas = true) {
    const select = $(selectSel);
    if (!select) return;
    const actual = select.value;
    select.textContent = '';
    if (incluirTodas) {
      const todas = document.createElement('option');
      todas.value = '';
      todas.textContent = 'Todas';
      select.append(todas);
    }
    for (const ent of entidades || []) {
      const op = document.createElement('option');
      op.value = ent;
      op.textContent = ent;
      select.append(op);
    }
    if (actual && (entidades || []).includes(actual)) {
      select.value = actual;
    } else if (!incluirTodas && entidades && entidades.length > 0) {
      select.value = entidades[0];
    }
  }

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

  // -------------------------------------------------------------- resultados --

  function mostrarAvisoRes(texto, esError = false) {
    const aviso = $('#aviso-resultados');
    if (!aviso) return;
    aviso.textContent = texto;
    aviso.classList.toggle('error', esError);
    aviso.hidden = false;
  }

  function ocultarAvisoRes() {
    const aviso = $('#aviso-resultados');
    if (aviso) aviso.hidden = true;
  }

  async function cargarResultados(refrescar = false) {
    if (!estado.evaluacion || estado.cargandoResultados) return;
    estado.cargandoResultados = true;
    try {
      const entidadRes = ($('#f-res-entidad')?.value || $('#f-entidad')?.value || '').trim();
      const params = { evaluacion: estado.evaluacion };
      if (entidadRes) params.entidad = entidadRes;
      if (refrescar) params.refrescar = '1';
      const datos = await pedir('resultados', params);
      estado.resultadosVm = normalizarResultados(datos);
      ocultarAvisoRes();
      poblarEntidades('#f-res-entidad', estado.resultadosVm.entidades);
      poblarDimensionesRes();
      poblarGruposRes();
      pintarResultados();
      poblarDimensionesMapa();
      pintarMapa();
    } catch (error) {
      mostrarAvisoRes(error.message, true);
    } finally {
      estado.cargandoResultados = false;
    }
  }

  function poblarDimensionesRes() {
    const select = $('#f-res-dimension');
    const vm = estado.resultadosVm;
    if (!select || !vm) return;
    const actual = select.value;
    select.textContent = '';
    if (vm.dimensiones.length === 0) {
      const opcion = document.createElement('option');
      opcion.value = '';
      opcion.textContent = 'Sin tabulación';
      select.append(opcion);
      return;
    }
    for (const dimension of vm.dimensiones) {
      const opcion = document.createElement('option');
      opcion.value = dimension;
      opcion.textContent = dimension;
      select.append(opcion);
    }
    select.value = vm.dimensiones.includes(actual)
      ? actual
      : (vm.dimensiones.includes('Entidad') ? 'Entidad' : vm.dimensiones[0]);
  }

  function poblarGruposRes() {
    const selectDim = $('#f-res-dimension');
    const select = $('#f-res-grupo');
    const vm = estado.resultadosVm;
    if (!select || !selectDim || !vm) return;
    const actual = select.value;
    const filas = filasDeDimension(vm, selectDim.value);
    select.textContent = '';
    if (filas.length === 0) {
      const opcion = document.createElement('option');
      opcion.value = '';
      opcion.textContent = 'Sin grupos';
      select.append(opcion);
      return;
    }
    for (const fila of filas) {
      const opcion = document.createElement('option');
      opcion.value = fila.grupo;
      opcion.textContent = fila.grupo || '—';
      select.append(opcion);
    }
    const grupos = filas.map((f) => f.grupo);
    select.value = grupos.includes(actual)
      ? actual
      : (grupos.includes('General') ? 'General' : grupos[0]);
  }

  function crearArcoSvg(cx, cy, r, angInicio, angFin) {
    const rad = (deg) => (deg * Math.PI) / 180;
    const x1 = cx + r * Math.cos(rad(angInicio));
    const y1 = cy + r * Math.sin(rad(angInicio));
    const x2 = cx + r * Math.cos(rad(angFin));
    const y2 = cy + r * Math.sin(rad(angFin));
    const largeArc = Math.abs(angFin - angInicio) > 180 ? 1 : 0;
    return `M ${x1.toFixed(2)} ${y1.toFixed(2)} A ${r} ${r} 0 ${largeArc} 1 ${x2.toFixed(2)} ${y2.toFixed(2)}`;
  }

  function crearSvgGauge({ segmentos, valor, maximo, textoCentro, subtitulo, meta = null }) {
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 220 152');
    svg.setAttribute('class', 'gauge-svg');

    const cx = 110;
    const cy = 110;
    const r = 78;
    const angMin = 150;
    const angMax = 390;
    const rango = angMax - angMin;

    for (const seg of segmentos) {
      const a1 = angMin + (seg.desde / maximo) * rango;
      const a2 = angMin + (seg.hasta / maximo) * rango;
      const path = document.createElementNS(ns, 'path');
      path.setAttribute('d', crearArcoSvg(cx, cy, r, a1, a2));
      path.setAttribute('fill', 'none');
      path.setAttribute('stroke', seg.color);
      path.setAttribute('stroke-width', '22');
      svg.append(path);
    }

    if (typeof valor === 'number' && Number.isFinite(valor)) {
      const clamped = Math.min(maximo, Math.max(0, valor));
      const ang = angMin + (clamped / maximo) * rango;
      const rad = (ang * Math.PI) / 180;
      const nx = cx + (r - 6) * Math.cos(rad);
      const ny = cy + (r - 6) * Math.sin(rad);

      const aguja = document.createElementNS(ns, 'line');
      aguja.setAttribute('x1', String(cx));
      aguja.setAttribute('y1', String(cy));
      aguja.setAttribute('x2', nx.toFixed(2));
      aguja.setAttribute('y2', ny.toFixed(2));
      aguja.setAttribute('stroke', '#1f2933');
      aguja.setAttribute('stroke-width', '3');
      aguja.setAttribute('stroke-linecap', 'round');
      svg.append(aguja);

      const centro = document.createElementNS(ns, 'circle');
      centro.setAttribute('cx', String(cx));
      centro.setAttribute('cy', String(cy));
      centro.setAttribute('r', '10');
      centro.setAttribute('fill', '#ffffff');
      centro.setAttribute('stroke', '#3e4c59');
      centro.setAttribute('stroke-width', '4');
      svg.append(centro);
    }

    if (typeof meta === 'number' && Number.isFinite(meta)) {
      const clampedMeta = Math.min(maximo, Math.max(0, meta));
      const angMeta = angMin + (clampedMeta / maximo) * rango;
      const radMeta = (angMeta * Math.PI) / 180;
      const mx = cx + r * Math.cos(radMeta);
      const my = cy + r * Math.sin(radMeta);
      const puntoMeta = document.createElementNS(ns, 'circle');
      puntoMeta.setAttribute('cx', mx.toFixed(2));
      puntoMeta.setAttribute('cy', my.toFixed(2));
      puntoMeta.setAttribute('r', '5');
      puntoMeta.setAttribute('fill', '#ffffff');
      puntoMeta.setAttribute('stroke', '#1f2933');
      puntoMeta.setAttribute('stroke-width', '2.5');
      svg.append(puntoMeta);
    }

    if (subtitulo) {
      const sub = document.createElementNS(ns, 'text');
      sub.setAttribute('x', String(cx));
      sub.setAttribute('y', '84');
      sub.setAttribute('text-anchor', 'middle');
      sub.setAttribute('class', 'gauge-svg-sub');
      sub.textContent = subtitulo;
      svg.append(sub);
    }

    const txt = document.createElementNS(ns, 'text');
    txt.setAttribute('x', String(cx));
    txt.setAttribute('y', '144');
    txt.setAttribute('text-anchor', 'middle');
    txt.setAttribute('class', 'gauge-svg-val');
    txt.textContent = textoCentro;
    svg.append(txt);

    return svg;
  }

  const ORDEN_GAUGES = [
    { key: 'estresA', titulo: 'Estrés Forma A', forma: 'A' },
    { key: 'extralaboralA', titulo: 'Extralaboral Forma A', forma: 'A' },
    { key: 'intralaboralA', titulo: 'Intralaboral Forma A', forma: 'A' },
    { key: 'estresB', titulo: 'Estrés Forma B', forma: 'B' },
    { key: 'extralaboralB', titulo: 'Extralaboral Forma B', forma: 'B' },
    { key: 'intralaboralB', titulo: 'Intralaboral Forma B', forma: 'B' },
  ];

  function tarjetaGauge(dim, g) {
    const tarjeta = document.createElement('div');
    const esFormaA = dim.forma === 'A' || dim.key.endsWith('A');
    const esFormaB = dim.forma === 'B' || dim.key.endsWith('B');
    tarjeta.className = `gauge-card${esFormaA ? ' forma-a' : esFormaB ? ' forma-b' : ''}`;
    const fuera = !!(g && g.fueraDeRango);
    if (fuera) tarjeta.classList.add('fuera');

    const titulo = document.createElement('p');
    titulo.className = 'gauge-titulo';
    titulo.textContent = dim.titulo || dim.columna;

    const cuerpo = document.createElement('div');
    cuerpo.className = 'gauge-cuerpo';

    const baremo = g ? g.baremo : null;
    /*
     * Sin baremo NO se inventa una escala: se muestra el puntaje y se dice
     * que no hay baremo. Poner [20, 40, 60, 80, 100] de relleno presenta un
     * baremo que nadie definió.
     */
    const limites = (baremo && Array.isArray(baremo.limites) && baremo.limites.length)
      ? baremo.limites
      : [];
    const etiquetas = (baremo && Array.isArray(baremo.etiquetas)) ? baremo.etiquetas : [];
    const maximo = limites.length ? limites[limites.length - 1] : 100;

    const leyendaBox = document.createElement('div');
    leyendaBox.className = 'gauge-leyenda-box';
    let prev = 0;
    limites.forEach((lim, i) => {
      const item = document.createElement('div');
      item.className = 'gauge-leyenda-item';
      item.style.backgroundColor = NIVELES[i] ? NIVELES[i].color : '#9aa5b1';
      const desdeTxt = prev === 0 ? '0' : formatearPuntaje(prev + 0.1);
      const hastaTxt = formatearPuntaje(lim);
      const r1 = document.createElement('span');
      r1.className = 'gl-rango';
      r1.textContent = `${desdeTxt} - ${hastaTxt}`;
      const r2 = document.createElement('span');
      r2.className = 'gl-nivel';
      r2.textContent = etiquetas[i] || '';
      item.append(r1, r2);
      leyendaBox.append(item);
      prev = lim;
    });

    const segmentos = [];
    let desde = 0;
    limites.forEach((lim, i) => {
      segmentos.push({
        desde,
        hasta: lim,
        color: NIVELES[i] ? NIVELES[i].color : '#9aa5b1',
      });
      desde = lim;
    });
    /* Sin baremo no hay bandas: un arco neutro, sin escala inventada. */
    if (segmentos.length === 0) {
      segmentos.push({ desde: 0, hasta: maximo, color: '#c9d3d2' });
    }

    const tienePuntaje = g && typeof g.puntaje === 'number' && Number.isFinite(g.puntaje);
    const textoCentro = tienePuntaje ? formatearPuntaje(g.puntaje) : '(En blanco)';
    const svg = crearSvgGauge({
      segmentos,
      valor: tienePuntaje ? g.puntaje : null,
      maximo,
      textoCentro,
    });

    const graficoWrap = document.createElement('div');
    graficoWrap.className = 'gauge-grafico-wrap';
    graficoWrap.append(svg);

    if (g && g.nivel && !fuera) {
      const badge = document.createElement('span');
      badge.className = 'gauge-nivel';
      badge.textContent = etiquetaDeNivel(g.nivel);
      badge.style.backgroundColor = colorDeNivel(g.nivel);
      graficoWrap.append(badge);
    }

    cuerpo.append(leyendaBox, graficoWrap);
    if (limites.length === 0) {
      const sinBaremo = document.createElement('p');
      sinBaremo.className = 'gauge-sin-baremo';
      sinBaremo.textContent = 'Sin baremo: el puntaje se muestra sin escala.';
      cuerpo.append(sinBaremo);
    }
    tarjeta.append(titulo, cuerpo);
    return tarjeta;
  }

  function pintarResultados() {
    const vm = estado.resultadosVm;
    if (!vm) return;
    const dimension = $('#f-res-dimension').value;
    const grupo = $('#f-res-grupo').value;
    const fila = filaPorGrupo(vm.filas, dimension, grupo)
      || filasDeDimension(vm, dimension)[0]
      || null;

    const ponerKpi = (sel, texto) => {
      const nodo = $(sel);
      nodo.textContent = texto;
      nodo.classList.toggle('sin-dato', texto === SIN_DATO);
    };
    ponerKpi('#kpi-res-muestra', fila ? formatearEntero(fila.maestra) : SIN_DATO);
    ponerKpi('#kpi-res-inactivos', fila && fila.inactivos !== undefined && fila.inactivos !== null ? formatearEntero(fila.inactivos) : SIN_DATO);
    ponerKpi('#kpi-res-evaluados', fila ? formatearEntero(fila.aplicadas) : SIN_DATO);
    ponerKpi('#kpi-res-formaa', fila ? formatearEntero(fila.participantesA) : SIN_DATO);
    ponerKpi('#kpi-res-formab', fila ? formatearEntero(fila.participantesB) : SIN_DATO);

    // La fecha de tabulacion de la fila elegida: ya no va en el header ni en el
    // menu de usuario (se mostraban para todos los roles y eran ruido).
    estado.fechas.tabulacion = (fila && fila.fecha) || null;

    const cobWrap = $('#gauge-cobertura-res');
    if (cobWrap) {
      cobWrap.textContent = '';
      const cobVal = fila && typeof fila.cobertura === 'number' ? fila.cobertura : null;
      const cobTexto = cobVal !== null ? formatearPorcentaje(cobVal) : SIN_DATO;
      const evActual = (estado.evaluaciones || []).find((e) => e.id === estado.evaluacion);
      const metaVal = umbralMeta(evActual);
      const colorCob = cobVal === null
        ? '#c9d3d2'
        : (metaVal === null ? '#009188' : (cobVal >= metaVal ? '#004843' : '#b45309'));
      const svgCob = crearSvgGauge({
        segmentos: [{ desde: 0, hasta: 100, color: colorCob }],
        valor: cobVal,
        maximo: 100,
        textoCentro: cobTexto,
        subtitulo: '% COBERTURA',
        meta: metaVal,
      });
      cobWrap.append(svgCob);
    }

    const contenedor = $('#gauges-res');
    contenedor.textContent = '';
    if (!fila) {
      const vacio = document.createElement('div');
      vacio.className = 'vacio';
      vacio.textContent = 'Sin datos de tabulación todavía.';
      contenedor.append(vacio);
    } else {
      for (const dim of ORDEN_GAUGES) {
        contenedor.append(tarjetaGauge(dim, fila.gauges[dim.key] || null));
      }
    }
  }
  // ---------------------------------------------------------------- cableado --

  $('#btn-limpiar')?.addEventListener('click', () => {
    $('#f-entidad').value = '';
    $('#f-ciudad').value = '';
    if ($('#f-region')) $('#f-region').value = '';
    if ($('#f-area-1')) $('#f-area-1').value = '';
    if ($('#f-area-2')) $('#f-area-2').value = '';
    if ($('#f-area-3')) $('#f-area-3').value = '';
    if ($('#f-area-4')) $('#f-area-4').value = '';
    if ($('#f-cargo')) $('#f-cargo').value = '';
    $('#f-desde').value = '';
    $('#f-hasta').value = '';
    estado.filtros = leerFiltros();
    cargarCobertura();
  });

  /* La pestana de resultados tambien se limpia de filtros. */
  $('#btn-res-limpiar')?.addEventListener('click', () => {
    if ($('#f-res-entidad')) $('#f-res-entidad').value = '';
    if ($('#f-res-dimension')) $('#f-res-dimension').value = '';
    if ($('#f-res-grupo')) $('#f-res-grupo').value = '';
    cargarResultados();
  });

  $('#f-evaluacion').addEventListener('change', () => {
    estado.evaluacion = $('#f-evaluacion').value;
    estado.filtros = leerFiltros();
    cargarCobertura();
    cargarResultados();
  });

  /* Salir: el backend borra la sesión y devuelve al login (o al portal). */
  $('#btn-salir')?.addEventListener('click', () => {
    window.location.href = '/sso/logout';
  });

  /*
   * El ícono del header (flecha circular) es el "Actualizar datos": el
   * operador acaba de cambiar la hoja (agregó filas) y los filtros siguen
   * mostrando lo viejo, porque el snapshot en disco vive un TTL. El botón
   * pide el dato con `refrescar=1`: el server borra el snapshot y lee la hoja
   * de verdad antes de responder.
   */
  function marcarActualizando(activo) {
    const boton = $('#btn-refrescar');
    if (!boton) return;
    boton.disabled = activo;
    boton.classList.toggle('girando', activo);
  }

  $('#btn-refrescar')?.addEventListener('click', async () => {
    marcarActualizando(true);
    try {
      await cargarEvaluaciones(true);
      await cargarCobertura(true);
      await cargarResultados(true);
    } finally {
      marcarActualizando(false);
    }
  });

  function poblarDimensionesMapa() {
    const select = $('#f-mapa-dimension');
    const vm = estado.resultadosVm;
    if (!select || !vm) return;
    const actual = select.value;
    select.textContent = '';
    if (vm.dimensiones.length === 0) {
      const op = document.createElement('option');
      op.value = '';
      op.textContent = 'Sin tabulación';
      select.append(op);
      return;
    }
    for (const dim of vm.dimensiones) {
      const op = document.createElement('option');
      op.value = dim;
      op.textContent = dim;
      select.append(op);
    }
    select.value = vm.dimensiones.includes(actual) ? actual : vm.dimensiones[0];
  }

  function pintarMapa() {
    const cont = $('#mapa-contenedor');
    const ley = $('#mapa-leyenda');
    const vm = estado.resultadosVm;
    if (!cont || !ley) return;

    ley.textContent = '';
    for (const n of NIVELES.filter((x) => x.key !== 'CRITICO')) {
      const chip = document.createElement('span');
      chip.className = 'mapa-chip';
      chip.style.backgroundColor = n.color;
      chip.textContent = n.etiqueta;
      ley.append(chip);
    }

    cont.textContent = '';
    if (!vm || vm.filas.length === 0) {
      const p = document.createElement('p');
      p.className = 'ayuda';
      p.textContent = 'Sin datos de tabulación para mostrar el mapa.';
      cont.append(p);
      return;
    }

    const dim = $('#f-mapa-dimension')?.value || vm.dimensiones[0];
    const filas = filasDeDimension(vm, dim);
    if (filas.length === 0) {
      const p = document.createElement('p');
      p.className = 'ayuda';
      p.textContent = 'No hay grupos para este agrupamiento.';
      cont.append(p);
      return;
    }

    const tabla = document.createElement('table');
    tabla.className = 'mapa-tabla';
    const thead = document.createElement('thead');
    const trHead = document.createElement('tr');
    const thGrupo = document.createElement('th');
    thGrupo.textContent = 'Grupo';
    trHead.append(thGrupo);
    for (const d of DIMENSIONES_GAUGE) {
      const th = document.createElement('th');
      th.textContent = d.columna;
      trHead.append(th);
    }
    thead.append(trHead);

    const grupoActivo = $('#f-res-grupo')?.value || '';
    const tbody = document.createElement('tbody');
    for (const fila of filas) {
      const tr = document.createElement('tr');
      tr.className = 'mapa-fila';
      if (fila.grupo === grupoActivo) {
        tr.classList.add('activa');
      }
      tr.addEventListener('click', () => {
        const selDim = $('#f-res-dimension');
        const selGrupo = $('#f-res-grupo');
        if (selDim && selDim.value !== dim) {
          selDim.value = dim;
          poblarGruposRes();
        }
        if (selGrupo) {
          selGrupo.value = fila.grupo;
        }
        pintarResultados();
        pintarMapa();
        const bloqueGauges = $('#bloque-gauges-res');
        if (bloqueGauges) {
          bloqueGauges.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
      });
      const tdNombre = document.createElement('td');
      tdNombre.className = 'mapa-grupo';
      tdNombre.textContent = fila.grupo;
      tr.append(tdNombre);
      for (const d of DIMENSIONES_GAUGE) {
        const g = fila.gauges[d.key];
        const td = document.createElement('td');
        td.className = 'mapa-celda';
        if (g && g.nivel && !g.fueraDeRango) {
          td.style.backgroundColor = colorDeNivel(g.nivel);
          td.title = `${fila.grupo} · ${d.columna}: ${etiquetaDeNivel(g.nivel)}`;
        } else {
          td.style.backgroundColor = '#e4e7eb';
          td.title = `${fila.grupo} · ${d.columna}: Sin dato`;
        }
        tr.append(td);
      }
      tbody.append(tr);
    }

    tabla.append(thead, tbody);
    cont.append(tabla);
  }

  for (const sel of ['#f-entidad', '#f-ciudad', '#f-region', '#f-area-1', '#f-area-2', '#f-area-3', '#f-area-4', '#f-cargo']) {
    $(sel)?.addEventListener('change', () => {
      estado.filtros = leerFiltros();
      cargarCobertura();
    });
  }

  $('#f-res-entidad')?.addEventListener('change', () => {
    cargarResultados();
  });

  async function enviar(endpoint, body) {
    const url = construirUrl(apiBase(), endpoint, {});
    const respuesta = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify(body),
    });
    const datos = await respuesta.json().catch(() => null);
    if (!respuesta.ok || !datos || datos.ok === false) {
      throw new Error((datos && datos.error) || `HTTP ${respuesta.status}`);
    }
    return datos;
  }

  function mostrarAvisoAsist(texto, esError = false) {
    const aviso = $('#aviso-asistencia');
    if (!aviso) return;
    aviso.textContent = texto;
    aviso.classList.toggle('error', esError);
    aviso.hidden = false;
  }

  function ocultarAvisoAsist() {
    const aviso = $('#aviso-asistencia');
    if (aviso) aviso.hidden = true;
  }

  function poblarFiltroProgEvaluacion() {
    const sel = $('#f-prog-evaluacion');
    if (!sel) return;
    const actual = sel.value || estado.progFiltros.evaluacion || '';
    sel.textContent = '';
    const todas = document.createElement('option');
    todas.value = '';
    todas.textContent = 'Todas las evaluaciones';
    sel.append(todas);

    /*
     * Solo las evaluaciones donde este usuario tiene programaciones: el
     * filtro es del trabajo propio, no del catálogo entero.
     */
    const vistas = new Map();
    for (const p of estado.programaciones || []) {
      const id = String(p.evaluacionId || '');
      if (id === '' || vistas.has(id)) continue;
      const ev = (estado.evaluaciones || []).find((e) => e.id === id);
      vistas.set(id, [p.cliente, ev && ev.descripcion].filter(Boolean).join(' · ') || id);
    }
    for (const ev of estado.evaluaciones || []) {
      if (!vistas.has(ev.id)) continue;
      vistas.set(ev.id, [ev.entidad, ev.anno, ev.descripcion].filter(Boolean).join(' · ') || ev.id);
    }
    for (const [id, etiqueta] of vistas) {
      const op = document.createElement('option');
      op.value = id;
      op.textContent = etiqueta;
      sel.append(op);
    }
    if (actual && Array.from(sel.options).some((o) => o.value === actual)) {
      sel.value = actual;
      estado.progFiltros.evaluacion = actual;
    }
  }

  function pintarEvaluacionesCards() {
    const cont = $('#lista-evaluaciones-cards');
    if (!cont) return;
    cont.textContent = '';
    const lista = estado.evaluaciones || [];
    if (lista.length === 0) {
      cont.textContent = 'Sin evaluaciones disponibles.';
      return;
    }
    for (const ev of lista) {
      const card = document.createElement('div');
      card.className = 'item-card';
      const info = document.createElement('div');
      info.className = 'item-card-info';
      const tit = document.createElement('strong');
      tit.textContent = ev.descripcion || [ev.entidad, ev.anno].filter(Boolean).join(' · ') || ev.id;
      const sub = document.createElement('span');
      sub.className = 'ayuda';
      sub.textContent = `${ev.entidad ? ev.entidad + ' · ' : ''}Activos: ${formatearEntero(ev.activos)} · Asistentes: ${formatearEntero(ev.asistentes)}`;
      info.append(tit, sub);

      /*
       * Las acciones van con iconos: calendario para las programaciones y
       * personas para la maestra. La maestra es solo del equipo (admin, super
       * admin o lider), asi que ese boton no se le muestra a los demas.
       */
      const acciones = document.createElement('div');
      acciones.className = 'item-card-der';

      const btnProgramaciones = document.createElement('button');
      btnProgramaciones.type = 'button';
      btnProgramaciones.className = 'boton icono';
      btnProgramaciones.title = 'Ver programaciones';
      btnProgramaciones.setAttribute('aria-label', 'Ver programaciones');
      btnProgramaciones.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true">'
        + '<path d="M7 2v2H5a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2h-2V2h-2v2H9V2H7Zm13 8H4V8h16v2Z"/></svg>';
      btnProgramaciones.addEventListener('click', () => {
        estado.progEvaluacionId = ev.id;
        estado.progFiltros.evaluacion = ev.id;
        estado.programaciones = null;
        activar('asistencia');
      });
      acciones.append(btnProgramaciones);

      if (estado.puedeVerMaestra) {
        const btnMaestra = document.createElement('button');
        btnMaestra.type = 'button';
        btnMaestra.className = 'boton icono';
        btnMaestra.title = 'Ver la maestra de empleados';
        btnMaestra.setAttribute('aria-label', 'Ver la maestra de empleados');
        btnMaestra.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true">'
          + '<path d="M16 11c1.66 0 2.99-1.34 2.99-3S17.66 5 16 5s-3 1.34-3 3 1.34 3 3 3Zm-8 0c1.66 0 2.99-1.34 2.99-3S9.66 5 8 5 5 1.34 5 3 1.34 3 3 3Zm0 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5Zm8 0c-.29 0-.62.02-.97.05 1.16.84 1.97 1.97 1.97 1.97V19h6v-2.5c0-2.33-4.67-3.5-8-3.5Z"/></svg>';
        btnMaestra.addEventListener('click', () => abrirMaestra(ev.id, ev));
        acciones.append(btnMaestra);
      }

      card.append(info, acciones);
      cont.append(card);
    }
  }

  /**
   * La MAESTRA de la evaluación: TODOS sus empleados, con si aplicaron y
   * cuándo. La abre el equipo (admin, super admin o líder) desde la tarjeta
   * de la evaluación, y muestra SOLO lo de esa evaluación.
   */
  async function abrirMaestra(evaluacion, ev) {
    if (!evaluacion) return;
    estado.maestraEvaluacion = evaluacion;
    estado.progEvaluacionId = evaluacion;
    estado.progFiltros.evaluacion = evaluacion;
    // La maestra vive en la pantalla de "Mis programaciones", que es donde
    // está el listado de programaciones de la evaluación.
    activar('asistencia');
    const bloqueProg = $('#bloque-programaciones');
    const bloqueMaestra = $('#bloque-maestra');
    if (bloqueProg) bloqueProg.hidden = true;
    if (bloqueMaestra) bloqueMaestra.hidden = false;

    // Una evaluación nueva abre con los filtros limpios.
    limpiarFiltrosMaestra();

    const titulo = $('#maestra-evaluacion');
    if (titulo) {
      const nombre = ev
        ? (ev.descripcion || [ev.entidad, ev.anno].filter(Boolean).join(' · ') || ev.id)
        : evaluacion;
      titulo.textContent = `${nombre} · ${evaluacion}`;
    }

    const meta = $('#maestra-meta');
    if (meta) meta.hidden = true;

    const lista = $('#lista-maestra');
    if (lista) lista.textContent = 'Cargando la maestra…';

    try {
      const datos = await pedir('maestra', { evaluacion });
      estado.maestraFilas = datos.filas || [];
      pintarMaestra();
    } catch (error) {
      if (meta) meta.hidden = true;
      if (lista) {
        lista.textContent = '';
        const aviso = document.createElement('p');
        aviso.className = 'ayuda';
        aviso.textContent = error.message;
        lista.append(aviso);
      }
    }
  }

  /** Pone los filtros de la maestra en blanco (estado y campos). */
  function limpiarFiltrosMaestra() {
    estado.maestraFiltros = { cedula: '', nombre: '', cargo: '' };
    for (const id of ['#f-maestra-cedula', '#f-maestra-nombre', '#f-maestra-cargo']) {
      const campo = $(id);
      if (campo) campo.value = '';
    }
  }

  /** Los metadatos de la maestra: total, activos, inactivos y asistieron. */
  function pintarMetaMaestra(filas) {
    const box = $('#maestra-meta');
    if (!box) return;
    const r = resumenMaestra(filas);
    box.hidden = false;
    box.textContent = '';
    const items = [
      ['Total', formatearEntero(r.total)],
      ['Activos', formatearEntero(r.activos)],
      ['Inactivos', formatearEntero(r.inactivos)],
      ['Asistieron', formatearEntero(r.asistieron)],
    ];
    for (const [rot, val] of items) {
      const div = document.createElement('div');
      div.className = 'prog-eval-stat';
      const s1 = document.createElement('span');
      s1.className = 'rotulo';
      s1.textContent = rot;
      const s2 = document.createElement('strong');
      s2.textContent = val;
      div.append(s1, s2);
      box.append(div);
    }
  }

  /** Las filas de la maestra: entidad, persona y el estado de la asistencia. */
  function pintarMaestra() {
    const lista = $('#lista-maestra');
    if (!lista) return;
    lista.textContent = '';
    const todas = estado.maestraFilas || [];
    const filas = filtrarMaestra(todas, estado.maestraFiltros);
    // Los metadatos son de lo que se está viendo (con filtros aplicados).
    pintarMetaMaestra(filas);
    if (todas.length === 0) {
      lista.textContent = 'Esta evaluación no tiene empleados en su maestra.';
      return;
    }
    if (filas.length === 0) {
      lista.textContent = 'Ningún empleado coincide con los filtros.';
      return;
    }
    for (const fila of filas) {
      const card = document.createElement('div');
      card.className = 'item-card';

      const info = document.createElement('div');
      info.className = 'item-card-info';
      const entidad = document.createElement('strong');
      entidad.textContent = fila.entidad || 'Sin entidad';
      const persona = document.createElement('span');
      persona.className = 'ayuda';
      persona.textContent = [
        fila.cedula ? `CC: ${fila.cedula}` : '',
        fila.nombre_completo || '',
        fila.cargo ? `- ${fila.cargo}` : '',
      ].filter(Boolean).join(', ');
      info.append(entidad, persona);

      const der = document.createElement('div');
      der.className = 'item-card-der';
      const estadoTexto = document.createElement('span');
      estadoTexto.className = 'ayuda';
      const partes = [fila.estado_asistencia || 'Pendiente'];
      if (fila.fecha_asistencia) partes.push(fila.fecha_asistencia);
      estadoTexto.textContent = partes.join(' · ');
      der.append(estadoTexto);

      card.append(info, der);
      lista.append(card);
    }
  }

  /** El CSV de la maestra de la evaluación abierta. */
  function urlMaestraCsv() {
    return construirUrl(apiBase(), 'maestra.csv', { evaluacion: estado.maestraEvaluacion || '' });
  }

  async function cargarProgramaciones() {
    try {
      const ev = estado.progFiltros.evaluacion || '';
      const datos = await pedir('programaciones', ev ? { evaluacion: ev } : {});
      estado.programaciones = datos.programaciones || [];
      estado.sesionActivaId = datos.sesionActivaId || null;
      ocultarAvisoAsist();
      poblarFiltroProgEvaluacion();
      pintarProgramaciones();
    } catch (error) {
      mostrarAvisoAsist(error.message, true);
    }
  }

  function pintarResumenEvalProg() {
    const box = $('#prog-eval-resumen');
    if (!box) return;
    const evId = estado.progEvaluacionId || estado.evaluacion || '';
    const ev = (estado.evaluaciones || []).find((e) => e.id === evId);
    if (!ev) {
      box.hidden = true;
      return;
    }
    const cob = ev.activos > 0 ? `${((ev.asistentes / ev.activos) * 100).toFixed(1).replace('.', ',')} %` : '—';
    box.hidden = false;
    box.textContent = '';
    const items = [
      ['Entidad', ev.entidad || '—'],
      ['Año', ev.anno || '—'],
      ['Maestra activos', formatearEntero(ev.activos)],
      ['Asistentes', formatearEntero(ev.asistentes)],
      ['Cobertura', cob],
    ];
    for (const [rot, val] of items) {
      const div = document.createElement('div');
      div.className = 'prog-eval-stat';
      const s1 = document.createElement('span');
      s1.className = 'rotulo';
      s1.textContent = rot;
      const s2 = document.createElement('strong');
      s2.textContent = val;
      div.append(s1, s2);
      box.append(div);
    }
  }

  function pintarProgramaciones() {
    pintarResumenEvalProg();
    const cont = $('#lista-programaciones-cards');
    if (!cont) return;
    cont.textContent = '';
    const todas = estado.programaciones || [];
    const lista = filtrarProgramaciones(todas, {
      vista: estado.progVista,
      evaluacion: estado.progFiltros.evaluacion,
      desde: estado.progFiltros.desde,
      hasta: estado.progFiltros.hasta,
    });
    if (todas.length === 0) {
      cont.textContent = 'Sin programaciones disponibles.';
      return;
    }
    if (lista.length === 0) {
      cont.textContent = estado.progVista === 'finalizadas'
        ? 'No hay programaciones finalizadas con estos filtros.'
        : 'No hay programaciones pendientes ni en proceso con estos filtros.';
      return;
    }
    for (const p of lista) {
      const card = document.createElement('div');
      card.className = 'item-card';

      const info = document.createElement('div');
      info.className = 'item-card-info';
      const tit = document.createElement('strong');
      tit.textContent = p.psicologo || `Programación ${p.id}`;
      const sub = document.createElement('span');
      sub.className = 'ayuda';
      sub.textContent = [p.fecha, p.sede].filter(Boolean).join(' - ') || '—';
      info.append(tit, sub);

      const der = document.createElement('div');
      der.className = 'item-card-der';
      const estadoBadge = document.createElement('span');
      const estCls = p.estado === 'En proceso' ? 'est-proceso' : (p.estado === 'Cerrada' ? 'est-cerrada' : 'est-pendiente');
      estadoBadge.className = `estado-pill ${estCls}`;
      estadoBadge.textContent = `${p.estadoTexto || p.estado}-${p.conteo ?? 0}`;

      const btnVer = document.createElement('button');
      btnVer.type = 'button';
      btnVer.className = 'btn-icono';
      btnVer.title = 'Ver programación';
      btnVer.textContent = '👁';
      btnVer.addEventListener('click', async () => {
        try {
          const det = await pedir('sesion', { id: p.id });
          mostrarSesion(det);
        } catch (e) {
          mostrarAvisoAsist(e.message, true);
        }
      });

      const btnAcc = document.createElement('button');
      btnAcc.type = 'button';
      btnAcc.className = 'btn-icono';
      if (p.estado === 'Pendiente') {
        btnAcc.title = 'Abrir sesión';
        btnAcc.textContent = '▶';
        btnAcc.disabled = !!(estado.sesionActivaId && estado.sesionActivaId !== p.id);
        btnAcc.addEventListener('click', async () => {
          try {
            const det = await enviar('sesion/abrir', { programacionId: p.id });
            mostrarSesion(det);
            cargarProgramaciones();
          } catch (e) {
            mostrarAvisoAsist(e.message, true);
          }
        });
      } else if (p.estado === 'En proceso') {
        btnAcc.title = 'Cerrar sesión';
        btnAcc.textContent = '■';
        btnAcc.addEventListener('click', async () => {
          try {
            const det = await enviar('sesion/cerrar', { programacionId: p.id });
            mostrarSesion(det);
            cargarProgramaciones();
          } catch (e) {
            mostrarAvisoAsist(e.message, true);
          }
        });
      } else {
        btnAcc.title = 'Reabrir sesión';
        btnAcc.textContent = '»';
        btnAcc.addEventListener('click', async () => {
          try {
            const det = await enviar('sesion/reabrir', { programacionId: p.id });
            mostrarSesion(det);
            cargarProgramaciones();
          } catch (e) {
            mostrarAvisoAsist(e.message, true);
          }
        });
      }
      der.append(estadoBadge, btnVer, btnAcc);
      card.append(info, der);
      cont.append(card);
    }
  }

  function mostrarSesion(det, opciones = {}) {
    const conservarBusqueda = opciones.conservarBusqueda === true;
    estado.sesionActual = det;
    const prog = det.programacion;
    $('#bloque-programaciones').hidden = true;
    $('#bloque-sesion').hidden = false;
    $('#sesion-fecha').textContent = prog.fecha || '';
    $('#sesion-titulo').textContent = prog.psicologo || 'Sesión';
    $('#sesion-sede').textContent = prog.sede || prog.cliente || '';
    $('#sesion-subtitulo').textContent = `${prog.direccion ? `Dirección: ${prog.direccion} · ` : ''}Estado: ${prog.estado}`;
    $('#sesion-conteo').textContent = String(det.asistentes ?? 0);
    const abierta = prog.estado === 'En proceso';
    $('#btn-sesion-cerrar').hidden = !abierta;

    /*
     * El buscador: se conserva como el psicólogo lo dejó (abierto con lo que
     * estaba buscando, o cerrado para ver la sesión limpia) y, al abrir una
     * sesión nueva, queda abierto y vacío.
     */
    if (conservarBusqueda) {
      const wrap = $('#sesion-buscador-wrap');
      if (wrap) wrap.hidden = !abierta || estado.busquedaCerrada;
      const abrirWrap = $('#emp-abrir-busqueda-wrap');
      if (abrirWrap) abrirWrap.hidden = !(abierta && estado.busquedaCerrada);
      if (estado.busquedaEmpleados && abierta && !estado.busquedaCerrada) {
        /* Refresco silencioso: la lista se queda donde está, sin saltos. */
        buscarEmpleados(estado.busquedaEmpleados, { silencioso: true });
      }
    } else {
      estado.busquedaEmpleados = '';
      estado.busquedaCerrada = false;
      const campo = $('#f-emp-buscar');
      if (campo) campo.value = '';
      const cont = $('#emp-resultados');
      if (cont) cont.textContent = '';
      const wrap = $('#sesion-buscador-wrap');
      if (wrap) wrap.hidden = !abierta;
      const abrirWrap = $('#emp-abrir-busqueda-wrap');
      if (abrirWrap) abrirWrap.hidden = true;
    }

    const cont = $('#lista-participantes-cards');
    cont.textContent = '';
    const lista = det.participantes || [];
    if (lista.length === 0) {
      cont.textContent = 'Sin registros en esta sesión.';
      return;
    }
    for (const part of lista) {
      const card = document.createElement('div');
      card.className = 'item-card';
      const info = document.createElement('div');
      info.className = 'item-card-info';
      const tit = document.createElement('strong');
      tit.textContent = `Forma ${part.forma || '—'}`;
      const sub = document.createElement('span');
      sub.className = 'ayuda';
      sub.textContent = `CC: ${part.cedula || '—'} - ${part.nombre || part.empleadoId} - ${part.cargo || '—'}`;

      const estRaw = String(part.estado || '');
      const dilRaw = String(part.diligencia || '').toLowerCase();
      let estLabel = 'Pendiente';
      let estClass = 'asist-pendiente';
      if (estRaw === '20' || dilRaw === 'aplicó' || dilRaw === 'aplico') {
        estLabel = 'Aplicó';
        estClass = 'asist-aplico';
      } else if (estRaw === '21' || dilRaw.includes('no aplic')) {
        estLabel = 'No aplicó';
        estClass = 'asist-no-aplico';
      }
      const badge = document.createElement('span');
      badge.className = `estado-pill ${estClass}`;
      badge.textContent = estLabel;

      info.append(tit, sub, badge);
      card.append(info);

      if (abierta) {
        const acciones = document.createElement('div');
        acciones.className = 'item-card-der';

        const btnNoAsistio = document.createElement('button');
        btnNoAsistio.type = 'button';
        btnNoAsistio.className = 'btn-icono-limpio peligro';
        btnNoAsistio.title = 'No asistió (elimina de asistencia)';
        btnNoAsistio.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h10v-2c0-1.1.45-2.1 1.17-2.83C14.12 14.44 12.96 14 12 14zm9.12 1.46L19.7 16.88l-1.42-1.42-1.06 1.06 1.42 1.42-1.42 1.42 1.06 1.06 1.42-1.42 1.42 1.42 1.06-1.06-1.42-1.42 1.42-1.42z"/></svg>';
        btnNoAsistio.addEventListener('click', async () => {
          try {
            const nuevo = await enviar('asistencias/marcar', {
              programacionId: prog.id,
              empleadoId: part.empleadoId,
              accion: 'no_asistio',
            });
            mostrarSesion(nuevo, { conservarBusqueda: true });
          } catch (e) {
            mostrarAvisoAsist(e.message, true);
          }
        });

        const btnNoDil = document.createElement('button');
        btnNoDil.type = 'button';
        btnNoDil.className = 'btn-icono-limpio naranja';
        btnNoDil.title = 'No diligencia voluntariamente';
        btnNoDil.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M20 2H4c-1.1 0-2 .9-2 2v18l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zm-4.3 11.3L14.3 14.7 12 12.4l-2.3 2.3-1.4-1.4L10.6 11 8.3 8.7l1.4-1.4L12 9.6l2.3-2.3 1.4 1.4L13.4 11l2.3 2.3z"/></svg>';
        btnNoDil.addEventListener('click', async () => {
          try {
            const nuevo = await enviar('asistencias/marcar', {
              programacionId: prog.id,
              empleadoId: part.empleadoId,
              accion: 'no_diligencia',
            });
            mostrarSesion(nuevo, { conservarBusqueda: true });
          } catch (e) {
            mostrarAvisoAsist(e.message, true);
          }
        });

        acciones.append(btnNoAsistio);

        if (estLabel !== 'No aplicó') {
          acciones.append(btnNoDil);
        }

        if (estLabel !== 'Aplicó') {
          const btnOk = document.createElement('button');
          btnOk.type = 'button';
          btnOk.className = 'btn-icono-limpio ok';
          btnOk.title = 'Aplicó';
          btnOk.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h10v-2c0-1.1.45-2.1 1.17-2.83C14.12 14.44 12.96 14 12 14zm9.6 1.6l-4.2 4.2-2.1-2.1-1.4 1.4 3.5 3.5 5.6-5.6z"/></svg>';
          btnOk.addEventListener('click', async () => {
            try {
              const nuevo = await enviar('asistencias/marcar', {
                programacionId: prog.id,
                empleadoId: part.empleadoId,
                accion: 'aplico',
              });
              mostrarSesion(nuevo, { conservarBusqueda: true });
            } catch (e) {
              mostrarAvisoAsist(e.message, true);
            }
          });
          acciones.append(btnOk);
        }

        card.append(acciones);
      }
      cont.append(card);
    }
  }

  /*
   * Filtros y vistas de "Mis programaciones".
   *
   * El filtro es del lado del navegador: la lista ya viene filtrada por
   * dueño en el servidor, así que filtrar otra vez no cuesta un request.
   */
  $('#f-prog-evaluacion')?.addEventListener('change', (e) => {
    estado.progFiltros.evaluacion = e.target.value || '';
    estado.progEvaluacionId = estado.progFiltros.evaluacion;
    pintarProgramaciones();
  });
  for (const sel of ['#f-prog-desde', '#f-prog-hasta']) {
    $(sel)?.addEventListener('change', (e) => {
      estado.progFiltros[sel === '#f-prog-desde' ? 'desde' : 'hasta'] = e.target.value || '';
      pintarProgramaciones();
    });
  }
  $('#btn-prog-limpiar')?.addEventListener('click', () => {
    estado.progFiltros = { evaluacion: '', desde: '', hasta: '' };
    estado.progEvaluacionId = '';
    const sel = $('#f-prog-evaluacion');
    if (sel) sel.value = '';
    for (const id of ['#f-prog-desde', '#f-prog-hasta']) {
      const el = $(id);
      if (el) el.value = '';
    }
    pintarProgramaciones();
  });
  for (const tab of document.querySelectorAll('.subtab[data-vista]')) {
    tab.addEventListener('click', () => {
      estado.progVista = tab.dataset.vista === 'finalizadas' ? 'finalizadas' : 'activas';
      for (const otro of document.querySelectorAll('.subtab[data-vista]')) {
        otro.setAttribute('aria-selected', otro === tab ? 'true' : 'false');
      }
      pintarProgramaciones();
    });
  }
  $('#btn-prog-refrescar')?.addEventListener('click', () => cargarProgramaciones());

  /*
   * Menú de usuario: abre y cierra. Como en cualquier app, se cierra al
   * hacer click afuera o al presionar Escape.
   */
  $('#btn-usuario')?.addEventListener('click', (e) => {
    e.stopPropagation();
    const panel = $('#panel-usuario');
    abrirMenuUsuario(!!panel && panel.hidden);
  });
  document.addEventListener('click', (e) => {
    const panel = $('#panel-usuario');
    if (!panel || panel.hidden) return;
    if (e.target instanceof Node && panel.contains(e.target)) return;
    if (e.target instanceof Node && e.target.closest && e.target.closest('#btn-usuario')) return;
    abrirMenuUsuario(false);
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') abrirMenuUsuario(false);
  });
  $('#btn-seguridad-login')?.addEventListener('click', () => {
    window.location.href = construirUrl(apiBase(), 'me', {});
  });
  $('#btn-seguridad-logout')?.addEventListener('click', () => {
    window.location.reload();
  });
  $('#btn-sesion-volver')?.addEventListener('click', () => {
    $('#bloque-sesion').hidden = true;
    $('#bloque-programaciones').hidden = false;
    cargarProgramaciones();
  });
  $('#btn-sesion-cerrar')?.addEventListener('click', async () => {
    const prog = estado.sesionActual?.programacion;
    if (!prog) return;
    try {
      const nuevo = await enviar('sesion/cerrar', { programacionId: prog.id });
      mostrarSesion(nuevo);
      cargarProgramaciones();
    } catch (e) {
      mostrarAvisoAsist(e.message, true);
    }
  });
  $('#btn-emp-nuevo-toggle')?.addEventListener('click', () => {
    const form = $('#emp-nuevo-form');
    if (form) form.hidden = !form.hidden;
  });

  $('#btn-emp-crear')?.addEventListener('click', async () => {
    const prog = estado.sesionActual?.programacion;
    if (!prog) return;
    try {
      const nuevo = await enviar('empleados/crear', {
        evaluacionId: prog.evaluacionId || estado.progEvaluacionId || estado.evaluacion || '',
        programacionId: prog.id,
        cedula: $('#n-emp-cedula')?.value || '',
        nombre: $('#n-emp-nombre')?.value || '',
        cargo: $('#n-emp-cargo')?.value || '',
        forma: $('#n-emp-forma')?.value || 'A',
      });
      if ($('#emp-nuevo-form')) $('#emp-nuevo-form').hidden = true;
      if ($('#n-emp-cedula')) $('#n-emp-cedula').value = '';
      if ($('#n-emp-nombre')) $('#n-emp-nombre').value = '';
      if ($('#n-emp-cargo')) $('#n-emp-cargo').value = '';
      ocultarAvisoAsist();
      /* Sigue en el buscador: puede seguir agregando gente a la sesión. */
      mostrarSesion(nuevo, { conservarBusqueda: true });
    } catch (e) {
      mostrarAvisoAsist(e.message, true);
    }
  });

  /**
   * Busca empleados pendientes de la sesión abierta.
   *
   * Se puede volver a llamar después de asignar: la lista se refresca (para
   * ver a quién ya se asignó) y el psicólogo sigue en el buscador.
   *
   * @param {string} q  lo que se busca
   * @param {{silencioso?:boolean}} opciones  `silencioso` no pone el cartel
   *        "Buscando…": en un refresco, vaciar la lista un instante mueve la
   *        página y el psychologist pierde el lugar (la lista se queda como
   *        está hasta que llega la nueva).
   */
  async function buscarEmpleados(q, opciones = {}) {
    const prog = estado.sesionActual?.programacion;
    if (!prog) return;
    const cont = $('#emp-resultados');
    if (cont && !opciones.silencioso) {
      cont.textContent = 'Buscando…';
    }
    try {
      const datos = await pedir('empleados/buscar', {
        evaluacion: prog.evaluacionId || estado.evaluacion || '',
        programacion: prog.id,
        q,
      });
      estado.busquedaEmpleados = q;
      pintarResultadosEmpleados(datos.empleados || [], prog);
    } catch (e) {
      if (cont) cont.textContent = e.message;
    }
  }

  /** Los resultados de la búsqueda, con el botón de asignar. */
  function pintarResultadosEmpleados(lista, prog) {
    const cont = $('#emp-resultados');
    if (!cont) return;
    cont.textContent = '';
    for (const emp of lista) {
      const fila = document.createElement('div');
      fila.className = 'emp-item';
      const info = document.createElement('span');
      info.textContent = `${emp.nombre} (${emp.cedula}) · ${emp.cargo}`;
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'boton';
      if (emp.yaRegistrado) {
        btn.textContent = 'Ya registrado';
        btn.disabled = true;
      } else if (emp.enOtraSesion) {
        btn.textContent = 'En otra sesión';
        btn.disabled = true;
      } else {
        btn.textContent = 'Asignar';
        btn.addEventListener('click', async () => {
          try {
            const nuevo = await enviar('asistencias/asignar', {
              programacionId: prog.id,
              empleadoId: emp.id,
            });
            /* Se conserva la búsqueda: el psicólogo sigue en el buscador. */
            mostrarSesion(nuevo, { conservarBusqueda: true });
          } catch (e) {
            mostrarAvisoAsist(e.message, true);
          }
        });
      }
      fila.append(info, btn);
      cont.append(fila);
    }
    if (lista.length === 0) {
      cont.textContent = 'Sin coincidencias.';
    }
  }

  $('#btn-emp-buscar')?.addEventListener('click', () => {
    buscarEmpleados(($('#f-emp-buscar')?.value || '').trim());
  });
  $('#f-emp-buscar')?.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') {
      e.preventDefault();
      buscarEmpleados(($('#f-emp-buscar')?.value || '').trim());
    }
  });

  /** Cierra el buscador: la sesión se ve limpia (solo participantes). */
  function cerrarBusquedaEmpleados() {
    estado.busquedaCerrada = true;
    estado.busquedaEmpleados = '';
    const campo = $('#f-emp-buscar');
    if (campo) campo.value = '';
    const cont = $('#emp-resultados');
    if (cont) cont.textContent = '';
    const wrap = $('#sesion-buscador-wrap');
    if (wrap) wrap.hidden = true;
    const abrirWrap = $('#emp-abrir-busqueda-wrap');
    if (abrirWrap) abrirWrap.hidden = false;
  }

  /** Vuelve a abrir el buscador. */
  function abrirBusquedaEmpleados() {
    estado.busquedaCerrada = false;
    const wrap = $('#sesion-buscador-wrap');
    if (wrap) wrap.hidden = false;
    const abrirWrap = $('#emp-abrir-busqueda-wrap');
    if (abrirWrap) abrirWrap.hidden = true;
    const campo = $('#f-emp-buscar');
    if (campo) campo.focus();
  }

  $('#btn-emp-cerrar-busqueda')?.addEventListener('click', cerrarBusquedaEmpleados);
  $('#btn-emp-abrir-busqueda')?.addEventListener('click', abrirBusquedaEmpleados);

  $('#btn-exportar-faltantes')?.addEventListener('click', () => {
    if (!estado.evaluacion) return;
    window.location.href = urlFaltantesCsv();
  });

  for (const th of document.querySelectorAll('#tabla-ciudad th.ordenable')) {
    th.addEventListener('click', () => {
      const col = th.dataset.col;
      const prev = estado.ordenCiudad;
      estado.ordenCiudad = { col, dir: prev && prev.col === col && prev.dir === 'desc' ? 'asc' : 'desc' };
      pintarCiudades(estado.ultimasCiudades || []);
    });
  }

  for (const th of document.querySelectorAll('#tabla-grupo th.ordenable')) {
    th.addEventListener('click', () => {
      const col = th.dataset.col;
      const prev = estado.ordenGrupo;
      estado.ordenGrupo = { col, dir: prev && prev.col === col && prev.dir === 'desc' ? 'asc' : 'desc' };
      pintarGrupos(estado.ultimosGrupos || []);
    });
  }

  $('#f-res-dimension').addEventListener('change', () => {
    poblarGruposRes();
    pintarResultados();
    const mapaSelect = $('#f-mapa-dimension');
    if (mapaSelect && Array.from(mapaSelect.options).some((o) => o.value === $('#f-res-dimension').value)) {
      mapaSelect.value = $('#f-res-dimension').value;
      pintarMapa();
    }
  });

  $('#f-res-grupo').addEventListener('change', () => {
    pintarResultados();
  });

  $('#f-mapa-dimension')?.addEventListener('change', () => {
    pintarMapa();
  });

  // ------------------------------------------------------------ sincronizar --
  function mostrarAvisoSync(texto, esError = false) {
    const aviso = $('#aviso-sincronizar');
    if (!aviso) return;
    aviso.textContent = texto;
    aviso.classList.toggle('error', esError);
    aviso.hidden = false;
  }

  function ocultarAvisoSync() {
    const aviso = $('#aviso-sincronizar');
    if (aviso) aviso.hidden = true;
  }

  function mostrarResultadoSync(mensaje, esError = false) {
    const cont = $('#sync-resultado');
    if (!cont) return;
    cont.textContent = '';
    cont.hidden = false;
    cont.classList.toggle('sync-error', !!esError);
    cont.textContent = mensaje;
  }

  /** Pinta el resumen con nodos del DOM: los detalles vienen de la hoja. */
  function pintarResumenSync(datos) {
    const cont = $('#sync-resultado');
    if (!cont) return;
    const resumen = formatearResumenSincronizacion(datos);
    cont.textContent = '';
    cont.hidden = false;
    cont.classList.remove('sync-error');

    const titulo = document.createElement('p');
    titulo.className = 'sync-exito';
    titulo.textContent = resumen.titulo;
    cont.append(titulo);

    const grid = document.createElement('div');
    grid.className = 'sync-resumen';
    for (const item of resumen.items) {
      const caja = document.createElement('div');
      caja.className = 'sync-item';
      const rotulo = document.createElement('span');
      rotulo.className = 'rotulo';
      rotulo.textContent = item.rotulo;
      const valor = document.createElement('span');
      valor.className = 'valor';
      valor.textContent = item.valor;
      caja.append(rotulo, valor);
      grid.append(caja);
    }
    cont.append(grid);

    if (resumen.detalles.length) {
      const detalle = document.createElement('div');
      detalle.className = 'sync-detalle';
      const fuerte = document.createElement('strong');
      fuerte.textContent = 'Detalle:';
      detalle.append(fuerte);
      for (const linea of resumen.detalles) {
        const p = document.createElement('div');
        p.textContent = '• ' + linea;
        detalle.append(p);
      }
      cont.append(detalle);
    }
  }

  /** Las programaciones que el admin puede usar como destino del cruce. */
  async function cargarProgramacionesSync() {
    const sel = $('#f-sync-programacion');
    if (!sel) return;
    try {
      const datos = await pedir('programaciones', {});
      const lista = datos.programaciones || [];
      sel.textContent = '';
      if (lista.length === 0) {
        const op = document.createElement('option');
        op.value = '';
        op.textContent = 'Sin programaciones disponibles';
        sel.append(op);
        return;
      }
      for (const p of lista) {
        const op = document.createElement('option');
        op.value = p.id;
        op.textContent = [p.fecha, p.sede, p.cliente, p.psicologo, p.estadoTexto]
          .filter(Boolean)
          .join(' · ');
        sel.append(op);
      }
    } catch (error) {
      mostrarAvisoSync(error.message, true);
    }
  }

  function invalidarEjecucionSync() {
    const btn = $('#btn-sync-ejecutar');
    if (btn) btn.disabled = true;
  }

  async function ejecutarSincronizar(dryRun) {
    const sheetId = ($('#f-sync-sheet-id')?.value || '').trim();
    const gid = ($('#f-sync-gid')?.value || '').trim();
    const programacionId = ($('#f-sync-programacion')?.value || '').trim();

    const error = validarSincronizacion({ sheetId, programacionId });
    if (error) {
      mostrarAvisoSync(error, true);
      return;
    }

    const btnDry = $('#btn-sync-dryrun');
    const btnExec = $('#btn-sync-ejecutar');
    if (btnDry) btnDry.disabled = true;
    if (btnExec) btnExec.disabled = true;
    ocultarAvisoSync();
    const cont = $('#sync-resultado');
    if (cont) {
      cont.hidden = true;
      cont.textContent = '';
    }

    try {
      const datos = await enviar('sincronizar-tabular', {
        sheetId,
        programacionId,
        gid,
        dryRun,
      });

      if (datos.ok) {
        pintarResumenSync(datos);
        if (dryRun) {
          // Solo después de ver la vista previa se habilita escribir.
          if (btnExec) btnExec.disabled = false;
        } else {
          await cargarCobertura(true);
          await cargarResultados(true);
        }
      } else {
        mostrarResultadoSync(datos.error || 'Error desconocido', true);
      }
    } catch (e) {
      mostrarResultadoSync(e.message, true);
    } finally {
      if (btnDry) btnDry.disabled = false;
    }
  }

  $('#btn-sync-dryrun')?.addEventListener('click', () => ejecutarSincronizar(true));
  $('#btn-sync-ejecutar')?.addEventListener('click', () => ejecutarSincronizar(false));
  for (const sel of ['#f-sync-sheet-id', '#f-sync-gid', '#f-sync-programacion']) {
    $(sel)?.addEventListener('change', invalidarEjecucionSync);
  }

  async function aplicarVisibilidadRoles() {
    // `salud` vive fuera del try: se usa mas abajo (para el item de renovar
    // el acceso a la hoja y su aviso). Declarado adentro, el front reventaba
    // con "salud is not defined" y no cargaba ni las evaluaciones.
    let salud = null;
    try {
      salud = await pedir('salud', {});
      if (salud && salud.version && $('#pie-version')) {
        $('#pie-version').textContent = `v${salud.version}`;
      }
    } catch {
    }

    let me = null;
    try {
      me = await pedir('me', {});
    } catch {
    }

    const vis = visibilidadRoles({
      ...(me || {}),
      identidad: estado.identidad || (me && me.identidad) || null,
      alcance: estado.alcance || (me && me.alcance) || null,
      roles: estado.roles || (me && me.roles) || null,
    });
    const esAdmin = vis.esAdmin;
    const mostrarAsistencia = vis.mostrarAsistencia;

    if (vis.sesion) {
      if ($('#btn-seguridad-login')) $('#btn-seguridad-login').hidden = true;
      if ($('#btn-seguridad-logout')) $('#btn-seguridad-logout').hidden = false;
    }
    if ($('#link-appsheet-movil')) $('#link-appsheet-movil').hidden = !esAdmin;
    if ($('#link-appsheet-web')) $('#link-appsheet-web').hidden = !esAdmin;
    $('#link-appsheet-movil')?.addEventListener('click', () => {
      window.open('https://www.appsheet.com/newshortcut/641a1c70-07d8-465a-ad9a-d56f7048a95c', '_blank', 'noopener');
    });
    $('#link-appsheet-web')?.addEventListener('click', () => {
      window.open('https://www.appsheet.com/start/641a1c70-07d8-465a-ad9a-d56f7048a95c', '_blank', 'noopener');
    });
    for (const el of document.querySelectorAll('[data-grupo="asistencia"], .nav-raiz-btn[data-modulo="asistencia"]')) {
      el.hidden = !mostrarAsistencia;
    }
    // Administración (Sincronizar): solo para el super admin (el de plataforma
    // y el que administra la app). La líder del programa administra el
    // programa, no la app: no ve este grupo.
    for (const el of document.querySelectorAll('[data-grupo="admin"], .nav-raiz-btn[data-modulo="admin"]')) {
      el.hidden = !vis.esSuperAdmin;
    }
    /*
     * El link de renovar el acceso de Google es del SUPER ADMIN: el grupo de
     * Administración también lo ve la líder del programa, pero la cuenta de
     * Google del server la administra el super admin.
     */
    // La maestra de empleados es del equipo (admin, super admin o lider).
    estado.puedeVerMaestra = vis.esAdmin;

    for (const el of document.querySelectorAll('[data-superadmin="true"]')) {
      el.hidden = !vis.esSuperAdmin;
    }
    /*
     * "Renovar acceso a la hoja" solo tiene sentido con OAuth: con un service
     * account no hay token de persona que renovar. Y si el token de OAuth esta
     * por vencer, se avisa (con la pantalla de consentimiento en modo Pruebas
     * Google lo caduca a los 7 dias y sin aviso la app se caia un dia).
     */
    const avisoGoogle = avisoTokenGoogle(salud, vis.esSuperAdmin);
    const botonRenovar = $('#link-autorizar-google');
    if (botonRenovar) {
      botonRenovar.hidden = !avisoGoogle.mostrarItem;
      botonRenovar.title = avisoGoogle.mostrarItem
        ? 'Abre la autorizacion de Google en la maquina donde corre la app local'
        : '';
    }
    const avisoVence = $('#aviso-token-google');
    if (avisoVence) {
      avisoVence.hidden = !avisoGoogle.mostrarAviso;
      if (avisoGoogle.mostrarAviso) avisoVence.textContent = avisoGoogle.texto;
    }
    $('#link-autorizar-google')?.addEventListener('click', () => {
      const url = (window.APP_CONFIG && window.APP_CONFIG.googleAuthUrl) || 'http://localhost:8088/auth/login';
      window.open(url, '_blank', 'noopener');
    });
    $('#btn-maestra-volver')?.addEventListener('click', () => {
      const bloqueMaestra = $('#bloque-maestra');
      const bloqueProg = $('#bloque-programaciones');
      if (bloqueMaestra) bloqueMaestra.hidden = true;
      if (bloqueProg) bloqueProg.hidden = false;
    });
    $('#btn-maestra-csv')?.addEventListener('click', () => {
      if (!estado.maestraEvaluacion) return;
      window.location.href = urlMaestraCsv();
    });
    // Filtros de la maestra: se aplican al escribir.
    for (const [id, clave] of [
      ['#f-maestra-cedula', 'cedula'],
      ['#f-maestra-nombre', 'nombre'],
      ['#f-maestra-cargo', 'cargo'],
    ]) {
      $(id)?.addEventListener('input', (evento) => {
        estado.maestraFiltros[clave] = evento.target.value;
        pintarMaestra();
      });
    }
    $('#btn-maestra-limpiar')?.addEventListener('click', () => {
      limpiarFiltrosMaestra();
      pintarMaestra();
    });
    // Las pestañas de admin (p.ej. Sincronizar) se ocultan para todos los
    // demás: son de a uno, pero la lista es la que manda.
    for (const tab of document.querySelectorAll('.tab[data-admin="true"]')) {
      tab.hidden = !vis.esSuperAdmin;
    }

    /*
     * El psicólogo de campo (el que hace las sesiones) NO ve el Dashboard:
     * es el del cliente, del líder y del admin (L43). Él trabaja con sus
     * programaciones, nada más.
     */
    const campoPsicologo = vis.esPsicologo && !vis.esAdmin && !vis.esLider;
    estado.campoPsicologo = campoPsicologo;
    for (const el of document.querySelectorAll('[data-grupo="dashboard"], .nav-raiz-btn[data-modulo="dashboard"]')) {
      el.hidden = campoPsicologo;
    }

    /*
     * El psicólogo de campo (el que hace las sesiones) solo ve la cobertura
     * en el dashboard: los resultados del BRP y las pruebas adicionales son
     * de la casa y del cliente. El admin, el líder y el cliente sí los ven.
     */
    const soloAsistencia = vis.esPsicologo && !vis.esAdmin && !vis.esLider;
    for (const tab of document.querySelectorAll('.tab[data-tab="resultados"], .tab[data-tab="pruebas"]')) {
      tab.hidden = soloAsistencia;
    }

    /*
     * Si la pestaña activa (o el hash de entrada) está oculta —porque es de
     * admin, porque su grupo no se muestra—, ir a la PRIMERA que se vea.
     */
    const tabActivo = document.querySelector('.tab[aria-selected="true"]');
    const grupoActivo = tabActivo && tabActivo.closest('.nav-grupo');
    const grupoOculto = !!grupoActivo && !!grupoActivo.hidden;
    if (tabActivo && (tabActivo.hidden || grupoOculto)) {
      const navEl = document.querySelector('.tabs');
      if (navEl && navEl.dataset.modulo === 'asistencia') delete navEl.dataset.modulo;
      const primera = tabs.find((t) => {
        if (t.hidden) return false;
        const grupo = t.closest('.nav-grupo');
        return !grupo || !grupo.hidden;
      });
      activar(primera ? primera.dataset.tab : 'cobertura');
    }
  }

  (async () => {
    try {
      await cargarAlcance();
      await aplicarVisibilidadRoles();
      await cargarEvaluaciones();
      estado.filtros = leerFiltros();
      /*
       * El psicólogo de campo no ve el Dashboard: no tiene sentido pagar la
       * lectura de la pestaña `resultados` (148 columnas) para una pantalla
       * que no va a ver. La cobertura sí se lee: de ahí sale la fecha de corte.
       */
      const promesas = [cargarCobertura()];
      if (!estado.campoPsicologo) {
        promesas.push(cargarResultados());
      }
      await Promise.all(promesas);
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
