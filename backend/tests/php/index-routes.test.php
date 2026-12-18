<?php
/**
 * El front controller: cada ruta declara las variables que usa.
 *
 * Un `use` que se olvida no se ve hasta que la ruta corre: PHP avisa por
 * warning y, si la variable se usa como llamada, la ruta revienta con un 500
 * (ya pasó con el callback del SSO, que usaba $resolverAlcance sin
 * declararla: el canje del code devolvía 500 y la app no abría sesión).
 *
 * Esta verificación es estática: mira el código de cada closure y comprueba
 * que las variables de la app que aparecen en su cuerpo estén en su lista
 * `use (...)`.
 *
 *   php tests/php/index-routes.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

Prueba::grupo('las rutas de index.php declaran lo que usan');

$archivo = __DIR__ . '/../../public/index.php';
Prueba::afirmar(is_file($archivo), 'el front controller está');
$codigo = (string)file_get_contents($archivo);

/** Variables de la app que una ruta puede usar. */
$appVars = ['json', 'capa', 'enAlcance', 'protegido', 'resolverAlcance', 'renderLogin', 'exigirSesion', 'root'];

$problemas = [];
$offset = 0;
while (true) {
    $pos = strpos($codigo, 'use (', $offset);
    if ($pos === false) {
        break;
    }
    $cierra = strpos($codigo, ')', $pos);
    if ($cierra === false) {
        break;
    }
    $declaradas = array_map(
        'trim',
        array_filter(explode(',', substr($codigo, $pos + 5, $cierra - $pos - 5)))
    );

    // El cuerpo de la closure: desde su llave hasta su cierre.
    $abre = strpos($codigo, '{', $cierra);
    if ($abre === false) {
        break;
    }
    $nivel = 0;
    $fin = $abre;
    $largo = strlen($codigo);
    for ($i = $abre; $i < $largo; $i++) {
        if ($codigo[$i] === '{') {
            $nivel++;
        } elseif ($codigo[$i] === '}') {
            $nivel--;
            if ($nivel === 0) {
                $fin = $i;
                break;
            }
        }
    }
    $cuerpo = substr($codigo, $abre, $fin - $abre);

    foreach ($appVars as $var) {
        if (in_array('$' . $var, $declaradas, true)) {
            continue;
        }
        if (str_contains($cuerpo, '$' . $var)) {
            $problemas[] = '$' . $var;
        }
    }

    $offset = $fin;
}

Prueba::igual(
    [],
    array_values(array_unique($problemas)),
    'ninguna ruta usa una variable de la app sin declararla en su use (...)'
);

// --------------------------------------------------------------------------
/*
 * Las rutas de la fase Asistencia (participantes y marcación) tienen que pasar
 * por la sesión igual que las de lectura. En producción quedaron registradas
 * fuera de $protegido(...): /api/programaciones y /api/sesion respondían 200
 * sin sesión (nombres, cédulas y cargos de participantes) y las escrituras
 * estaban abiertas.
 */
Prueba::grupo('las rutas de la fase Asistencia exigen sesión');

$rutasDeAsistencia = [
    '/api/programaciones',
    '/api/sesion',
    '/api/sesion/abrir',
    '/api/sesion/cerrar',
    '/api/sesion/reabrir',
    '/api/empleados/buscar',
    '/api/empleados/crear',
    '/api/asistencias/asignar',
    '/api/asistencias/marcar',
];

foreach ($rutasDeAsistencia as $ruta) {
    $patron = '#\$router->(?:get|post)\(\s*\'' . preg_quote($ruta, '#') . '\'\s*,\s*\$protegido\(#';
    Prueba::afirmar(
        (bool)preg_match($patron, $codigo),
        $ruta . ' está envuelta en $protegido(...)'
    );
}

Prueba::cerrar();
