/**
 * Reglas puras de la PWA: resolución de la URL de API, formato de números y
 * normalización del payload que devuelve el backend.
 *
 * Lo que se verifica es que la app no invente datos: un null del backend llega
 * a la pantalla como "Sin dato", nunca como 0 ni como NaN.
 *
 * Run: node --test tests/js/
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import {
  resolverApiBase,
  construirUrl,
  formatearPorcentaje,
  formatearEntero,
  normalizarCobertura,
  normalizarResultados,
  filasDeDimension,
  filaPorGrupo,
  formatearPuntaje,
  evaluacionPorDefecto,
  umbralMeta,
  faltantesDe,
  avisoDeAlcance,
  claveCache,
  debePurgar,
  etiquetaCiudad,
  fechaCorta,
  visibilidadRoles,
  validarSincronizacion,
  formatearResumenSincronizacion,
  fechaIso,
  filtrarProgramaciones,
  inicialesDe,
  fechaLegible,
  totalesPorForma,
  avisoTokenGoogle,
  filtrarMaestra,
  resumenMaestra,
} from '../../public/pwa/js/app.mjs';

const HREF = 'https://brp.deseguridad.net/';

test('la base de API relativa se resuelve contra la URL del documento', () => {
  assert.equal(resolverApiBase('./api', HREF), 'https://brp.deseguridad.net/api');
  assert.equal(
    resolverApiBase('./api', 'https://brp.deseguridad.net/pwa/index.html'),
    'https://brp.deseguridad.net/pwa/api',
  );
  assert.equal(resolverApiBase('api', HREF), 'https://brp.deseguridad.net/api');
});

test('una base absoluta se respeta tal cual', () => {
  assert.equal(resolverApiBase('https://api.deseguridad.net/api', HREF), 'https://api.deseguridad.net/api');
  assert.equal(resolverApiBase('http://localhost:8090/api', HREF), 'http://localhost:8090/api');
});

test('una base mal formada no rompe: se devuelve vacía', () => {
  assert.equal(resolverApiBase('', HREF), '');
  assert.equal(resolverApiBase(null, HREF), '');
  assert.equal(resolverApiBase(undefined, HREF), '');
});

test('construirUrl arma el endpoint y descarta los filtros vacíos', () => {
  const url = construirUrl('https://brp.deseguridad.net/api', 'cobertura', {
    evaluacion: '8f90ad9f',
    entidad: '',
    ciudad: '11001',
    desde: null,
  });
  assert.equal(url, 'https://brp.deseguridad.net/api/cobertura?evaluacion=8f90ad9f&ciudad=11001');
});

test('construirUrl sin parámetros no deja signo de pregunta', () => {
  assert.equal(construirUrl('https://x/api', 'evaluaciones', {}), 'https://x/api/evaluaciones');
  assert.equal(construirUrl('https://x/api', 'evaluaciones', undefined), 'https://x/api/evaluaciones');
});

test('un porcentaje nulo se muestra como Sin dato, no como 0', () => {
  assert.equal(formatearPorcentaje(null), 'Sin dato');
  assert.equal(formatearPorcentaje(undefined), 'Sin dato');
  assert.equal(formatearPorcentaje(NaN), 'Sin dato');
});

test('un porcentaje real se muestra con coma decimal', () => {
  assert.equal(formatearPorcentaje(86.5), '86,5 %');
  assert.equal(formatearPorcentaje(0), '0,0 %');
  assert.equal(formatearPorcentaje(89), '89,0 %');
});

test('un entero nulo se muestra como Sin dato', () => {
  assert.equal(formatearEntero(null), 'Sin dato');
  assert.equal(formatearEntero(undefined), 'Sin dato');
});

test('un entero real se muestra con separador de miles', () => {
  assert.equal(formatearEntero(0), '0');
  assert.equal(formatearEntero(999), '999');
  assert.equal(formatearEntero(2741), '2.741');
  assert.equal(formatearEntero(3432), '3.432');
});

test('normalizarCobertura tolera un payload vacío sin romper', () => {
  const vm = normalizarCobertura(null);
  assert.equal(vm.cobertura.asistencia, null);
  assert.equal(vm.denominadores.asistencia, null);
  assert.equal(vm.totales.asistentes, null, 'sin payload, asistentes es null y no undefined');
  assert.deepEqual(vm.porDia, []);
  assert.deepEqual(vm.porMunicipio, []);
  assert.deepEqual(vm.porGrupo, []);
  assert.deepEqual(vm.notas, []);
});

test('normalizarCobertura conserva los null del backend', () => {
  const vm = normalizarCobertura({
    meta: { recibidos: null, aplicadas: null, anuladas: null, sinDiligencia: null, retirados: null, faltantes: null },
    cobertura: { oficial: null, bruta: null, asistencia: 86.5 },
    denominadores: { oficial: null, bruta: null, asistencia: 3169 },
    totales: { asistentes: 2741 },
    porDia: [{ fecha: '2026-10-01', conteo: 18 }],
    porMunicipio: [{
      codigo: '11001',
      nombre: 'BOGOTÁ. D.C.',
      maestros: 1234,
      asistentes: 1101,
      cobertura: 89.2,
      formas: [{ forma: 'A', maestros: 600, asistentes: 540 }, { forma: 'B', maestros: 634, asistentes: 561 }],
    }],
    porGrupo: [{ dimension: 'Area_1', grupo: 'Vicepresidencia Comercial', maestra: 1907, asistentes: 1552, cobertura: 81.4 }],
    estadoProceso: { corteAsistencia: '2026-11-17', tabulacion: null, cierreRetiros: null },
    fuentes: { resultados: { filas: 1, actualizadoEn: null } },
    notas: ['La meta del cliente no está en el Sheet'],
  });
  assert.equal(vm.meta.recibidos, null);
  assert.equal(vm.cobertura.oficial, null);
  assert.equal(vm.cobertura.asistencia, 86.5);
  assert.equal(vm.denominadores.asistencia, 3169);
  assert.equal(vm.totales.asistentes, 2741, 'los asistentes sobreviven a la normalización');
  assert.equal(vm.porDia.length, 1);
  assert.equal(vm.porMunicipio[0].codigo, '11001');
  assert.equal(vm.porGrupo[0].dimension, 'Area_1');
  assert.equal(vm.estadoProceso.tabulacion, null);
  assert.equal(vm.fuentes.resultados.filas, 1);
  assert.equal(vm.hayTabulacion, true);
});

test('el detalle A/B se arma con el desglose por Forma dentro de cada ciudad', () => {
  const totales = totalesPorForma([
    {
      codigo: '11001',
      maestros: 1234,
      asistentes: 1101,
      formas: [{ forma: 'A', maestros: 600, asistentes: 540 }, { forma: 'B', maestros: 634, asistentes: 561 }],
    },
    {
      codigo: '5001',
      maestros: 200,
      asistentes: 150,
      formas: [{ forma: 'A', maestros: 200, asistentes: 150 }],
    },
  ]);
  assert.equal(totales.maestraA, 800, 'A suma lo que aporta la forma A de cada ciudad');
  assert.equal(totales.maestraB, 634);
  assert.equal(totales.asistA, 690);
  assert.equal(totales.asistB, 561);
});

test('el detalle A/B también lee el payload viejo (fila partida por Forma)', () => {
  const totales = totalesPorForma([
    { codigo: '11001', forma: 'A', maestros: 600, asistentes: 540 },
    { codigo: '11001', forma: 'B', maestros: 634, asistentes: 561 },
  ]);
  assert.equal(totales.maestraA, 600);
  assert.equal(totales.maestraB, 634);
  assert.equal(totales.asistA, 540);
  assert.equal(totales.asistB, 561);
});

test('sin datos de Forma el detalle A/B queda en cero, no en undefined ni NaN', () => {
  const totales = totalesPorForma([{ codigo: '11001', maestros: 10, asistentes: 5 }]);
  assert.equal(totales.maestraA, 0);
  assert.equal(totales.maestraB, 0);
  assert.equal(totales.asistA, 0);
  assert.equal(totales.asistB, 0);
});

test('normalizarCobertura marca que no hay tabulación cuando resultados viene en 0', () => {
  const vm = normalizarCobertura({ fuentes: { resultados: { filas: 0, actualizadoEn: null } } });
  assert.equal(vm.hayTabulacion, false);
  assert.equal(vm.fuentes.resultados.filas, 0);
});

test('una fila de municipio sin código se rotula (Sin ciudad)', () => {
  assert.equal(etiquetaCiudad({ codigo: null, nombre: '(Sin ciudad)' }), '(Sin ciudad)');
  assert.equal(etiquetaCiudad({ codigo: '11001', nombre: 'BOGOTÁ. D.C.' }), 'BOGOTÁ. D.C.');
  assert.equal(etiquetaCiudad({ codigo: '99999', nombre: null }), '(Sin ciudad)');
  assert.equal(etiquetaCiudad(null), '(Sin ciudad)');
});

test('la fecha ISO se muestra dd/mm/yyyy', () => {
  assert.equal(fechaCorta('2026-10-01'), '01/10/2026');
  assert.equal(fechaCorta('2026-10-01T08:30:00'), '01/10/2026');
  assert.equal(fechaCorta(null), 'Sin dato');
  assert.equal(fechaCorta(''), 'Sin dato');
});

test('la clave de caché lleva el usuario y la evaluación', () => {
  assert.equal(claveCache('ana', '8f90ad9f'), 'brp_cache_ana_8f90ad9f');
  assert.equal(claveCache('ana', '8f90ad9f'), claveCache('ana', '8f90ad9f'));
  assert.notEqual(claveCache('ana', '8f90ad9f'), claveCache('bob', '8f90ad9f'));
});

test('la caché se purga cuando cambia el usuario', () => {
  assert.equal(debePurgar('ana', 'bob'), true);
  assert.equal(debePurgar('ana', 'ana'), false);
  assert.equal(debePurgar(null, 'ana'), false);
  assert.equal(debePurgar('ana', null), true);
});

// ------------------------------------------------------------- resultados --

function payloadResultados() {
  const baremo = (limites) => ({ limites, etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'], fuente: 'looker', pendiente: false });
  return {
    ok: true,
    evaluacion: '8f90ad9f',
    dimensiones: ['Entidad', 'Area_1'],
    notas: [],
    filas: [
      {
        grupo: 'General', dimension: 'Entidad',
        participantesA: 724, participantesB: 2099, aplicadas: 2823,
        maestra: 3169, cobertura: 89.1,
        gauges: {
          estresA: { puntaje: 12.4, nivel: 'MEDIO', fueraDeRango: false, baremo: baremo([7.8, 12.7, 17.8, 25.0, 100]) },
          intralaboralA: { puntaje: 150, nivel: null, fueraDeRango: true, baremo: baremo([10.7, 18.0, 23.5, 30.8, 100]) },
          extralaboralB: { puntaje: null, nivel: null, fueraDeRango: false, baremo: baremo([11.4, 17.7, 22.7, 28.5, 100]) },
        },
      },
      {
        grupo: 'VP de Riesgos', dimension: 'Area_1',
        participantesA: 3, participantesB: 0, aplicadas: 3,
        maestra: null, cobertura: null,
        gauges: {},
      },
    ],
  };
}

test('normalizarResultados conserva filas, gauges y baremos del backend', () => {
  const vm = normalizarResultados(payloadResultados());
  assert.deepEqual(vm.dimensiones, ['Entidad', 'Area_1']);
  assert.equal(vm.filas.length, 2);
  const general = vm.filas[0];
  assert.equal(general.grupo, 'General');
  assert.equal(general.dimension, 'Entidad');
  assert.equal(general.participantesA, 724);
  assert.equal(general.aplicadas, 2823);
  assert.equal(general.maestra, 3169);
  assert.equal(general.cobertura, 89.1);
  assert.equal(general.gauges.estresA.nivel, 'MEDIO');
  assert.equal(general.gauges.estresA.puntaje, 12.4);
  assert.deepEqual(general.gauges.estresA.baremo.limites, [7.8, 12.7, 17.8, 25.0, 100]);
  assert.equal(general.gauges.intralaboralA.fueraDeRango, true, 'fuera de rango viaja marcado');
  assert.equal(general.gauges.intralaboralA.nivel, null);
  assert.equal(general.gauges.extralaboralB.puntaje, null, 'sin dato sigue null, no 0');
  assert.equal(vm.filas[1].maestra, null);
  assert.equal(vm.filas[1].cobertura, null);
  assert.deepEqual(vm.filas[1].gauges, {});
});

test('normalizarResultados tolera un payload vacío sin romper', () => {
  const vm = normalizarResultados(null);
  assert.deepEqual(vm.dimensiones, []);
  assert.deepEqual(vm.filas, []);
  assert.deepEqual(vm.notas, []);
  const raro = normalizarResultados({ filas: 'no-es-lista', dimensiones: 42, notas: null });
  assert.deepEqual(raro.filas, []);
  assert.deepEqual(raro.dimensiones, []);
});

test('filasDeDimension y filaPorGrupo seleccionan sobre lo normalizado', () => {
  const vm = normalizarResultados(payloadResultados());
  assert.equal(filasDeDimension(vm, 'Entidad').length, 1);
  assert.equal(filasDeDimension(vm, 'Area_1').length, 1);
  assert.equal(filasDeDimension(vm, '').length, 2, 'sin dimensión, todas');
  assert.equal(filaPorGrupo(vm.filas, 'Area_1', 'VP de Riesgos').grupo, 'VP de Riesgos');
  assert.equal(filaPorGrupo(vm.filas, 'Area_1', 'General'), null, 'el grupo tiene que existir en esa dimensión');
  assert.equal(filaPorGrupo(vm.filas, 'Entidad', 'General').grupo, 'General');
});

test('la evaluación por defecto es la de mayor maestra, no la primera de la lista', () => {  const lista = [
    { id: 'chica', activos: 41 },
    { id: 'grande', activos: 3170 },
    { id: 'media', activos: 687 },
  ];
  assert.equal(evaluacionPorDefecto(lista).id, 'grande');
  assert.equal(evaluacionPorDefecto([{ id: 'a', activos: 0 }, { id: 'b', activos: 0 }]).id, 'a', 'sin gente en ninguna, la primera');
  assert.equal(evaluacionPorDefecto([]), null);
  assert.equal(evaluacionPorDefecto(null), null);
});

test('un puntaje se muestra con coma decimal y el vacío como Sin dato', () => {
  assert.equal(formatearPuntaje(28.5), '28,5');
  assert.equal(formatearPuntaje(150), '150,0');
  assert.equal(formatearPuntaje(null), 'Sin dato');
  assert.equal(formatearPuntaje(undefined), 'Sin dato');
  assert.equal(formatearPuntaje('abc'), 'Sin dato');
});

test('el umbral de cobertura solo existe si la hoja lo define', () => {
  assert.equal(umbralMeta({ id: 'x', meta: 80 }), 80, 'con meta en la hoja, el umbral es ese');
  assert.equal(umbralMeta({ id: 'x' }), null, 'sin meta no hay umbral: no se inventa un 80');
  assert.equal(umbralMeta({ id: 'x', meta: null }), null);
  assert.equal(umbralMeta({ id: 'x', meta: 0 }), null, 'cero no es un umbral');
  assert.equal(umbralMeta(null), null);
});

test('los faltantes son "Sin dato" cuando falta un número, no cero', () => {
  assert.equal(faltantesDe(100, 60), 40);
  assert.equal(faltantesDe(100, 100), 0);
  assert.equal(faltantesDe(null, 60), null, 'sin maestra no hay faltantes calculables');
  assert.equal(faltantesDe(100, null), null, 'sin asistentes tampoco');
  assert.equal(faltantesDe(60, 100), 0, 'nunca negativo');
});

test('sin clientes asignados la app lo dice, en vez de mostrar tablas vacías', () => {
  assert.equal(avisoDeAlcance({ nits: ['860035827'] }), null, 'con clientes no hay aviso');
  assert.equal(avisoDeAlcance(null), null, 'sin SSO configurado no hay aviso');
  assert.match(
    String(avisoDeAlcance({ nits: [], sin_cliente: [], sin_crm: [], error: null })),
    /No tienes clientes asignados/,
  );
  assert.match(
    String(avisoDeAlcance({ nits: [], sin_cliente: ['111'], sin_crm: [], error: null })),
    /entidades en el CRM que no son clientes/,
  );
  assert.match(
    String(avisoDeAlcance({ nits: [], sin_cliente: [], sin_crm: [], error: 'el CRM no respondió' })),
    /No se pudo resolver tu alcance/,
  );
});

test('los roles resueltos por el servidor mandan sobre la identidad cruda', () => {
  const base = {
    sso: true,
    identidad: {
      usuario: { id: 2, email: 'ana@ejemplo.com', nombre: 'Ana', rol_id: 7, rol_nombre: 'Psicólogo' },
      tenants: [],
      permisos: [],
    },
    alcance: { nits: ['900'], sin_cliente: [], sin_crm: [], error: null },
    roles: {
      esAdmin: false,
      esSuperAdmin: false,
      esLider: false,
      esPsicologo: true,
      esCliente: false,
      rolConocido: true,
      rolTexto: 'Psicólogo',
      puedeVerAplicacion: true,
    },
  };
  const psicologa = visibilidadRoles(base);
  assert.equal(psicologa.correo, 'ana@ejemplo.com');
  assert.equal(psicologa.rolId, 7);
  assert.equal(psicologa.esPsicologo, true);
  assert.equal(psicologa.esAdmin, false);
  assert.equal(psicologa.esLider, false);
  assert.equal(psicologa.esSuperAdmin, false, 'la psicóloga no es super admin: lo de Google no le toca');
  assert.equal(psicologa.rolTexto, 'Psicólogo', 'el rol se muestra en el header');
  assert.equal(psicologa.mostrarAsistencia, true, 'el servidor habilitó el menú: el front obedece');
  assert.equal(psicologa.sesion, true);

  /* El super admin (el del server) es el único que ve renovar el acceso. */
  const superAdmin = visibilidadRoles({
    ...base,
    roles: { ...base.roles, esAdmin: true, esSuperAdmin: true },
  });
  assert.equal(superAdmin.esSuperAdmin, true, 'el servidor lo dice y el front obedece');

  /*
   * Si el servidor todavía no manda el campo (app nueva contra server viejo),
   * el front usa el rol EN LA APP: el global viene vacío y no alcanza.
   */
  const porRolEnLaApp = visibilidadRoles({
    ...base,
    roles: { rolEnLaApp: 'Administrador de app' },
  });
  assert.equal(porRolEnLaApp.esSuperAdmin, true, 'sin el campo del servidor, manda el rol de la app');

  const liderEnLaApp = visibilidadRoles({
    ...base,
    roles: { rolEnLaApp: 'Psicólogo líder' },
  });
  assert.equal(liderEnLaApp.esSuperAdmin, false, 'la líder del programa no es super admin');

  /*
   * El "es psicólogo" lo dice el servidor: si el rol viene en el bundle del
   * CRM (y no en `usuario.rol_nombre`), el front no lo puede deducir.
   */
  const soloRolEnBundle = visibilidadRoles({
    ...base,
    identidad: { usuario: { id: 2, email: 'ana@ejemplo.com' }, tenants: [], permisos: [] },
    roles: { ...base.roles, esPsicologo: true },
  });
  assert.equal(soloRolEnBundle.esPsicologo, true, 'el rol del servidor manda aunque la identidad no lo traiga');

  const noPsicologo = visibilidadRoles({ ...base, roles: { ...base.roles, esPsicologo: false } });
  assert.equal(noPsicologo.esPsicologo, false, 'y si el servidor dice que no, no es');

  /* Si el servidor dice que NO, el front no lo muestra: no se vuelve a
     adivinar en el navegador. */
  const sinPermiso = visibilidadRoles({ ...base, roles: { ...base.roles, puedeVerAplicacion: false } });
  assert.equal(sinPermiso.mostrarAsistencia, false);
});

test('sin los roles del servidor el front falla cerrado (no muestra Aplicación)', () => {
  const sinRoles = visibilidadRoles({
    sso: true,
    identidad: {
      usuario: { id: 2, email: 'ana@ejemplo.com', rol_id: 7, rol_nombre: 'Psicólogo' },
      tenants: [],
      permisos: [],
    },
    alcance: { nits: ['900'] },
  });
  assert.equal(sinRoles.mostrarAsistencia, false, 'sin respuesta del servidor, no se muestra');
  assert.equal(sinRoles.esAdmin, false);
});

test('un rol null del CRM no ve el menú de Aplicación', () => {
  const nulo = visibilidadRoles({
    sso: true,
    identidad: {
      usuario: { id: 5, email: 'x@ejemplo.com', nombre: 'X', rol_id: null },
      tenants: [],
      permisos: [],
    },
    alcance: { nits: ['900'], sin_cliente: [], sin_crm: [], error: null },
    roles: {
      esAdmin: false,
      esLider: false,
      esCliente: false,
      rolConocido: false,
      puedeVerAplicacion: false,
    },
  });
  assert.equal(nulo.rolConocido, false);
  assert.equal(nulo.esAdmin, false);
  assert.equal(nulo.esCliente, false);
  assert.equal(nulo.mostrarAsistencia, false, 'rol desconocido: fail-closed, no se muestra');
  assert.equal(nulo.correo, 'x@ejemplo.com');
});

test('el rol Cliente no ve el menú de Aplicación; admin y líder sí son admin/líder', () => {
  const cliente = visibilidadRoles({
    sso: true,
    identidad: {
      usuario: { id: 4, email: 'cliente@empresa.com', rol_id: 5, rol_nombre: 'Cliente' },
      permisos: [],
    },
    alcance: { nits: ['900'] },
    roles: { esAdmin: false, esLider: false, esCliente: true, rolConocido: true, puedeVerAplicacion: false },
  });
  assert.equal(cliente.esCliente, true);
  assert.equal(cliente.mostrarAsistencia, false);

  const admin = visibilidadRoles({
    sso: true,
    identidad: {
      usuario: { id: 1, email: 'persona@ejemplo.com', rol_id: 1 },
      permisos: [],
    },
    alcance: { nits: ['900'] },
    roles: { esAdmin: true, esLider: true, esCliente: false, rolConocido: true, puedeVerAplicacion: true },
  });
  assert.equal(admin.esAdmin, true);
  assert.equal(admin.esLider, true);
  assert.equal(admin.mostrarAsistencia, true);

  const lider = visibilidadRoles({
    sso: true,
    identidad: {
      usuario: { id: 3, email: 'lider@ejemplo.com', rol_id: null, rol_nombre: 'Psicólogo líder' },
      permisos: [],
    },
    alcance: { nits: ['900'] },
  });
  assert.equal(lider.esLider, true);
  assert.equal(lider.esAdmin, false);

  const comodin = visibilidadRoles({
    sso: true,
    identidad: {
      usuario: { id: 8, email: 'perm@ejemplo.com', rol_id: null },
      permisos: ['*'],
    },
    alcance: { nits: ['900'] },
  });
  assert.equal(comodin.esAdmin, true);
});

test('sin SSO (desarrollo local) el actor es admin y ve Aplicación', () => {
  const local = visibilidadRoles({ ok: true, sso: false, identidad: null });
  assert.equal(local.esAdmin, true);
  assert.equal(local.esLider, true);
  assert.equal(local.mostrarAsistencia, true);
  assert.equal(local.sesion, false);
});

// ------------------------------------------------------------ programaciones --
test('la fecha de la hoja se pasa a ISO para compararla con el filtro', () => {
  assert.equal(fechaIso('10/01/2026 08:00'), '2026-01-10');
  assert.equal(fechaIso('5/3/2026'), '2026-03-05');
  assert.equal(fechaIso('sin fecha'), null);
  assert.equal(fechaIso(null), null);
  assert.equal(fechaIso(''), null);
});

test('las programaciones se separan en las que hay que hacer y las ya cerradas', () => {
  const lista = [
    { id: 'p1', estado: 'Pendiente', fecha: '10/01/2026 08:00', evaluacionId: 'EV1' },
    { id: 'p2', estado: 'En proceso', fecha: '11/01/2026 08:00', evaluacionId: 'EV1' },
    { id: 'p3', estado: 'Cerrada', fecha: '12/01/2026 08:00', evaluacionId: 'EV2' },
  ];
  assert.deepEqual(
    filtrarProgramaciones(lista, { vista: 'activas' }).map((p) => p.id),
    ['p1', 'p2'],
    'la vista de activas trae pendientes y en proceso',
  );
  assert.deepEqual(
    filtrarProgramaciones(lista, { vista: 'finalizadas' }).map((p) => p.id),
    ['p3'],
    'la de finalizadas trae solo las cerradas',
  );
  assert.deepEqual(
    filtrarProgramaciones(lista, {}).map((p) => p.id),
    ['p1', 'p2'],
    'sin vista indicada, se muestran las activas',
  );
});

test('el filtro por evaluación y por fecha recorta la lista', () => {
  const lista = [
    { id: 'p1', estado: 'Pendiente', fecha: '10/01/2026 08:00', evaluacionId: 'EV1' },
    { id: 'p2', estado: 'Pendiente', fecha: '15/02/2026 08:00', evaluacionId: 'EV2' },
    { id: 'p3', estado: 'Cerrada', fecha: '20/03/2026 08:00', evaluacionId: 'EV1' },
  ];
  assert.deepEqual(
    filtrarProgramaciones(lista, { vista: 'activas', evaluacion: 'EV1' }).map((p) => p.id),
    ['p1'],
    'filtro por evaluación',
  );
  assert.deepEqual(
    filtrarProgramaciones(lista, { vista: 'activas', desde: '2026-01-01', hasta: '2026-01-31' }).map((p) => p.id),
    ['p1'],
    'filtro por rango de fechas',
  );
  assert.deepEqual(
    filtrarProgramaciones(lista, { vista: 'finalizadas', desde: '2026-01-01' }).map((p) => p.id),
    ['p3'],
    'el filtro de fecha también aplica a las finalizadas',
  );
  assert.deepEqual(
    filtrarProgramaciones(lista, { vista: 'activas', desde: '2026-02-01', hasta: '2026-02-28' }).map((p) => p.id),
    ['p2'],
    'una programación fuera del rango no aparece',
  );
});

// ------------------------------------------------------------ menú de usuario --
test('las fechas del menú se muestran en el formato que sea', () => {
  assert.equal(fechaLegible('2026-12-15'), '15/12/2026', 'la fecha ISO se pasa a dd/mm/aaaa');
  assert.equal(fechaLegible('15/12/2026'), '15/12/2026', 'la fecha de la hoja se deja como está');
  assert.equal(fechaLegible(''), 'Sin dato');
  assert.equal(fechaLegible(null), 'Sin dato');
  assert.equal(fechaLegible('cuando sea'), 'Sin dato', 'una fecha que no se entiende no se inventa');
});

test('las iniciales del avatar se sacan del nombre o del correo', () => {
  assert.equal(inicialesDe('Jaime Novoa'), 'JN');
  assert.equal(inicialesDe('  Ana  María  López '), 'AL');
  assert.equal(inicialesDe('direccion.tis@gmail.com'), 'D');
  assert.equal(inicialesDe('Oscár'), 'O');
  assert.equal(inicialesDe(''), '');
  assert.equal(inicialesDe(null), '');
});

// ------------------------------------------------------------ sincronizar --
test('la sincronización exige la hoja y la programación destino', () => {
  assert.equal(
    validarSincronizacion({ sheetId: '', programacionId: 'prog-1' }),
    'Falta el ID de la hoja de tabulación.',
  );
  assert.equal(
    validarSincronizacion({ sheetId: '   ', programacionId: 'prog-1' }),
    'Falta el ID de la hoja de tabulación.',
  );
  assert.equal(
    validarSincronizacion({ sheetId: 'hoja-1', programacionId: '' }),
    'Elige la programación destino.',
  );
  assert.equal(validarSincronizacion({ sheetId: 'hoja-1', programacionId: 'prog-1' }), null);
  assert.equal(validarSincronizacion(null), 'Falta el ID de la hoja de tabulación.');
});

test('el resumen de la sincronización muestra los contadores y "Sin dato" si no vienen', () => {
  const previo = formatearResumenSincronizacion({
    ok: true,
    dryRun: true,
    tabulados: 3,
    actualizadosEmp: 2,
    fechaAsignada: 1,
    inactivados: 1,
    nuevasAsistencias: 2,
    detalles: ['Empleado EV1-1 (CC 1001): fecha_evaluacion ← 15/01/2026'],
  });
  assert.equal(previo.titulo, 'Vista previa (no se escribió nada)');
  assert.ok(previo.lineas.includes('Tabulados leídos: 3'));
  assert.ok(previo.lineas.includes('Empleados a actualizar: 2'));
  assert.ok(previo.lineas.includes('Fecha asignada: 1'));
  assert.ok(previo.lineas.includes('Inactivos: 1'));
  assert.ok(previo.lineas.includes('Asistencias nuevas: 2'));
  assert.deepEqual(previo.detalles, ['Empleado EV1-1 (CC 1001): fecha_evaluacion ← 15/01/2026']);

  const aplicado = formatearResumenSincronizacion({ ok: true, dryRun: false, actualizadosEmp: 0 });
  assert.equal(aplicado.titulo, 'Sincronización aplicada');
  assert.ok(
    aplicado.lineas.includes('Tabulados leídos: Sin dato'),
    'un contador que no vino NO se muestra como cero',
  );
  assert.deepEqual(aplicado.detalles, []);
});

test('faltantesDe devuelve null si falta un número', () => {
  assert.equal(faltantesDe(100, null), null);
  assert.equal(faltantesDe(null, 50), null);
});

test('claveCache incluye usuario y evaluación', () => {
  assert.equal(claveCache('ana', 'eval1'), 'brp_cache_ana_eval1');
  assert.notEqual(claveCache('ana', 'eval1'), claveCache('bob', 'eval1'));
});

test('debePurgar detecta cambio de usuario', () => {
  assert.equal(debePurgar('ana', 'bob'), true);
  assert.equal(debePurgar('ana', 'ana'), false);
  assert.equal(debePurgar(null, 'ana'), false);
  assert.equal(debePurgar('ana', null), true);
});

test('avisoTokenGoogle: con service account no hay item de renovar ni aviso', () => {
  const conSa = avisoTokenGoogle({ modo: 'service account', refresh_expira_en: null }, true);
  assert.equal(conSa.mostrarItem, false, 'no hay token de persona que renovar');
  assert.equal(conSa.mostrarAviso, false);
});

test('avisoTokenGoogle: con OAuth el item aparece solo para el super admin', () => {
  assert.equal(avisoTokenGoogle({ modo: 'oauth' }, true).mostrarItem, true);
  assert.equal(avisoTokenGoogle({ modo: 'oauth' }, false).mostrarItem, false);
  assert.equal(avisoTokenGoogle(null, true).mostrarItem, true, 'si no se sabe el modo, se deja disponible');
});

test('avisoTokenGoogle: avisa cuando el token esta por vencer', () => {
  const porVencer = avisoTokenGoogle({ modo: 'oauth', refresh_expira_en: 3 }, true);
  assert.equal(porVencer.mostrarAviso, true);
  assert.match(porVencer.texto, /vence en 3 dias/);

  const vencido = avisoTokenGoogle({ modo: 'oauth', refresh_expira_en: 0 }, true);
  assert.equal(vencido.mostrarAviso, true);
  assert.match(vencido.texto, /ya vencio/);

  const lejos = avisoTokenGoogle({ modo: 'oauth', refresh_expira_en: 30 }, true);
  assert.equal(lejos.mostrarAviso, false, 'con 30 dias no se molesta al super admin');
});

test('la salud se declara FUERA del try (si no, el front reventa con "salud is not defined")', () => {
  const fuente = readFileSync(new URL('../../public/pwa/js/app.mjs', import.meta.url), 'utf8');
  assert.match(
    fuente,
    /let\s+salud\s*=\s*null\s*;/,
    'la salud se declara antes del try que la pide',
  );
  assert.doesNotMatch(
    fuente,
    /const\s+salud\s*=\s*await\s+pedir\('salud'/,
    'no puede quedar const adentro del try: se usa mas abajo',
  );
  assert.match(fuente, /avisoTokenGoogle\(salud,/, 'y se usa en el item de renovar acceso');
});

const FILAS_MAESTRA = [
  {
    id: 'EVM-1', cedula: '1001', nombre_completo: 'ANA PÉREZ', cargo: 'Gerente de Tecnología',
    activo: '1', estado_asistencia: 'Aplicó', fecha_asistencia: '2026-03-10',
  },
  {
    id: 'EVM-2', cedula: '1002', nombre_completo: 'LUIS DÍAZ', cargo: 'Analista',
    activo: '1', estado_asistencia: 'No aplicó', fecha_asistencia: '2026-03-11',
  },
  {
    id: 'EVM-3', cedula: '2003', nombre_completo: 'MARÍA RAMOS', cargo: 'Analista',
    activo: '', estado_asistencia: 'Pendiente', fecha_asistencia: '',
  },
];

test('filtrarMaestra filtra por cédula, nombre y cargo a la vez', () => {
  assert.equal(filtrarMaestra(FILAS_MAESTRA, {}).length, 3, 'sin filtros muestra todo');
  assert.deepEqual(
    filtrarMaestra(FILAS_MAESTRA, { cedula: '1002' }).map((f) => f.id),
    ['EVM-2'],
    'cédula por contiene',
  );
  assert.deepEqual(
    filtrarMaestra(FILAS_MAESTRA, { cedula: '10.01' }).map((f) => f.id),
    ['EVM-1'],
    'la cédula con puntos encuentra a la persona',
  );
  assert.deepEqual(
    filtrarMaestra(FILAS_MAESTRA, { nombre: 'perez' }).map((f) => f.id),
    ['EVM-1'],
    'nombre sin tilde encuentra a Pérez',
  );
  assert.deepEqual(
    filtrarMaestra(FILAS_MAESTRA, { cargo: 'analista', nombre: 'maria' }).map((f) => f.id),
    ['EVM-3'],
    'varios filtros se combinan (y coincidencia parcial)',
  );
  assert.equal(filtrarMaestra(FILAS_MAESTRA, { nombre: 'nadie' }).length, 0, 'sin coincidencias da lista vacía');
});

test('resumenMaestra cuenta total, activos, inactivos y asistieron', () => {
  assert.deepEqual(resumenMaestra(FILAS_MAESTRA), {
    total: 3,
    activos: 2,
    inactivos: 1,
    asistieron: 1,
  });
  assert.deepEqual(resumenMaestra([]), { total: 0, activos: 0, inactivos: 0, asistieron: 0 });
});
