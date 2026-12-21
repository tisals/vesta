<?php
/**
 * Auditoría sobre las pestañas existentes (S11, T14).
 *
 * La PWA escribe `login` (inicio/cierre de sesión) y `Control_Asistencias`
 * (quién abre/cierra/consulta una sesión) en la hoja maestra. No se crea una
 * bitácora nueva. Lo que se verifica acá:
 *
 *  - Las columnas se resuelven por NOMBRE normalizado, no por posición.
 *  - Nunca se escribe una contraseña (la columna heredada queda vacía).
 *  - El cierre actualiza la MISMA fila del login (fecha logout + Estado).
 *  - `Control_Asistencias` liga cada acción con el dispositivo del login.
 *  - Si la pestaña no existe o la escritura falla, la acción principal no rompe.
 *
 *   php tests/php/auditoria.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

/*
 * La sesión se abre antes de cualquier eco: en CLI, `session_start()` después
 * de haber escrito en la salida emite warning. Las pruebas de la sesión de
 * auditoría (al final) la necesitan activa.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

/*
 * Los errores que la auditoría registra en el log son esperados en las
 * pruebas de tolerancia: se mandan a un archivo temporal para no ensuciar la
 * salida de la suite.
 */
ini_set('error_log', sys_get_temp_dir() . '/asistencia-auditoria-test.log');

use App\AuditoriaService;
use App\ConnectionLayer;
use App\SsoAuth;

const ENC_LOGIN = [
    'id_login', 'device', 'user', 'Tel', 'Contraseña', 'email', 'fecha login',
    'fecha logout', 'Rol', 'Recuperar_Contraseña', 'Estado', 'id_programacion_en_foco',
];
const ENC_CONTROL = [
    'id_control', 'email', 'id_programacion_activa', 'Id_evaluacion_activa',
    'Fecha_sesion_activa', 'Estado',
];

function conexionAuditoria(): ConexionEnMemoria
{
    return new ConexionEnMemoria([
        'login' => ['encabezado' => ENC_LOGIN, 'filas' => [
            ['88edf97d', 'uuid-viejo', '3153148756', '3153148756', '123', 'viejo@ejemplo.com', '27/11/2026 10:21:25', '', '1', '', 'Abierto', ''],
            ['84d58565', 'uuid-viejo-2', '3176513863', '3176513863', '123', 'otro@ejemplo.com', '27/11/2026 10:20:37', '', '4', '', 'Abierto', ''],
        ]],
        'Control_Asistencias' => ['encabezado' => ENC_CONTROL, 'filas' => []],
    ]);
}

/** Fila como mapa columna → valor (para no depender de posiciones). */
function filaAuditoria(array $tabla, int $i): array
{
    $fila = $tabla['filas'][$i] ?? [];
    $mapa = [];
    foreach ($tabla['encabezado'] as $pos => $nombre) {
        $mapa[$nombre] = $fila[$pos] ?? '';
    }
    return $mapa;
}

// --------------------------------------------------------------------------
Prueba::grupo('login: el inicio de sesión deja su rastro en `login`');

$con = conexionAuditoria();
$servicio = new AuditoriaService($con);
$meta = $servicio->registrarLogin(
    ['id' => 9, 'email' => 'Ana@Ejemplo.com', 'name' => 'Ana'],
    'Psicólogo'
);

Prueba::afirmar(is_array($meta), 'registrarLogin devuelve la referencia de auditoría');
Prueba::igual(3, count($con->tablas['login']['filas']), 'agrega una fila a login');
$fila = filaAuditoria($con->tablas['login'], 2);

Prueba::igual(8, strlen((string)($meta['id_login'] ?? '')), 'id_login es un id corto de 8 caracteres (como la hoja)');
Prueba::igual($meta['id_login'], $fila['id_login'], 'id_login queda en la columna id_login');
Prueba::afirmar(
    (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', (string)$fila['device']),
    'device es un UUID'
);
Prueba::igual($meta['device'], $fila['device'], 'el device devuelto es el que quedó en la fila');
Prueba::igual('ana@ejemplo.com', $fila['email'], 'el email del actor queda en email (normalizado)');
Prueba::igual('ana@ejemplo.com', $fila['user'], 'el usuario de login es el email (identificador en Vesta)');
Prueba::igual('Psicólogo', $fila['Rol'], 'el rol legible queda en Rol');
Prueba::igual('Abierto', $fila['Estado'], 'el login nace Abierto');
Prueba::igual('', $fila['fecha logout'], 'sin fecha de cierre al abrir');
Prueba::afirmar(
    (bool)preg_match('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}:\d{2}$#', (string)$fila['fecha login']),
    'fecha login en d/m/Y H:i:s'
);
Prueba::igual('', $fila['Contraseña'], 'NUNCA se escribe la contraseña (la columna heredada queda vacía)');
Prueba::igual('', $fila['Tel'], 'no se inventa teléfono');
Prueba::igual('', $fila['Recuperar_Contraseña'], 'no se toca Recuperar_Contraseña');
Prueba::igual('', $fila['id_programacion_en_foco'], 'sin programación en foco al iniciar');

/* Las columnas se resuelven por nombre: un encabezado en otro orden no corre los datos. */
$encRevuelto = array_reverse(ENC_LOGIN);
$conRev = new ConexionEnMemoria(['login' => ['encabezado' => $encRevuelto, 'filas' => []]]);
$metaRev = (new AuditoriaService($conRev))->registrarLogin(['email' => 'B@Ejemplo.com'], 'Cliente');
$fRev = filaAuditoria($conRev->tablas['login'], 0);
Prueba::afirmar($metaRev !== null, 'con el encabezado en otro orden también registra');
Prueba::igual($metaRev['id_login'], $fRev['id_login'], 'las columnas se resuelven por nombre, no por posición');
Prueba::igual('b@ejemplo.com', $fRev['email'], 'el email cae en su columna aunque esté en otra posición');
Prueba::igual('Cliente', $fRev['Rol'], 'y el Rol también');

// --------------------------------------------------------------------------
Prueba::grupo('login: el cierre actualiza la misma fila (fecha logout + Cerrado)');

$con = conexionAuditoria();
$servicio = new AuditoriaService($con);
$meta = $servicio->registrarLogin(['email' => 'ana@ejemplo.com'], 'Psicóloga');
$ok = $servicio->registrarLogout((string)$meta['id_login']);

Prueba::afirmar($ok, 'registrarLogout encuentra la fila del login');
$fila = filaAuditoria($con->tablas['login'], 2);
Prueba::igual('Cerrado', $fila['Estado'], 'el logout deja Estado Cerrado');
Prueba::afirmar(
    (bool)preg_match('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}:\d{2}$#', (string)$fila['fecha logout']),
    'el logout escribe fecha logout en d/m/Y H:i:s'
);
Prueba::igual($meta['id_login'], $fila['id_login'], 'el id_login se conserva');
Prueba::igual('Abierto', filaAuditoria($con->tablas['login'], 0)['Estado'], 'no toca las otras filas');
Prueba::igual(3, count($con->tablas['login']['filas']), 'el logout no agrega una fila nueva');
Prueba::afirmar(!$servicio->registrarLogout('no-existe'), 'un id inexistente no actualiza nada y devuelve false');
Prueba::afirmar(!$servicio->registrarLogout(''), 'un id vacío no actualiza nada');

// --------------------------------------------------------------------------
Prueba::grupo('Control_Asistencias: quién abre/cierra/consulta y con qué dispositivo');

$con = conexionAuditoria();
$servicio = new AuditoriaService($con);
$meta = $servicio->registrarLogin(['email' => 'ana@ejemplo.com'], 'Psicóloga');
$idControl = $servicio->registrarControl('ana@ejemplo.com', 'prog-1', 'EV1', (string)$meta['device']);

Prueba::afirmar(is_string($idControl) && $idControl !== '', 'registrarControl devuelve el id de la fila');
Prueba::igual(1, count($con->tablas['Control_Asistencias']['filas']), 'agrega una fila a Control_Asistencias');
$fila = filaAuditoria($con->tablas['Control_Asistencias'], 0);
Prueba::igual($idControl, $fila['id_control'], 'id_control queda en su columna');
Prueba::afirmar(
    (bool)preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/', (string)$fila['id_control']),
    'id_control es un UUID en mayúsculas (como la hoja)'
);
Prueba::igual('ana@ejemplo.com', $fila['email'], 'email: quién hizo la acción');
Prueba::igual('prog-1', $fila['id_programacion_activa'], 'id_programacion_activa: sobre qué sesión');
Prueba::igual('EV1', $fila['Id_evaluacion_activa'], 'Id_evaluacion_activa: a qué evaluación pertenece');
Prueba::afirmar(
    (bool)preg_match('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}:\d{2}$#', (string)$fila['Fecha_sesion_activa']),
    'Fecha_sesion_activa en d/m/Y H:i:s'
);
Prueba::igual($meta['device'], $fila['Estado'], 'Estado liga la acción con el dispositivo del login');

Prueba::nulo($servicio->registrarControl('', 'prog-1', 'EV1', 'dev'), 'sin actor no escribe control (fail closed)');
Prueba::nulo($servicio->registrarControl('ana@ejemplo.com', '', 'EV1', 'dev'), 'sin programación no escribe control');
Prueba::igual(1, count($con->tablas['Control_Asistencias']['filas']), 'los casos vacíos no agregan filas');

/* Dos acciones sobre la misma sesión son dos rastros (cada una con su id). */
$otro = $servicio->registrarControl('luis@ejemplo.com', 'prog-1', 'EV1', 'otro-dev');
Prueba::afirmar($otro !== $idControl, 'cada acción tiene su propio id_control');
Prueba::igual(2, count($con->tablas['Control_Asistencias']['filas']), 'la segunda acción agrega otra fila');

// --------------------------------------------------------------------------
Prueba::grupo('la auditoría no rompe la acción principal si la hoja falla');

$vacia = new ConexionEnMemoria(['Programaciones' => ['encabezado' => ['id'], 'filas' => []]]);
$sinTab = new AuditoriaService($vacia);
Prueba::nulo($sinTab->registrarLogin(['email' => 'x@y.z'], 'Cliente'), 'sin pestaña login no rompe el login');
Prueba::afirmar(!$sinTab->registrarLogout('abc'), 'sin pestaña login el logout devuelve false');
Prueba::nulo(
    $sinTab->registrarControl('x@y.z', 'prog-1', 'EV1', 'dev'),
    'sin pestaña Control_Asistencias no rompe la acción'
);

/* Escritura que Google rechaza (cuota, red): se registra en log y no se propaga. */
$rota = new class implements ConnectionLayer {
    public function nombre(): string
    {
        return 'rota';
    }

    public function tabs(): array
    {
        return ['login', 'Control_Asistencias'];
    }

    public function leer(string $tab): array
    {
        return [
            'encabezado' => $tab === 'login' ? ENC_LOGIN : ENC_CONTROL,
            'filas' => [],
        ];
    }

    /** @param string[] $fila */
    public function agregarFila(string $tab, array $fila): void
    {
        throw new \RuntimeException('cuota agotada');
    }
};
$servicioRoto = new AuditoriaService($rota);
Prueba::nulo(
    $servicioRoto->registrarLogin(['email' => 'x@y.z'], 'Cliente'),
    'una escritura fallida en login no rompe la acción'
);
Prueba::nulo(
    $servicioRoto->registrarControl('x@y.z', 'prog-1', 'EV1', 'dev'),
    'una escritura fallida en control no rompe la acción'
);

// --------------------------------------------------------------------------
/*
 * La sesión PHP transporta la referencia del login (id_login + device) para
 * poder cerrarlo y para que cada control quede ligado al mismo dispositivo.
 * La sesión se inicia al principio del archivo: en CLI los ecos posteriores
 * impedirían abrirla.
 */
Prueba::grupo('la sesión guarda la referencia del login y el dispositivo');

$guardada = SsoAuth::auditoria();
Prueba::nulo($guardada, 'sin login auditado no hay referencia en la sesión');

SsoAuth::guardarAuditoria('abc12345', 'dev-1');
Prueba::igual(
    ['id_login' => 'abc12345', 'device' => 'dev-1'],
    SsoAuth::auditoria(),
    'guardarAuditoria/auditoria conservan id_login y device'
);
Prueba::igual('dev-1', SsoAuth::dispositivo(), 'dispositivo() reutiliza el del login');

$_SESSION = [];
$dev = SsoAuth::dispositivo();
Prueba::afirmar(
    (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $dev),
    'sin dispositivo previo, dispositivo() genera un UUID'
);
Prueba::igual($dev, SsoAuth::dispositivo(), 'dispositivo() es estable dentro de la sesión');

Prueba::cerrar();
