<?php
/**
 * Pruebas de la MAESTRA completa de una evaluación: todos sus empleados (con
 * el estado de si aplicaron, la fecha y los datos de la persona) y el CSV con
 * la misma estructura que el de los pendientes, pero con todos.
 *
 *   php tests/php/maestra.test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\CoverageService;

const ENC_EMPLEADOS_M = [
    'id', 'Cedula', 'Nombre_completo', 'Desc_Cargo', 'Entidad', 'Area_1', 'Area_2',
    'Area_3', 'Area_4', 'Region', 'Ciudad', 'Forma', 'evaluacion_id', 'Estado',
];

const ENC_ASISTENCIAS_M = [
    'id', 'Id_empleado', 'datetime', 'forma_aplicada', 'estado', 'Observaciones',
];

/**
 * Dos empleados activos y uno inactivo de la misma evaluación, más uno de otra.
 * El id del empleado es "<evaluacion>-<numero>" (sin guiones en la evaluación).
 */
function conexionMaestra(): ConexionEnMemoria
{
    return new ConexionEnMemoria([
        'Empleados' => [
            'encabezado' => ENC_EMPLEADOS_M,
            'filas' => [
                ['EVM-1', '1001', 'ANA PEREZ', 'CARGO 1', 'AvVillas', 'Area A', '', '', '', 'Norte', '11001', 'A', 'EVM', '1'],
                ['EVM-2', '1002', 'LUIS DIAZ', 'CARGO 2', 'AvVillas', 'Area A', '', '', '', 'Norte', '11001', 'B', 'EVM', '1'],
                ['EVM-3', '1003', 'MARIA RAMOS', 'CARGO 3', 'AvVillas', 'Area A', '', '', '', 'Norte', '11001', 'A', 'EVM', '2'],
                ['EVX-4', '1004', 'OTRA EVAL', 'CARGO 4', 'VORTICE', 'Area B', '', '', '', 'Norte', '11001', 'A', 'EVX', '1'],
            ],
        ],
        'Asistencias' => [
            'encabezado' => ENC_ASISTENCIAS_M,
            'filas' => [
                ['A-1', 'EVM-1', '10/03/2026', 'A', '20', ''],
                ['A-2', 'EVM-2', '11/03/2026', 'B', '21', ''],
            ],
        ],
    ]);
}

Prueba::grupo('la maestra trae TODOS los empleados de la evaluación');

$servicio = new CoverageService(conexionMaestra());
$filas = $servicio->maestraDe('EVM');

Prueba::igual(3, count($filas), 'los tres empleados de la evaluación (también el inactivo)');
Prueba::afirmar(
    !in_array('EVX-4', array_column($filas, 'id'), true),
    'y ninguno de otra evaluación'
);

$porId = [];
foreach ($filas as $fila) {
    $porId[$fila['id']] = $fila;
}

Prueba::igual('Aplicó', $porId['EVM-1']['estado_asistencia'], 'el que tiene asistencia 20 cuenta como Aplicó');
Prueba::igual('2026-03-10', $porId['EVM-1']['fecha_asistencia'], 'con la fecha de la asistencia');
Prueba::igual('No aplicó', $porId['EVM-2']['estado_asistencia'], 'el que tiene asistencia 21 es No aplicó');
Prueba::igual('Pendiente', $porId['EVM-3']['estado_asistencia'], 'el que no tiene registro está Pendiente');
Prueba::igual('', $porId['EVM-3']['fecha_asistencia'], 'y sin fecha');

Prueba::grupo('la maestra trae los datos de la persona');

Prueba::igual('1001', $porId['EVM-1']['cedula'], 'la cédula');
Prueba::igual('ANA PEREZ', $porId['EVM-1']['nombre_completo'], 'el nombre');
Prueba::igual('CARGO 1', $porId['EVM-1']['cargo'], 'el cargo');
Prueba::igual('AvVillas', $porId['EVM-1']['entidad'], 'la entidad');

Prueba::grupo('el CSV de la maestra tiene la estructura de los pendientes y a todos');

$csv = $servicio->maestraCsv('EVM');
$lineas = array_values(array_filter(explode("\r\n", $csv), static fn(string $l): bool => trim($l) !== ''));
$encabezado = str_getcsv(str_replace("\xEF\xBB\xBF", '', $lineas[0]), ',', '"', '');

Prueba::igual(
    ['id', 'cedula', 'nombre_completo', 'entidad', 'ciudad', 'region', 'area_1', 'area_2', 'area_3', 'area_4', 'cargo', 'forma'],
    $encabezado,
    'el encabezado es el de los pendientes'
);
Prueba::igual(4, count($lineas), 'el encabezado más los tres empleados');
Prueba::afirmar(
    (bool)preg_match('/"EVM-3"/', $lineas[3] ?? ''),
    'incluye al que no aplicó (los pendientes lo excluyen)'
);
Prueba::afirmar(
    (bool)preg_match('/"MARIA RAMOS"/', $csv),
    'y al que no tiene registro de asistencia'
);

Prueba::cerrar();
