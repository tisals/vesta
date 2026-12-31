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
$appVars = ['json', 'capa', 'enAlcance', 'protegido', 'resolverAlcance', 'renderLogin', 'exigirSesion', 'root', 'actor', 'exigirProgramacion', 'auditarAlSalir'];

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

// --------------------------------------------------------------------------
/*
 * La sincronización contra tabulación ESCRIBE en la hoja maestra (Fecha_evaluacion,
 * Estado y filas de Asistencias). Por lo tanto: exige sesión, exige rol de
 * administrador y respeta el alcance de cliente de la evaluación destino.
 */
Prueba::grupo('la sincronización contra tabulación es de admin y con alcance');

$posSync = strpos($codigo, "'/api/sincronizar-tabular'");
$bloqueSync = $posSync === false ? '' : substr($codigo, $posSync, 2600);
Prueba::afirmar($posSync !== false, 'la ruta /api/sincronizar-tabular existe');
Prueba::afirmar(
    str_contains($bloqueSync, '$protegido('),
    'la sincronización pasa por $protegido(...)'
);
Prueba::afirmar(
    str_contains($bloqueSync, 'esSuperAdmin'),
    'la sincronización exige al super admin (el de plataforma o el de la app), no a la líder del programa'
);
Prueba::afirmar(
    str_contains($bloqueSync, '$enAlcance('),
    'la sincronización respeta el alcance de cliente'
);

/*
 * La maestra de empleados: la ve el equipo (admin, super admin o líder) y
 * sale SOLO de la evaluación elegida.
 */
Prueba::grupo('la maestra es del equipo y sale de la evaluación elegida');

Prueba::afirmar(str_contains($codigo, "'/api/maestra'"), 'la ruta /api/maestra existe');
Prueba::afirmar(str_contains($codigo, "'/api/maestra.csv'"), 'y el CSV de la maestra');

$posMaestra = strpos($codigo, "'/api/maestra'");
$bloqueMaestra = $posMaestra === false ? '' : substr($codigo, $posMaestra, 2200);
Prueba::afirmar(
    str_contains($bloqueMaestra, '$protegido('),
    'la maestra pasa por $protegido(...)'
);
Prueba::afirmar(
    str_contains($bloqueMaestra, 'esAdmin'),
    'y exige rol de administrador (admin, super admin o líder)'
);
Prueba::afirmar(
    str_contains($bloqueMaestra, 'maestraDe('),
    'la lista sale de la maestra del servicio'
);
Prueba::afirmar(
    str_contains($bloqueMaestra, '$enAlcance('),
    'la maestra respeta el alcance de cliente de la evaluación'
);

/*
 * El chequeo de salud tiene que ser honesto: con un refresh token vencido
 * (Google lo caduca a los 7 días en modo Pruebas) decía 'autorizado: true'
 * mientras la app estaba caída con 500.
 */
Prueba::grupo('el chequeo de salud dice la verdad sobre la credencial de Google');

$posSalud = strpos($codigo, "'/api/salud'");
$bloqueSalud = $posSalud === false ? '' : substr($codigo, $posSalud, 1600);
Prueba::afirmar(
    str_contains($bloqueSalud, 'refreshExpiraEnDias()'),
    'el chequeo pregunta cuántos días le quedan al refresh token'
);
Prueba::afirmar(
    str_contains($bloqueSalud, "'refresh_expira_en'"),
    'y lo publica'
);
Prueba::afirmar(
    str_contains($bloqueSalud, '$expira === null || $expira > 0'),
    'con el token vencido NO dice que está autorizado'
);

$codigoFactory = (string)file_get_contents(__DIR__ . '/../../src/GoogleClientFactory.php');
Prueba::afirmar(
    str_contains($codigoFactory, 'function refreshExpiraEnDias'),
    'la factory sabe calcular la vida que le queda al refresh token'
);
Prueba::afirmar(
    str_contains($codigoFactory, 'refresh_token_expires_in'),
    'leyendo el refresh_token_expires_in que devuelve Google'
);

/*
 * El alcance NO puede quedar congelado en el login: un cambio en el CRM (un
 * NIT nuevo, la app asignada a otra entidad) se tenía que ver cerrando
 * sesión y volviendo a entrar.
 */
Prueba::grupo('el alcance se refresca solo y a mano');

Prueba::afirmar(
    str_contains($codigo, "'/api/alcance/refrescar'"),
    'existe la ruta para refrescar el alcance a mano'
);
Prueba::afirmar(
    str_contains($codigo, 'App\SsoAuth::alcanceAntiguo()'),
    'las rutas protegidas refrescan el alcance cuando está viejo'
);
Prueba::afirmar(
    str_contains($codigo, 'App\SsoAuth::guardarAlcance('),
    'y lo guardan en la sesión'
);
Prueba::afirmar(
    str_contains($codigo, "App\SsoAuth::token()"),
    'el token de la sesión es lo que permite re-resolverlo'
);

$codigoSso = (string)file_get_contents(__DIR__ . '/../../src/SsoAuth.php');
Prueba::afirmar(
    str_contains($codigoSso, 'function guardarAlcance'),
    'la sesión sabe guardar un alcance nuevo'
);
Prueba::afirmar(
    str_contains($codigoSso, 'function alcanceAntiguo'),
    'y saber si el que tiene está viejo'
);
Prueba::afirmar(
    str_contains($codigoSso, "'alcance_resuelto_en'"),
    'guardando cuándo se resolvió'
);

/*
 * El catálogo de evaluaciones se restringe para el psicólogo de campo: solo
 * las evaluaciones donde tiene programaciones (L39).
 */
Prueba::grupo('el catálogo de evaluaciones se restringe al psicólogo de campo');

$posEval = strpos($codigo, "'/api/evaluaciones'");
$bloqueEval = $posEval === false ? '' : substr($codigo, $posEval, 2200);
Prueba::afirmar($posEval !== false, 'la ruta /api/evaluaciones existe');
Prueba::afirmar(
    str_contains($bloqueEval, 'esPsicologo'),
    'la ruta distingue al psicólogo de campo'
);
Prueba::afirmar(
    str_contains($bloqueEval, 'listarProgramaciones'),
    'y lo acota a las evaluaciones donde tiene programaciones'
);

/*
 * Auditoría (S11, T14): el inicio de sesión escribe en `login`, el logout
 * actualiza esa fila, y abrir/cerrar/consultar una sesión escribe en
 * `Control_Asistencias`. Sin bitácora nueva y sin bloquear la respuesta.
 */
Prueba::grupo('la auditoría se escribe en las pestañas existentes (login y Control_Asistencias)');

$tramos = static function (string $codigo, string $clave, int $largo): string {
    $pos = strpos($codigo, $clave);
    return $pos === false ? '' : substr($codigo, $pos, $largo);
};

$bloqueCallback = $tramos($codigo, "'/sso/callback'", 4200);
Prueba::afirmar(str_contains($bloqueCallback, 'registrarLogin'), '/sso/callback registra el inicio de sesión en login');
Prueba::afirmar(str_contains($bloqueCallback, 'guardarAuditoria'), '/sso/callback guarda la referencia en la sesión');

$bloqueLogin = $tramos($codigo, "\$router->post('/sso/login'", 4200);
Prueba::afirmar(str_contains($bloqueLogin, 'registrarLogin'), '/sso/login registra el inicio de sesión en login');
Prueba::afirmar(str_contains($bloqueLogin, 'guardarAuditoria'), '/sso/login guarda la referencia en la sesión');

$bloqueLogout = $tramos($codigo, "'/sso/logout'", 1800);
Prueba::afirmar(str_contains($bloqueLogout, 'registrarLogout'), '/sso/logout cierra la fila del login');

/* El helper audita DESPUÉS de entregar la respuesta (finish_request). */
$bloqueHelper = $tramos($codigo, '$auditarAlSalir = static function', 1600);
Prueba::afirmar(str_contains($bloqueHelper, 'registrarControl'), 'el helper de auditoría escribe en Control_Asistencias');
Prueba::afirmar(str_contains($bloqueHelper, 'finish_request'), 'la escritura no suma latencia a la respuesta');

$bloqueSesion = $tramos($codigo, "\$router->get('/api/sesion'", 1600);
Prueba::afirmar(str_contains($bloqueSesion, 'auditarAlSalir'), 'consultar una sesión deja rastro en Control_Asistencias');

$bloqueAbrir = $tramos($codigo, "\$router->post('/api/sesion/abrir'", 2200);
Prueba::afirmar(str_contains($bloqueAbrir, 'auditarAlSalir'), 'abrir una sesión deja rastro en Control_Asistencias');

$bloqueCerrar = $tramos($codigo, "\$router->post('/api/sesion/cerrar'", 2200);
Prueba::afirmar(str_contains($bloqueCerrar, 'auditarAlSalir'), 'cerrar una sesión deja rastro en Control_Asistencias');

$bloqueReabrir = $tramos($codigo, "\$router->post('/api/sesion/reabrir'", 2200);
Prueba::afirmar(str_contains($bloqueReabrir, 'auditarAlSalir'), 'reabrir una sesión deja rastro en Control_Asistencias');

Prueba::cerrar();
