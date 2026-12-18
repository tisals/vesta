<?php
/**
 * Router: CORS exacto, preflight y preservación del comportamiento previo.
 *
 * El Router registra las cabeceras que aplica, así el comportamiento se puede
 * verificar en CLI (donde headers_list() no devuelve nada). El cable real se
 * comprueba aparte, con curl contra el server.
 *
 * Run: php tests/php/router.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\Router;

const ORIGEN_PERMITIDO = 'https://brp.deseguridad.net';

/**
 * Corre un request contra el Router y devuelve [codigo, cabeceras, cuerpo].
 *
 * @return array{0:int,1:array<string,string>,2:string}
 */
function correr(Router $router, string $metodo, string $ruta, ?string $origen = null): array
{
    $_SERVER['REQUEST_METHOD'] = $metodo;
    $_SERVER['REQUEST_URI'] = $ruta;
    $_SERVER['HTTP_HOST'] = 'localhost:8090';
    if ($origen === null) {
        unset($_SERVER['HTTP_ORIGIN']);
    } else {
        $_SERVER['HTTP_ORIGIN'] = $origen;
    }
    ob_start();
    $router->dispatch();
    $cuerpo = (string)ob_get_clean();
    return [$router->codigo(), $router->cabeceras(), $cuerpo];
}

function routerDePrueba(): Router
{
    $router = new Router([ORIGEN_PERMITIDO, 'http://localhost:8090']);
    /*
     * El handler NO llama a header()/http_response_code(): en CLI ya hay salida
     * y PHP avisa. El Router registra sus propias cabeceras y código, que es lo
     * que se verifica acá.
     */
    $router->get('/api/prueba', function (): void {
        echo '{"dato":"secreto"}';
    });
    return $router;
}

// --------------------------------------------------------------------------
Prueba::grupo('CORS: origen permitido');

[$codigo, $cabeceras, $cuerpo] = correr(routerDePrueba(), 'GET', '/api/prueba', ORIGEN_PERMITIDO);
Prueba::igual(ORIGEN_PERMITIDO, $cabeceras['Access-Control-Allow-Origin'] ?? null, 'devuelve el origen exacto, nunca *');
Prueba::igual('Origin', $cabeceras['Vary'] ?? null, 'Vary: Origin');
Prueba::igual('GET, OPTIONS', $cabeceras['Access-Control-Allow-Methods'] ?? null, 'métodos permitidos');
Prueba::igual('Content-Type, Authorization', $cabeceras['Access-Control-Allow-Headers'] ?? null, 'headers permitidos');
Prueba::igual('600', $cabeceras['Access-Control-Max-Age'] ?? null, 'max-age del preflight');
Prueba::contiene('secreto', $cuerpo, 'con origen permitido sí hay datos');

// --------------------------------------------------------------------------
Prueba::grupo('CORS: origen no permitido');

[$codigo, $cabeceras, $cuerpo] = correr(routerDePrueba(), 'GET', '/api/prueba', 'https://evil.example');
Prueba::igual(403, $codigo, 'origen no permitido → 403');
Prueba::afirmar(!isset($cabeceras['Access-Control-Allow-Origin']), 'no manda Access-Control-Allow-Origin');
Prueba::afirmar(!str_contains($cuerpo, 'secreto'), 'la respuesta NO lleva datos');
Prueba::contiene('origen no permitido', $cuerpo, 'explica el motivo');

// --------------------------------------------------------------------------
Prueba::grupo('CORS: preflight');

[$codigo, $cabeceras, $cuerpo] = correr(routerDePrueba(), 'OPTIONS', '/api/prueba', ORIGEN_PERMITIDO);
Prueba::igual(204, $codigo, 'preflight permitido → 204');
Prueba::igual('', $cuerpo, 'el preflight no lleva cuerpo');
Prueba::igual(ORIGEN_PERMITIDO, $cabeceras['Access-Control-Allow-Origin'] ?? null, 'el preflight devuelve el origen');
Prueba::igual('GET, OPTIONS', $cabeceras['Access-Control-Allow-Methods'] ?? null, 'el preflight declara los métodos');
Prueba::igual('Content-Type, Authorization', $cabeceras['Access-Control-Allow-Headers'] ?? null, 'el preflight declara los headers');
Prueba::igual('600', $cabeceras['Access-Control-Max-Age'] ?? null, 'el preflight declara el max-age');

[$codigo, $cabeceras, $cuerpo] = correr(routerDePrueba(), 'OPTIONS', '/api/prueba', 'https://evil.example');
Prueba::igual(403, $codigo, 'preflight de origen ajeno → 403');
Prueba::afirmar(!isset($cabeceras['Access-Control-Allow-Origin']), 'el preflight ajeno no manda ACAO');

/* El preflight funciona aunque la ruta no exista: el navegador pregunta antes. */
[$codigo, , ] = correr(routerDePrueba(), 'OPTIONS', '/api/no-existe', ORIGEN_PERMITIDO);
Prueba::igual(204, $codigo, 'preflight sobre una ruta desconocida también responde');

// --------------------------------------------------------------------------
Prueba::grupo('sin Origin y mismo origen');

[$codigo, $cabeceras, $cuerpo] = correr(routerDePrueba(), 'GET', '/api/prueba');
Prueba::contiene('secreto', $cuerpo, 'sin Origin (curl, mismo origen) la API responde');
Prueba::afirmar(!isset($cabeceras['Access-Control-Allow-Origin']), 'sin Origin no hace falta ACAO');

[$codigo, $cabeceras, $cuerpo] = correr(routerDePrueba(), 'GET', '/api/prueba', 'http://localhost:8090');
Prueba::contiene('secreto', $cuerpo, 'el mismo origen del server no se bloquea');
Prueba::afirmar(!isset($cabeceras['Access-Control-Allow-Origin']), 'mismo origen no necesita ACAO');

/* Sin lista configurada, cualquier origen cruzado se rechaza. */
$vacio = new Router([]);
$vacio->get('/api/prueba', function (): void {
    echo 'secreto';
});
[$codigo, $cabeceras, $cuerpo] = correr($vacio, 'GET', '/api/prueba', ORIGEN_PERMITIDO);
Prueba::igual(403, $codigo, 'sin APP_ORIGINS, un origen cruzado se rechaza');
Prueba::afirmar(!str_contains($cuerpo, 'secreto'), 'y no filtra datos');

// --------------------------------------------------------------------------
Prueba::grupo('comportamiento previo preservado');

[$codigo, , $cuerpo] = correr(routerDePrueba(), 'GET', '/api/no-existe');
Prueba::igual(404, $codigo, 'ruta desconocida → 404');
Prueba::contiene('no encontrado', $cuerpo, 'y el texto de siempre');

/* Los estáticos siguen saliendo de public/. */
$publico = dirname(__DIR__, 2) . '/public/index.html';
if (is_file($publico)) {
    [$codigo, $cabeceras, $cuerpo] = correr(routerDePrueba(), 'GET', '/index.html');
    Prueba::igual(200, $codigo, 'un estático de public/ se sirve');
    Prueba::contiene('text/html', $cabeceras['Content-Type'] ?? '', 'con su content-type');
    Prueba::afirmar($cuerpo !== '', 'y con contenido');
} else {
    Prueba::afirmar(true, 'public/index.html no existe en esta copia: se omite el caso');
}

/* Un POST same-origin sigue funcionando (el módulo ya escribía así). */
$conPost = new Router([ORIGEN_PERMITIDO]);
$conPost->post('/api/escritura', function (): void {
    echo 'escrito';
});
[$codigo, , $cuerpo] = correr($conPost, 'POST', '/api/escritura', 'http://localhost:8090');
Prueba::contiene('escrito', $cuerpo, 'un POST del mismo origen no se bloquea');

[$codigo, $cabeceras, $cuerpo] = correr($conPost, 'POST', '/api/escritura', 'https://evil.example');
Prueba::igual(403, $codigo, 'un POST desde un origen ajeno se rechaza');
Prueba::afirmar(!str_contains($cuerpo, 'escrito'), 'y no ejecuta la escritura');

// --------------------------------------------------------------------------
/*
 * El servidor web normaliza '..' antes de llegar a PHP, pero de eso no se
 * puede depender: el Router sirve archivos de disco y un '.env' con la
 * credencial de Google vive un nivel arriba de public/. Si el Router se usa
 * detrás de otro server (o con un proxy que no normaliza), esto sería una
 * fuga. La defensa va acá, no en la configuración del server.
 */
Prueba::grupo('el servidor de estáticos no sale de public/');

foreach (['/../.env', '/../src/Entorno.php', '/pwa/../../.env'] as $intento) {
    [$codigo, , $cuerpo] = correr(routerDePrueba(), 'GET', $intento);
    Prueba::igual(404, $codigo, 'no sirve ' . $intento);
    Prueba::afirmar(!str_contains($cuerpo, 'GOOGLE'), 'y el cuerpo no trae contenido de configuración');
}

Prueba::cerrar();
