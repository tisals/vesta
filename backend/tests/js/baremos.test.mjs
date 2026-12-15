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
  BAREMOS_RES2764,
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
  // estres A: 7.8 | 12.7 | 17.8 | 25.0 | 100
  assert.equal(nivelPorPuntaje('estresA', 5), 'MUY_BAJO');
  assert.equal(nivelPorPuntaje('estresA', 7.8), 'MUY_BAJO');
  assert.equal(nivelPorPuntaje('estresA', 12.7), 'BAJO');
  assert.equal(nivelPorPuntaje('estresA', 17.8), 'MEDIO');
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
    assert.ok(BAREMOS_RES2764[d.key], `falta el baremo oficial de ${d.key}`);
  }
});

test('el baremo oficial clasifica 28,5 en intralaboral A como Medio', () => {
  // Es el caso que aparece en la fila de resultados de AvVillas: el dato trae
  // "Riesgo Medio" para 28,5 en intralaboral A.
  const b = BAREMOS_RES2764.intralaboralA;
  const nivel = 28.5 <= b.bajo ? 'MUY_BAJO' : 28.5 <= b.medio ? 'BAJO' : 28.5 <= b.alto ? 'MEDIO' : 'ALTO';
  assert.equal(nivel, 'MEDIO');
});
