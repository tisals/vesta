<?php
/**
 * Codificacion — repara el texto que la hoja trae doble-codificado.
 *
 * En `Empleados` hay 296 celdas con texto que se guardó dos veces en UTF-8:
 * "DirecciÃ³n General" en vez de "Dirección General". No es un problema del
 * lector (no toca bytes: el JSON de Google llega bien) ni de la API: la celda
 * contiene los caracteres "Ã³", que es lo que hay que reparar.
 *
 * Por qué importa: los filtros de la PWA se llenan con estos valores, así que
 * un "Ã" se ve en pantalla; y dos etiquetas del mismo grupo que difieren solo
 * en la codificación se cuentan como dos grupos distintos.
 *
 * La reparación es conservadora: solo se aplica cuando el texto tiene la
 * firma del doble UTF-8 y cuando la reconstrucción da un UTF-8 válido. Un
 * texto bien escrito nunca se toca.
 */

namespace App;

final class Codificacion
{
    /**
     * Firmas del doble UTF-8. "Ã" es la de los acentos españoles; las otras
     * aparecen con comillas tipográficas, rayas y emoji.
     */
    private const MARCAS = ["\u{00C3}", "\u{00C2}", "\u{00E2}", "\u{00EF}", "\u{00F0}"];

    /**
     * Devuelve el valor con la codificación reparada, o el mismo valor si no
     * hay nada que reparar.
     */
    public static function reparar(string $valor): string
    {
        if ($valor === '' || !self::tieneMarca($valor)) {
            return $valor;
        }

        /*
         * Windows-1252 cubre lo que se cuela de verdad (comillas " ", rayas —,
         * elipsis …). ISO-8859-1 es el plan B para textos sin esos signos.
         */
        $bytes = @iconv('UTF-8', 'Windows-1252', $valor);
        if ($bytes === false || $bytes === '') {
            $bytes = @iconv('UTF-8', 'ISO-8859-1', $valor);
        }
        if ($bytes === false || $bytes === '') {
            return $valor;
        }

        /* Si la reconstrucción no es UTF-8 válido, el valor no era mojibake. */
        if (preg_match('//u', $bytes) !== 1) {
            return $valor;
        }

        return $bytes;
    }

    private static function tieneMarca(string $valor): bool
    {
        foreach (self::MARCAS as $marca) {
            if (str_contains($valor, $marca)) {
                return true;
            }
        }
        return false;
    }
}
