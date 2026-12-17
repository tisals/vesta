/**
 * Tests del motor de baremos.
 *
 * Lo que se verifica acá no es el dato del Sheet (eso se prueba en la API),
 * sino las reglas puras: la escala de colores, la normalización del texto
 * libre que manda la plataforma y la clasificación por puntaje.
 *
 * Run: node --test tests/js/
 */
import test from 'node:test';
import assert from 'node:assert/strict';

import {
  NIVELES,
  BAREMOS,
  DIMENSIONES_GAUGE,
  normalizarNivel,
  colorDeNivel,
  etiquetaDeNivel,
  nivelPorPuntaje,
} from '../../public/pwa/js/baremos.mjs';

test('la escala tiene 6 niveles con los colores del gauge', () => {
  assert.equal(NIVELES.length, 6);
  assert.deepEqual(
    NIVELES.map((n) => n.color),
    ['#09812e', '#8ccf63', '#d6da0e', '#f0a200', '#d71919', '#690303'],
  );
});

test('normaliza el texto libre de la plataforma de evaluacion', () => {
  assert.equal(normalizarNivel('Riesgo Medio'), 'MEDIO');
  assert.equal(normalizarNivel('RIESGO ALTO'), 'ALTO');
  assert.equal(normalizarNivel('riesgo bajo'), 'BAJO');
  assert.equal(normalizarNivel('Sin riesgo o riesgo despreciable'), 'MUY_BAJO');
  assert.equal(normalizarNivel('Riesgo Muy Alto'), 'MUY_ALTO');
  assert.equal(normalizarNivel(' Riesgo Crítico '), 'CRITICO');
});

test('normalizarNivel devuelve null en vez de inventar un nivel', () => {
  assert.equal(normalizarNivel(''), null);
  assert.equal(normalizarNivel(null), null);
  assert.equal(normalizarNivel(undefined), null);
  assert.equal(normalizarNivel('texto sin nivel'), null);
});

test('el color de un nivel es el de la escala y el de un nivel inexistente es neutro', () => {
  assert.equal(colorDeNivel('ALTO'), '#f0a200');
  assert.equal(colorDeNivel('MUY_BAJO'), '#09812e');
  assert.equal(colorDeNivel('NO_EXISTE'), '#9aa5b1');
  assert.equal(etiquetaDeNivel('MEDIO'), 'Medio');
});

test('clasifica por puntaje contra los limites de la dimension', () => {
  // estres A: 7.8 | 12.6 | 17.7 | 25.0 | 100
  assert.equal(nivelPorPuntaje('estresA', 5), 'MUY_BAJO');
  assert.equal(nivelPorPuntaje('estresA', 7.8), 'MUY_BAJO');
  assert.equal(nivelPorPuntaje('estresA', 12.6), 'BAJO');
  assert.equal(nivelPorPuntaje('estresA', 17.7), 'MEDIO');
  assert.equal(nivelPorPuntaje('estresA', 25.0), 'ALTO');
  assert.equal(nivelPorPuntaje('estresA', 25.1), 'MUY_ALTO');
});

test('nivelPorPuntaje no inventa con puntaje vacio o dimension desconocida', () => {
  assert.equal(nivelPorPuntaje('estresA', null), null);
  assert.equal(nivelPorPuntaje('estresA', NaN), null);
  assert.equal(nivelPorPuntaje('noExiste', 10), null);
});

test('las 6 dimensiones del heat map estan definidas y con baremo', () => {
  assert.equal(DIMENSIONES_GAUGE.length, 6);
  for (const d of DIMENSIONES_GAUGE) {
    const b = BAREMOS[d.key];
    assert.ok(b, `falta el baremo de ${d.key}`);
    assert.equal(b.limites.length, b.etiquetas.length, `${d.key}: limites y etiquetas no coinciden`);
    assert.ok(b.limites.length >= 4, `${d.key}: un baremo de menos de 4 bandas`);
  }
});

test('los limites de cada baremo estan ordenados', () => {
  for (const [clave, b] of Object.entries(BAREMOS)) {
    for (let i = 1; i < b.limites.length; i++) {
      assert.ok(b.limites[i] >= b.limites[i - 1], `${clave}: limites desordenados`);
    }
  }
});

test('los baremos oficiales tienen las 6 dimensiones con forma', () => {
  for (const d of DIMENSIONES_GAUGE) {
    assert.ok(BAREMOS[d.key], `falta el baremo oficial de ${d.key}`);
  }
});

test('el baremo oficial clasifica 28,5 en intralaboral A como Medio', () => {
  // Es el caso que aparece en la fila de resultados de AvVillas: el dato trae
  // "Riesgo Medio" para 28,5 en intralaboral A.
  assert.equal(nivelPorPuntaje('intralaboralA', 28.5), 'MEDIO');
});

test('los cortes del intralaboral son los de la tabla 33 del manual', () => {
  // Tabla 33: forma A 0,0-19,7 | 19,8-25,8 | 25,9-31,5 | 31,6-38,0 | 38,1-100
  //           forma B 0,0-20,6 | 20,7-26,0 | 26,1-31,2 | 31,3-38,7 | 38,8-100
  assert.deepEqual(BAREMOS.intralaboralA.limites, [19.7, 25.8, 31.5, 38.0, 100]);
  assert.deepEqual(BAREMOS.intralaboralB.limites, [20.6, 26.0, 31.2, 38.7, 100]);

  assert.equal(nivelPorPuntaje('intralaboralA', 19.7), 'MUY_BAJO');
  assert.equal(nivelPorPuntaje('intralaboralA', 19.8), 'BAJO');
  assert.equal(nivelPorPuntaje('intralaboralA', 25.9), 'MEDIO');
  assert.equal(nivelPorPuntaje('intralaboralA', 31.6), 'ALTO');
  assert.equal(nivelPorPuntaje('intralaboralA', 38.1), 'MUY_ALTO');

  assert.equal(nivelPorPuntaje('intralaboralB', 20.6), 'MUY_BAJO');
  assert.equal(nivelPorPuntaje('intralaboralB', 20.7), 'BAJO');
  assert.equal(nivelPorPuntaje('intralaboralB', 26.1), 'MEDIO');
  assert.equal(nivelPorPuntaje('intralaboralB', 31.3), 'ALTO');
  assert.equal(nivelPorPuntaje('intralaboralB', 38.8), 'MUY_ALTO');
});

test('el extralaboral tiene cinco bandas (una por nivel ocupacional)', () => {
  // Parte 2, pág. 55 (jefes/profesionales/técnicos): 0,0-11,3 | 11,4-16,9 |
  // 17,0-22,6 | 22,7-29,0 | 29,1-100
  // Parte 3, pág. 1 (auxiliares/operarios): 0,0-12,9 | 13,0-17,7 | 17,8-24,2 |
  // 24,3-32,3 | 32,4-100
  assert.deepEqual(BAREMOS.extralaboralA.limites, [11.3, 16.9, 22.6, 29.0, 100]);
  assert.deepEqual(BAREMOS.extralaboralB.limites, [12.9, 17.7, 24.2, 32.3, 100]);
  assert.equal(BAREMOS.extralaboralA.etiquetas.length, 5);

  assert.equal(nivelPorPuntaje('extralaboralA', 11.3), 'MUY_BAJO');
  assert.equal(nivelPorPuntaje('extralaboralA', 11.4), 'BAJO');
  assert.equal(nivelPorPuntaje('extralaboralA', 17.0), 'MEDIO');
  assert.equal(nivelPorPuntaje('extralaboralA', 22.7), 'ALTO');
  assert.equal(nivelPorPuntaje('extralaboralA', 29.1), 'MUY_ALTO');

  assert.equal(nivelPorPuntaje('extralaboralB', 12.9), 'MUY_BAJO');
  assert.equal(nivelPorPuntaje('extralaboralB', 13.0), 'BAJO');
  assert.equal(nivelPorPuntaje('extralaboralB', 17.8), 'MEDIO');
  assert.equal(nivelPorPuntaje('extralaboralB', 24.3), 'ALTO');
  assert.equal(nivelPorPuntaje('extralaboralB', 32.4), 'MUY_ALTO');
});

test('las bandas del gauge reproducen el nivel que trae la plataforma', () => {
  // Muestra real de la tabulación de AvVillas (puntaje, nivel de la hoja):
  // el baremo tiene que clasificarlo en el MISMO nivel.
  const casos = [
    ['intralaboralA', 15.8, 'MUY_BAJO'],
    ['intralaboralA', 20.6, 'BAJO'],
    ['intralaboralA', 26.6, 'MEDIO'],
    ['intralaboralA', 32.7, 'ALTO'],
    ['intralaboralA', 41.1, 'MUY_ALTO'],
    ['intralaboralB', 20.6, 'MUY_BAJO'],
    ['intralaboralB', 26.3, 'MEDIO'],
    ['intralaboralB', 39.1, 'MUY_ALTO'],
    ['extralaboralA', 11.3, 'MUY_BAJO'],
    ['extralaboralA', 16.5, 'BAJO'],
    ['extralaboralA', 19.5, 'MEDIO'],
    ['extralaboralA', 25.0, 'ALTO'],
    ['extralaboralB', 14.9, 'BAJO'],
    ['extralaboralB', 19.6, 'MEDIO'],
    ['extralaboralB', 25.5, 'ALTO'],    ['estresA', 19.2, 'ALTO'],
    ['estresB', 11.8, 'BAJO'],
  ];
  for (const [clave, puntaje, esperado] of casos) {
    assert.equal(nivelPorPuntaje(clave, puntaje), esperado, `${clave} con ${puntaje}`);
  }
});
