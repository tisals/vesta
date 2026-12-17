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
 *  2. Los LÍMITES de cada dimensión y forma: los cortes con los que el nivel
 *     de riesgo cambia de banda, por factor y forma.
 *
 * Lo que la app usa para pintar es el NIVEL que ya viene en el dato
 * (`resultados` trae "nivel de riesgo" por dimensión). Los límites pintan las
 * bandas del gauge y su leyenda: si el corte no es el de la tabla, la banda
 * donde cae la aguja NO es la del nivel que muestra la insignia, y el gauge se
 * contradice. Por eso los límites tienen que ser los de la tabla oficial.
 *
 * PROCEDENCIA de cada valor:
 *   - 'res2764'  : tabla oficial del baremo (Resolución 2764 de 2022).
 *   - 'tabla 33' : "Baremos para el puntaje total del cuestionario de factores
 *                   de riesgo psicosocial intralaboral (formas A y B)", pág. 87
 *                   del Manual general de la Batería.
 *   - 'hoja'     : corte derivado de la clasificación de la plataforma (la
 *                   columna "nivel de riesgo" de la tabulación); falta
 *                   confirmarlo contra la tabla oficial (está en la parte 2
 *                   del documento).
 *   - 'pendiente': todavía sin confirmar contra la tabla oficial.
 *
 * Las bandas: intralaboral y estrés tienen CINCO (el último tope es el "muy
 * alto"); el extralaboral tiene CUATRO (su tabla oficial no tiene "muy alto").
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
 *
 * PROCEDENCIA de cada valor:
 *   - 'res2764'   : tabla oficial del baremo (Resolución 2764 de 2022).
 *   - 'tabla 33'  : "Baremos para el puntaje total del cuestionario de factores
 *                   de riesgo psicosocial intralaboral (formas A y B)" (pág. 87
 *                   del Manual general de la Batería).
 *   - 'looker'    : leído del panel de estilos de Looker Studio, sin confirmar.
 *   - 'hoja'      : derivado de la clasificación de la plataforma (la columna
 *                   "nivel de riesgo" de la tabulación).
 *
 * Las bandas: intralaboral y estrés tienen CINCO (el último tope es el "muy
 * alto"); extralaboral tiene CUATRO (no hay "muy alto" en su tabla oficial) y
 * por eso su último tope es el 100 de la escala.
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
    dimension: 'intralaboral', forma: 'A', fuente: 'tabla 33', pendiente: false,
    limites: [19.7, 25.8, 31.5, 38.0, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
  },
  intralaboralB: {
    dimension: 'intralaboral', forma: 'B', fuente: 'tabla 33', pendiente: false,
    limites: [20.6, 26.0, 31.2, 38.7, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
  },
  extralaboralA: {
    dimension: 'extralaboral', forma: 'A', fuente: 'res2764', pendiente: false,
    limites: [11.3, 16.9, 22.5, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto'],
  },
  extralaboralB: {
    dimension: 'extralaboral', forma: 'B', fuente: 'hoja', pendiente: true,
    limites: [11.4, 17.7, 23.4, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto'],
  },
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
