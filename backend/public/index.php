<?php
/**
 * Bootstrap. Same shape as Horas-extras/public/index.php: dotenv, autoload,
 * router, dispatch. Everything the app needs -- the Sheets credential -- stays
 * on the server. The browser never sees it.
 */

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/../storage/logs/php_error.log');

$root = dirname(__DIR__);

require_once $root . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable($root);
$dotenv->safeLoad();

spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\')) {
        $p = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (file_exists($p)) {
            require_once $p;
        }
    }
});

$factory = new App\GoogleClientFactory($root . '/secrets');

/*
 * Orígenes cruzados permitidos. La PWA y la API pueden quedar en el mismo
 * origen (no hace falta CORS), pero si el bundle estático vive en otro host,
 * esta es la lista blanca. Nunca '*'.
 */
$origenes = array_values(array_filter(array_map(
    'trim',
    explode(',', (string)($_ENV['APP_ORIGINS'] ?? ''))
)));
$router = new App\Router($origenes);

/** La capa de conexión con caché de snapshots: una sola por request. */
$conexion = null;
$capa = static function () use ($root, &$conexion): App\ConnectionLayer {
    if ($conexion === null) {
        $conexion = App\FabricaConexion::conCache(App\FabricaConexion::desdeEntorno($root), $root);
    }
    return $conexion;
};

/** helper: responder JSON */
$json = static function ($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
};

// ------------------------------------------------------------------ salud ----
$router->get('/api/salud', function () use ($factory, $capa, $json): void {
    $json([
        'ok' => true,
        'modo' => $factory->isServiceAccount() ? 'service account' : 'oauth',
        'autorizado' => $factory->hasRefreshToken(),
        'capa' => $capa()->nombre(),
        'sheet_registro' => $_ENV['GOOGLE_SHEET_REGISTRO_ID'] ?? null,
        'sheet_maestra' => $_ENV['GOOGLE_SHEET_MAESTRA_ID'] ?? null,
    ]);
});

// ------------------------------------------------- la PWA de lectura (BRP) ----
// Solo lectura: la PWA consulta, no escribe. La escritura sigue siendo AppSheet.

/** Selector de evaluación: qué hay, de qué entidad y con cuánta gente. */
$router->get('/api/evaluaciones', function () use ($capa, $json): void {
    try {
        $conexion = $capa();
        $servicio = new App\EvaluacionesService($conexion);
        $json(['ok' => true, 'fuente' => $conexion->nombre(), 'evaluaciones' => $servicio->listar()]);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
});

/** Cobertura y asistencia de una evaluación, con sus filtros. */
$router->get('/api/cobertura', function () use ($capa, $json): void {
    $evaluacion = trim((string)($_GET['evaluacion'] ?? ''));
    if ($evaluacion === '') {
        $json(['ok' => false, 'error' => 'Falta el parámetro evaluacion.'], 400);
        return;
    }
    $filtros = [];
    foreach ([
        'entidad', 'ciudad', 'region', 'area_1', 'area_2', 'area_3', 'area_4',
        'cargo', 'sede', 'forma', 'dimension', 'desde', 'hasta',
    ] as $clave) {
        $valor = trim((string)($_GET[$clave] ?? ''));
        if ($valor !== '') {
            $filtros[$clave] = $valor;
        }
    }
    try {
        $conexion = $capa();
        $servicio = new App\CoverageService($conexion);
        $payload = $servicio->calcular($evaluacion, $filtros);
        $json(['ok' => true, 'fuente' => $conexion->nombre()] + $payload);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
});

/** Callback SSO estándar: intercambia `code`, valida en /me/identity y redirige a la PWA. */
$router->get('/sso/callback', function () use ($json): void {
    $code = trim((string)($_GET['code'] ?? ''));
    if ($code === '') {
        $json(['ok' => false, 'error' => 'Falta el parámetro code de SSO.'], 400);
        return;
    }
    $token = App\SsoAuth::intercambiarCode($code);
    if ($token === null) {
        $json(['ok' => false, 'error' => 'No se pudo intercambiar el code de SSO.'], 401);
        return;
    }
    $identidad = App\SsoAuth::validarIdentidad($token);
    if ($identidad === null) {
        $json(['ok' => false, 'error' => 'Identidad inválida en /me/identity.'], 401);
        return;
    }
    App\SsoAuth::asegurarSesion();
    $_SESSION['brp_sso'] = ['identidad' => $identidad];
    header('Location: /pwa/');
});

/** Identidad actual de la sesión SSO (o 401 con loginUrl). */
$router->get('/api/me', function () use ($json): void {
    if (!App\SsoAuth::estaHabilitado()) {
        $json(['ok' => true, 'sso' => false, 'identidad' => null]);
        return;
    }
    $identidad = App\SsoAuth::usuarioActual();
    if ($identidad === null) {
        $json(['ok' => false, 'error' => 'No autenticado.', 'loginUrl' => App\SsoAuth::shellUrl()], 401);
        return;
    }
    $json(['ok' => true, 'sso' => true, 'identidad' => $identidad]);
});

/** Exportación CSV de empleados activos sin asistencia registrada. */
$router->get('/api/faltantes', function () use ($capa, $json): void {
    $evaluacion = trim((string)($_GET['evaluacion'] ?? ''));
    if ($evaluacion === '') {
        $json(['ok' => false, 'error' => 'Falta el parámetro evaluacion.'], 400);
        return;
    }
    $filtros = [];
    foreach ([
        'entidad', 'ciudad', 'region', 'area_1', 'area_2', 'area_3', 'area_4',
        'cargo', 'sede', 'forma', 'dimension', 'grupo', 'desde', 'hasta',
    ] as $clave) {
        $valor = trim((string)($_GET[$clave] ?? ''));
        if ($valor !== '') {
            $filtros[$clave] = $valor;
        }
    }
    try {
        $conexion = $capa();
        $servicio = new App\CoverageService($conexion);
        $csv = $servicio->faltantesCsv($evaluacion, $filtros);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="faltantes.csv"');
        echo $csv;
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
});

/** Resultados BRP (gauges) de la tabulación vigente, por dimensión y grupo. */
$router->get('/api/resultados', function () use ($capa, $json): void {
    $evaluacion = trim((string)($_GET['evaluacion'] ?? ''));
    if ($evaluacion === '') {
        $json(['ok' => false, 'error' => 'Falta el parámetro evaluacion.'], 400);
        return;
    }
    $dimension = trim((string)($_GET['dimension'] ?? ''));
    $grupo = trim((string)($_GET['grupo'] ?? ''));
    $entidad = trim((string)($_GET['entidad'] ?? ''));
    try {
        $conexion = $capa();
        $servicio = new App\ResultadosService($conexion);
        $payload = $servicio->consultar(
            $evaluacion,
            $dimension !== '' ? $dimension : null,
            $grupo !== '' ? $grupo : null,
            $entidad !== '' ? $entidad : null
        );
        $json(['ok' => true, 'fuente' => $conexion->nombre()] + $payload);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
});

// ------------------------------------------------------- authorizing --------
$router->get('/auth/login', function () use ($factory): void {
    try {
        header('Location: ' . $factory->authUrl());
    } catch (Throwable $e) {
        http_response_code(500);
        echo 'Error iniciando la autorizacion: ' . htmlspecialchars($e->getMessage());
    }
});

$router->get('/auth/callback', function () use ($factory): void {
    try {
        $factory->storeTokenFromCode($_GET['code'] ?? '');
        header('Location: /');
    } catch (Throwable $e) {
        http_response_code(500);
        echo 'Error completando la autorizacion: ' . htmlspecialchars($e->getMessage());
    }
});

/*
 * Alias: el redirect URI registrado en Google Cloud es '/callback', no
 * '/auth/callback'. Google exige coincidencia exacta, así que esta ruta
 * existe para que el flujo no dependa de editar la consola.
 */
$router->get('/callback', function () use ($factory): void {
    try {
        $factory->storeTokenFromCode($_GET['code'] ?? '');
        header('Location: /');
    } catch (Throwable $e) {
        http_response_code(500);
        echo 'Error completando la autorizacion: ' . htmlspecialchars($e->getMessage());
    }
});

// --------------------------------------------------------------- las fotos ----
// The operator decides by looking at the paper. The id is the pipeline's
// (img-36), not a file name: images.manifest.json maps it.
$catalogo = new App\CatalogoFotos($root . '/../bench');
$router->get('/foto/{id}', function (array $p) use ($catalogo): void {
    $catalogo->servir($p['id']);
});

// --------------------------------------------------------------- el cruce ----
$router->get('/api/cruce', function () use ($root, $json): void {
    $file = $root . '/../bench/out-71/registro.json';
    if (!file_exists($file)) {
        $json(['error' => 'falta bench/out-71/registro.json'], 404);
        return;
    }
    header('Content-Type: application/json; charset=utf-8');
    readfile($file);
});

/** Escribir el cruce completo en la planilla, una fila por foto. */
$router->post('/api/push', function () use ($factory, $root, $json): void {
    try {
        $writer = App\CruceWriter::fromEnv($factory);
        $csv = $root . '/../bench/out-71/registro-por-archivo.csv';
        if (!file_exists($csv)) {
            throw new RuntimeException('falta bench/out-71/registro-por-archivo.csv');
        }
        $raw = (string)file_get_contents($csv);
        $lines = explode("\n", trim($raw));
        $header = str_getcsv(array_shift($lines), ';');
        $rows = array_map(static fn($l) => str_getcsv($l, ';'), $lines);
        $writer->replace('Cruce', $header, $rows);
        $json(['ok' => true, 'filas' => count($rows), 'tab' => 'Cruce']);
    } catch (Throwable $e) {
        $json(['error' => $e->getMessage()], 500);
    }
});

/** Guardar las correcciones del operador. */
$router->post('/api/correcciones', function () use ($factory, $root, $json): void {
    try {
        $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $correcciones = $in['correcciones'] ?? [];
        $registro = $in['registro'] ?? [];
        if (!$correcciones) {
            throw new RuntimeException('no vinieron correcciones');
        }
        $writer = App\CruceWriter::fromEnv($factory);
        $header = ['idProgramacion', 'archivo', 'fecha', 'hora', 'totalAnterior', 'totalCorregido'];
        $rows = [];
        foreach ($correcciones as $c) {
            $p = null;
            foreach ($registro as $x) {
                if (($x['archivo'] ?? '') === ($c['archivo'] ?? '')) {
                    $p = $x;
                    break;
                }
            }
            $rows[] = [
                $p['idProgramacion'] ?? ($c['id'] ?? ''),
                $c['archivo'] ?? '',
                $p['fecha'] ?? '',
                $p['hora'] ?? '',
                $c['totalAnterior'] ?? '',
                $c['totalCorregido'] ?? '',
            ];
        }
        $writer->replace('Correcciones', $header, $rows);
        $json(['ok' => true, 'correcciones' => count($rows), 'tab' => 'Correcciones']);
    } catch (Throwable $e) {
        $json(['error' => $e->getMessage()], 500);
    }
});

// -------------------------------------------------------------- la pagina ----
$router->get('/', function (): void {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/../public/index.html');
});

$router->dispatch();
