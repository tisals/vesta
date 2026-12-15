<?php
/**
 * Stub de MySQL/MariaDB.
 *
 * Mismo contrato que SheetAdapter, cero datos: si algo lo pide, falla y lo
 * dice. La migración a base de datos es una fase posterior; lo que ya está
 * fijado es el contrato, para que cambiar la fuente no toque el negocio.
 */

namespace App;

final class MySQLAdapter implements ConnectionLayer
{
    private const MENSAJE = 'MySQLAdapter no configurado: la capa de conexión ya define el contrato, '
        . 'pero esta fuente todavía no está implementada. Hoy la lectura sale de Google Sheets.';

    public function nombre(): string
    {
        return 'mysql';
    }

    public function tabs(): array
    {
        throw new \RuntimeException(self::MENSAJE);
    }

    public function leer(string $tab): array
    {
        throw new \RuntimeException(self::MENSAJE);
    }
}
