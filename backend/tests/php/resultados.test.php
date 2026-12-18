<?php
/**
 * ResultadosService — la pestaña 2 (gauges) de la PWA.
 *
 * Lo que se verifica acá:
 *  - El puntaje y el nivel salen de las columnas de PUNTAJE TOTAL de cada
 *    dimensión y forma, resueltas por texto de encabezado (nunca por posición).
 *  - El nivel se normaliza a la escala canónica de 6; el dato manda.
 *  - Fuera del rango del baremo NO se clampa: fueraDeRango=true y nivel=null.
 *  - Cada puntaje viaja con su baremo (límites y etiquetas) para la leyenda.
 *  - Maestra y cobertura se CALCULAN (las columnas EP/ER vienen vacías):
 *    maestra = empleados activos de la evaluación en el grupo.
 *
 *   php tests/php/resultados.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\ResultadosService;

const ENCABEZADOS_RESULTADOS = [
    'Extra', // columna corrida a propósito: nada se lee por posición
    'Descripcion',
    'Numero de participantes Forma A',
    'Numero de participantes Forma B',
    'PUNTAJE TOTAL del cuestionario de factores de riesgo psicosocial intralaboral - Forma A (puntaje transformado)',
    'PUNTAJE TOTAL del cuestionario de factores de riesgo psicosocial intralaboral - Forma A (nivel de riesgo)',
    'Puntaje total evaluación de estrés Forma A (puntaje transformado)',
    'Puntaje total evaluación de estrés Forma A (nivel de riesgo)',
    'PUNTAJE TOTAL del cuestionario de factores de riesgo psicosocial intralaboral - Forma B (puntaje transformado)',
    'PUNTAJE TOTAL del cuestionario de factores de riesgo psicosocial intralaboral - Forma B (nivel de riesgo)',
    'Puntaje total evaluación de estrés Forma B (puntaje transformado)',
    'Puntaje total evaluación de estrés Forma B (nivel de riesgo)',
    'PUNTAJE TOTAL del cuestionario de factores de riesgo psicosocial extralaboral Forma A (puntaje transformado)',
    'PUNTAJE TOTAL del cuestionario de factores de riesgo psicosocial extralaboral Forma A (nivel de riesgo)',
    'PUNTAJE TOTAL del cuestionario de factores de riesgo psicosocial extralaboral Forma B (puntaje transformado)',
    'PUNTAJE TOTAL del cuestionario de factores de riesgo psicosocial extralaboral Forma B (nivel de riesgo)',
    "Maestra\n",
    'Grupo Ocupacional',
    'Cobertura',
];

/** fila: [extra, descripcion, partA, partB, intraA, intraAnivel, estresA, estresAnivel, intraB, intraBnivel, estresB, estresBnivel, extraA, extraAnivel, extraB, extraBnivel, maestraVacia, dimension, coberturaVacia] */
function conexionResultados(array $filasResultados): ConexionEnMemoria
{
    return new ConexionEnMemoria([
        'Empleados' => [
            'encabezado' => ['id', 'Estado', 'Entidad', 'Area_1', 'Ciudad', 'Region'],
            'filas' => [
                ['EV-A-1', '1', 'AvVillas', 'Vicepresidencia Comercial', 'BOGOTA', 'Norte'],
                ['EV-A-2', '1', 'AvVillas', 'Vicepresidencia Comercial', 'BOGOTA', 'Norte'],
                ['EV-A-3', '1', 'AvVillas', 'VP de Riesgos', 'MEDELLIN', 'Sur'],
                // Inactivo: nunca entra en la maestra.
                ['EV-A-4', '2', 'AvVillas', 'Vicepresidencia Comercial', 'BOGOTA', 'Norte'],
                // Otra evaluación: no se mezcla.
                ['EV-B-1', '1', 'Otra', 'Vicepresidencia Comercial', 'BOGOTA', 'Norte'],
            ],
        ],
        'resultados' => [
            'encabezado' => ENCABEZADOS_RESULTADOS,
            'filas' => $filasResultados,
        ],
    ]);
}

$FILAS = [
    ['x', 'General', '2', '1', '28,5', 'Riesgo Medio', '5.2', 'Sin riesgo o riesgo despreciable', '150', 'Riesgo Alto', '', '', '20.0', 'RIESGO MUY ALTO', '33.3', 'critico', '', 'Entidad', ''],
    ['x', 'Vicepresidencia Comercial', '1', '1', '10', 'Riesgo Bajo', '', '', '', '', '', '', '', '', '', '', '', 'Area_1', ''],
    ['x', 'VP de Riesgos', '0', '1', '', '', '', '', '', '', '', '', '', '', '', '', '', 'Area_1', ''],
    ['x', 'Directivo', '1', '0', '', '', '', '', '', '', '', '', '', '', '', '', '', 'NivelX', ''],
];

/** Valor de una clave o un centinela: `??` no sirve para esperar null. */
function valor(array $arr, string $clave)
{
    return array_key_exists($clave, $arr) ? $arr[$clave] : 'x';
}

Prueba::grupo('fila General: participantes, maestra calculada y gauges');

$servicio = new ResultadosService(conexionResultados($FILAS));
$todo = $servicio->consultar('EV-A');

Prueba::igual('EV-A', $todo['evaluacion'] ?? null, 'devuelve la evaluación pedida');
Prueba::afirmar(in_array('Entidad', $todo['dimensiones'] ?? [], true), 'las dimensiones salen de la columna Grupo Ocupacional');
Prueba::igual(4, count($todo['filas'] ?? []), 'sin filtros devuelve todas las filas tabuladas');

$general = null;
foreach ($todo['filas'] as $fila) {
    if (($fila['grupo'] ?? '') === 'General') {
        $general = $fila;
    }
}
Prueba::afirmar($general !== null, 'la fila General está');
Prueba::igual(2, $general['participantesA'] ?? null, 'participantes Forma A');
Prueba::igual(1, $general['participantesB'] ?? null, 'participantes Forma B');
Prueba::igual(3, $general['aplicadas'] ?? null, 'aplicadas = A + B');
Prueba::igual(3, $general['maestra'] ?? null, 'maestra General = activos de la evaluación (inactivos y otra evaluación quedan fuera)');
Prueba::cerca(100.0, $general['cobertura'] ?? null, 0.001, 'cobertura = 100 × aplicadas / maestra');

Prueba::cerca(28.5, $general['gauges']['intralaboralA']['puntaje'] ?? null, 0.001, 'puntaje intralaboral A con coma decimal');
Prueba::igual('MEDIO', $general['gauges']['intralaboralA']['nivel'] ?? null, 'el nivel viene del dato, normalizado');
Prueba::igual(false, $general['gauges']['intralaboralA']['fueraDeRango'] ?? null, 'dentro del baremo no se marca fuera de rango');
Prueba::igual('MUY_BAJO', $general['gauges']['estresA']['nivel'] ?? null, '"Sin riesgo o riesgo despreciable" es MUY_BAJO');
Prueba::igual('MUY_ALTO', $general['gauges']['extralaboralA']['nivel'] ?? null, '"RIESGO MUY ALTO" no se degrada a ALTO');
Prueba::igual('CRITICO', $general['gauges']['extralaboralB']['nivel'] ?? null, '"critico" sin acento también normaliza');

Prueba::grupo('fuera del baremo no se clampa en silencio');

Prueba::igual(true, $general['gauges']['intralaboralB']['fueraDeRango'] ?? null, 'puntaje 150 supera el tope del baremo: fueraDeRango');
Prueba::nulo(valor($general['gauges']['intralaboralB'] ?? [], 'nivel'), 'y el nivel se anula aunque el dato diga "Riesgo Alto"');
Prueba::cerca(150.0, $general['gauges']['intralaboralB']['puntaje'] ?? null, 0.001, 'el puntaje se devuelve tal cual, sin clampear');

Prueba::grupo('el baremo viaja con cada puntaje');

Prueba::igual(
    [7.8, 12.6, 17.7, 25.0, 100.0],
    $general['gauges']['estresA']['baremo']['limites'] ?? null,
    'estrés A lleva sus límites oficiales (mismos que baremos.mjs)'
);
Prueba::igual(
    'res2764',
    $general['gauges']['estresA']['baremo']['fuente'] ?? null,
    'y la procedencia del baremo viaja con el puntaje'
);
Prueba::igual(
    5,
    count($general['gauges']['estresA']['baremo']['etiquetas'] ?? []),
    'y las etiquetas de sus bandas para la leyenda'
);
Prueba::igual(
    [19.7, 25.8, 31.5, 38.0, 100.0],
    $general['gauges']['intralaboralA']['baremo']['limites'] ?? null,
    'intralaboral A lleva los cortes de la tabla 33 del manual general'
);
Prueba::igual(
    [20.6, 26.0, 31.2, 38.7, 100.0],
    $general['gauges']['intralaboralB']['baremo']['limites'] ?? null,
    'e intralaboral B los suyos'
);
Prueba::igual(
    [11.3, 16.9, 22.6, 29.0, 100.0],
    $general['gauges']['extralaboralA']['baremo']['limites'] ?? null,
    'el extralaboral tiene cinco bandas: una por nivel ocupacional'
);
Prueba::igual(
    [12.9, 17.7, 24.2, 32.3, 100.0],
    $general['gauges']['extralaboralB']['baremo']['limites'] ?? null,
    'y la forma B tiene los cortes de los auxiliares y operarios'
);
Prueba::igual(
    5,
    count($general['gauges']['extralaboralA']['baremo']['etiquetas'] ?? []),
    'con sus cinco etiquetas'
);

Prueba::grupo('puntaje vacío es sin dato, no cero');

Prueba::nulo(valor($general['gauges']['estresB'] ?? [], 'puntaje'), 'estrés B sin puntaje: null');
Prueba::nulo(valor($general['gauges']['estresB'] ?? [], 'nivel'), 'y nivel null');
Prueba::igual(false, $general['gauges']['estresB']['fueraDeRango'] ?? null, 'sin dato no es fuera de rango');

Prueba::grupo('maestra por grupo y dimensión desconocida');

$porGrupo = [];
foreach ($todo['filas'] as $fila) {
    $porGrupo[$fila['grupo']] = $fila;
}
Prueba::igual(2, $porGrupo['Vicepresidencia Comercial']['maestra'] ?? null, 'la maestra de Área_1 cuenta solo activos de esa área');
Prueba::igual(1, $porGrupo['VP de Riesgos']['maestra'] ?? null, 'VP de Riesgos tiene 1 activo');
Prueba::cerca(100.0, $porGrupo['VP de Riesgos']['cobertura'] ?? null, 0.001, 'cobertura por grupo = aplicadas del grupo / su maestra');
Prueba::nulo(valor($porGrupo['Directivo'] ?? [], 'maestra'), 'dimensión desconocida: maestra null, nunca estimada');
Prueba::nulo(valor($porGrupo['Directivo'] ?? [], 'cobertura'), 'y cobertura null');

Prueba::grupo('filtros por dimensión y grupo');

$soloEntidad = $servicio->consultar('EV-A', 'Entidad', 'General');
Prueba::igual(1, count($soloEntidad['filas']), 'dimensión + grupo exactos devuelven una fila');

$area1 = $servicio->consultar('EV-A', 'area_1');
Prueba::igual(2, count($area1['filas']), 'la dimensión se compara normalizada');
Prueba::igual(
    ['Vicepresidencia Comercial', 'VP de Riesgos'],
    array_column($area1['filas'], 'grupo'),
    'solo las filas de esa dimensión'
);

$una = $servicio->consultar('EV-A', null, 'vicepresidencia comercial');
Prueba::igual(1, count($una['filas']), 'el grupo se compara sin importar mayúsculas');
Prueba::igual('Vicepresidencia Comercial', $una['filas'][0]['grupo'] ?? null, 'y devuelve la etiqueta real del dato');

Prueba::grupo('sin tabulación todavía');

$sinDatos = (new ResultadosService(conexionResultados([])))->consultar('EV-A');
Prueba::igual([], $sinDatos['filas'], 'sin filas en resultados no hay filas que mostrar');
Prueba::afirmar(
    str_contains(implode(' ', $sinDatos['notas'] ?? []), 'Sin datos de tabulación'),
    'y la nota lo dice, en vez de romper'
);

Prueba::grupo('tabulación de otra evaluación no produce cobertura imposible');

$ajena = $servicio->consultar('EV-B');
$generalAjena = null;
foreach ($ajena['filas'] as $fila) {
    if (($fila['grupo'] ?? '') === 'General') {
        $generalAjena = $fila;
    }
}
Prueba::igual(1, $generalAjena['maestra'] ?? null, 'la maestra de EV-B es su único activo');
Prueba::nulo(valor($generalAjena ?? [], 'cobertura'), '3 aplicadas sobre 1 de maestra no dan un porcentaje: cobertura null');
Prueba::afirmar(
    str_contains(implode(' ', $ajena['notas'] ?? []), 'corresponde a otra evaluación'),
    'y la nota dice que la tabulación es de otra evaluación'
);

/**
 * Misma historia, pero con la dimensión COMO VIENE EN LA HOJA: "Area 1" (con
 * espacio y mayúscula). La hoja de empleados la llama "Area_1": si el servicio
 * no traduce una forma en la otra, la maestra del grupo sale "Sin dato".
 */
function conexionResultadosConEspacio(): ConexionEnMemoria
{
    return new ConexionEnMemoria([
        'Empleados' => [
            'encabezado' => ['id', 'Estado', 'Entidad', 'Area_1', 'Ciudad', 'Region'],
            'filas' => [
                ['EV-A-1', '1', 'AvVillas', 'Gerencia de Tecnologia', 'BOGOTA', 'Norte'],
                ['EV-A-2', '1', 'AvVillas', 'Gerencia de Tecnologia', 'BOGOTA', 'Norte'],
                // Inactivo del mismo grupo: cuenta como inactivo, no como maestra.
                ['EV-A-3', '2', 'AvVillas', 'Gerencia de Tecnologia', 'BOGOTA', 'Norte'],
            ],
        ],
        'resultados' => [
            'encabezado' => ENCABEZADOS_RESULTADOS,
            'filas' => [
                // Fila: [extra, descripcion, partA, partB, ... , dimension, coberturaVacia]
                ['x', 'General', '2', '1', '', '', '', '', '', '', '', '', '', '', '', '', '', 'Entidad', ''],
                ['x', 'Gerencia de Tecnologia', '1', '1', '', '', '', '', '', '', '', '', '', '', '', '', '', 'Area 1', ''],
            ],
        ],
    ]);
}

Prueba::grupo('el filtro de entidad no deja la tabulación sin grupos');

/*
 * La hoja `resultados` NO tiene columna de entidad (149 columnas: Descripcion,
 * participantes, gauges, Maestra, Grupo Ocupacional, Cobertura, Evaluacion_id).
 * Por eso el filtro de entidad no puede descartar filas: la fila "General" de
 * la dimension "Entidad" es el total de la evaluacion, no el de una entidad.
 */
$porEntidad = $servicio->consultar('EV-A', null, null, 'AvVillas');
Prueba::igual(4, count($porEntidad['filas']), 'con la entidad filtrada siguen las 4 filas tabuladas');

$generalEntidad = null;
foreach ($porEntidad['filas'] as $fila) {
    if (($fila['grupo'] ?? '') === 'General') {
        $generalEntidad = $fila;
    }
}
Prueba::afirmar($generalEntidad !== null, 'la fila General (dimension Entidad) no se borra');
Prueba::igual(3, $generalEntidad['maestra'] ?? null, 'y su maestra son los activos de la entidad filtrada');
Prueba::igual(1, $generalEntidad['inactivos'] ?? null, 'con los inactivos de esa entidad');

$gruposEntidad = [];
foreach ($porEntidad['filas'] as $fila) {
    if (($fila['dimension'] ?? '') === 'Area_1') {
        $gruposEntidad[$fila['grupo']] = $fila;
    }
}
Prueba::afirmar(isset($gruposEntidad['Vicepresidencia Comercial']), 'y los grupos de area siguen disponibles');
Prueba::igual(2, $gruposEntidad['Vicepresidencia Comercial']['maestra'] ?? null, 'con la maestra del grupo');

/**
 * Dimensión por ciudad: la tabulación escribe el nombre ("MEDELLÍN -
 * ANTIOQUIA") y la hoja de empleados el código ("5001"). Sin el cruce, la
 * población del grupo quedaría en "Sin dato".
 */
function conexionResultadosPorCiudad(): ConexionEnMemoria
{
    $encabezado = [...ENCABEZADOS_RESULTADOS, 'Evaluacion_id'];
    return new ConexionEnMemoria([
        'Empleados' => [
            'encabezado' => ['id', 'Estado', 'Entidad', 'Area_1', 'Ciudad'],
            'filas' => [
                ['EV-A-1', '1', 'AvVillas', 'Grupo', '5001'],
                ['EV-A-2', '1', 'AvVillas', 'Grupo', '5001'],
                ['EV-A-3', '2', 'AvVillas', 'Grupo', '5001'],
                ['EV-A-4', '1', 'AvVillas', 'Grupo', '11001'],
            ],
        ],
        'Ciudades' => [
            'encabezado' => ['cod_municipio', 'Municipio', 'Tipo_municipio', 'Cod_departamento', 'Departamento'],
            'filas' => [
                ['5001', 'MEDELLÍN', 'Municipio', '5', 'ANTIOQUIA'],
                // Con punto: la tabulación escribe "BOGOTÁ D.C".
                ['11001', 'BOGOTÁ. D.C.', 'Municipio', '11', 'BOGOTÁ. D.C.'],
            ],
        ],
        'resultados' => [
            'encabezado' => $encabezado,
            'filas' => [
                ['x', 'MEDELLÍN - ANTIOQUIA', '1', '1', '', '', '', '', '', '', '', '', '', '', '', '', '', 'Municipio', '', 'EV-A'],
            ],
        ],
    ]);
}

/**
 * El nombre de la ciudad escrito distinto: la hoja de ciudades pone
 * "BOGOTÁ. D.C." y la tabulación "BOGOTÁ D.C".
 */
function conexionResultadosPorCiudadBogota(): ConexionEnMemoria
{
    $encabezado = [...ENCABEZADOS_RESULTADOS, 'Evaluacion_id'];
    return new ConexionEnMemoria([
        'Empleados' => [
            'encabezado' => ['id', 'Estado', 'Entidad', 'Area_1', 'Ciudad'],
            'filas' => [
                ['EV-A-1', '1', 'AvVillas', 'Grupo', '11001'],
                ['EV-A-2', '1', 'AvVillas', 'Grupo', '11001'],
                ['EV-A-3', '1', 'AvVillas', 'Grupo', '5001'],
            ],
        ],
        'Ciudades' => [
            'encabezado' => ['cod_municipio', 'Municipio', 'Tipo_municipio', 'Cod_departamento', 'Departamento'],
            'filas' => [
                ['5001', 'MEDELLÍN', 'Municipio', '5', 'ANTIOQUIA'],
                ['11001', 'BOGOTÁ. D.C.', 'Municipio', '11', 'BOGOTÁ. D.C.'],
            ],
        ],
        'resultados' => [
            'encabezado' => $encabezado,
            'filas' => [
                ['x', 'BOGOTÁ D.C', '1', '1', '', '', '', '', '', '', '', '', '', '', '', '', '', 'Municipio', '', 'EV-A'],
            ],
        ],
    ]);
}

/**
 * Tabulación con la columna `Evaluacion_id` (la hoja real la tiene) y dos
 * evaluaciones de la misma entidad: el filtro de entidad se resuelve por el
 * join evaluación → entidad y cada fila cuenta los empleados de SU evaluación.
 */
function conexionResultadosPorEntidad(): ConexionEnMemoria
{
    $encabezado = [...ENCABEZADOS_RESULTADOS, 'Evaluacion_id'];
    return new ConexionEnMemoria([
        'Empleados' => [
            'encabezado' => ['id', 'Estado', 'Entidad', 'Area_1'],
            'filas' => [
                ['EV-A-1', '1', 'AvVillas', 'Vicepresidencia Comercial'],
                ['EV-A-2', '1', 'AvVillas', 'Vicepresidencia Comercial'],
                ['EV-B-1', '1', 'AvVillas', 'Gerencia de Tecnologia'],
                ['EV-B-2', '1', 'AvVillas', 'Gerencia de Tecnologia'],
                ['EV-B-3', '1', 'AvVillas', 'Gerencia de Tecnologia'],
                // Otra entidad: el filtro por join la descarta.
                ['EV-C-1', '1', 'Otra', 'Vicepresidencia Comercial'],
            ],
        ],
        'resultados' => [
            'encabezado' => $encabezado,
            'filas' => [
                ['x', 'Vicepresidencia Comercial', '1', '1', '', '', '', '', '', '', '', '', '', '', '', '', '', 'Area 1', '', 'EV-A'],
                ['x', 'Gerencia de Tecnologia', '2', '1', '', '', '', '', '', '', '', '', '', '', '', '', '', 'Area 1', '', 'EV-B'],
                ['x', 'Vicepresidencia Comercial', '1', '1', '', '', '', '', '', '', '', '', '', '', '', '', '', 'Area 1', '', 'EV-C'],
            ],
        ],
    ]);
}

Prueba::grupo('el filtro de entidad se resuelve por el join evaluación → entidad');

$svcJoin = new ResultadosService(conexionResultadosPorEntidad());
$porEntidad = $svcJoin->consultar('EV-A', null, null, 'AvVillas');

Prueba::igual(2, count($porEntidad['filas']), 'solo las filas de la entidad filtrada (la de otra entidad se va)');

$gruposJoin = [];
foreach ($porEntidad['filas'] as $fila) {
    $gruposJoin[$fila['grupo']] = $fila;
}
Prueba::igual('EV-A', $gruposJoin['Vicepresidencia Comercial']['evaluacion'] ?? null, 'cada fila viaja con su evaluación');
Prueba::igual('AvVillas', $gruposJoin['Vicepresidencia Comercial']['entidad'] ?? null, 'y con su entidad (el join)');
Prueba::igual(2, $gruposJoin['Vicepresidencia Comercial']['maestra'] ?? null, 'la primera fila cuenta los activos de SU evaluación');
Prueba::igual(3, $gruposJoin['Gerencia de Tecnologia']['maestra'] ?? null, 'la segunda fila, los de la suya (no los de la pedida)');
Prueba::igual(
    100.0,
    $gruposJoin['Gerencia de Tecnologia']['cobertura'] ?? null,
    'y la cobertura sale de esa misma maestra (3 aplicadas / 3 activos de su evaluación)'
);

Prueba::grupo('la dimensión "Municipio" cruza el código de la hoja con el nombre de la tabulación');

$svcCiudad = new ResultadosService(conexionResultadosPorCiudad());
$ciudad = $svcCiudad->consultar('EV-A');
$filaCiudad = null;
foreach ($ciudad['filas'] as $fila) {
    if (($fila['grupo'] ?? '') === 'MEDELLÍN - ANTIOQUIA') {
        $filaCiudad = $fila;
    }
}
Prueba::afirmar($filaCiudad !== null, 'la fila del municipio está');
Prueba::igual(2, $filaCiudad['maestra'] ?? null, 'la cuenta a los empleados con ese código de ciudad (la hoja trae el código)');
Prueba::igual(1, $filaCiudad['inactivos'] ?? null, 'y los inactivos del mismo grupo');

Prueba::grupo('el nombre de la ciudad se reconoce aunque se escriba distinto ("BOGOTÁ D.C" vs "BOGOTÁ. D.C.")');

$svcCiudadBogota = new ResultadosService(conexionResultadosPorCiudadBogota());
$bogota = $svcCiudadBogota->consultar('EV-A');
$filaBogota = null;
foreach ($bogota['filas'] as $fila) {
    if (($fila['grupo'] ?? '') === 'BOGOTÁ D.C') {
        $filaBogota = $fila;
    }
}
Prueba::afirmar($filaBogota !== null, 'la fila está');
Prueba::igual(2, $filaBogota['maestra'] ?? null, 'y cuenta a los empleados de ese código (11001)');

Prueba::grupo('la dimensión de la hoja ("Area 1") encuentra su campo en Empleados');
$conEspacio = new ResultadosService(conexionResultadosConEspacio());
$resEspacio = $conEspacio->consultar('EV-A');

$filaGrupo = null;
foreach ($resEspacio['filas'] as $fila) {
    if (($fila['grupo'] ?? '') === 'Gerencia de Tecnologia') {
        $filaGrupo = $fila;
    }
}
Prueba::afirmar($filaGrupo !== null, 'la fila del grupo está');
Prueba::igual(2, $filaGrupo['maestra'] ?? null, 'la maestra sale de los empleados del grupo (2 activos)');
Prueba::igual(1, $filaGrupo['inactivos'] ?? null, 'y los inactivos del grupo se cuentan aparte');
Prueba::cerca(100.0, $filaGrupo['cobertura'] ?? null, 0.001, 'la cobertura = aplicadas del grupo / su maestra');

Prueba::cerrar();
