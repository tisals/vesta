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

require_once $root . '/config/routes.php';

$factory = new App\GoogleClientFactory($root . '/secrets');
$router = new App\Router();

/** helper: responder JSON */
$json = static function ($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
};

// ------------------------------------------------------------------ salud ----
$router->get('/api/salud', function () use ($factory, $json): void {
    $json([
        'ok' => true,
        'modo' => $factory->isServiceAccount() ? 'service account' : 'oauth',
        'autorizado' => $factory->hasRefreshToken(),
        'sheet_registro' => $_ENV['GOOGLE_SHEET_REGISTRO_ID'] ?? null,
        'sheet_maestra' => $_ENV['GOOGLE_SHEET_MAESTRA_ID'] ?? null,
    ]);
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
