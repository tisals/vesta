<?php
/**
 * Fábrica de la capa de conexión.
 *
 * Construir NO toca Google: el cliente se crea recién cuando se lee una
 * pestaña, así el resto de la app (salud, selector) sigue funcionando aunque no
 * haya credencial. Un /api/salud que se cae porque falta la service account no
 * sirve para diagnosticar nada.
 */

namespace App;

final class FabricaConexion
{
    /**
     * La capa que corresponde al entorno. Es el punto único de decisión: el
     * resto del backend pide `FabricaConexion::desdeEntorno()` y no sabe si
     * detrás hay Sheets, MySQL o el fixture.
     */
    public static function desdeEntorno(?string $root = null): ConnectionLayer
    {
        return self::crear($root);
    }

    public static function crear(?string $root = null): ConnectionLayer
    {
        $root = $root ?? dirname(__DIR__);

        if (Entorno::booleano('ASISTENCIA_FIXTURE')) {
            return new FixtureAdapter();
        }

        $modo = strtolower((string)Entorno::leer('ASISTENCIA_CAPA', 'sheet'));
        if ($modo === 'mysql') {
            return new MySQLAdapter();
        }

        return new SheetAdapter(
            new GoogleClientFactory($root . '/secrets'),
            (string)Entorno::leer('GOOGLE_SHEET_MAESTRA_ID', '')
        );
    }

    public static function conCache(ConnectionLayer $conexion, ?string $root = null): ConnectionLayer
    {
        $root = $root ?? dirname(__DIR__);
        $dir = (string)Entorno::leer('ASISTENCIA_CACHE_DIR', $root . '/storage/cache');
        $ttl = Entorno::entero('ASISTENCIA_CACHE_TTL', 60);
        return new CacheConexion($conexion, $dir, $ttl);
    }
}
