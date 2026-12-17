<?php
/**
 * Baremos — límites de riesgo por dimensión y forma, y normalización del nivel.
 *
 * Espejo deliberado de `public/pwa/js/baremos.mjs`: el front no recalcula el
 * nivel (lo usa), pero la API sí necesita los límites para marcar
 * `fueraDeRango` sin clampear en silencio (S12). Los valores se fijan por test
 * en ambos lados (`resultados.test.php` acá, `baremos.test.mjs` en el front):
 * si un lado cambia, el otro revienta.
 *
 * La procedencia de cada baremo ('looker', 'pendiente') se conserva tal cual:
 * todavía falta confirmarlos contra el panel de estilos (T11).
 */

namespace App;

final class Baremos
{
    /** Las 6 dimensiones de los gauges, en el orden de las columnas del mapa. */
    public const GAUGE_KEYS = ['estresA', 'estresB', 'intralaboralA', 'intralaboralB', 'extralaboralA', 'extralaboralB'];

    /**
     * Límites por dimensión y forma. `limites` son los topes superiores de cada
     * banda, en orden ascendente; `etiquetas`, las bandas que el baremo declara.
     *
     * PROCEDENCIA:
     *  - 'res2764'        : tabla oficial del baremo (Resolución 2764 de 2022).
     *  - 'res2764 parte N': la misma tabla en la parte N del Manual general de
     *                       la Batería (1 = intralaboral, 2 y 3 = extralaboral
     *                       por nivel ocupacional, 4 = estrés).
     *  - 'hoja'           : derivado de la propia clasificación de la plataforma
     *                       (la columna "nivel de riesgo" de la tabulación).
     *  - 'pendiente'      : todavía sin confirmar contra la tabla oficial.
     *
     * Las bandas: los tres cuestionarios tienen CINCO (el último tope es el
     * "muy alto"); el extralaboral y el estrés se bareman por nivel ocupacional
     * (jefes/profesionales/técnicos = forma A; auxiliares/operarios = forma B).
     */
    public const BAREMOS = [
        'estresA' => [
            'dimension' => 'estrés', 'forma' => 'A', 'fuente' => 'res2764', 'pendiente' => false,
            'limites' => [7.8, 12.6, 17.7, 25.0, 100.0],
            'etiquetas' => ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
        ],
        'estresB' => [
            'dimension' => 'estrés', 'forma' => 'B', 'fuente' => 'res2764', 'pendiente' => false,
            'limites' => [6.5, 11.8, 17.0, 23.4, 100.0],
            'etiquetas' => ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
        ],
        'intralaboralA' => [
            'dimension' => 'intralaboral', 'forma' => 'A', 'fuente' => 'res2764 parte 1', 'pendiente' => false,
            'limites' => [19.7, 25.8, 31.5, 38.0, 100.0],
            'etiquetas' => ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
        ],
        'intralaboralB' => [
            'dimension' => 'intralaboral', 'forma' => 'B', 'fuente' => 'res2764 parte 1', 'pendiente' => false,
            'limites' => [20.6, 26.0, 31.2, 38.7, 100.0],
            'etiquetas' => ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
        ],
        'extralaboralA' => [
            'dimension' => 'extralaboral', 'forma' => 'A', 'fuente' => 'res2764 parte 2', 'pendiente' => false,
            'limites' => [11.3, 16.9, 22.6, 29.0, 100.0],
            'etiquetas' => ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
        ],
        'extralaboralB' => [
            'dimension' => 'extralaboral', 'forma' => 'B', 'fuente' => 'res2764 parte 3', 'pendiente' => false,
            'limites' => [12.9, 17.7, 24.2, 32.3, 100.0],
            'etiquetas' => ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
        ],
    ];

    /** El baremo de una dimensión/forma, tal como viaja en la respuesta de la API. */
    public static function baremo(string $clave): array
    {
        return self::BAREMOS[$clave] ?? [];
    }

    /**
     * Normaliza el texto de nivel que manda la plataforma a la escala canónica
     * de 6. Mismo orden de chequeos que `normalizarNivel` en baremos.mjs:
     * "muy alto" tiene que ganarle a "alto".
     */
    public static function normalizarNivel(?string $texto): ?string
    {
        if ($texto === null) {
            return null;
        }
        $t = CoverageService::normalizarTexto($texto);
        if ($t === '') {
            return null;
        }
        if (str_contains($t, 'sin riesgo') || str_contains($t, 'despreciable') || $t === 'muy bajo') {
            return 'MUY_BAJO';
        }
        if (str_contains($t, 'critico')) {
            return 'CRITICO';
        }
        if (str_contains($t, 'muy alto')) {
            return 'MUY_ALTO';
        }
        if (str_contains($t, 'alto')) {
            return 'ALTO';
        }
        if (str_contains($t, 'medio')) {
            return 'MEDIO';
        }
        if (str_contains($t, 'bajo')) {
            return 'BAJO';
        }
        return null;
    }

    /**
     * Fuera del rango del baremo: el puntaje no se clampa, se marca (S12).
     * Sin puntaje no hay rango que violar: sin dato no es fuera de rango.
     */
    public static function fueraDeRango(string $clave, ?float $puntaje): bool
    {
        if ($puntaje === null) {
            return false;
        }
        $baremo = self::BAREMOS[$clave] ?? null;
        if ($baremo === null) {
            return true;
        }
        $maximo = max($baremo['limites']);
        return $puntaje < 0.0 || $puntaje > $maximo;
    }
}
