<?php
/**
 * Lectura del entorno.
 *
 * Dotenv escribe en $_ENV; las variables del proceso (docker -e, php -S)
 * llegan por $_SERVER y getenv(), porque el CLI de PHP no siempre tiene la E en
 * variables_order. Un solo lugar resuelve esa diferencia: nadie más lee $_ENV.
 */

namespace App;

final class Entorno
{
    public static function leer(string $clave, ?string $defecto = null): ?string
    {
        foreach ([$_ENV[$clave] ?? null, $_SERVER[$clave] ?? null, getenv($clave)] as $valor) {
            if (is_string($valor) && $valor !== '') {
                return $valor;
            }
        }
        return $defecto;
    }

    public static function booleano(string $clave): bool
    {
        $valor = strtolower(trim((string)self::leer($clave, '')));
        return in_array($valor, ['1', 'true', 'si', 'sí', 'yes', 'on'], true);
    }

    public static function entero(string $clave, int $defecto): int
    {
        $valor = self::leer($clave);
        return ($valor !== null && is_numeric($valor)) ? (int)$valor : $defecto;
    }
}
