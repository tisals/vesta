<?php
/**
 * Cruza el CSV de tabulación publicada contra Empleados y Asistencias
 * del Sheet configurado en .env, asociando los faltantes a la programación
 * pendiente del lugar d08e6ced (AvVillas-virtual).
 *
 * Uso:
 *   php scripts/cruzar_tabulacion.php storage/tabulacion_tmp.csv --dry-run
 *   php scripts/cruzar_tabulacion.php storage/tabulacion_tmp.csv
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();

$csvPath = $argv[1] ?? (dirname(__DIR__) . '/storage/tabulacion_tmp.csv');
$dryRun = in_array('--dry-run', $argv, true);
$lugarObjetivo = 'd08e6ced';

if (!is_file($csvPath)) {
    fwrite(STDERR, "No existe el CSV: {$csvPath}\n");
    exit(1);
}

function soloDigitos(string $v): string
{
    return (string)preg_replace('/\D+/', '', $v);
}

function fechaEspADdmmyyyy(string $v): string
{
    $v = trim($v);
    if ($v === '') return '';
    $meses = [
        'ene' => '01', 'feb' => '02', 'mar' => '03', 'abr' => '04',
        'may' => '05', 'jun' => '06', 'jul' => '07', 'ago' => '08',
        'sep' => '09', 'oct' => '10', 'nov' => '11', 'dic' => '12',
    ];
    if (preg_match('/^(\d{1,2})-([a-zA-Z]{3})-(\d{2,4})$/', $v, $m) === 1) {
        $mes = $meses[strtolower($m[2])] ?? '01';
        $anio = strlen($m[3]) === 2 ? '20' . $m[3] : $m[3];
        return sprintf('%02d/%s/%s', (int)$m[1], $mes, $anio);
    }
    return $v;
}

// 1. Leer CSV
$fh = fopen($csvPath, 'r');
$encCsv = fgetcsv($fh);
$idxCsv = [];
foreach ($encCsv as $i => $col) {
    $idxCsv[App\CoverageService::normalizarTexto((string)$col)] = $i;
}
$tabulados = [];
while (($row = fgetcsv($fh)) !== false) {
    $cc = soloDigitos((string)($row[$idxCsv['cedula'] ?? -1] ?? ''));
    if ($cc === '') continue;
    $fechaRaw = trim((string)($row[$idxCsv['fecha'] ?? -1] ?? ''));
    $obsRaw = trim((string)($row[$idxCsv['observacion de aplicacion'] ?? -1] ?? ''));
    $notasRaw = trim((string)($row[$idxCsv['notas'] ?? -1] ?? ''));
    $retiradoRaw = trim((string)($row[$idxCsv['cruce con retirados'] ?? -1] ?? ''));
    if ($fechaRaw === '' && $retiradoRaw === '') {
        continue;
    }
    $textoEstado = App\CoverageService::normalizarTexto($notasRaw . ' ' . $obsRaw);
    $noAplico = str_contains($textoEstado, 'no aplic') || str_contains($textoEstado, 'no diligenc');
    $tabulados[$cc] = [
        'fecha' => fechaEspADdmmyyyy($fechaRaw),
        'forma' => strtoupper(trim((string)($row[$idxCsv['encuesta'] ?? -1] ?? 'A'))),
        'obs' => $obsRaw !== '' ? $obsRaw : $notasRaw,
        'noAplico' => $noAplico,
        'retirado' => $retiradoRaw !== '',
    ];
}
fclose($fh);
echo "Tabulados leídos del CSV: " . count($tabulados) . "\n";

// 2. Conectar al Sheet
$conexion = App\FabricaConexion::crear(dirname(__DIR__));
$tablaProg = $conexion->leer('Programaciones');
$idxProg = [];
foreach ($tablaProg['encabezado'] as $i => $c) {
    $idxProg[App\CoverageService::normalizarTexto((string)$c)] = $i;
}

$progPendienteId = null;
$evaluacionId = null;
foreach ($tablaProg['filas'] as $f) {
    $lugar = trim((string)($f[$idxProg['id_lugar'] ?? -1] ?? ''));
    if ($lugar === $lugarObjetivo) {
        $progPendienteId = trim((string)($f[$idxProg['id'] ?? -1] ?? ''));
        $evaluacionId = trim((string)($f[$idxProg['id_evaluacion'] ?? ($idxProg['evaluacion_id'] ?? -1)] ?? ''));
        break;
    }
}
if (!$progPendienteId || !$evaluacionId) {
    fwrite(STDERR, "No se encontró programación para el lugar {$lugarObjetivo}.\n");
    exit(1);
}
echo "Programación destino: {$progPendienteId} (evaluación {$evaluacionId}, lugar {$lugarObjetivo})\n";

// 3. Indexar asistencias existentes
$tablaAsist = $conexion->leer('Asistencias');
$idxAsist = [];
foreach ($tablaAsist['encabezado'] as $i => $c) {
    $idxAsist[App\CoverageService::normalizarTexto((string)$c)] = $i;
}
$yaAsistieron = [];
foreach ($tablaAsist['filas'] as $f) {
    $eid = trim((string)($f[$idxAsist['id_empleado'] ?? -1] ?? ''));
    if ($eid !== '') $yaAsistieron[$eid] = true;
}

// 4. Cruzar contra Empleados
$tablaEmp = $conexion->leer('Empleados');
$idxEmp = [];
foreach ($tablaEmp['encabezado'] as $i => $c) {
    $idxEmp[App\CoverageService::normalizarTexto((string)$c)] = $i;
}

$actualizadosEmp = 0;
$nuevasAsistencias = 0;
$conFechaAntes = 0;
$enAsistAntes = 0;
$ahora = date('d/m/Y H:i:s');

foreach ($tablaEmp['filas'] as $i => $f) {
    $id = trim((string)($f[$idxEmp['id'] ?? -1] ?? ''));
    $par = App\CoverageService::idEmpleado($id);
    $ev = $par['evaluacion_id'] ?? trim((string)($f[$idxEmp['evaluacion_id'] ?? -1] ?? ''));
    if ($ev !== $evaluacionId) continue;

    if (trim((string)($f[$idxEmp['fecha_evaluacion'] ?? -1] ?? '')) !== '') $conFechaAntes++;
    if (isset($yaAsistieron[$id])) $enAsistAntes++;

    $cc = soloDigitos((string)($f[$idxEmp['cedula'] ?? -1] ?? ''));
    if ($cc === '' || !isset($tabulados[$cc])) continue;

    $dato = $tabulados[$cc];
    $fechaActual = trim((string)($f[$idxEmp['fecha_evaluacion'] ?? -1] ?? ''));
    $estadoActual = trim((string)($f[$idxEmp['estado'] ?? -1] ?? ''));
    $necesitaFecha = ($fechaActual === '' && $dato['fecha'] !== '');
    $necesitaInactivar = ($dato['retirado'] && $estadoActual !== '2');

    if ($necesitaFecha || $necesitaInactivar) {
        $actualizadosEmp++;
        if (!$dryRun && method_exists($conexion, 'actualizarFila')) {
            if ($necesitaFecha && isset($idxEmp['fecha_evaluacion'])) {
                $f[$idxEmp['fecha_evaluacion']] = $dato['fecha'];
            }
            if ($necesitaInactivar && isset($idxEmp['estado'])) {
                $f[$idxEmp['estado']] = '2';
            }
            $conexion->actualizarFila('Empleados', $i, $f);
            usleep(1100000);
        }
    }

    if ($dato['fecha'] !== '' && !isset($yaAsistieron[$id])) {
        $nuevasAsistencias++;
        if (!$dryRun && method_exists($conexion, 'agregarFila')) {
            $nueva = array_fill(0, count($tablaAsist['encabezado']), '');
            $poner = static function (array &$arr, array $idx, string $col, string $val): void {
                if (isset($idx[$col])) $arr[$idx[$col]] = $val;
            };
            $poner($nueva, $idxAsist, 'id', substr(bin2hex(random_bytes(4)), 0, 8));
            $poner($nueva, $idxAsist, 'id_empleado', $id);
            $poner($nueva, $idxAsist, 'datetime', $dato['fecha'] ?: $ahora);
            $poner($nueva, $idxAsist, 'forma_aplicada', $dato['forma'] ?: 'A');
            $poner($nueva, $idxAsist, 'observaciones', $dato['obs']);
            $poner($nueva, $idxAsist, 'id_programacion', $progPendienteId);
            $poner($nueva, $idxAsist, 'estado', $dato['noAplico'] ? '21' : '20');
            $poner($nueva, $idxAsist, 'diligencia', $dato['noAplico'] ? 'No aplicó' : 'Aplicó');
            if ($dato['noAplico']) {
                $poner($nueva, $idxAsist, 'motivo', $dato['obs'] ?: 'No diligencia voluntariamente');
            }
            $poner($nueva, $idxAsist, 'created_at', $ahora);
            $conexion->agregarFila('Asistencias', $nueva);
            usleep(1100000);
        }
    }
}

echo "Empleados con Fecha_evaluacion antes: {$conFechaAntes} | En Asistencias antes: {$enAsistAntes}\n";
echo ($dryRun ? '[DRY-RUN] ' : '') . "Empleados a actualizar Fecha_evaluacion: {$actualizadosEmp}\n";
echo ($dryRun ? '[DRY-RUN] ' : '') . "Asistencias nuevas a insertar: {$nuevasAsistencias}\n";
