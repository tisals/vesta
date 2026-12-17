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
     *  - 'res2764'   : la tabla oficial del baremo (Resolución 2764 de 2022).
     *  - 'tabla 33'  : "Baremos para el puntaje total del cuestionario de
     *                  factores de riesgo psicosocial intralaboral (formas A y B)"
     *                  (pág. 87 del Manual general de la Batería).
     *  - 'looker'    : leído del panel de estilos de Looker Studio, SIN
     *                  confirmar contra la tabla oficial.
     *  - 'hoja'      : derivado de la propia clasificación de la plataforma
     *                  (la columna "nivel de riesgo" de la tabulación).
     *
     * Las bandas: el intralaboral y el estrés tienen CINCO (el último tope es
     * el "muy alto"); el extralaboral tiene CUATRO (no existe "muy alto" en la
     * tabla oficial), y por eso su último tope es el 100 de la escala.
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
            'dimension' => 'intralaboral', 'forma' => 'A', 'fuente' => 'tabla 33', 'pendiente' => false,
            'limites' => [19.7, 25.8, 31.5, 38.0, 100.0],
            'etiquetas' => ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
        ],
        'intralaboralB' => [
            'dimension' => 'intralaboral', 'forma' => 'B', 'fuente' => 'tabla 33', 'pendiente' => false,
            'limites' => [20.6, 26.0, 31.2, 38.7, 100.0],
            'etiquetas' => ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto', 'Riesgo Muy Alto'],
        ],
        'extralaboralA' => [
            'dimension' => 'extralaboral', 'forma' => 'A', 'fuente' => 'res2764', 'pendiente' => false,
            'limites' => [11.3, 16.9, 22.5, 100.0],
            'etiquetas' => ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto'],
        ],
        'extralaboralB' => [
            'dimension' => 'extralaboral', 'forma' => 'B', 'fuente' => 'hoja', 'pendiente' => true,
            'limites' => [11.4, 17.7, 23.4, 100.0],
            'etiquetas' => ['Sin riesgo o riesgo despreciable', 'Riesgo Bajo', 'Riesgo Medio', 'Riesgo Alto'],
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
