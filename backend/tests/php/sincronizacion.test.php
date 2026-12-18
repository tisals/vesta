<?php
/**
 * Pantalla admin "Sincronizar contra tabulación".
 *
 * Tres cosas se prueban acá:
 *
 *  1. `TabulacionCsv` lee el CSV publicado (columnas por NOMBRE, no por
 *     posición) y arma el mapa cédula → dato.
 *  2. `TabulacionDescarga` entiende lo que el administrador pega: el id de la
 *     hoja, el id de una publicación ("Publicar en la web") o la URL entera.
 *  3. `SincronizarService` cruza la tabulación contra Empleados y Asistencias
 *     de UNA evaluación, y en dry-run no escribe nada.
 *
 * Run: php tests/php/sincronizacion.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\SincronizarService;
use App\TabulacionCsv;
use App\TabulacionDescarga;

const ENC_PROG_SYNC = ['id', 'id_evaluacion', 'id_lugar', 'fecha', 'hora_inicio', 'psicologo', 'Estado'];
const ENC_EMP_SYNC = ['id', 'Cedula', 'Nombre_completo', 'Desc_Cargo', 'Forma', 'evaluacion_id', 'Fecha_evaluacion', 'Estado'];
const ENC_ASIST_SYNC = [
    'id', 'Id_empleado', 'datetime', 'forma_aplicada', 'Observaciones', 'Id_programacion',
    'tipo_asistencia', 'estado', 'Lista_asistencia', 'Diligencia', 'motivo', 'firma', 'created_at',
];

/**
 * Fixture del cruce: dos evaluaciones y una programación por evaluación.
 *
 * EV1-2 tiene Fecha_evaluacion pero no tiene fila en Asistencias (así lo deja
 * el cruce), EV1-3 es el retirado, y EV2-1 repite la cédula 1001 en otra
 * evaluación: ese tiene que quedar intacto.
 */
function fixtureSincronizacion(): ConexionEnMemoria
{
    return new ConexionEnMemoria([
        'Programaciones' => ['encabezado' => ENC_PROG_SYNC, 'filas' => [
            ['prog-ana', 'EV1', 'L1', '10/01/2026', '08:00', '3001', '7'],
            ['prog-otro', 'EV2', 'L2', '12/01/2026', '08:00', '3002', '6'],
        ]],
        'Empleados' => ['encabezado' => ENC_EMP_SYNC, 'filas' => [
            ['EV1-1', '1001', 'PERSONA UNO', 'CARGO', 'A', 'EV1', '', '1'],
            ['EV1-2', '2001', 'PERSONA DOS', 'CARGO', 'B', 'EV1', '01/12/2026 08:00', '1'],
            ['EV1-3', '3001', 'PERSONA TRES', 'CARGO', 'A', 'EV1', '', '1'],
            ['EV2-1', '1001', 'OTRA EVALUACION', 'CARGO', 'A', 'EV2', '', '1'],
        ]],
        'Asistencias' => ['encabezado' => ENC_ASIST_SYNC, 'filas' => []],
    ]);
}

/** El CSV publicado por la tabulación (mismas columnas que usa el script). */
function csvTabulacion(): string
{
    return "Cedula;FECHA;Encuesta;Observacion de aplicacion;Notas;Cruce con retirados\n"
        . "1001;15-ene-2026;A;Aplicó;;\n"
        . "2001;16-ene-2026;B;No aplicó;No aplicó;;\n"
        . "3001;;;Retirado;;SÍ\n"
        . ";09-ene-2026;A;Sin cédula;;\n"
        . "9999;;;;;\n";
}

// --------------------------------------------------------------------------
Prueba::grupo('TabulacionCsv: lee el CSV de tabulación');

$tabla = TabulacionCsv::parsear(csvTabulacion());
Prueba::igual(6, count($tabla['encabezado']), 'el encabezado tiene 6 columnas');
Prueba::igual('Cedula', $tabla['encabezado'][0], 'la primera columna es Cedula');
Prueba::igual(5, count($tabla['filas']), 'lee las 5 filas de datos');

$tabulados = TabulacionCsv::tabulados($tabla);
Prueba::igual(3, count($tabulados), 'la fila sin cédula y la que no trae fecha ni retiro se descartan');
Prueba::igual('15/01/2026', $tabulados['1001']['fecha'], 'la fecha en español se pasa a dd/mm/aaaa');
Prueba::igual('A', $tabulados['1001']['forma'], 'la forma se lee de la columna Encuesta');
Prueba::igual(false, $tabulados['1001']['noAplico'], 'quien aplicó no es "no aplicó"');
Prueba::igual(false, $tabulados['1001']['retirado'], 'sin "Cruce con retirados" no está retirado');
Prueba::igual(true, $tabulados['2001']['noAplico'], '"No aplicó" se detecta en Notas');
Prueba::igual(true, $tabulados['3001']['retirado'], '"Cruce con/MS" con contenido marca retirado');
Prueba::igual('', $tabulados['3001']['fecha'], 'el retirado no trae fecha: no se inventa');

$csvComa = "Cedula,FECHA,Encuesta,Observacion de aplicacion,Notas,Cruce con retirados\n"
    . "1001,15/01/2026,A,,\n";
$tablaComa = TabulacionCsv::parsear($csvComa);
Prueba::igual(6, count($tablaComa['encabezado']), 'el delimitador se detecta solo (coma)');

$csvBom = "\xEF\xBB\xBF" . "Cedula;FECHA\n1001;15/01/2026\n";
$tablaBom = TabulacionCsv::parsear($csvBom);
Prueba::igual('Cedula', $tablaBom['encabezado'][0], 'el BOM no se cuela en el nombre de la columna');

$errorCedula = false;
try {
    TabulacionCsv::tabulados(['encabezado' => ['Descripcion', 'Maestra'], 'filas' => []]);
} catch (Throwable $e) {
    $errorCedula = str_contains($e->getMessage(), 'Cedula');
}
Prueba::afirmar($errorCedula, 'una hoja sin columna Cedula se queja en vez de no hacer nada');

// --------------------------------------------------------------------------
Prueba::grupo('TabulacionDescarga: el id que pega el administrador');

$interprete = TabulacionDescarga::interpretar('1QT2OeLclK_GmghEraI64yktSK0o-hZo9VtVTdSy1aYA');
Prueba::igual('1QT2OeLclK_GmghEraI64yktSK0o-hZo9VtVTdSy1aYA', $interprete['id'], 'un id pelado se usa tal cual');
Prueba::igual('', $interprete['gid'], 'sin gid no hay gid');

$interpreteUrl = TabulacionDescarga::interpretar(
    'https://docs.google.com/spreadsheets/d/e/2PACX-1vSc4ntXj8bvnVi09zTotBlnAugpLupJyK5N9II/edit?gid=1674445228#gid=42'
);
Prueba::igual('2PACX-1vSc4ntXj8bvnVi09zTotBlnAugpLupJyK5N9II', $interpreteUrl['id'], 'de la URL se saca el id de la publicación');
Prueba::igual('42', $interpreteUrl['gid'], 'de la URL se saca el gid');

$interpreteNormal = TabulacionDescarga::interpretar(
    'https://docs.google.com/spreadsheets/d/1mc6bj9UgiXl_W_a-cFWrxsNcwddykV0XOlhOgynfSOY/edit'
);
Prueba::igual(
    '1mc6bj9UgiXl_W_a-cFWrxsNcwddykV0XOlhOgynfSOY',
    $interpreteNormal['id'],
    'de la URL de una hoja normal se saca el id'
);

$errorId = false;
try {
    TabulacionDescarga::interpretar('no es un id');
} catch (Throwable $e) {
    $errorId = str_contains($e->getMessage(), 'id de la hoja');
}
Prueba::afirmar($errorId, 'un id inválido se rechaza con un mensaje claro');

$urlPublicada = TabulacionDescarga::urlCsv('2PACX-1vSc4ntXj8bvnVi09zTotBlnAugpLupJyK5N9II', '42');
Prueba::afirmar(str_contains($urlPublicada, '/d/e/'), 'una publicación se exporta por /d/e/');
Prueba::afirmar(str_contains($urlPublicada, 'output=csv'), 'la URL pública pide CSV');
Prueba::afirmar(str_contains($urlPublicada, 'gid=42'), 'el gid viaja en la URL');

$urlNormal = TabulacionDescarga::urlCsv('1mc6bj9UgiXl_W_a-cFWrxsNcwddykV0XOlhOgynfSOY');
Prueba::afirmar(str_contains($urlNormal, '/export?format=csv'), 'una hoja normal se exporta por /export');

// --------------------------------------------------------------------------
Prueba::grupo('SincronizarService: cruce de tabulación (dry-run y execute)');

$conexion = fixtureSincronizacion();
$descargador = static function (string $sheetId, string $gid): string {
    return csvTabulacion();
};
$servicio = new SincronizarService($conexion, $descargador);

// --- dry-run -------------------------------------------------------------
$previo = $servicio->previsualizar('SHEET_TEST', 'prog-ana');
Prueba::afirmar($previo['ok'], 'dry-run devuelve ok');
Prueba::igual(3, $previo['tabulados'], 'lee 3 personas tabuladas');
Prueba::igual(2, $previo['actualizadosEmp'], 'dry-run: 1 con fecha nueva + 1 retirado');
Prueba::igual(1, $previo['fechaAsignada'], 'dry-run: 1 Fecha_evaluacion por escribir');
Prueba::igual(1, $previo['inactivados'], 'dry-run: 1 queda inactivo');
Prueba::igual(2, $previo['nuevasAsistencias'], 'dry-run: 2 asistencias nuevas');
Prueba::igual(1, $previo['conFechaAntes'], 'dry-run: 1 empleado ya tenía fecha');
Prueba::igual(0, $previo['enAsistAntes'], 'dry-run: nadie tenía asistencia');

$empleadosTrasPrevio = $conexion->leer('Empleados')['filas'];
Prueba::igual('', $empleadosTrasPrevio[0][6], 'dry-run NO escribe Fecha_evaluacion');
Prueba::igual('1', $empleadosTrasPrevio[2][7], 'dry-run NO cambia el Estado');
Prueba::igual(0, count($conexion->leer('Asistencias')['filas']), 'dry-run NO inserta asistencias');

// --- execute -------------------------------------------------------------
$ejecucion = $servicio->ejecutar('SHEET_TEST', 'prog-ana');
Prueba::afirmar($ejecucion['ok'], 'execute devuelve ok');
Prueba::igual(2, $ejecucion['actualizadosEmp'], 'execute: 2 empleados actualizados');
Prueba::igual(2, $ejecucion['nuevasAsistencias'], 'execute: 2 asistencias insertadas');

$empleados = $conexion->leer('Empleados')['filas'];
Prueba::igual('15/01/2026', $empleados[0][6], 'execute: Fecha_evaluacion del que aplicó');
Prueba::igual('1', $empleados[1][7], 'execute: al que ya tenía fecha no se le toca el Estado');
Prueba::igual('2', $empleados[2][7], 'execute: el retirado queda con Estado 2');
Prueba::igual('', $empleados[3][6], 'execute: la otra evaluación queda intacta');

$asistencias = $conexion->leer('Asistencias')['filas'];
Prueba::igual(2, count($asistencias), 'execute: Asistencias tiene las 2 filas nuevas');
Prueba::igual('EV1-1', $asistencias[0][1], 'la primera asistencia es del que aplicó');
Prueba::igual('prog-ana', $asistencias[0][5], 'la asistencia cuelga de la programación destino');
Prueba::igual('20', $asistencias[0][7], 'estado 20 = aplicó');
Prueba::igual('Aplicó', $asistencias[0][9], 'diligencia "Aplicó"');
Prueba::igual('A', $asistencias[0][3], 'forma A');
Prueba::igual('15/01/2026', $asistencias[0][2], 'la fecha de la tabulación es la fecha de la asistencia');
Prueba::igual('EV1-2', $asistencias[1][1], 'la segunda asistencia es del que no aplicó');
Prueba::igual('21', $asistencias[1][7], 'estado 21 = no aplicó');
Prueba::igual('No aplicó', $asistencias[1][9], 'diligencia "No aplicó"');
Prueba::igual('No aplicó', $asistencias[1][10], 'el motivo queda escrito');
Prueba::igual('B', $asistencias[1][3], 'forma B');

// --- idempotencia --------------------------------------------------------
$repetido = $servicio->ejecutar('SHEET_TEST', 'prog-ana');
Prueba::igual(0, $repetido['actualizadosEmp'], 'sincronizar dos veces no actualiza de nuevo');
Prueba::igual(0, $repetido['nuevasAsistencias'], 'sincronizar dos veces no duplica asistencias');
Prueba::igual(2, count($conexion->leer('Asistencias')['filas']), 'siguen siendo 2 asistencias');

// --- errores -------------------------------------------------------------
$errorProg = false;
try {
    $servicio->previsualizar('SHEET_TEST', 'prog-inexistente');
} catch (Throwable $e) {
    $errorProg = str_contains($e->getMessage(), 'No se encontró la programación');
}
Prueba::afirmar($errorProg, 'una programación que no existe se rechaza con un mensaje claro');

$errorCsv = false;
try {
    $servicioMal = new SincronizarService($conexion, static function (string $s, string $g): string {
        return "Descripcion;Maestra\nalgo;1\n";
    });
    $servicioMal->previsualizar('SHEET_TEST', 'prog-ana');
} catch (Throwable $e) {
    $errorCsv = str_contains($e->getMessage(), 'Cedula');
}
Prueba::afirmar($errorCsv, 'una hoja que no es de tabulación se rechaza en vez de cruzar cero');

Prueba::cerrar();
