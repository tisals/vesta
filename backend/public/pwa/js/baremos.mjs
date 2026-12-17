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
 *   - 'res2764'        : tabla oficial del baremo (Resolución 2764 de 2022).
 *   - 'res2764 parte N': la misma tabla en la parte N del Manual general de la
 *                        Batería (1 = intralaboral, 2 y 3 = extralaboral por
 *                        nivel ocupacional, 4 = estrés).
 *   - 'hoja'           : corte derivado de la clasificación de la plataforma.
 *   - 'pendiente'      : todavía sin confirmar contra la tabla oficial.
 *
 * Las bandas: los tres cuestionarios tienen CINCO (el último tope es el "muy
 * alto"). El intralaboral, el extralaboral y el estrés se bareman por nivel
 * ocupacional: jefes/profesionales/técnicos = forma A; auxiliares/operarios =
 * forma B.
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
    dimension: 'intralaboral', forma: 'A', fuente: 'res2764 parte 1', pendiente: false,
    limites: [19.7, 25.8, 31.5, 38.0, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
  },
  intralaboralB: {
    dimension: 'intralaboral', forma: 'B', fuente: 'res2764 parte 1', pendiente: false,
    limites: [20.6, 26.0, 31.2, 38.7, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
  },
  extralaboralA: {
    dimension: 'extralaboral', forma: 'A', fuente: 'res2764 parte 2', pendiente: false,
    limites: [11.3, 16.9, 22.6, 29.0, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
  },
  extralaboralB: {
    dimension: 'extralaboral', forma: 'B', fuente: 'res2764 parte 3', pendiente: false,
    limites: [12.9, 17.7, 24.2, 32.3, 100],
    etiquetas: ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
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
