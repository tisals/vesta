<?php
/**
 * Fórmulas de cobertura, normalizaciones y agrupamiento.
 *
 * El fixture reproduce la aritmética de control de AvVillas (evaluación
 * 8f90ad9f) que está en odd/tasks/asistencia-pwa-lectura.md:
 *   padrón 3426 · activos 3169 · asistencias distintas 2761 · cobertura ~80,6 % (maestra total)
 *
 * Run: php tests/php/cobertura.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\CoverageService;

const EVALUACION = '8f90ad9f';
const ENTIDAD = 'AVAL VALOR COMPARTIDO S.A';

/** Encabezado real de la pestaña Empleados (verificado contra la hoja). */
const ENC_EMPLEADOS = [
    'id', 'Cedula', 'Tipo_Doc', 'Nombre_completo', 'Nombre_1', 'Nombre_2', 'Apellido_1', 'Apellido_2',
    'Fecha_Ing', 'Desc_Cargo', 'Entidad', 'Area_1', 'Area_2', 'Area_3', 'Area_4', 'Region', 'Ciudad',
    'Forma', 'Observaciones', 'evaluacion_id', 'Correo_Corporativo', 'Fecha_evaluacion', 'Foto',
    'created_at', 'updated_at', 'Tel', 'Sede', 'Estado',
];

/** Encabezado real de la pestaña Asistencias (verificado contra la hoja). */
const ENC_ASISTENCIAS = [
    'id', 'Id_empleado', 'datetime', 'forma_aplicada', 'Observaciones', 'Id_programacion',
    'tipo_asistencia', 'estado', 'Lista_asistencia', 'Diligencia', 'motivo', 'firma', 'created_at',
];

const ENC_CIUDADES = [
    'cod_municipio', 'Municipio', 'Tipo_municipio', 'Cod_departamento', 'Departamento',
    'Longitud', 'Latitud', 'created_at', 'updated_at',
];

/**
 * Encabezado de `resultados` con el contrato del owner: la dimensión vive en
 * `EQ: Grupo ocupacional`, la etiqueta del grupo en `descripcion`, y `Area`
 * existe pero viene vacía y NO es fuente de nada.
 */
const ENC_RESULTADOS = [
    'descripcion',
    'Numero de participantes Forma A',
    'Numero de participantes Forma B',
    'Area',
    'Maestra',
    'EQ: Grupo ocupacional',
    'Cobertura',
];

/**
 * Fixture de AvVillas: 3426 filas de Empleados (3169 activas, 257 inactivas)
 * y las filas de Asistencias que dan 2761 empleados distintos con estado 20.
 * La maestra total (Asistencia/Cobertura) son las 3426 filas.
 */
function fixtureAvVillas(array $resultados = null): ConexionEnMemoria
{
    $ciudades = ['11001', '5001', '8001', 'BOGOTA', '', 'null'];
    $areas1 = ['Vicepresidencia Comercial', 'Vicepresidencia Financiera'];
    /*
     * Area_2 se mueve con un índice INDEPENDIENTE de Area_1. Si ambos usaran
     * $i % 2, cada Area_1 traería siempre el mismo Area_2 y el caso "el mismo
     * Area_2 bajo dos Area_1 distintas" no existiría en el fixture.
     */
    $areas2 = ['Comercialización', 'Riesgos'];
    $filasEmpleados = [];
    $idsActivos = [];

    for ($i = 0; $i < 3426; $i++) {
        $activo = $i < 3169;
        $cedula = (string)(1000000 + $i);
        $id = EVALUACION . '-' . $cedula;
        $filasEmpleados[] = [
            $id,
            $cedula,
            '16',
            'NOMBRE ' . $i . ' APELLIDO ' . $i,
            'NOMBRE', '', 'APELLIDO', '',
            '1/1/2020',
            'CARGO ' . ($i % 7),
            ENTIDAD,
            $areas1[$i % 2],
            $areas2[intdiv($i, 2) % 2],
            '',
            '',
            ($i % 5 === 0) ? 'Antioquia' : '',
            $ciudades[$i % 6],
            ($i % 2 === 0) ? 'A' : 'B',
            '',
            EVALUACION,
            'correo' . $i . '@ejemplo.com',
            '24/10/2025 7:49:51',
            'foto' . $i . '.png',
            '24/10/2025 7:49',
            '24/10/2025 7:49',
            '300' . $i,
            'sede' . ($i % 3),
            $activo ? '1' : '2',
        ];
        if ($activo) {
            $idsActivos[] = $id;
        }
    }

    $filasAsistencias = [];
    $dias = ['18/08/2026 8:30', '28/08/2026 8:30', '01/09/2026 11:00', '02/09/2026 8:30', '07/09/2026 14:00'];
    // 2741 empleados activos distintos con estado 20 (Aplicó).
    for ($i = 0; $i < 2741; $i++) {
        $filasAsistencias[] = [
            'a' . $i, $idsActivos[$i], $dias[$i % 5], ($i % 2 === 0) ? 'A' : 'B', '', 'p' . ($i % 9),
            '23', '20', '', 'TRUE', '', '', '18/08/2026 9:00',
        ];
    }
    // 40 duplicados del mismo día: no deben inflar el conteo distinto.
    for ($i = 0; $i < 40; $i++) {
        $filasAsistencias[] = [
            'dup' . $i, $idsActivos[$i], $dias[$i % 5], 'A', '', 'p' . $i, '23', '20', '', 'TRUE', '', '', '18/08/2026 9:05',
        ];
    }
    // 30 con estado 21 (No aplicó): no cuentan como asistencia.
    for ($i = 0; $i < 30; $i++) {
        $filasAsistencias[] = [
            'na' . $i, $idsActivos[2800 + $i], $dias[$i % 5], 'B', '', 'p' . $i, '23', '21', '', 'FALSE', '', '', '18/08/2026 9:10',
        ];
    }
    // 20 de empleados INACTIVOS: no entran en la cobertura de asistencia.
    for ($i = 0; $i < 20; $i++) {
        $filasAsistencias[] = [
            'in' . $i, EVALUACION . '-' . (string)(1000000 + 3200 + $i), $dias[$i % 5], 'A', '', 'p' . $i, '23', '20', '', 'TRUE', '', '', '18/08/2026 9:15',
        ];
    }
    // 5 de OTRA evaluación: no deben entrar.
    for ($i = 0; $i < 5; $i++) {
        $filasAsistencias[] = [
            'ot' . $i, 'OTRAEVAL-' . (string)(9000 + $i), '19/01/2026 9:15', 'A', '', 'p' . $i, '23', '20', '', 'TRUE', '', '', '19/01/2026 9:20',
        ];
    }

    $filasCiudades = [
        ['5001', 'MEDELLÍN', 'Municipio', '5', 'ANTIOQUIA', '-755', '62', '24/09/2025 23:06:11', '24/09/2025 23:06:11'],
        ['8001', 'BARRANQUILLA', 'Municipio', '8', 'ATLÁNTICO', '-748', '109', '24/09/2025 23:06:11', '24/09/2025 23:06:11'],
        ['11001', 'BOGOTÁ. D.C.', 'Municipio', '11', 'BOGOTÁ. D.C.', '-741', '46', '24/09/2025 23:06:11', '24/09/2025 23:06:11'],
    ];

    $filasResultados = $resultados ?? [
        ['General', '724', '2099', '', '', 'Entidad', ''],
    ];

    return new ConexionEnMemoria([
        'Empleados' => ['encabezado' => ENC_EMPLEADOS, 'filas' => $filasEmpleados],
        'Asistencias' => ['encabezado' => ENC_ASISTENCIAS, 'filas' => $filasAsistencias],
        'Ciudades' => ['encabezado' => ENC_CIUDADES, 'filas' => $filasCiudades],
        'resultados' => ['encabezado' => ENC_RESULTADOS, 'filas' => $filasResultados],
    ]);
}

// --------------------------------------------------------------------------
Prueba::grupo('normalizaciones');

Prueba::igual('11001', CoverageService::normalizarCiudad('BOGOTA'), '"BOGOTA" se normaliza a 11001');
Prueba::igual('11001', CoverageService::normalizarCiudad(' bogota '), 'con espacios y minúsculas también');
Prueba::igual('11001', CoverageService::normalizarCiudad('BOGOTÁ'), 'la variante con tilde es el mismo municipio');
Prueba::nulo(CoverageService::normalizarCiudad(''), 'cadena vacía es (Sin ciudad)');
Prueba::nulo(CoverageService::normalizarCiudad('null'), '"null" textual es (Sin ciudad)');
Prueba::nulo(CoverageService::normalizarCiudad('NULL'), '"NULL" en mayúsculas también');
Prueba::nulo(CoverageService::normalizarCiudad(null), 'null de PHP es (Sin ciudad)');
Prueba::igual('5001', CoverageService::normalizarCiudad('5001'), '5001 = Medellín, sin cero inicial');
Prueba::igual('5001', CoverageService::normalizarCiudad('05001'), 'el cero inicial se saca');
Prueba::igual('8001', CoverageService::normalizarCiudad('8001'), '8001 = Barranquilla');
Prueba::igual('11001', CoverageService::normalizarCiudad('11001'), '11001 = Bogotá');
Prueba::nulo(CoverageService::normalizarCiudad('Antioquia'), 'un texto que no es código no se inventa como ciudad');

Prueba::igual('2026-01-19T09:15:00', CoverageService::fechaIso('19/01/2026 9:15'), 'dd/mm/yyyy hh:mm → ISO');
Prueba::igual('2025-10-24T07:49:00', CoverageService::fechaIso('24/10/2025 7:49'), 'hora de un dígito');
Prueba::igual('2025-10-24T07:49:51', CoverageService::fechaIso('24/10/2025 7:49:51'), 'con segundos');
/*
 * La hoja es dd/mm/yyyy (verificado: '24/10/2025 7:49:51'). '3/8/2020' es el
 * 3 de agosto, no el 8 de marzo: leerlo como mes/día rompería porDia, donde
 * '01/09/2026' tiene que ser el 1 de septiembre y no el 9 de enero.
 */
Prueba::igual('2020-08-03', CoverageService::fechaIso('3/8/2020'), 'sin hora, día y mes de un dígito');
Prueba::nulo(CoverageService::fechaIso(''), 'vacío no es fecha');
Prueba::nulo(CoverageService::fechaIso('no es fecha'), 'texto basura no es fecha');

Prueba::igual(
    ['evaluacion_id' => '8f90ad9f', 'nro' => '37746212'],
    CoverageService::idEmpleado('8f90ad9f-37746212'),
    'Id_empleado → (evaluacion_id, nro)'
);
Prueba::nulo(CoverageService::idEmpleado('sin-guion'), 'un id sin separador no se inventa');
Prueba::nulo(CoverageService::idEmpleado(''), 'vacío no es id');

// --------------------------------------------------------------------------
Prueba::grupo('clave de grupo (path)');

Prueba::igual(
    CoverageService::claveDeGrupo(['Comercialización']),
    CoverageService::claveDeGrupo(['Comercialización']),
    'el mismo path da la misma clave'
);
Prueba::afirmar(
    CoverageService::claveDeGrupo(['Vicepresidencia Comercial', 'Comercialización'])
        !== CoverageService::claveDeGrupo(['Vicepresidencia Financiera', 'Comercialización']),
    'Area_1 + Area_2 no colisionan aunque el Area_2 sea igual'
);
Prueba::afirmar(
    CoverageService::claveDeGrupo(['A › B']) !== CoverageService::claveDeGrupo(['A', 'B']),
    'un nombre que contiene el separador no colisiona con un path de dos niveles'
);

// --------------------------------------------------------------------------
Prueba::grupo('fórmulas de cobertura (fixture AvVillas)');

$servicio = new CoverageService(fixtureAvVillas());
$payload = $servicio->calcular(EVALUACION, []);

Prueba::igual(3426, $payload['padron']['filas'], 'padrón de la evaluación');
Prueba::igual(3169, $payload['padron']['activos'], 'padrón activo (Estado 1)');
Prueba::igual(3426, $payload['denominadores']['asistencia'], 'el denominador de asistencia es la maestra total');
Prueba::igual(2761, $payload['totales']['asistentes'], 'asistencias = COUNT(DISTINCT Id_empleado) con estado 20');
Prueba::cerca(80.6, $payload['cobertura']['asistencia'], 0.05, 'cobertura de asistencia 80,6 %');
Prueba::afirmar(
    $payload['cobertura']['asistencia'] >= 80.5 && $payload['cobertura']['asistencia'] <= 80.7,
    'cobertura de asistencia dentro del rango verificado 80,5-80,7 %'
);

// Lo que no se puede calcular con los datos disponibles va en null, con nota.
Prueba::nulo($payload['meta']['recibidos'], 'la meta del cliente no está en el Sheet');
Prueba::nulo($payload['meta']['retirados'], 'los retiros no están en el Sheet');
Prueba::nulo($payload['meta']['anuladas'], 'anuladas no están en el Sheet');
Prueba::nulo($payload['meta']['sinDiligencia'], 'sin diligenciar no está en el Sheet');
Prueba::nulo($payload['meta']['faltantes'], 'faltantes depende de la meta');
Prueba::nulo($payload['cobertura']['oficial'], 'cobertura oficial sin meta ni retiros');
Prueba::nulo($payload['cobertura']['bruta'], 'cobertura bruta sin meta');
Prueba::nulo($payload['denominadores']['oficial'], 'denominador oficial sin meta');
Prueba::afirmar(is_array($payload['notas']) && $payload['notas'] !== [], 'las notas explican los null');

$json = json_encode($payload, JSON_UNESCAPED_UNICODE);
Prueba::afirmar(!str_contains($json, '1000000'), 'la respuesta no lleva cédulas');
Prueba::afirmar(!str_contains($json, 'APELLIDO'), 'la respuesta no lleva nombres de empleados');
Prueba::afirmar(!str_contains($json, 'correo'), 'la respuesta no lleva correos');
Prueba::afirmar(!str_contains($json, 'foto'), 'la respuesta no lleva fotos');
Prueba::afirmar(!str_contains($json, 'Cedula'), 'la respuesta no lleva la columna Cedula');

// --------------------------------------------------------------------------
Prueba::grupo('porDia');

Prueba::igual(5, count($payload['porDia']), 'un punto por día de programación');
$sumaDias = 0;
foreach ($payload['porDia'] as $dia) {
    $sumaDias += $dia['conteo'];
    Prueba::afirmar(preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia['fecha']) === 1, 'fecha ISO de día: ' . $dia['fecha']);
}
Prueba::igual(2761, $sumaDias, 'cada empleado aparece una vez por día');
Prueba::igual('2026-08-18', $payload['porDia'][0]['fecha'], 'orden ascendente por fecha');

// --------------------------------------------------------------------------
Prueba::grupo('porMunicipio: una fila por ciudad, sin partirla por Forma');

$porCodigo = [];
foreach ($payload['porMunicipio'] as $fila) {
    $clave = (string)($fila['codigo'] ?? 'SIN');
    Prueba::afirmar(
        !isset($porCodigo[$clave]),
        'la ciudad ' . $clave . ' aparece una sola vez (la tabla no separa por Forma)'
    );
    Prueba::afirmar(
        !array_key_exists('forma', $fila),
        'la fila de la ciudad no viene partida por Forma'
    );
    $porCodigo[$clave] = $fila;
}
Prueba::afirmar(isset($porCodigo['11001']), 'BOGOTA y 11001 se funden en una sola fila');
Prueba::afirmar(isset($porCodigo['SIN']), 'las filas sin ciudad quedan con codigo null');
Prueba::igual('BOGOTÁ. D.C.', $porCodigo['11001']['nombre'], 'la etiqueta sale de Ciudades.Municipio');
Prueba::igual('(Sin ciudad)', $porCodigo['SIN']['nombre'], 'sin ciudad se rotula explícito');
$sumaMaestros = 0;
$sumaAsistentes = 0;
$sumaFormas = 0;
foreach ($payload['porMunicipio'] as $fila) {
    $sumaMaestros += $fila['maestros'];
    $sumaAsistentes += $fila['asistentes'];
    if ($fila['maestros'] === 0) {
        Prueba::nulo($fila['cobertura'], 'sin denominador la cobertura del municipio es null');
    } else {
        Prueba::cerca(
            round(100 * $fila['asistentes'] / $fila['maestros'], 1),
            $fila['cobertura'],
            0.05,
            'cobertura del municipio ' . ($fila['codigo'] ?? 'SIN')
        );
    }
    /* El desglose por Forma se conserva DENTRO de la fila de la ciudad. */
    $maestrosForma = 0;
    $asistentesForma = 0;
    $formasVistas = [];
    foreach ($fila['formas'] as $detalle) {
        Prueba::afirmar(
            !isset($formasVistas[$detalle['forma']]),
            'cada Forma aparece una sola vez en el desglose de ' . ($fila['codigo'] ?? 'SIN')
        );
        $formasVistas[$detalle['forma']] = true;
        $maestrosForma += $detalle['maestros'];
        $asistentesForma += $detalle['asistentes'];
        $sumaFormas += $detalle['maestros'];
    }
    Prueba::igual($fila['maestros'], $maestrosForma, 'el desglose por Forma suma la maestra de la ciudad');
    Prueba::igual($fila['asistentes'], $asistentesForma, 'el desglose por Forma suma los asistentes de la ciudad');
}
Prueba::igual(3426, $sumaMaestros, 'los maestros por municipio suman la maestra total');
Prueba::igual(2761, $sumaAsistentes, 'los asistentes por municipio suman las asistencias');
Prueba::igual(3426, $sumaFormas, 'el desglose por Forma sigue sumando la maestra total');

// --------------------------------------------------------------------------
Prueba::grupo('porGrupo (path Area_1 › Area_2)');

$conArea2 = $servicio->calcular(EVALUACION, ['dimension' => 'Area_2']);
$grupos = [];
foreach ($conArea2['porGrupo'] as $fila) {
    $grupos[$fila['grupo']] = $fila;
}
Prueba::igual('Area_2', $conArea2['porGrupo'][0]['dimension'], 'cada fila dice su dimensión');
Prueba::afirmar(count($grupos) >= 4, 'Area_2 se abre por Area_1: hay al menos 4 grupos');
Prueba::afirmar(
    isset($grupos['Vicepresidencia Comercial › Comercialización'])
    && isset($grupos['Vicepresidencia Financiera › Comercialización']),
    'el mismo Area_2 bajo dos Area_1 distintas NO se fusiona'
);
$sumaGrupo = 0;
foreach ($conArea2['porGrupo'] as $fila) {
    $sumaGrupo += $fila['maestra'];
}
Prueba::igual(3426, $sumaGrupo, 'la maestra por grupo suma la maestra total');

$conArea1 = $servicio->calcular(EVALUACION, ['dimension' => 'Area_1']);
Prueba::igual(2, count($conArea1['porGrupo']), 'Area_1 agrupa en dos grupos');

// --------------------------------------------------------------------------
Prueba::grupo('filtros');

$filtrado = $servicio->calcular(EVALUACION, ['entidad' => ENTIDAD, 'ciudad' => '11001']);
Prueba::afirmar($filtrado['denominadores']['asistencia'] > 0, 'el filtro por ciudad deja gente');
Prueba::afirmar($filtrado['denominadores']['asistencia'] < 3169, 'el filtro por ciudad achica el denominador');
foreach ($filtrado['porMunicipio'] as $fila) {
    Prueba::igual('11001', $fila['codigo'], 'el filtro por ciudad deja solo esa ciudad');
}

$porFecha = $servicio->calcular(EVALUACION, ['desde' => '2026-09-01', 'hasta' => '2026-09-07']);
$fechas = array_column($porFecha['porDia'], 'fecha');
Prueba::afirmar(
    $fechas !== [] && min($fechas) >= '2026-09-01' && max($fechas) <= '2026-09-07',
    'el periodo acota el histograma'
);

$vacio = $servicio->calcular(EVALUACION, ['entidad' => 'NO EXISTE']);
Prueba::igual(0, $vacio['denominadores']['asistencia'], 'sin gente el denominador es 0');
Prueba::nulo($vacio['cobertura']['asistencia'], 'división por cero → null, nunca 0 ni NaN');
Prueba::igual([], $vacio['porDia'], 'sin gente no hay histograma');
Prueba::igual([], $vacio['porMunicipio'], 'sin gente no hay tabla de municipios');

// --------------------------------------------------------------------------
Prueba::grupo('resultados: lectura por texto de encabezado');

Prueba::igual(1, $payload['fuentes']['resultados']['filas'], 'cuenta las filas que hay');
Prueba::nulo($payload['fuentes']['resultados']['actualizadoEn'], 'sin columna de fecha, actualizadoEn es null');
$entidad = $payload['fuentes']['resultados']['porDimension']['Entidad'] ?? null;
Prueba::afirmar($entidad !== null, 'la dimensión sale de la columna EQ: Grupo ocupacional');
Prueba::igual(2823, $entidad['participantes'] ?? null, '724 + 2099 = 2823 participantes tabulados');
Prueba::igual(['General'], $entidad['grupos'] ?? null, 'la etiqueta del grupo sale de descripcion');

/*
 * La columna `Area` existe y trae cualquier cosa: NO puede ser la fuente del
 * grupo ni de su etiqueta.
 */
$conAreaViva = new CoverageService(fixtureAvVillas([
    ['Vicepresidencia de Tecnología', '100', '50', 'OTRA COSA', '', 'Area_1', ''],
]));
$leido = $conAreaViva->calcular(EVALUACION, []);
$dim = $leido['fuentes']['resultados']['porDimension']['Area_1'] ?? null;
Prueba::igual(['Vicepresidencia de Tecnología'], $dim['grupos'] ?? null, 'el grupo sale de descripcion, no de Area');
Prueba::afirmar(!isset($leido['fuentes']['resultados']['porDimension']['OTRA COSA']), 'Area no crea una dimensión');

/* Encabezados con salto de línea dentro del nombre y con el prefijo EQ:. */
$conSaltos = new CoverageService(new ConexionEnMemoria([
    'Empleados' => ['encabezado' => ENC_EMPLEADOS, 'filas' => []],
    'Asistencias' => ['encabezado' => ENC_ASISTENCIAS, 'filas' => []],
    'Ciudades' => ['encabezado' => ENC_CIUDADES, 'filas' => []],
    'resultados' => ['encabezado' => [
        "descripcion",
        "Numero de participantes\nForma A",
        "Numero de participantes\nForma B",
        "PUNTAJE TOTAL del cuestionario de factores de riesgo psicosocial intralaboral\n- Forma A (puntaje transformado)",
        "EQ: Grupo ocupacional",
    ], 'filas' => [
        ['Gerencia Nacional de Crédito', '12', '8', '28,5', 'Regional'],
    ]],
]));
$salto = $conSaltos->calcular(EVALUACION, []);
$regional = $salto['fuentes']['resultados']['porDimension']['Regional'] ?? null;
Prueba::igual(20, $regional['participantes'] ?? null, 'los encabezados con salto de línea se detectan igual');
Prueba::igual(['Gerencia Nacional de Crédito'], $regional['grupos'] ?? null, 'la etiqueta sigue saliendo de descripcion');

/* Los 8 grupos de Area_1 que pide el criterio de aceptación, cuando la hoja los trae. */
$ocho = [];
foreach ([
    'Vicepresidencia Comercial',
    'Vicepresidencia de Desarrollo de Negocios e Innovación',
    'Gerencia de Tecnología',
    'Gerencia Nacional de Operaciones',
    'Gerencia Nacional de Crédito',
    'Vicepresidencia de Talento y Gestión Corporativa',
    'VP de Riesgos',
    'Vicepresidencia Financiera',
] as $i => $nombre) {
    $ocho[] = [$nombre, (string)(100 + $i), (string)(200 + $i), '', '', 'Area_1', ''];
}
$conOcho = new CoverageService(fixtureAvVillas($ocho));
$area1 = $conOcho->calcular(EVALUACION, [])['fuentes']['resultados']['porDimension']['Area_1'] ?? null;
Prueba::igual(8, count($area1['grupos'] ?? []), 'con 8 filas de Area_1 la lista da 8 grupos');
Prueba::igual('Vicepresidencia Comercial', $area1['grupos'][0] ?? null, 'en el orden en que vienen en la hoja');

// --------------------------------------------------------------------------
Prueba::grupo('resultados progresivos');

$sinResultados = new CoverageService(new ConexionEnMemoria([
    'Empleados' => ['encabezado' => ENC_EMPLEADOS, 'filas' => []],
    'Asistencias' => ['encabezado' => ENC_ASISTENCIAS, 'filas' => []],
    'Ciudades' => ['encabezado' => ENC_CIUDADES, 'filas' => []],
    'resultados' => ['encabezado' => ENC_RESULTADOS, 'filas' => []],
]));
$vacioTotal = $sinResultados->calcular(EVALUACION, []);
Prueba::igual(0, $vacioTotal['fuentes']['resultados']['filas'], 'sin filas de resultados, 0');
Prueba::igual([], $vacioTotal['fuentes']['resultados']['porDimension'], 'sin filas, no hay dimensiones');
Prueba::afirmar(
    in_array('Sin datos de tabulación todavía', $vacioTotal['notas'], true),
    'avisa que no hay tabulación'
);
Prueba::nulo($vacioTotal['cobertura']['asistencia'], 'evaluación vacía: cobertura null');

/* Con columna de fecha de tabulación, actualizadoEn deja de ser null. */
$conFecha = new CoverageService(new ConexionEnMemoria([
    'Empleados' => ['encabezado' => ENC_EMPLEADOS, 'filas' => []],
    'Asistencias' => ['encabezado' => ENC_ASISTENCIAS, 'filas' => []],
    'Ciudades' => ['encabezado' => ENC_CIUDADES, 'filas' => []],
    'resultados' => ['encabezado' => ['descripcion', 'Numero de participantes Forma A', 'Numero de participantes Forma B', 'EQ: Grupo ocupacional', 'Fecha de tabulacion'], 'filas' => [
        ['General', '10', '20', 'Entidad', '01/10/2026'],
        ['Otra', '1', '2', 'Entidad', '15/10/2026'],
    ]],
]));
$conFechaPayload = $conFecha->calcular(EVALUACION, []);
Prueba::igual('2026-10-15', $conFechaPayload['fuentes']['resultados']['actualizadoEn'], 'toma la fecha de tabulación más reciente');

// La tabulación no lleva evaluacion_id: si trae más aplicadas que activos
// tiene la evaluación pedida, es de otra evaluación y no se muestra.
Prueba::grupo('tabulación de otra evaluación: aplicadas no se muestran');

$ajena = (new CoverageService(fixtureAvVillas([
    ['General', '3000', '1000', '', '', 'Entidad', ''],
])))->calcular(EVALUACION, []);
Prueba::nulo($ajena['meta']['aplicadas'], '4000 aplicadas sobre 3169 activos: aplicadas null');
Prueba::afirmar(
    str_contains(implode(' ', $ajena['notas'] ?? []), 'corresponde a otra evaluación'),
    'y la nota lo explica'
);

Prueba::cerrar();
