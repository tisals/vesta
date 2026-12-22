<?php
/**
 * Capa de conexión: contrato, implementaciones y caché de snapshots.
 *
 * Lo que se verifica acá es el contrato, no el dato: que el negocio hable con
 * una interface, que MySQL sea un stub honesto, que la fábrica no construya el
 * cliente de Google sin credencial y que la caché respete el TTL y la clave
 * por pestaña + cantidad de filas.
 *
 * Run: php tests/php/conexion.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\CacheConexion;
use App\ConnectionLayer;
use App\FabricaConexion;
use App\FixtureAdapter;
use App\GoogleClientFactory;
use App\MySQLAdapter;

/** Conexión que cuenta cuántas veces le leen una pestaña. */
final class ConexionContadora implements ConnectionLayer
{
    public int $lecturas = 0;
    public int $escrituras = 0;
    private array $tabs;

    public function __construct(array $tabs = null)
    {
        $this->tabs = $tabs ?? [
            'Empleados' => ['encabezado' => ['id', 'Estado'], 'filas' => [['1', '1'], ['2', '1']]],
            'Asistencias' => ['encabezado' => ['Id_empleado', 'estado'], 'filas' => [['1', '20']]],
        ];
    }

    public function nombre(): string
    {
        return 'contadora';
    }

    public function tabs(): array
    {
        return array_keys($this->tabs);
    }

    public function leer(string $tab): array
    {
        $this->lecturas++;
        if (!isset($this->tabs[$tab])) {
            throw new \RuntimeException("La pestaña '{$tab}' no existe.");
        }
        return $this->tabs[$tab];
    }

    /** @param string[] $fila */
    public function agregarFila(string $tab, array $fila): void
    {
        $this->escrituras++;
        $this->tabs[$tab]['filas'][] = array_values($fila);
    }

    /** @param string[] $fila */
    public function actualizarFila(string $tab, int $indice, array $fila): void
    {
        $this->escrituras++;
        $this->tabs[$tab]['filas'][$indice] = array_values($fila);
    }
}

// --------------------------------------------------------------------------
Prueba::grupo('contrato de la interface');

$fixture = new FixtureAdapter();
Prueba::igual('fixture', $fixture->nombre(), 'la implementación de prueba se identifica como fixture');
Prueba::afirmar(in_array('Empleados', $fixture->tabs(), true), 'el fixture expone la pestaña Empleados');
Prueba::afirmar(in_array('Asistencias', $fixture->tabs(), true), 'el fixture expone la pestaña Asistencias');
Prueba::afirmar(in_array('resultados', $fixture->tabs(), true), 'el fixture expone la pestaña resultados');
$tabla = $fixture->leer('Empleados');
Prueba::afirmar(isset($tabla['encabezado'], $tabla['filas']), 'leer() devuelve encabezado y filas');
Prueba::afirmar(is_array($tabla['encabezado']) && $tabla['encabezado'] !== [], 'el encabezado no está vacío');
Prueba::afirmar($tabla['filas'] !== [], 'el fixture trae filas');

$error = null;
try {
    $fixture->leer('NoExiste');
} catch (\Throwable $e) {
    $error = $e->getMessage();
}
Prueba::contiene('NoExiste', (string)$error, 'pedir una pestaña que no existe dice cuál es');

// --------------------------------------------------------------------------
Prueba::grupo('MySQLAdapter es un stub honesto');

$mysql = new MySQLAdapter();
Prueba::igual('mysql', $mysql->nombre(), 'se identifica como mysql');
$error = null;
try {
    $mysql->tabs();
} catch (\Throwable $e) {
    $error = $e->getMessage();
}
Prueba::contiene('no configurado', strtolower((string)$error), 'tabs() tira "no configurado", no datos inventados');
$error = null;
try {
    $mysql->leer('Empleados');
} catch (\Throwable $e) {
    $error = $e->getMessage();
}
Prueba::contiene('no configurado', strtolower((string)$error), 'leer() tira "no configurado"');

// --------------------------------------------------------------------------
Prueba::grupo('la fábrica no necesita credencial para construir');

$_ENV['ASISTENCIA_FIXTURE'] = '1';
$desdeFixture = FabricaConexion::desdeEntorno();
Prueba::igual('fixture', $desdeFixture->nombre(), 'con ASISTENCIA_FIXTURE=1 la fábrica devuelve el fixture');
unset($_ENV['ASISTENCIA_FIXTURE']);

$sinFlag = FabricaConexion::desdeEntorno();
Prueba::igual('sheet', $sinFlag->nombre(), 'sin el flag, la fábrica devuelve el adapter de Sheets');
Prueba::afirmar($sinFlag instanceof \App\SheetAdapter, 'es un SheetAdapter');
/* Construir no puede tocar Google: el cliente se crea recién al leer. */
Prueba::afirmar(true, 'la fábrica construyó sin credencial');

/* El adapter real, sin credencial, falla al leer y lo dice. */
$error = null;
try {
    $sinFlag->leer('Empleados');
} catch (\Throwable $e) {
    $error = $e->getMessage();
}
Prueba::afirmar($error !== null, 'leer sin credencial tira un error explícito');
Prueba::afirmar(
    $error === null || !str_contains($error, 'private_key'),
    'el error no filtra material de credencial'
);

// --------------------------------------------------------------------------
Prueba::grupo('caché de snapshots (TTL + clave por pestaña y filas)');

$dir = sys_get_temp_dir() . '/asistencia-cache-' . bin2hex(random_bytes(4));
mkdir($dir, 0777, true);

$interna = new ConexionContadora();
$cache = new CacheConexion($interna, $dir, 60);

$primera = $cache->leer('Empleados');
Prueba::igual(1, $interna->lecturas, 'la primera lectura va a la fuente');
$segunda = $cache->leer('Empleados');
Prueba::igual(1, $interna->lecturas, 'la segunda lectura sale de la caché');
Prueba::igual($primera, $segunda, 'la caché devuelve el mismo snapshot');

$archivos = glob($dir . '/empleados-*.json');
Prueba::igual(1, count($archivos), 'se escribió un solo archivo por pestaña');
Prueba::contiene('empleados-2.json', implode(',', $archivos), 'el nombre del archivo lleva la cantidad de filas');

/* Otra pestaña no comparte la entrada de caché. */
$cache->leer('Asistencias');
Prueba::igual(2, $interna->lecturas, 'otra pestaña se lee de la fuente');
Prueba::igual(2, count(glob($dir . '/*.json')), 'cada pestaña tiene su archivo');

/* Vencido el TTL, se relee. */
$vencida = new CacheConexion($interna, $dir, 0);
$vencida->leer('Empleados');
Prueba::igual(3, $interna->lecturas, 'con TTL 0 se relee de la fuente');

/*
 * Si la hoja crece, el snapshot nuevo no pisa el anterior: la clave del archivo
 * lleva la cantidad de filas.
 *
 * Va con TTL 0 porque una entrada fresca no se puede invalidar "por tamaño"
 * sin leer la fuente primero, y leer para decidir si hay que leer cuesta lo
 * mismo que leer. Lo que se verifica acá es que el snapshot viejo y el nuevo
 * conviven, no que la caché adivine el tamaño.
 */
$interna2 = new ConexionContadora([
    'Empleados' => ['encabezado' => ['id', 'Estado'], 'filas' => [['1', '1'], ['2', '1'], ['3', '1']]],
]);
$crece = new CacheConexion($interna2, $dir, 0);
$crece->leer('Empleados');
Prueba::igual(1, $interna2->lecturas, 'el snapshot de otro tamaño se lee de la fuente');
Prueba::afirmar(
    count(glob($dir . '/empleados-*.json')) >= 2,
    'la clave por cantidad de filas deja las dos entradas'
);

/* Un archivo corrupto no rompe: se relee de la fuente. */
file_put_contents($dir . '/asistencias-1.json', 'esto no es json');
$roto = new CacheConexion($interna, $dir, 60);
try {
    $roto->leer('Asistencias');
    Prueba::afirmar(true, 'un snapshot corrupto se relee sin romper');
} catch (\Throwable $e) {
    Prueba::afirmar(false, 'un snapshot corrupto no debe romper: ' . $e->getMessage());
}

/*
 * Purgar el snapshot: es lo que hace el boton "Actualizar datos" cuando el
 * operador agregado filas a la hoja y quiere verlas ya (sin esperar el TTL).
 */
$antes = $interna->lecturas;
$borrados = $cache->purgar();
Prueba::afirmar($borrados > 0, 'purgar borra los snapshots que habia');
Prueba::igual(0, count(glob($dir . '/*.json')), 'y no queda ningun snapshot en disco');
$cache->leer('Empleados');
Prueba::igual($antes + 1, $interna->lecturas, 'despues de purgar, la lectura va a la fuente');

/*
 * Purgar UNA pestaña: al asignar un participante se escribe en Asistencias y
 * no tiene que invalidar Empleados (4.519 filas). Purgar todo obligaba a
 * releer del Google lo que no habia cambiado, y la busqueda que seguia a la
 * asignacion pasaba de 140 ms a 1,5 s.
 */
$cache->leer('Empleados');
$cache->leer('Asistencias');
Prueba::igual(2, count(glob($dir . '/*.json')), 'hay un snapshot por pestaña');
$lecturasAntes = $interna->lecturas;
$cache->purgar('Asistencias');
Prueba::igual(1, count(glob($dir . '/*.json')), 'purgar una pestaña deja la otra');
Prueba::contiene('empleados-', implode(',', glob($dir . '/*.json')), 'la que queda es la de Empleados');
$cache->leer('Empleados');
Prueba::igual($lecturasAntes, $interna->lecturas, 'Empleados sigue en la caché: no se relee');
$cache->leer('Asistencias');
Prueba::igual($lecturasAntes + 1, $interna->lecturas, 'Asistencias sí se relee (cambió)');

foreach (glob($dir . '/*.json') ?: [] as $f) {
    unlink($f);
}
rmdir($dir);

/*
 * Escribir ACTUALIZA el snapshot en vez de invalidarlo.
 *
 * Antes se purgaba la pestaña: al asignar un participante, la búsqueda que
 * seguía releía `Asistencias` (3.872 filas) de Google — casi un segundo y
 * medio. Si sabemos exactamente qué fila se agregó o cambió, no hay por qué
 * releer todo. Y si no hay snapshot vivo, se purga y la próxima lectura va a
 * la fuente, como siempre.
 */
Prueba::grupo('al escribir se actualiza el snapshot, no se relee la hoja');

$dirEsc = sys_get_temp_dir() . '/asistencia-cache-esc-' . bin2hex(random_bytes(4));
mkdir($dirEsc, 0777, true);
$internaEsc = new ConexionContadora();
$cacheEsc = new CacheConexion($internaEsc, $dirEsc, 60);

$cacheEsc->leer('Asistencias');
Prueba::igual(1, $internaEsc->lecturas, 'lectura inicial: va a la fuente');
Prueba::igual(1, count(glob($dirEsc . '/asistencias-*.json')), 'queda un snapshot de Asistencias');

$cacheEsc->agregarFila('Asistencias', ['2', '20']);
Prueba::igual(1, $internaEsc->escrituras, 'la fila se escribió en la fuente');
$leidos = $cacheEsc->leer('Asistencias');
Prueba::igual(1, $internaEsc->lecturas, 'agregar una fila NO obliga a releer la hoja');
Prueba::igual(2, count($leidos['filas']), 'el snapshot ya trae la fila nueva');
Prueba::igual(['2', '20'], $leidos['filas'][1], 'y es exactamente la fila escrita');
Prueba::igual(1, count(glob($dirEsc . '/asistencias-*.json')), 'el snapshot viejo se reemplazó (no quedan dos)');

$cacheEsc->actualizarFila('Asistencias', 0, ['1', '21']);
$leidos = $cacheEsc->leer('Asistencias');
Prueba::igual(1, $internaEsc->lecturas, 'actualizar una fila tampoco relee la hoja');
Prueba::igual(['1', '21'], $leidos['filas'][0], 'el snapshot trae la fila actualizada');

/* Con el TTL vencido no se extiende la vida de un snapshot viejo. */
$cacheVencida = new CacheConexion($internaEsc, $dirEsc, 0);
$cacheVencida->agregarFila('Asistencias', ['3', '20']);
Prueba::igual(0, count(glob($dirEsc . '/asistencias-*.json')), 'snapshot vencido: se purga en vez de refrescarlo');
$lecturasAntesEsc = $internaEsc->lecturas;
$cacheVencida->leer('Asistencias');
Prueba::igual($lecturasAntesEsc + 1, $internaEsc->lecturas, 'y la próxima lectura va a la fuente');

foreach (glob($dirEsc . '/*.json') ?: [] as $f) {
    unlink($f);
}
rmdir($dirEsc);

/*
 * `login` NO se guarda en disco: la hoja trae la columna `Contraseña` de la
 * app vieja en texto plano. La auditoría la lee para escribir, pero no puede
 * dejar una copia en `storage/cache`.
 */
Prueba::grupo('la pestaña login no se cachea en disco (trae contraseñas legacy)');

$dirLogin = sys_get_temp_dir() . '/asistencia-cache-login-' . bin2hex(random_bytes(4));
mkdir($dirLogin, 0777, true);
$internaLogin = new ConexionContadora([
    'login' => ['encabezado' => ['id_login', 'Contraseña'], 'filas' => [['88edf97d', '123']]],
]);
$cacheLogin = new CacheConexion($internaLogin, $dirLogin, 60);
$leidoLogin = $cacheLogin->leer('login');
Prueba::igual(1, $internaLogin->lecturas, 'login se lee de la fuente');
Prueba::igual(0, count(glob($dirLogin . '/login-*.json') ?: []), 'leer login no escribe snapshot en disco');
$cacheLogin->leer('login');
Prueba::igual(1, $internaLogin->lecturas, 'en el mismo request se memoiza (no repele a Google)');
$otroRequest = new CacheConexion($internaLogin, $dirLogin, 60);
$otroRequest->leer('login');
Prueba::igual(2, $internaLogin->lecturas, 'en otro request login vuelve a la fuente (no hay snapshot)');
$cacheLogin->agregarFila('login', ['nuevo', '']);
Prueba::igual(0, count(glob($dirLogin . '/login-*.json') ?: []), 'agregar a login tampoco escribe snapshot');
Prueba::igual(['id_login', 'Contraseña'], $leidoLogin['encabezado'], 'la lectura sí devuelve la tabla para poder escribir');
rmdir($dirLogin);

// --------------------------------------------------------------------------
/*
 * La URL de autorización: el scope tiene que llegar limpio a Google.
 *
 * createAuthUrl($scope, $queryParams) aplana su primer argumento como scopes:
 * si ahí se le pasa un array asociativo ('scope' => ..., 'access_type' => ...),
 * los VALORES se pegan como scopes y Google responde 400 invalid_scope
 * ('...drive.file offline consent 1'). Este test clava el contrato para que
 * no vuelva a pasar: el scope es exactamente SCOPES, nada más.
 */
Prueba::grupo('la URL de autorización lleva el scope limpio');

$dirOAuth = sys_get_temp_dir() . '/asistencia-oauth-' . bin2hex(random_bytes(4));
mkdir($dirOAuth, 0777, true);
file_put_contents($dirOAuth . '/oauth-client.json', json_encode([
    'web' => [
        'client_id' => '000000000000-test.apps.googleusercontent.com',
        'client_secret' => 'secreto-de-prueba',
        'auth_uri' => 'https://accounts.google.com/o/oauth2/auth',
        'token_uri' => 'https://oauth2.googleapis.com/token',
        'redirect_uris' => ['http://localhost:8088/callback'],
    ],
]));

$redirectPrevio = $_ENV['OAUTH_REDIRECT_URI'] ?? null;
$_ENV['OAUTH_REDIRECT_URI'] = 'http://localhost:8088/callback';

$url = (new GoogleClientFactory($dirOAuth))->authUrl();
parse_str((string)parse_url($url, PHP_URL_QUERY), $params);

Prueba::igual(
    implode(' ', GoogleClientFactory::SCOPES),
    $params['scope'] ?? null,
    'el scope es exactamente los scopes pedidos, sin valores pegados'
);
Prueba::igual('http://localhost:8088/callback', $params['redirect_uri'] ?? null, 'el redirect_uri es el configurado');
Prueba::igual('code', $params['response_type'] ?? null, 'response_type=code');
Prueba::igual('offline', $params['access_type'] ?? null, 'access_type=offline (refresh token)');
Prueba::igual('consent', $params['prompt'] ?? null, 'prompt=consent');

if ($redirectPrevio === null) {
    unset($_ENV['OAUTH_REDIRECT_URI']);
} else {
    $_ENV['OAUTH_REDIRECT_URI'] = $redirectPrevio;
}
unlink($dirOAuth . '/oauth-client.json');
rmdir($dirOAuth);

// --------------------------------------------------------------------------
/*
 * client() con un token ya guardado.
 *
 * El token que guarda storeTokenFromCode() trae created + expires_in, NO
 * expires_at. El guard viejo leía $token['expires_at'] (clave que no existe),
 * creía que estaba vencido y llamaba refreshToken() sin argumentos, que en
 * google/apiclient v2 es refreshToken($refreshToken) y revienta con un
 * TypeError. Lo correcto es isAccessTokenExpired() y
 * fetchAccessTokenWithRefreshToken().
 *
 * Estas dos ramas se prueban sin red: la de refresco real se verifica contra
 * el servidor, porque ahí sí hay un round-trip a Google.
 */
Prueba::grupo('client() con token guardado');

$dirToken = sys_get_temp_dir() . '/asistencia-token-' . bin2hex(random_bytes(4));
mkdir($dirToken, 0777, true);
file_put_contents($dirToken . '/oauth-client.json', json_encode([
    'web' => [
        'client_id' => '000000000000-test.apps.googleusercontent.com',
        'client_secret' => 'secreto-de-prueba',
        'auth_uri' => 'https://accounts.google.com/o/oauth2/auth',
        'token_uri' => 'https://oauth2.googleapis.com/token',
        'redirect_uris' => ['http://localhost:8088/callback'],
    ],
]));
$credencialPrevia = $_ENV['GOOGLE_APPLICATION_CREDENTIALS'] ?? null;
$_ENV['GOOGLE_APPLICATION_CREDENTIALS'] = ''; /* que no gane una service account */

/* Vigente: tiene que devolver el cliente tal cual, sin ir a Google. */
file_put_contents($dirToken . '/tokens.json', json_encode([
    'access_token' => 'token-de-prueba',
    'refresh_token' => 'refresh-de-prueba',
    'expires_in' => 3600,
    'created' => time(),
]));
$cliente = null;
$errorVigente = null;
try {
    $cliente = (new GoogleClientFactory($dirToken))->client();
} catch (\Throwable $e) {
    $errorVigente = get_class($e) . ': ' . $e->getMessage();
}
Prueba::igual(null, $errorVigente, 'con token vigente no se refresca ni se rompe');
Prueba::igual('token-de-prueba', $cliente?->getAccessToken()['access_token'] ?? null, 'devuelve el mismo access token, sin ir a Google');
Prueba::afirmar($cliente !== null && !$cliente->isAccessTokenExpired(), 'y el token sigue vigente');

/* Vencido y sin refresh token: error explícito, no un TypeError de argumentos. */
file_put_contents($dirToken . '/tokens.json', json_encode([
    'access_token' => 'token-de-prueba',
    'expires_in' => 3600,
    'created' => time() - 7200,
]));
$error = null;
try {
    (new GoogleClientFactory($dirToken))->client();
} catch (\TypeError $e) {
    $error = 'TypeError: ' . $e->getMessage();
} catch (\RuntimeException $e) {
    $error = $e->getMessage();
}
Prueba::afirmar(!str_contains((string)$error, 'TypeError'), 'vencido sin refresh token no revienta con un error de argumentos');
Prueba::contiene('/auth/login', (string)$error, 'y dice cómo volver a autorizar');

if ($credencialPrevia === null) {
    unset($_ENV['GOOGLE_APPLICATION_CREDENTIALS']);
} else {
    $_ENV['GOOGLE_APPLICATION_CREDENTIALS'] = $credencialPrevia;
}
unlink($dirToken . '/tokens.json');
unlink($dirToken . '/oauth-client.json');
rmdir($dirToken);

Prueba::cerrar();
