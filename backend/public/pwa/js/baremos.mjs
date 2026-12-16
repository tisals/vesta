/**
 * baremos.js — niveles de riesgo y baremos del BRP.
 *
 * Dos cosas distintas conviven acá:
 *
 *  1. La ESCALA de 6 niveles con sus colores. Sale del gauge que ya existe
 *     (D:\desarrollo\looker-gauge\GC\index.json): Muy Bajo, Bajo, Medio, Alto,
 *     Muy Alto, Crítico. Son los mismos colores que el velocímetro, así que
 *     el heat map y el gauge hablan el mismo idioma.
 *
 *  2. Los LÍMITES de cada dimensión y forma. Hoy viven en el panel de estilos
 *     de Looker Studio (no en código), y por eso no hay forma de reproducirlos
 *     sin esa pantalla. Acá se consolidan con la procedencia de cada número.
 *
 * Lo que la app usa para pintar es el NIVEL que ya viene en el dato
 * (`resultados` trae "nivel de riesgo" por dimensión). Los límites se usan para
 * la leyenda del gauge y para verificar, no para decidir el nivel.
 *
 * PROCEDENCIA de cada valor:
 *   - 'res2764'  : baremos oficiales de la Resolución 2764, ya presentes en
 *                  Benchmark BRP/index.html (BAREMOS_BRP). Son de 4 bandas para
 *                  intra y extra, y de 5 para el estrés.
 *   - 'looker'   : los que tiene hoy el dashboard de Looker, leídos de las
 *                  leyendas de los velocímetros. Son de 5 bandas.
 *   - 'pendiente': todavía sin confirmar contra el panel de estilos de Looker.
 *
 * Cuando se confirme el panel de estilos, se cambia 'pendiente' por 'looker' y
 * se ajustan los límites. No se tocan los colores: son los del gauge.
 */

/** Escala de 6 niveles. El orden es ascendente por límite. */
export const NIVELES = [
  { key: 'MUY_BAJO', etiqueta: 'Muy Bajo', color: '#09812e' },
  { key: 'BAJO', etiqueta: 'Bajo', color: '#8ccf63' },
  { key: 'MEDIO', etiqueta: 'Medio', color: '#d6da0e' },
  { key: 'ALTO', etiqueta: 'Alto', color: '#f0a200' },
  { key: 'MUY_ALTO', etiqueta: 'Muy Alto', color: '#d71919' },
  { key: 'CRITICO', etiqueta: 'Crítico', color: '#690303' },
];

const POR_KEY = new Map(NIVELES.map((n) => [n.key, n]));

/**
 * Normaliza el texto que manda la plataforma de evaluación.
 *
 * Viene libre y con capitalización inconsistente: "Riesgo Medio", "RIESGO ALTO",
 * "Sin riesgo o riesgo despreciable". Sin esto, el heat map muestra filas
 * duplicadas y la leyenda no cierra.
 */
export function normalizarNivel(texto) {
  if (texto === null || texto === undefined) return null;
  const t = String(texto).trim().toLowerCase();
  if (t === '') return null;

  if (t.includes('sin riesgo') || t.includes('despreciable') || t === 'muy bajo') {
    return 'MUY_BAJO';
  }
  if (t.includes('critico') || t.includes('crítico')) return 'CRITICO';
  if (t.includes('muy alto')) return 'MUY_ALTO';
  if (t.includes('alto')) return 'ALTO';
  if (t.includes('medio')) return 'MEDIO';
  if (t.includes('bajo')) return 'BAJO';

  return null;
}

/** Color de un nivel canónico. Si el nivel no existe, gris neutro. */
export function colorDeNivel(nivel) {
  const n = POR_KEY.get(nivel);
  return n ? n.color : '#9aa5b1';
}

/** Etiqueta canónica de un nivel. */
export function etiquetaDeNivel(nivel) {
  const n = POR_KEY.get(nivel);
  return n ? n.etiqueta : 'Sin nivel';
}

/**
 * Límites por dimensión y forma.
 *
 * `limites` son los topes superiores de cada banda, en orden ascendente.
 * `etiquetas` son las etiquetas de las bandas que el baremo declara.
 */
export const BAREMOS = {
  estresA: {
    dimension: 'estrés', forma: 'A', fuente: 'res2764', pendiente: false,
    limites: [7.8, 12.6, 17.7, 25.0, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
  },
  estresB: {
    dimension: 'estrés', forma: 'B', fuente: 'res2764', pendiente: false,
    limites: [6.5, 11.8, 17.0, 23.4, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
  },
  intralaboralA: {
    dimension: 'intralaboral', forma: 'A', fuente: 'looker', pendiente: true,
    limites: [10.7, 18.0, 23.5, 30.8, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
  },
  intralaboralB: {
    dimension: 'intralaboral', forma: 'B', fuente: 'looker', pendiente: true,
    limites: [9.9, 16.2, 21.3, 28.4, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
  },
  extralaboralA: {
    dimension: 'extralaboral', forma: 'A', fuente: 'looker', pendiente: true,
    limites: [11.4, 17.7, 22.7, 28.5, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
  },
  extralaboralB: {
    dimension: 'extralaboral', forma: 'B', fuente: 'looker', pendiente: true,
    limites: [11.4, 17.7, 22.7, 28.5, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
  },
};

/**
 * Baremos oficiales de la Resolución 2764 para los totales (4 bandas para
 * intra y extra, 5 para el estrés). Están en Benchmark BRP/index.html y son
 * los que reproducen el nivel que trae el dato: 28,5 en intralaboral A cae en
 * "Riesgo Medio" con 19,7 / 25,8 / 31,5.
 */
export const BAREMOS_RES2764 = {
  intralaboralA: { bajo: 19.7, medio: 25.8, alto: 31.5 },
  intralaboralB: { bajo: 20.6, medio: 26.0, alto: 31.2 },
  extralaboralA: { bajo: 11.3, medio: 16.9, alto: 22.5 },
  extralaboralB: { bajo: 12.1, medio: 16.0, alto: 21.5 },
  estresA: { bajo: 12.6, medio: 17.7, alto: 25.0 },
  estresB: { bajo: 11.8, medio: 17.0, alto: 23.4 },
};

/** Las 6 dimensiones de los gauges, en el orden de las columnas del heat map. */
export const DIMENSIONES_GAUGE = [
  { key: 'estresA', columna: 'Estrés A' },
  { key: 'estresB', columna: 'Estrés B' },
  { key: 'intralaboralA', columna: 'Intra A' },
  { key: 'intralaboralB', columna: 'Intra B' },
  { key: 'extralaboralA', columna: 'Extra A' },
  { key: 'extralaboralB', columna: 'Extra B' },
];

/** Dimensiones por las que se puede agrupar en el heat map. */
export const DIMENSIONES_GRUPO = [
  { key: 'Area_1', etiqueta: 'Área 1' },
  { key: 'Ciudad', etiqueta: 'Ciudad' },
  { key: 'Region', etiqueta: 'Regional' },
  { key: 'Entidad', etiqueta: 'Empresa' },
];

/**
 * Baremo de una dimensión/forma contra un puntaje transformado.
 * Devuelve el nivel canónico según los límites configurados.
 */
export function nivelPorPuntaje(clave, puntaje) {
  const b = BAREMOS[clave];
  if (!b || puntaje === null || puntaje === undefined || Number.isNaN(Number(puntaje))) {
    return null;
  }
  const p = Number(puntaje);
  for (let i = 0; i < b.limites.length; i++) {
    if (p <= b.limites[i]) {
      return NIVELES[i].key;
    }
  }
  return NIVELES[NIVELES.length - 1].key;
}
