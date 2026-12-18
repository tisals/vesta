<?php
/**
 * Router. La forma sigue a Horas-extras: una clase plana, despachada desde
 * public/index.php, con el front y la API servidos por el mismo proceso.
 *
 * Las rutas pueden llevar parámetros: '/foto/{id}'.
 *
 * CORS: el front puede vivir en otro origen (el bundle estático en el
 * subdominio de Hostinger, la API en el VPS). Se emite el origen EXACTO de la
 * lista de permitidos, nunca '*', y se responde el preflight. Si el request es
 * del mismo origen (o no trae Origin: curl, same-origin), no hace falta CORS.
 *
 * El Router guarda el código y las cabeceras que aplicó porque en CLI
 * (headers_list()) no hay forma de leerlas, y así el comportamiento se puede
 * probar sin levantar un servidor.
 */

namespace App;

class Router
{
    /** @var array<string, array<int, array{0:string,1:callable}>> */
    private array $routes = [];

    /** @var array<string, string> */
    private array $cabeceras = [];

    private int $codigo = 200;

    private const METODOS = 'GET, OPTIONS';
    private const CABECERAS = 'Content-Type, Authorization';
    private const MAX_AGE = '600';

    /**
     * @param string[] $origenes orígenes cruzados permitidos (APP_ORIGINS).
     */
    public function __construct(private array $origenes = [])
    {
    }

    public function get(string $path, callable $handler): void
    {
        $this->routes['GET'][] = [$path, $handler];
    }

    public function post(string $path, callable $handler): void
    {
        $this->routes['POST'][] = [$path, $handler];
    }

    public function codigo(): int
    {
        return $this->codigo;
    }

    /** @return array<string, string> */
    public function cabeceras(): array
    {
        return $this->cabeceras;
    }

    public function dispatch(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $path = rtrim($path, '/') ?: '/';

        $origen = $_SERVER['HTTP_ORIGIN'] ?? null;

        if (is_string($origen) && $origen !== '' && !$this->esMismoOrigen($origen)) {
            if (!$this->permitido($origen)) {
                $this->estado(403);
                $this->cabecera('Content-Type', 'application/json; charset=utf-8');
                echo json_encode([
                    'error' => 'origen no permitido',
                    'nota' => 'Este origen no está en APP_ORIGINS. La API no responde a orígenes cruzados no autorizados.',
                ], JSON_UNESCAPED_UNICODE);
                return;
            }
            $this->cabecera('Access-Control-Allow-Origin', $origen);
            $this->cabecera('Vary', 'Origin');
            $this->cabecera('Access-Control-Allow-Methods', self::METODOS);
            $this->cabecera('Access-Control-Allow-Headers', self::CABECERAS);
            $this->cabecera('Access-Control-Max-Age', self::MAX_AGE);
        }

        /* El navegador pregunta antes de la petición real: se responde aunque la
           ruta no exista, porque el preflight no la conoce. */
        if ($method === 'OPTIONS') {
            $this->estado(204);
            return;
        }

        foreach ($this->routes[$method] ?? [] as [$pattern, $handler]) {
            $regex = '#^' . preg_replace('#\{([A-Za-z_][A-Za-z0-9_]*)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
            if (preg_match($regex, $path, $m)) {
                $params = [];
                foreach ($m as $k => $v) {
                    if (!is_int($k)) {
                        $params[$k] = $v;
                    }
                }
                $handler($params);
                return;
            }
        }

        /*
         * Archivos estáticos de public/.
         *
         * realpath() resuelve '..' y symlinks, y falla si el archivo no existe;
         * después se exige que el resultado quede DENTRO de public/. Sin ese
         * segundo paso, '/../.env' serviría la credencial de Google: se probó
         * y devolvía 200 con el contenido. El server web normaliza '..' antes
         * de llegar a PHP, pero el Router no puede depender de eso.
         */
        $publico = realpath(__DIR__ . '/../public');
        $file = $publico === false ? false : realpath($publico . $path);
        if ($file !== false && is_dir($file)) {
            $indice = realpath($file . DIRECTORY_SEPARATOR . 'index.html');
            $file = $indice === false ? false : $indice;
        }
        $dentro = $publico !== false
            && $file !== false
            && str_starts_with($file, $publico . DIRECTORY_SEPARATOR);

        if ($path !== '/' && $dentro && is_file($file)) {
            $types = ['html' => 'text/html; charset=utf-8', 'js' => 'application/javascript; charset=utf-8',
                'mjs' => 'text/javascript; charset=utf-8',
                'css' => 'text/css; charset=utf-8', 'json' => 'application/json; charset=utf-8',
                'webmanifest' => 'application/manifest+json; charset=utf-8',
                'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'svg' => 'image/svg+xml',
                'ico' => 'image/x-icon', 'webp' => 'image/webp'];
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $this->cabecera('Content-Type', $types[$ext] ?? 'application/octet-stream');
            readfile($file);
            return;
        }

        $this->estado(404);
        $this->cabecera('Content-Type', 'text/plain; charset=utf-8');
        echo 'no encontrado';
    }

    private function cabecera(string $nombre, string $valor): void
    {
        $this->cabeceras[$nombre] = $valor;
        /* En CLI no hay cabeceras HTTP: header() avisa y no sirve de nada. */
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header($nombre . ': ' . $valor);
        }
    }

    private function estado(int $codigo): void
    {
        $this->codigo = $codigo;
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            http_response_code($codigo);
        }
    }

    /** El mismo origen no es un request cruzado: no necesita CORS. */
    private function esMismoOrigen(string $origen): bool
    {
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if ($host === '') {
            return false;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? '') === '443')
            || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        return self::normalizarOrigen($origen) === self::normalizarOrigen(($https ? 'https://' : 'http://') . $host);
    }

    private function permitido(string $origen): bool
    {
        $buscado = self::normalizarOrigen($origen);
        foreach ($this->origenes as $permitido) {
            if ($buscado === self::normalizarOrigen((string)$permitido)) {
                return true;
            }
        }
        return false;
    }

    /** El origen se compara sin la barra final y sin distinguir mayúsculas. */
    private static function normalizarOrigen(string $origen): string
    {
        return strtolower(rtrim(trim($origen), '/'));
    }
}
