<?php
/**
 * EvaluacionesService — el selector de la PWA.
 *
 * Lo que se verifica acá es que el selector NO invente números: padrón y
 * activos salen de `Empleados`, asistentes de `Asistencias` contando personas
 * distintas. Si estos conteos están mal, la primera pantalla miente antes de
 * que el usuario toque un filtro.
 *
 *   php tests/php/evaluaciones.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\EvaluacionesService;

/** Arma una conexión con las pestañas que el servicio necesita. */
function conexionEval(array $evaluaciones, array $empleados, array $asistencias): ConexionEnMemoria
{
    return new ConexionEnMemoria([
        'Evaluaciones' => [
            'encabezado' => ['id', 'Medicion', 'id_company', 'anno', 'descripcion', 'Estado', 'Psicologo Lider'],
            'filas' => $evaluaciones,
        ],
        'Empleados' => [
            'encabezado' => ['id', 'Estado', 'Entidad', 'Area_1'],
            'filas' => $empleados,
        ],
        'Asistencias' => [
            'encabezado' => ['Id_empleado', 'estado', 'datetime'],
            'filas' => $asistencias,
        ],
    ]);
}

Prueba::grupo('una fila por evaluación, con sus conteos');

$servicio = new EvaluacionesService(conexionEval(
    [
        ['EV-A', 'BRP', '900', '2025', 'AvVillas 2025', '7', 'Ana'],
        ['EV-B', 'BRP', '901', '2026', 'Otra entidad 2026', '7', 'Luis'],
    ],
    [
        // EV-A: 3 en el padrón, 2 activos.
        ['EV-A-1', '1', 'AvVillas', 'Comercial'],
        ['EV-A-2', '1', 'AvVillas', 'Comercial'],
        ['EV-A-3', '2', 'AvVillas', 'Riesgos'],
        // EV-B: 1 activo.
        ['EV-B-1', '1', 'Otra', 'Operaciones'],
    ],
    [
        // EV-A-1 asiste dos veces: es UNA persona, no dos.
        ['EV-A-1', '20', '01/10/2025 8:00:00'],
        ['EV-A-1', '20', '02/10/2025 9:00:00'],
        // EV-A-2 no aplicó: no cuenta.
        ['EV-A-2', '21', '01/10/2025 8:00:00'],
        // EV-A-3 está inactivo: aplicó, pero no está en el denominador.
        ['EV-A-3', '20', '01/10/2025 8:00:00'],
        // Registro de otra evaluación: no se mezcla.
        ['EV-B-1', '20', '03/10/2026 8:00:00'],
    ]
));

$filas = $servicio->listar();

Prueba::igual(2, count($filas), 'una fila por evaluación cargada');

$porId = [];
foreach ($filas as $fila) {
    $porId[$fila['id']] = $fila;
}

Prueba::igual(3, $porId['EV-A']['padron'] ?? null, 'el padrón cuenta todas las filas de Empleados');
Prueba::igual(2, $porId['EV-A']['activos'] ?? null, 'los activos son los de Estado = 1');
Prueba::igual(1, $porId['EV-A']['asistentes'] ?? null, 'los asistentes son personas distintas con estado 20');
Prueba::afirmar(
    $porId['EV-A']['asistentes'] <= $porId['EV-A']['activos'],
    'un inactivo con asistencia no infla los asistentes por encima de los activos'
);

Prueba::igual(1, $porId['EV-B']['padron'] ?? null, 'el padrón no se mezcla entre evaluaciones');
Prueba::igual(1, $porId['EV-B']['asistentes'] ?? null, 'la asistencia de otra evaluación no se cuenta acá');

Prueba::igual('AvVillas', $porId['EV-A']['entidad'] ?? null, 'la entidad sale de Empleados, no de Empresas');
Prueba::igual('BRP', $porId['EV-A']['medicion'] ?? null, 'la medición sale del encabezado Medicion');
Prueba::igual('AvVillas 2025', $porId['EV-A']['descripcion'] ?? null, 'la descripción se lee por nombre de columna');

Prueba::grupo('el encabezado se resuelve por texto, no por posición');

/*
 * La hoja mete columnas nuevas. Si el servicio leyera por índice fijo, esta
 * evaluación saldría con medicion = '900' (la columna id_company corrida a la
 * posición 1). Se lee por nombre de columna.
 */
$conColumnasNuevas = new EvaluacionesService(new ConexionEnMemoria([
    'Evaluaciones' => [
        'encabezado' => ['id', 'id_company', 'Medicion', 'anno', 'descripcion', 'Estado', 'Psicologo Lider'],
        'filas' => [['EV-C', '900', 'BRP', '2024', 'Entidad 2024', '7', 'Ana']],
    ],
    'Empleados' => ['encabezado' => ['id', 'Estado', 'Entidad'], 'filas' => []],
    'Asistencias' => ['encabezado' => ['Id_empleado', 'estado', 'datetime'], 'filas' => []],
]));
$desplazada = $conColumnasNuevas->listar()[0] ?? [];

Prueba::igual('2024', $desplazada['anno'] ?? null, 'el año sale de la columna anno, aunque esté corrida');
Prueba::igual('BRP', $desplazada['medicion'] ?? null, 'la medición sigue siendo la de la columna Medicion');
Prueba::igual(0, $desplazada['padron'] ?? null, 'sin empleados el padrón es 0, no null');

Prueba::grupo('orden del selector');

$ordenadas = $servicio->listar();
Prueba::igual('EV-B', $ordenadas[0]['id'], 'la evaluación más nueva va primero');
Prueba::igual('EV-A', $ordenadas[1]['id'], 'la más vieja va después');

Prueba::grupo('filas incompletas');

$sinId = new EvaluacionesService(conexionEval(
    [['', 'BRP', '900', '2025', 'sin id', '7', '']],
    [],
    []
));
Prueba::igual(0, count($sinId->listar()), 'una evaluación sin id no se ofrece para elegir');

Prueba::grupo('el filtro por cliente (alcance)');

/*
 * El alcance viene del CRM: los NITs que el usuario tiene. Acá se prueba que
 * la lista de evaluaciones se recorta a los clientes permitidos, y que sin
 * lista (SSO apagado) no se recorta nada.
 */
$conClientes = new EvaluacionesService(new ConexionEnMemoria([
    'Evaluaciones' => [
        'encabezado' => ['id', 'Medicion', 'id_company', 'anno', 'descripcion', 'Estado', 'Meta'],
        'filas' => [
            ['EV-A', 'BRP', '860035827', '2026', 'AvVillas', '7', '0.8'],
            ['EV-B', 'BRP', '830057687', '2025', 'ATECNO', '7', ''],
        ],
    ],
    'Empleados' => [
        'encabezado' => ['id', 'Estado', 'Entidad', 'Area_1'],
        'filas' => [],
    ],
    'Asistencias' => [
        'encabezado' => ['id', 'Id_empleado', 'datetime', 'forma_aplicada', 'estado'],
        'filas' => [],
    ],
]));

$filtradas = $conClientes->listar(['860035827']);
Prueba::igual(1, count($filtradas), 'solo la evaluación del cliente permitido');
Prueba::igual('EV-A', $filtradas[0]['id'] ?? null, 'y es la del NIT permitido');

$dosClientes = $conClientes->listar(['860035827', '830057687']);
Prueba::igual(2, count($dosClientes), 'con dos clientes permitidos, salen las dos evaluaciones');

$variante = $conClientes->listar(['901940570']);
Prueba::igual(0, count($variante), 'un NIT que no es de esta evaluación no abre nada');

$sinAlcance = $conClientes->listar([]);
Prueba::igual(0, count($sinAlcance), 'allowlist vacía: no se ve ninguna evaluación');

$sinFiltro = $conClientes->listar(null);
Prueba::igual(2, count($sinFiltro), 'sin filtro (SSO apagado) salen todas');

Prueba::cerrar();
