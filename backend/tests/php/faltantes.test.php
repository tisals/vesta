<?php
/**
 * Exportación de faltantes y filtros del API.
 *
 * Lo que se verifica acá es que el CSV no invente alcance: el filtro por
 * grupo tiene que traer a los de ese grupo y solo esos, el de "(Sin ciudad)"
 * tiene que traer a los que NO tienen ciudad (no a todos), y el `meta` que
 * viaja en la evaluación es el de la hoja o nada.
 *
 *   php tests/php/faltantes.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\CoverageService;
use App\EvaluacionesService;

const ENC_EMPLEADOS_F = [
    'id', 'Cedula', 'Nombre_completo', 'Nombre_1', 'Nombre_2', 'Apellido_1', 'Apellido_2',
    'Desc_Cargo', 'Entidad', 'Area_1', 'Area_2', 'Area_3', 'Area_4', 'Region', 'Ciudad',
    'Sede', 'Forma', 'evaluacion_id', 'Estado',
];

const ENC_EVAL_F = ['id', 'Medicion', 'id_company', 'anno', 'descripcion', 'Estado', 'Meta'];

/**
 * Cuatro empleados activos y uno ya asistido:
 *  - A1 en Bogotá, VP Comercial, sin asistencia
 *  - A2 en Medellín, VP Comercial, sin asistencia
 *  - A3 en Bogotá, VP Riesgos, sin asistencia
 *  - A4 sin ciudad, VP Riesgos, sin asistencia
 *  - A5 en Bogotá, ya asistido
 */
function conexionFaltantes(array $evaluaciones = null): ConexionEnMemoria
{
    return new ConexionEnMemoria([
        'Empleados' => [
            'encabezado' => ENC_EMPLEADOS_F,
            'filas' => [
                ['EV-1-1001', '1001', 'ANA MARIA PEREZ', 'ANA', 'MARIA', 'PEREZ', 'GOMEZ', 'CARGO 1', 'AvVillas', 'Vicepresidencia Comercial', 'Comercialización', 'Área 3 A1', 'Área 4 A1', 'Norte', '11001', 'Sede Norte', 'A', 'EV-1', '1'],
                ['EV-1-1002', '1002', 'LUIS CARLOS DIAZ', 'LUIS', 'CARLOS', 'DIAZ', '', 'CARGO 2', 'AvVillas', 'Vicepresidencia Comercial', 'Comercialización', 'Área 3 A2', 'Área 4 A2', 'Norte', '5001', 'Sede Sur', 'A', 'EV-1', '1'],
                ['EV-1-1003', '1003', 'NOMBRE A3', 'NOMBRE', '', 'APELLIDO', '', 'CARGO 3', 'AvVillas', 'VP de Riesgos', 'Riesgos', '', '', 'Norte', '11001', '', 'B', 'EV-1', '1'],
                ['EV-1-1004', '1004', 'NOMBRE A4', 'NOMBRE', '', 'APELLIDO', '', 'CARGO 4', 'AvVillas', 'VP de Riesgos', 'Riesgos', '', '', 'Norte', '', '', 'A', 'EV-1', '1'],
                ['EV-1-1005', '1005', 'NOMBRE A5', 'NOMBRE', '', 'APELLIDO', '', 'CARGO 5', 'AvVillas', 'VP de Riesgos', 'Riesgos', '', '', 'Norte', '11001', '', 'A', 'EV-1', '1'],
                ['EV-1-1006', '1006', 'NOMBRE A6', 'NOMBRE', '', 'APELLIDO', '', 'CARGO 6', 'AvVillas', 'VP de Riesgos', 'Riesgos', '', '', 'Norte', '11001', '', 'A', 'EV-1', '2'],
            ],
        ],
        'Asistencias' => [
            'encabezado' => ['id', 'Id_empleado', 'datetime', 'forma_aplicada', 'estado'],
            'filas' => [
                ['as-1', 'EV-1-1005', '01/09/2026 8:30', 'A', '20'],
            ],
        ],
        'Evaluaciones' => [
            'encabezado' => ENC_EVAL_F,
            'filas' => $evaluaciones ?? [['EV-1', 'BRP', '901', '2026', 'BRP Demo', '7', '']],
        ],
        'Ciudades' => [
            'encabezado' => ['cod_municipio', 'Municipio', 'Tipo_municipio', 'Cod_departamento', 'Departamento'],
            'filas' => [
                ['11001', 'BOGOTÁ. D.C.', 'Municipio', '11', 'BOGOTÁ'],
                ['5001', 'MEDELLÍN', 'Municipio', '5', 'ANTIOQUIA'],
            ],
        ],
    ]);
}

/** IDs de un CSV con BOM, en orden. */
function idsDelCsv(string $csv): array
{
    $lineas = array_values(array_filter(explode("\r\n", $csv), static fn(string $l): bool => trim($l) !== ''));
    array_shift($lineas); // encabezado
    $ids = [];
    foreach ($lineas as $linea) {
        $ids[] = substr($linea, 1, strpos($linea, '","') - 1);
    }
    return $ids;
}

/** Filas del CSV como mapas encabezado → valor (sin el BOM). */
function filasDelCsv(string $csv): array
{
    $lineas = array_values(array_filter(explode("\r\n", $csv), static fn(string $l): bool => trim($l) !== ''));
    $lineas[0] = str_replace("\xEF\xBB\xBF", '', $lineas[0]);
    $encabezado = str_getcsv($lineas[0], ',', '"', '');
    $filas = [];
    foreach (array_slice($lineas, 1) as $linea) {
        $valores = str_getcsv($linea, ',', '"', '');
        $filas[] = array_combine($encabezado, $valores) ?: [];
    }
    return $filas;
}

Prueba::grupo('el CSV de faltantes');

$servicio = new CoverageService(conexionFaltantes());
$csv = $servicio->faltantesCsv('EV-1');

Prueba::afirmar(str_starts_with($csv, "\xEF\xBB\xBF"), 'arranca con BOM UTF-8 (Excel lo abre bien)');
Prueba::igual(
    '"id","cedula","nombre_completo","entidad","ciudad","region","area_1","area_2","area_3","area_4","cargo","forma"',
    trim(str_replace("\xEF\xBB\xBF", '', explode("\r\n", $csv)[0] ?? '')),
    'el encabezado trae cédula y nombre completo (nombres y apellidos) además de cargo y áreas'
);
Prueba::igual(
    ['EV-1-1001', 'EV-1-1002', 'EV-1-1003', 'EV-1-1004'],
    idsDelCsv($csv),
    'trae a los activos sin asistencia y a nadie más (ni el que ya asistió, ni el inactivo)'
);

Prueba::grupo('el CSV de faltantes trae los datos de la persona');

$filas = filasDelCsv($csv);
$primera = $filas[0] ?? [];
Prueba::igual('1001', $primera['cedula'] ?? null, 'cédula');
Prueba::igual('ANA MARIA PEREZ', $primera['nombre_completo'] ?? null, 'nombre completo (nombres y apellidos)');
Prueba::igual('CARGO 1', $primera['cargo'] ?? null, 'cargo');
Prueba::igual('Vicepresidencia Comercial', $primera['area_1'] ?? null, 'área 1');
Prueba::igual('Comercialización', $primera['area_2'] ?? null, 'área 2');
Prueba::igual('Área 3 A1', $primera['area_3'] ?? null, 'área 3');
Prueba::igual('Área 4 A1', $primera['area_4'] ?? null, 'área 4');
Prueba::igual('11001', $primera['ciudad'] ?? null, 'ciudad');

Prueba::grupo('el filtro por grupo no se rompe');

$porGrupo = $servicio->faltantesCsv('EV-1', ['dimension' => 'Area_1', 'grupo' => 'Vicepresidencia Comercial']);
Prueba::igual(['EV-1-1001', 'EV-1-1002'], idsDelCsv($porGrupo), 'filtra por el grupo de la dimensión');

$porGrupoRiesgos = $servicio->faltantesCsv('EV-1', ['dimension' => 'Area_1', 'grupo' => 'VP de Riesgos']);
Prueba::igual(['EV-1-1003', 'EV-1-1004'], idsDelCsv($porGrupoRiesgos), 'otro grupo trae a los suyos');

Prueba::grupo('"(Sin ciudad)" trae a los que no tienen ciudad');

$sinCiudad = $servicio->faltantesCsv('EV-1', ['ciudad' => '(Sin ciudad)']);
Prueba::igual(['EV-1-1004'], idsDelCsv($sinCiudad), 'solo los que no tienen ciudad, no todos los faltantes');

Prueba::grupo('filtro por ciudad');

$bogota = $servicio->faltantesCsv('EV-1', ['ciudad' => '11001']);
Prueba::igual(['EV-1-1001', 'EV-1-1003'], idsDelCsv($bogota), 'por código de municipio');

Prueba::grupo('la meta de la evaluación es la de la hoja o nada');

$conMeta = (new EvaluacionesService(conexionFaltantes([['EV-1', 'BRP', '901', '2026', 'BRP Demo', '7', '0.8']])))->listar();
Prueba::cerca(80.0, $conMeta[0]['meta'] ?? null, 0.001, '"0.8" es 80 %');

$conPorcentaje = (new EvaluacionesService(conexionFaltantes([['EV-1', 'BRP', '901', '2026', 'BRP Demo', '7', '85%']])))->listar();
Prueba::cerca(85.0, $conPorcentaje[0]['meta'] ?? null, 0.001, '"85%" es 85');

$sinMeta = (new EvaluacionesService(conexionFaltantes([['EV-1', 'BRP', '901', '2026', 'BRP Demo', '7', '']])))->listar();
Prueba::nulo($sinMeta[0]['meta'], 'celda vacía: meta null, no un 80 inventado');

Prueba::cerrar();
