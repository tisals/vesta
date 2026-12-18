<?php
/**
 * ConnectionLayer — una sola capa de conexión.
 *
 * El código de negocio (CoverageService, EvaluacionesService) habla SIEMPRE
 * con esta interface y nunca con la API de Google. Hoy hay tres
 * implementaciones:
 *
 *   SheetAdapter    Google Sheets, vía el GoogleClientFactory que ya existe.
 *                   Resuelve las pestañas por NOMBRE (mismo criterio que
 *                   CruceWriter::tabId()), nunca por gid.
 *   MySQLAdapter    stub con el mismo contrato: tira "no configurado". Existe
 *                   para dejar fijo que la capa se puede cambiar de fuente sin
 *                   tocar el negocio.
 *   FixtureAdapter  datos de prueba, solo detrás de ASISTENCIA_FIXTURE=1.
 *
 * Y un decorador, CacheConexion, que guarda el snapshot de cada pestaña en
 * storage/cache con TTL: Empleados tiene 4519 filas y Asistencias 3740, no se
 * pueden releer en cada request.
 *
 * Cada clase vive en su archivo: el autoloader PSR-4 resuelve una clase por
 * archivo, y tenerlas juntas obligaba a un require_once extra en cada punto de
 * entrada (index.php, pruebas), que es justo el tipo de paso que se olvida.
 */

namespace App;

interface ConnectionLayer
{
    /** Nombre de la fuente: 'sheet' | 'mysql' | 'fixture'. */
    public function nombre(): string;

    /** Nombres de las pestañas (o tablas) disponibles. */
    public function tabs(): array;

    /**
     * Snapshot crudo de una pestaña.
     *
     * @return array{encabezado: string[], filas: array<int, string[]>}
     */
    public function leer(string $tab): array;
}
