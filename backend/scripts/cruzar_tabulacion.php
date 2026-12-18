<?php
/**
 * Cruza el CSV de tabulación contra Empleados y Asistencias del Sheet
 * configurado en .env.
 *
 * La lógica del cruce vive en App\SincronizarService: la misma que usa la
 * pantalla admin "Sincronizar contra tabulación". Este script es la vía de
 * consola, para correr el cruce contra una hoja de desarrollo sin abrir la
 * app (y sin login).
 *
 * Uso:
 *   php scripts/cruzar_tabulacion.php storage/tabulacion_tmp.csv --dry-run
 *   php scripts/cruzar_tabulacion.php storage/tabulacion_tmp.csv --programacion=13b3d0e2
 *   php scripts/cruzar_tabulacion.php storage/tabulacion_tmp.csv --lugar=d08e6ced
 *
 * Sin --programacion se busca la primera programación del lugar (por defecto
 * d08e6ced, AvVillas-virtual).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

$csvPath = $argv[1] ?? ($root . '/storage/tabulacion_tmp.csv');
$dryRun = in_array('--dry-run', $argv, true);

$opciones = [];
foreach ($argv as $arg) {
    if (preg_match('/^--([a-zA-Z]+)=(.*)$/', $arg, $m) === 1) {
        $opciones[$m[1]] = $m[2];
    }
}
$lugarObjetivo = trim((string)($opciones['lugar'] ?? 'd08e6ced'));

if (!is_file($csvPath)) {
    fwrite(STDERR, "No existe el CSV: {$csvPath}\n");
    exit(1);
}

/** La programación destino: la del lugar, salvo que venga explícita. */
function resolverProgramacion(App\ConnectionLayer $conexion, string $lugar, ?string $programacionId): string
{
    if ($programacionId !== null && $programacionId !== '') {
        return $programacionId;
    }
    $tabla = $conexion->leer('Programaciones');
    $idx = [];
    foreach ($tabla['encabezado'] as $i => $col) {
        $idx[App\CoverageService::normalizarTexto((string)$col)] = $i;
    }
    foreach ($tabla['filas'] as $fila) {
        if (trim((string)($fila[$idx['id_lugar'] ?? -1] ?? '')) === $lugar) {
            $id = trim((string)($fila[$idx['id'] ?? -1] ?? ''));
            if ($id !== '') {
                return $id;
            }
        }
    }
    fwrite(STDERR, "No se encontró programación para el lugar {$lugar}.\n");
    exit(1);
}

$conexion = App\FabricaConexion::crear($root);
$programacionId = resolverProgramacion(
    $conexion,
    $lugarObjetivo,
    isset($opciones['programacion']) ? trim((string)$opciones['programacion']) : null
);

/* El CSV es local: el servicio recibe un lector en vez de un id de hoja. */
$lector = static function (string $sheetId, string $gid) use ($csvPath): string {
    return (string)file_get_contents($csvPath);
};

$servicio = new App\SincronizarService($conexion, $lector);
$resumen = $dryRun
    ? $servicio->previsualizar('LOCAL', $programacionId)
    : $servicio->ejecutar('LOCAL', $programacionId);

echo ($dryRun ? '[DRY-RUN] ' : '') . "Programación destino: {$programacionId}\n";
echo ($dryRun ? '[DRY-RUN] ' : '') . 'Empleados a actualizar: ' . $resumen['actualizadosEmp']
    . " (fecha {$resumen['fechaAsignada']}, inactivos {$resumen['inactivados']})\n";
echo ($dryRun ? '[DRY-RUN] ' : '') . 'Asistencias nuevas a insertar: ' . $resumen['nuevasAsistencias'] . "\n";
foreach ($resumen['detalles'] as $linea) {
    echo '  · ' . $linea . "\n";
}
