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
$purgado = false;
$capa = static function () use ($root, &$conexion, &$purgado): App\ConnectionLayer {
    if ($conexion === null) {
        $conexion = App\FabricaConexion::conCache(App\FabricaConexion::desdeEntorno($root), $root);
    }
    /*
     * `?refrescar=1`: el operador acaba de cambiar la hoja y quiere ver los
     * datos ya. Se borra el snapshot de disco ANTES de leer, asi que lo que
     * sale es la hoja de verdad y no el cache de hace un minuto. Una vez por
     * pedido: el snapshot recien escrito no se vuelve a borrar.
     */
    if (!$purgado && isset($_GET['refrescar']) && $_GET['refrescar'] !== '') {
        $purgado = true;
        if ($conexion instanceof App\CacheConexion) {
            $conexion->purgar();
        }
    }
    return $conexion;
};

/** helper: responder JSON */
$json = static function ($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
};

/**
 * Guard de sesion.
 *
 * Las rutas de datos exigen sesion cuando el SSO esta configurado (o cuando
 * SSO_REQUIRED=1). Sin SSO -desarrollo local- siguen abiertas, y al servir
 * asi se deja una advertencia en el log: un modulo en Internet sin esto
 * expone datos de personas.
 */
$exigirSesion = static function () use ($json): bool {
    if (!App\SsoAuth::exigirSesionActiva()) {
        return true;
    }
    try {
        App\SsoAuth::exigirIdentidad();
        return true;
    } catch (App\SsoNoAutenticado $e) {
        $loginUrl = $e->loginUrl();
        $json([
            'ok' => false,
            'error' => $loginUrl === ''
                ? 'No autenticado, y este servidor no tiene configurado el portal de entrada para reingresar (SSO_SHELL_URL).'
                : 'No autenticado.',
            'loginUrl' => $loginUrl,
        ], 401);
        return false;
    }
};

/**
 * ¿Esta evaluacion esta dentro del alcance de cliente del usuario?
 *
 * Con el SSO apagado no hay filtro (desarrollo local). Con el SSO prendido, la
 * evaluacion tiene que pertenecer a uno de los clientes del usuario: si no,
 * 403 con el detalle del alcance (que clientes ve, cuales no se pudieron
 * emparejar y por que).
 */
$enAlcance = static function (App\ConnectionLayer $conexion, string $evaluacion) use ($json): bool {
    $permitidos = App\SsoAuth::permitidos();
    if ($permitidos === null) {
        return true;
    }
    if (App\Alcance::puedeVer($conexion, $evaluacion, $permitidos)) {
        return true;
    }
    $json([
        'ok' => false,
        'error' => 'Esta evaluacion no esta dentro de tu alcance de cliente.',
        'alcance' => App\SsoAuth::alcance(),
    ], 403);
    return false;
};

/**
 * Refresca el alcance de la sesión si está viejo.
 *
 * Se define antes que el refresco en sí (que se asigna más abajo, cuando ya
 * se sabe resolver el alcance): por eso va por referencia.
 */
$refrescarAlcance = null;

/** Envuelve un handler para que exija sesion antes de correrlo. */
$protegido = static function (callable $handler) use ($exigirSesion, &$refrescarAlcance): callable {
    return static function (array $params = []) use ($handler, $exigirSesion, &$refrescarAlcance): void {
        if (!$exigirSesion()) {
            return;
        }
        /*
         * El alcance se resuelve en el login y se cachea en la sesión: sin
         * esto, un cambio en el CRM (un NIT nuevo, la app asignada a otra
         * entidad) no se veía hasta que el usuario cerrara sesión. Si está
         * viejo, se re-resuelve solo.
         */
        if (is_callable($refrescarAlcance) && App\SsoAuth::alcanceAntiguo()) {
            $refrescarAlcance();
        }
        $handler($params);
    };
};

/**
 * Actor de la sesión actual resuelto a roles del módulo.
 *
 * La identidad del SSO es anidada (`usuario.{email, rol_id, rol_nombre}`),
 * no plana: leer `$identidad['email']` o `$identidad['rol']` daba null y el
 * menú/filtros quedaban apagados para todos. Roles::desdeIdentidad() resuelve
 * el mapa en un solo lugar (y degrada si el CRM manda el rol null).
 *
 * @return array<string, mixed>
 */
$actor = static function (): array {
    $sso = App\SsoAuth::estaHabilitado();
    $identidad = $sso ? App\SsoAuth::identidad() : null;
    return App\Roles::desdeIdentidad($identidad, $sso);
};

/**
 * Exige dueño (o admin/líder) y alcance de cliente sobre una programación.
 * Devuelve los datos de la programación, o null si ya respondió 403/404.
 *
 * @param array<string, mixed> $actor
 * @return array<string, mixed>|null
 */
$exigirProgramacion = static function (App\AsistenciaService $servicio, string $id, array $quien) use ($capa, $enAlcance, $json): ?array {
    try {
        $datos = $servicio->exigirAcceso($id, (string)$quien['email'], (bool)($quien['esAdmin'] || $quien['esLider']));
    } catch (App\AccesoDenegado $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], $e->getCode() ?: 403);
        return null;
    }
    if (!$enAlcance($capa(), (string)($datos['evaluacionId'] ?? ''))) {
        return null;
    }
    return $datos;
};

/**
 * Deja rastro de control de asistencia (S11) sin sumar la escritura a la
 * respuesta. `litespeed_finish_request` / `fastcgi_finish_request` entregan
 * la respuesta al cliente y recién después se hace el `append` a Google
 * (0,5–0,9 s). Si el SAPI no lo expone, se registra al terminar el script.
 */
$auditarAlSalir = static function (string $email, string $programacionId, string $evaluacionId) use ($capa): void {
    $registrar = static function () use ($capa, $email, $programacionId, $evaluacionId): void {
        try {
            (new App\AuditoriaService($capa()))->registrarControl(
                $email,
                $programacionId,
                $evaluacionId,
                App\SsoAuth::dispositivo()
            );
        } catch (Throwable $e) {
            error_log('asistencia/auditoria control: ' . $e->getMessage());
        }
    };
    foreach (['litespeed_finish_request', 'fastcgi_finish_request'] as $fin) {
        if (function_exists($fin)) {
            $fin();
            $registrar();
            return;
        }
    }
    register_shutdown_function($registrar);
};


/**
 * Sin SSO configurado, las rutas de datos NO exigen sesión: es lo que permite
 * trabajar en local. En un servidor público eso deja los datos abiertos, así
 * que se deja dicho en el log, no solo en la documentación.
 */
if (!App\SsoAuth::exigirSesionActiva()) {
    error_log(
        'asistencia: se sirve SIN SSO (MERCURIO_BASE_URL / SSO_APP_SLUG sin configurar). '
        . 'Las rutas de datos no exigen sesión. No publiques el módulo así.'
    );
}

// ------------------------------------------------------------------ salud ----
$router->get('/api/salud', function () use ($factory, $capa, $json, $root): void {
    $composer = @json_decode((string)@file_get_contents($root . '/composer.json'), true);
    /*
     * El chequeo de salud tiene que ser HONESTO: antes decia 'autorizado:
     * true' solo porque existia un refresh_token en el archivo, y la app
     * estaba caida con 500 mientras el endpoint juraba que todo bien.
     *
     * - Con service account: hay llave, y la llave no caduca.
     * - Con OAuth: hay refresh token Y no está vencido (Google lo caduca a
     *   los 7 días cuando la pantalla de consentimiento está en modo
     *   Pruebas; `refresh_expira_en` dice cuántos días le quedan).
     */
    $expira = $factory->refreshExpiraEnDias();
    $conServiceAccount = $factory->isServiceAccount();
    $autorizado = $conServiceAccount
        ? true
        : ($factory->hasRefreshToken() && ($expira === null || $expira > 0));
    $json([
        'ok' => true,
        'version' => $composer['version'] ?? '1.2.0',
        'modo' => $conServiceAccount ? 'service account' : 'oauth',
        'autorizado' => $autorizado,
        'refresh_expira_en' => $conServiceAccount ? null : $expira,
        'capa' => $capa()->nombre(),
        'sheet_registro' => $_ENV['GOOGLE_SHEET_REGISTRO_ID'] ?? null,
        'sheet_maestra' => $_ENV['GOOGLE_SHEET_MAESTRA_ID'] ?? null,
    ]);
});

// ------------------------------------------------- la PWA de lectura (BRP) ----
// Solo lectura: la PWA consulta, no escribe. La escritura sigue siendo AppSheet.

/**
 * Refresca el alcance de cliente de la sesión.
 *
 * A mano, para cuando el CRM cambió (un NIT nuevo, la app asignada a otra
 * entidad) y el usuario quiere verlo sin cerrar sesión. Con el refresco
 * automático (cada pocos minutos) esto es el atajo.
 */
$router->post('/api/alcance/refrescar', $protegido(function () use ($json, $refrescarAlcance): void {
    $refrescado = $refrescarAlcance();
    $json([
        'ok' => $refrescado,
        'alcance' => App\SsoAuth::alcance(),
        'mensaje' => $refrescado
            ? 'Alcance actualizado con el CRM.'
            : 'No se pudo actualizar el alcance: cierra sesión y vuelve a entrar.',
    ], $refrescado ? 200 : 409);
}));

/**
 * Selector de evaluación: qué hay, de qué entidad y con cuánta gente.
 *
 * Para el psicólogo de campo (el que hace las sesiones) el catálogo se
 * restringe a las evaluaciones donde TIENE programaciones: listarle todas
 * las del cliente lo metía a medir cobertura de evaluaciones en las que no
 * trabaja (L39). El cliente y el admin siguen viendo las suyas.
 */
$router->get('/api/evaluaciones', $protegido(function () use ($capa, $json, $actor): void {
    try {
        $conexion = $capa();
        $a = $actor();
        $servicio = new App\EvaluacionesService($conexion);
        $evaluaciones = $servicio->listar(App\SsoAuth::permitidos());

        if ($a['esPsicologo'] && !$a['esAdmin'] && !$a['esLider']) {
            $propias = (new App\AsistenciaService($conexion))->listarProgramaciones(
                (string)$a['email'],
                false
            );
            $ids = [];
            foreach ($propias['programaciones'] as $p) {
                $id = trim((string)($p['evaluacionId'] ?? ''));
                if ($id !== '') {
                    $ids[$id] = true;
                }
            }
            $evaluaciones = array_values(array_filter(
                $evaluaciones,
                static function (array $e) use ($ids): bool {
                    return isset($ids[(string)($e['id'] ?? '')]);
                }
            ));
        }

        $json([
            'ok' => true,
            'fuente' => $conexion->nombre(),
            'evaluaciones' => $evaluaciones,
        ]);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}));

/** Cobertura y asistencia de una evaluación, con sus filtros. */
$router->get('/api/cobertura', $protegido(function () use ($capa, $json, $enAlcance): void {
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
        if (!$enAlcance($conexion, $evaluacion)) {
            return;
        }
        $servicio = new App\CoverageService($conexion);
        $payload = $servicio->calcular($evaluacion, $filtros);
        $json(['ok' => true, 'fuente' => $conexion->nombre()] + $payload);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}));

/**
 * Resuelve el alcance por cliente de un token de Mercury: le pide al gateway
 * los NITs de las entidades del usuario y los cruza con la pestaña Empresas.
 *
 * @return array{nits:array<int,string>, sin_cliente:array<int,string>, sin_crm:array<int,string>, sin_identificacion:array<int,string>, por_nombre:array<int,string>, recibidos:int, error:?string}
 */
$resolverAlcance = static function (string $token) use ($capa): array {
    $alcance = [
        'nits' => [], 'sin_cliente' => [], 'sin_crm' => [], 'sin_identificacion' => [],
        'por_nombre' => [], 'recibidos' => 0, 'error' => null,
    ];
    if (App\SsoAuth::gatewayUrl() === '') {
        $alcance['error'] = 'falta MERCURIO_BASE_URL: no se puede resolver el alcance por cliente';
        return $alcance;
    }
    /*
     * El alcance se le PIDE al gateway (Mercury) con el token de esta app (el
     * de destino): el sanctum del usuario viaja dentro de sus claims y Mercury
     * lo usa para preguntar al CRM, que no queda expuesto.
     */
    $gateway = new App\AlcanceCliente(App\SsoAuth::gatewayUrl(), App\SsoAuth::appSlug());
    $permisos = $gateway->permisosDeApp($token);
    $alcance = App\Alcance::resolver($capa(), $permisos['nits'], $permisos['sin_identificacion'] ?? []);
    $alcance['recibidos'] = (int)($permisos['recibidos'] ?? 0);
    $alcance['error'] = $permisos['error'];
    return $alcance;
};

/**
 * Re-resuelve el alcance de la sesión con el token que hay en ella.
 *
 * El alcance se cruzaba con la hoja UNA vez, en el login: si el CRM cambiaba
 * (un NIT nuevo, la app asignada a otra entidad), la app seguía mostrando el
 * catálogo viejo —o vacío— hasta que el usuario cerrara sesión. Ahora se
 * refresca solo (cada pocos minutos) y a mano cuando se pida.
 *
 * Nunca rompe la app: si el CRM no responde, se conserva el alcance viejo.
 */
$refrescarAlcance = static function () use ($capa, $resolverAlcance): bool {
    $token = App\SsoAuth::token();
    if ($token === null) {
        return false;
    }
    try {
        $alcance = $resolverAlcance($token);
    } catch (Throwable $e) {
        error_log('asistencia/alcance: no se pudo refrescar: ' . $e->getMessage());
        return false;
    }
    if (!empty($alcance['error'])) {
        // El CRM no respondió: se deja el alcance que había.
        error_log('asistencia/alcance: el gateway respondió con error: ' . (string)$alcance['error']);
        return false;
    }
    App\SsoAuth::guardarAlcance($alcance);
    return true;
};

/**
 * Callback del SSO: canjea el `code`, verifica el token del broker, pide la
 * identidad a /me/identity y abre sesión.
 *
 * El `return_to` lo manda el portal de entrada; solo puede ser un camino
 * interno (nunca una URL absoluta: sería un redirect abierto).
 */
$router->get('/sso/callback', function () use ($json, $capa, $resolverAlcance): void {
    $code = trim((string)($_GET['code'] ?? ''));
    $retorno = App\SsoAuth::retornoSeguro((string)($_GET['return_to'] ?? '/pwa/'));

    if ($code === '') {
        $json(['ok' => false, 'error' => 'Falta el código de inicio de sesión.'], 400);
        return;
    }
    if (!App\SsoAuth::estaHabilitado()) {
        $json(['ok' => false, 'error' => 'El inicio de sesión no está configurado en este servidor.'], 503);
        return;
    }
    if (App\SsoAuth::jwtSecreto() === '') {
        /* Fail-closed: sin secreto no se puede verificar el token. */
        $json([
            'ok' => false,
            'error' => 'El acceso por SSO no está disponible: falta el secreto del broker.',
            'codigo' => 'SSO_JWT_SECRET_MISSING',
        ], 503);
        return;
    }

    try {
        $broker = new App\SsoBroker(
            App\SsoAuth::baseUrl(),
            App\SsoAuth::appSlug(),
            App\SsoAuth::appSecret(),
        );
        $canje = $broker->intercambiarCode($code, App\SsoAuth::jwtSecreto());
        if (!$canje['ok']) {
            $json(['ok' => false, 'error' => $canje['error'], 'codigo' => $canje['codigo']], $canje['estado']);
            return;
        }

        $identidad = $broker->identidad((string)$canje['token']);
        if (!$identidad['ok']) {
            $json(['ok' => false, 'error' => 'No se pudo resolver la identidad del usuario.'], 401);
            return;
        }

        /*
         * Alcance por cliente: los NITs de las entidades del usuario (del CRM)
         * se cruzan con el registro de clientes (pestaña Empresas de la hoja).
         * Lo que no empareja se guarda para reportarlo, no se descarta.
         */
        $alcance = ['nits' => [], 'sin_cliente' => [], 'sin_crm' => [], 'error' => null];
        $sanctum = (string)($canje['sanctum_token'] ?? '');
        if ($sanctum === '' || App\SsoAuth::gatewayUrl() === '') {
            $alcance['error'] = $sanctum === ''
                ? 'el canje no devolvió un sanctum_token para preguntar el alcance por cliente'
                : 'falta MERCURIO_BASE_URL: no se puede resolver el alcance por cliente';
        } else {
            $alcance = $resolverAlcance((string) $canje['token']);
        }

        App\SsoAuth::guardarIdentidad(
            $identidad['usuario'],
            $identidad['tenants'],
            $identidad['permisos'],
            $alcance,
            $identidad['rol'],
            $identidad['apps'],
            (string) $canje['token']
        );
        /*
         * Auditoría (S11): el inicio de sesión deja rastro en la pestaña
         * `login` que ya existe en la hoja maestra. Si la escritura falla, el
         * login sigue igual.
         */
        try {
            $rolesSso = App\Roles::desdeIdentidad($identidad, true);
            $metaLogin = (new App\AuditoriaService($capa()))->registrarLogin(
                $identidad['usuario'],
                $rolesSso['rolNombre'] !== '' ? $rolesSso['rolNombre'] : $rolesSso['rolTexto']
            );
            if ($metaLogin !== null) {
                App\SsoAuth::guardarAuditoria($metaLogin['id_login'], $metaLogin['device']);
            }
        } catch (Throwable $e) {
            error_log('asistencia/auditoria login: ' . $e->getMessage());
        }
        header('Location: ' . $retorno);
    } catch (Throwable $e) {
        error_log('asistencia/sso: ' . $e->getMessage());
        $json(['ok' => false, 'error' => 'Error en el inicio de sesión.'], 500);
    }
});

/**
 * Login temporal: pantalla local que pide el identificador (el correo o el
 * teléfono) y la contraseña directamente a Mercury (`POST /auth/login`). Es un
 * puente mientras el portal de entrada no resuelve el reingreso por SSO; se
 * prende con `SSO_LOGIN_TEMPORAL=1`.
 */
$renderLogin = static function (string $error = '', string $retorno = '/pwa/', int $estado = 200, bool $challenge = false, string $identificador = ''): void {
    http_response_code($estado);
    header('Content-Type: text/html; charset=utf-8');
    echo App\SsoLoginPage::render($error, $retorno, $challenge, $identificador);
};

$router->get('/sso/login', function () use ($renderLogin): void {
    if (!App\SsoAuth::loginTemporalHabilitado()) {
        header('Location: ' . (App\SsoAuth::shellUrl() ?: '/'), true, 302);
        return;
    }
    // Un login a medio camino (segundo factor) que el usuario abandona: las
    // credenciales pendientes se descartan.
    App\SsoAuth::loginPendiente();
    $retorno = App\SsoAuth::retornoSeguro((string)($_GET['return_to'] ?? '/pwa/'));
    $renderLogin('', $retorno);
});

$router->post('/sso/login', function () use ($json, $capa, $resolverAlcance, $renderLogin): void {
    if (!App\SsoAuth::loginTemporalHabilitado()) {
        $json(['ok' => false, 'error' => 'El login temporal no está habilitado.'], 404);
        return;
    }
    if (!App\SsoAuth::estaHabilitado()) {
        $renderLogin('El inicio de sesión no está configurado en este servidor.', '/pwa/', 503);
        return;
    }

    $codigo = trim((string)($_POST['code'] ?? ''));
    $pendiente = $codigo !== '' ? App\SsoAuth::loginPendiente() : null;
    if ($pendiente !== null) {
        // Reintento del segundo factor: las credenciales quedaron guardadas en
        // la sesion del servidor cuando el broker pidio el codigo.
        $identificador = $pendiente['identificador'];
        $password = $pendiente['password'];
    } else {
        // El identificador es el correo O el telefono de la persona.
        $identificador = trim((string)($_POST['identificador'] ?? $_POST['email'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
    }
    $retorno = App\SsoAuth::retornoSeguro((string)($_POST['return_to'] ?? '/pwa/'));

    try {
        $broker = new App\SsoBroker(
            App\SsoAuth::baseUrl(),
            App\SsoAuth::appSlug(),
            App\SsoAuth::appSecret(),
        );
        $login = $broker->login($identificador, $password, $codigo !== '' ? $codigo : null);
        if (!$login['ok'] && ($login['challenge'] ?? false) === true) {
            // El broker pidio el codigo del segundo factor: se guarda lo que
            // falta (el codigo) y se vuelve a pintar la pantalla pidiendo el.
            App\SsoAuth::guardarLoginPendiente($identificador, $password);
            $renderLogin(
                (string)($login['error'] ?? 'Te enviamos un código a tu correo.'),
                $retorno,
                401,
                true,
                $identificador
            );
            return;
        }
        if (!$login['ok'] || $login['token'] === null) {
            $renderLogin((string)($login['error'] ?? 'Credenciales incorrectas.'), $retorno, 401);
            return;
        }

        $identidad = $broker->identidad($login['token']);
        if (!$identidad['ok']) {
            $renderLogin('No se pudo resolver la identidad del usuario.', $retorno, 401);
            return;
        }

        $alcance = $resolverAlcance($login['token']);
        App\SsoAuth::guardarIdentidad(
            $identidad['usuario'],
            $identidad['tenants'],
            $identidad['permisos'],
            $alcance,
            $identidad['rol'],
            $identidad['apps'],
            (string) $login['token']
        );
        try {
            $rolesSso = App\Roles::desdeIdentidad($identidad, true);
            $metaLogin = (new App\AuditoriaService($capa()))->registrarLogin(
                $identidad['usuario'],
                $rolesSso['rolNombre'] !== '' ? $rolesSso['rolNombre'] : $rolesSso['rolTexto']
            );
            if ($metaLogin !== null) {
                App\SsoAuth::guardarAuditoria($metaLogin['id_login'], $metaLogin['device']);
            }
        } catch (Throwable $e) {
            error_log('asistencia/auditoria login: ' . $e->getMessage());
        }
        header('Location: ' . $retorno, true, 302);
    } catch (Throwable $e) {
        error_log('asistencia/sso-login: ' . $e->getMessage());
        $renderLogin('No se pudo iniciar sesión. Prueba de nuevo.', $retorno, 500);
    }
});

/** Identidad de la sesión actual (o 401 con la URL de reingreso). */
$router->get('/api/me', function () use ($json): void {
    if (!App\SsoAuth::estaHabilitado()) {
        $json([
            'ok' => true,
            'sso' => false,
            'identidad' => null,
            'roles' => [
                'esAdmin' => true,
                'esCliente' => false,
                'esPsicologo' => true,
                'rolConocido' => true,
                'rolId' => 0,
                'rolNombre' => 'local',
                'rolTexto' => 'Administrador',
                'puedeVerAplicacion' => true,
            ],
        ]);
        return;
    }
    $identidad = App\SsoAuth::identidad();
    if ($identidad === null) {
        $loginUrl = App\SsoAuth::loginUrl('/pwa/');
        $json([
            'ok' => false,
            'error' => $loginUrl === ''
                ? 'No autenticado, y este servidor no tiene configurado el portal de entrada para reingresar (SSO_SHELL_URL).'
                : 'No autenticado.',
            'loginUrl' => $loginUrl,
        ], 401);
        return;
    }
    /*
     * Los roles viaja resueltos por el servidor: el front no vuelve a
     * adivinar si el usuario es cliente o admin (esa duplicación fue la que
     * dejó el menú de Aplicación a la vista de todo el mundo).
     */
    $roles = App\Roles::desdeIdentidad($identidad, true);
    $rolEnLaApp = '';
    foreach ((array)($identidad['apps'] ?? []) as $app) {
        if (is_array($app) && (string)($app['slug'] ?? '') === 'vesta') {
            $rolEnLaApp = (string)($app['rol'] ?? '');
            break;
        }
    }
    $json([
        'ok' => true,
        'sso' => true,
        'identidad' => $identidad,
        'alcance' => App\SsoAuth::alcance(),
        'roles' => [
            'esAdmin' => $roles['esAdmin'],
            'esSuperAdmin' => $roles['esSuperAdmin'],
            'esLider' => $roles['esLider'],
            'esPsicologo' => $roles['esPsicologo'],
            'esCliente' => $roles['esCliente'],
            'rolConocido' => $roles['rolConocido'],
            'rolId' => $roles['rolId'],
            'rolNombre' => $roles['rolNombre'],
            'rolTexto' => $roles['rolTexto'],
            'puedeVerAplicacion' => $roles['puedeVerAplicacion'],
            // El rol global y el de la app: para diagnosticar por qué el menú
            // de Aplicación está (o no) a la vista.
            'rolGlobal' => is_array($identidad['rol'] ?? null) ? $identidad['rol']['nombre'] ?? '' : '',
            'rolEnLaApp' => $rolEnLaApp,
        ],
    ]);
});

/** Cierre de sesión: se olvida la identidad y se vuelve al portal de entrada. */
$router->get('/sso/logout', function () use ($capa): void {
    /*
     * Auditoría (S11): antes de borrar la sesión se cierra la MISMA fila de
     * `login` (fecha logout + Estado Cerrado). Si no hay referencia o falla
     * la escritura, el logout sigue.
     */
    $ref = App\SsoAuth::auditoria();
    if ($ref !== null && $ref['id_login'] !== '') {
        try {
            (new App\AuditoriaService($capa()))->registrarLogout($ref['id_login']);
        } catch (Throwable $e) {
            error_log('asistencia/auditoria logout: ' . $e->getMessage());
        }
    }
    App\SsoAuth::cerrarSesion();
    $destino = App\SsoAuth::loginTemporalHabilitado()
        ? '/sso/login'
        : (App\SsoAuth::shellUrl() ?: '/');
    header('Location: ' . $destino, true, 302);
});

/** --- Fase Asistencia: Programaciones y Marcación en campo --- */
$router->get('/api/programaciones', $protegido(function () use ($capa, $json, $actor, $enAlcance): void {
    try {
        $a = $actor();
        $evaluacion = trim((string)($_GET['evaluacion'] ?? ''));
        $conexion = $capa();
        if ($evaluacion !== '' && !$enAlcance($conexion, $evaluacion)) {
            return;
        }
        $servicio = new App\AsistenciaService($conexion);
        $resultado = $servicio->listarProgramaciones(
            (string)$a['email'],
            (bool)($a['esAdmin'] || $a['esLider']),
            $evaluacion !== '' ? $evaluacion : null
        );
        $permitidos = App\SsoAuth::permitidos();
        if ($permitidos !== null) {
            $resultado['programaciones'] = array_values(array_filter(
                $resultado['programaciones'],
                static function (array $p) use ($conexion, $permitidos): bool {
                    $ev = (string)($p['evaluacionId'] ?? '');
                    return $ev !== '' && App\Alcance::puedeVer($conexion, $ev, $permitidos);
                }
            ));
        }
        $json(['ok' => true] + $resultado);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}));

$router->get('/api/sesion', $protegido(function () use ($capa, $json, $actor, $exigirProgramacion, $auditarAlSalir): void {
    $id = trim((string)($_GET['id'] ?? ''));
    if ($id === '') {
        $json(['ok' => false, 'error' => 'Falta el parámetro id.'], 400);
        return;
    }
    try {
        $a = $actor();
        $servicio = new App\AsistenciaService($capa());
        $datos = $exigirProgramacion($servicio, $id, $a);
        if ($datos === null) {
            return;
        }
        $json(['ok' => true] + $servicio->detalleSesion($id));
        $auditarAlSalir((string)$a['email'], $id, (string)($datos['evaluacionId'] ?? ''));
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}));

$router->post('/api/sesion/abrir', $protegido(function () use ($capa, $json, $actor, $exigirProgramacion, $auditarAlSalir): void {
    $body = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
    $id = trim((string)($body['programacionId'] ?? ''));
    if ($id === '') {
        $json(['ok' => false, 'error' => 'Falta programacionId.'], 400);
        return;
    }
    try {
        $a = $actor();
        $servicio = new App\AsistenciaService($capa());
        $datos = $exigirProgramacion($servicio, $id, $a);
        if ($datos === null) {
            return;
        }
        $json(['ok' => true] + $servicio->abrirSesion($id, (string)$a['email'], (bool)($a['esAdmin'] || $a['esLider'])));
        $auditarAlSalir((string)$a['email'], $id, (string)($datos['evaluacionId'] ?? ''));
    } catch (App\AccesoDenegado $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], $e->getCode() ?: 403);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}));

$router->post('/api/sesion/cerrar', $protegido(function () use ($capa, $json, $actor, $exigirProgramacion, $auditarAlSalir): void {
    $body = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
    $id = trim((string)($body['programacionId'] ?? ''));
    if ($id === '') {
        $json(['ok' => false, 'error' => 'Falta programacionId.'], 400);
        return;
    }
    try {
        $a = $actor();
        $servicio = new App\AsistenciaService($capa());
        $datos = $exigirProgramacion($servicio, $id, $a);
        if ($datos === null) {
            return;
        }
        $json(['ok' => true] + $servicio->cerrarSesion($id, (string)$a['email'], (bool)($a['esAdmin'] || $a['esLider'])));
        $auditarAlSalir((string)$a['email'], $id, (string)($datos['evaluacionId'] ?? ''));
    } catch (App\AccesoDenegado $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], $e->getCode() ?: 403);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}));

$router->post('/api/sesion/reabrir', $protegido(function () use ($capa, $json, $actor, $exigirProgramacion, $auditarAlSalir): void {
    $body = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
    $id = trim((string)($body['programacionId'] ?? ''));
    if ($id === '') {
        $json(['ok' => false, 'error' => 'Falta programacionId.'], 400);
        return;
    }
    try {
        $a = $actor();
        $servicio = new App\AsistenciaService($capa());
        $datos = $exigirProgramacion($servicio, $id, $a);
        if ($datos === null) {
            return;
        }
        $esAdmin = (bool)($a['esAdmin'] || $a['esLider']);
        $json(['ok' => true] + $servicio->reabrirSesion($id, $esAdmin));
        $auditarAlSalir((string)$a['email'], $id, (string)($datos['evaluacionId'] ?? ''));
    } catch (App\AccesoDenegado $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], $e->getCode() ?: 403);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}));

$router->get('/api/empleados/buscar', $protegido(function () use ($capa, $json, $actor, $enAlcance): void {
    $ev = trim((string)($_GET['evaluacion'] ?? ''));
    $prog = trim((string)($_GET['programacion'] ?? ''));
    $q = trim((string)($_GET['q'] ?? ''));
    if ($ev === '' || $prog === '') {
        $json(['ok' => false, 'error' => 'Faltan evaluacion y programacion.'], 400);
        return;
    }
    try {
        $a = $actor();
        $conexion = $capa();
        if (!$enAlcance($conexion, $ev)) {
            return;
        }
        $servicio = new App\AsistenciaService($conexion);
        $json([
            'ok' => true,
            'empleados' => $servicio->buscarEmpleados(
                $ev,
                $prog,
                $q,
                (string)$a['email'],
                (bool)($a['esAdmin'] || $a['esLider'])
            ),
        ]);
    } catch (App\AccesoDenegado $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], $e->getCode() ?: 403);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}));

$router->post('/api/empleados/crear', $protegido(function () use ($capa, $json, $actor, $enAlcance): void {
    $body = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
    $ev = trim((string)($body['evaluacionId'] ?? ''));
    $prog = trim((string)($body['programacionId'] ?? ''));
    if ($ev === '' || $prog === '') {
        $json(['ok' => false, 'error' => 'Faltan evaluacionId y programacionId.'], 400);
        return;
    }
    try {
        $a = $actor();
        $conexion = $capa();
        if (!$enAlcance($conexion, $ev)) {
            return;
        }
        $servicio = new App\AsistenciaService($conexion);
        $json(['ok' => true] + $servicio->crearEmpleadoYAsignar(
            $ev,
            $prog,
            $body,
            (string)$a['email'],
            (bool)($a['esAdmin'] || $a['esLider'])
        ));
    } catch (App\AccesoDenegado $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], $e->getCode() ?: 403);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}));

$router->post('/api/asistencias/asignar', $protegido(function () use ($capa, $json, $actor, $exigirProgramacion): void {
    $body = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
    $prog = trim((string)($body['programacionId'] ?? ''));
    $emp = trim((string)($body['empleadoId'] ?? ''));
    if ($prog === '' || $emp === '') {
        $json(['ok' => false, 'error' => 'Faltan programacionId y empleadoId.'], 400);
        return;
    }
    try {
        $a = $actor();
        $servicio = new App\AsistenciaService($capa());
        if ($exigirProgramacion($servicio, $prog, $a) === null) {
            return;
        }
        $json(['ok' => true] + $servicio->asignarParticipante(
            $prog,
            $emp,
            (string)$a['email'],
            (bool)($a['esAdmin'] || $a['esLider'])
        ));
    } catch (App\AccesoDenegado $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], $e->getCode() ?: 403);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}));

$router->post('/api/asistencias/marcar', $protegido(function () use ($capa, $json, $actor, $exigirProgramacion): void {
    $body = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
    $prog = trim((string)($body['programacionId'] ?? ''));
    $emp = trim((string)($body['empleadoId'] ?? ''));
    $accion = trim((string)($body['accion'] ?? 'aplico'));
    if ($prog === '' || $emp === '') {
        $json(['ok' => false, 'error' => 'Faltan programacionId y empleadoId.'], 400);
        return;
    }
    try {
        $a = $actor();
        $servicio = new App\AsistenciaService($capa());
        if ($exigirProgramacion($servicio, $prog, $a) === null) {
            return;
        }
        $json(['ok' => true] + $servicio->marcarParticipante(
            $prog,
            $emp,
            $accion,
            (string)$a['email'],
            (bool)($a['esAdmin'] || $a['esLider'])
        ));
    } catch (App\AccesoDenegado $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], $e->getCode() ?: 403);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}));

/** Exportación CSV de empleados activos sin asistencia registrada. */
$router->get('/api/faltantes', $protegido(function () use ($capa, $json, $enAlcance): void {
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
        if (!$enAlcance($conexion, $evaluacion)) {
            return;
        }
        $servicio = new App\CoverageService($conexion);
        $csv = $servicio->faltantesCsv($evaluacion, $filtros);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="faltantes.csv"');
        echo $csv;
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}));

/** La maestra completa de una evaluación: todos sus empleados y su estado. */
$router->get('/api/maestra', $protegido(function () use ($capa, $json, $enAlcance, $actor): void {
    $evaluacion = trim((string)($_GET['evaluacion'] ?? ''));
    if ($evaluacion === '') {
        $json(['ok' => false, 'error' => 'Falta el parámetro evaluacion.'], 400);
        return;
    }
    $a = $actor();
    if (!$a['esAdmin']) {
        $json(['ok' => false, 'error' => 'Acceso denegado: la maestra es para el equipo (admin, super admin o líder).'], 403);
        return;
    }
    $filtros = [];
    foreach ([
        'entidad', 'ciudad', 'region', 'area_1', 'area_2', 'area_3', 'area_4',
        'cargo', 'sede', 'forma',
    ] as $clave) {
        $valor = trim((string)($_GET[$clave] ?? ''));
        if ($valor !== '') {
            $filtros[$clave] = $valor;
        }
    }
    try {
        $conexion = $capa();
        if (!$enAlcance($conexion, $evaluacion)) {
            return;
        }
        $servicio = new App\CoverageService($conexion);
        $filas = $servicio->maestraDe($evaluacion, $filtros);
        $json([
            'ok' => true,
            'evaluacion' => $evaluacion,
            'filas' => $filas,
            'total' => count($filas),
        ]);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}));

/** El CSV de la maestra completa (todos los empleados, apliquen o no). */
$router->get('/api/maestra.csv', $protegido(function () use ($capa, $json, $enAlcance, $actor): void {
    $evaluacion = trim((string)($_GET['evaluacion'] ?? ''));
    if ($evaluacion === '') {
        $json(['ok' => false, 'error' => 'Falta el parámetro evaluacion.'], 400);
        return;
    }
    $a = $actor();
    if (!$a['esAdmin']) {
        $json(['ok' => false, 'error' => 'Acceso denegado: la maestra es para el equipo (admin, super admin o líder).'], 403);
        return;
    }
    $filtros = [];
    foreach ([
        'entidad', 'ciudad', 'region', 'area_1', 'area_2', 'area_3', 'area_4',
        'cargo', 'sede', 'forma',
    ] as $clave) {
        $valor = trim((string)($_GET[$clave] ?? ''));
        if ($valor !== '') {
            $filtros[$clave] = $valor;
        }
    }
    try {
        $conexion = $capa();
        if (!$enAlcance($conexion, $evaluacion)) {
            return;
        }
        $servicio = new App\CoverageService($conexion);
        $csv = $servicio->maestraCsv($evaluacion, $filtros);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="maestra.csv"');
        echo $csv;
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}));

/** Resultados BRP (gauges) de la tabulación vigente, por dimensión y grupo. */
$router->get('/api/resultados', $protegido(function () use ($capa, $json, $enAlcance): void {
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
        if (!$enAlcance($conexion, $evaluacion)) {
            return;
        }
        $servicio = new App\ResultadosService($conexion);
        $payload = $servicio->consultar(
            $evaluacion,
            $dimension !== '' ? $dimension : null,
            $grupo !== '' ? $grupo : null,
            $entidad !== '' ? $entidad : null,
            App\SsoAuth::permitidos()
        );
        $json(['ok' => true, 'fuente' => $conexion->nombre()] + $payload);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}));

/**
 * Admin: Sincronizar contra tabulación (vista previa o ejecución).
 *
 * El destino es una PROGRAMACIÓN (no un lugar suelto): la evaluación se
 * deriva de ella, y el alcance de cliente se verifica contra esa evaluación
 * antes de tocar nada. Igual que las otras rutas de datos, exige sesión.
 */
$router->post('/api/sincronizar-tabular', $protegido(function () use ($capa, $json, $actor, $enAlcance, $factory): void {
    try {
        $a = $actor();
        if (!$a['esSuperAdmin']) {
            $json(['ok' => false, 'error' => 'Acceso denegado: se requiere rol de administrador de la app.'], 403);
            return;
        }

        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) {
            $body = $_POST;
        }
        $sheetId = trim((string)($body['sheetId'] ?? ''));
        $programacionId = trim((string)($body['programacionId'] ?? ''));
        $gid = trim((string)($body['gid'] ?? ''));
        // Sin dryRun explícito, se previsualiza: nadie escribe por accidente.
        $dryRun = !array_key_exists('dryRun', $body) || (bool)$body['dryRun'];

        if ($sheetId === '') {
            $json(['ok' => false, 'error' => 'Falta el ID de la hoja de tabulación.'], 400);
            return;
        }
        if ($programacionId === '') {
            $json(['ok' => false, 'error' => 'Falta la programación destino.'], 400);
            return;
        }

        $conexion = $capa();
        $asistencia = new App\AsistenciaService($conexion);
        $prog = $asistencia->exigirAcceso($programacionId, (string)$a['email'], true);
        $evaluacionId = (string)($prog['evaluacionId'] ?? '');
        if ($evaluacionId === '' || !$enAlcance($conexion, $evaluacionId)) {
            return;
        }

        $servicio = new App\SincronizarService(
            $conexion,
            static fn(string $id, string $g): string => App\TabulacionDescarga::descargar($id, $g, $factory)
        );
        $resultado = $dryRun
            ? $servicio->previsualizar($sheetId, $programacionId, $gid)
            : $servicio->ejecutar($sheetId, $programacionId, $gid);

        $json(['ok' => true] + $resultado);
    } catch (App\AccesoDenegado $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], $e->getCode() ?: 403);
    } catch (Throwable $e) {
        $json(['ok' => false, 'error' => $e->getMessage()], 400);
    }
}));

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
$router->get('/foto/{id}', $protegido(function (array $p) use ($catalogo): void {
    $catalogo->servir($p['id']);
}));

// --------------------------------------------------------------- el cruce ----
$router->get('/api/cruce', $protegido(function () use ($root, $json): void {
    $file = $root . '/../bench/out-71/registro.json';
    if (!file_exists($file)) {
        $json(['error' => 'falta bench/out-71/registro.json'], 404);
        return;
    }
    header('Content-Type: application/json; charset=utf-8');
    readfile($file);
}));

/** Escribir el cruce completo en la planilla, una fila por foto. */
$router->post('/api/push', $protegido(function () use ($factory, $root, $json): void {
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
}));

/** Guardar las correcciones del operador. */
$router->post('/api/correcciones', $protegido(function () use ($factory, $root, $json): void {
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
}));

// -------------------------------------------------------------- la pagina ----
/**
 * ¿Hay que mandarlo a la pantalla de login antes de mostrar la PWA?
 *
 * Con el login temporal prendido y sin sesion, la respuesta correcta es el
 * login: mandarlo a la PWA obliga a que el JS de la app descubra el 401 y
 * reingrese (parpadeo, y si el service worker sirve el shell cacheado, el
 * usuario queda trabado en una pantalla sin salida). La redireccion la hace
 * el servidor, no el navegador.
 */
$debeIrAlLogin = static function (): bool {
    if (!App\SsoAuth::loginTemporalHabilitado() || !App\SsoAuth::estaHabilitado()) {
        return false;
    }
    return App\SsoAuth::identidad() === null;
};

// La raiz lleva a la PWA (el producto de lectura). Antes servia aqui el shell
// viejo, y como estaba protegido devolvia un 401 en JSON al abrir el dominio
// sin sesion: el usuario veia un JSON, no la app.
$router->get('/', function () use ($debeIrAlLogin): void {
    $destino = $debeIrAlLogin() ? App\SsoAuth::loginUrl('/pwa/') : '/pwa/';
    header('Location: ' . $destino, true, 302);
});

/**
 * La PWA se sirve desde aca (y no como archivo estatico) para poder mandarle
 * al login a quienTodavía no tiene sesion.
 */
$router->get('/pwa', function () use ($debeIrAlLogin): void {
    if ($debeIrAlLogin()) {
        header('Location: ' . App\SsoAuth::loginUrl('/pwa/'), true, 302);
        return;
    }
    /*
     * Sin barra final, los assets relativos de la PWA (css, js, manifiesto)
     * se resolverian contra la raiz y la app quedaria sin estilo. Se manda a
     * la forma canonica.
     */
    $ruta = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/pwa/'), PHP_URL_PATH) ?: '/pwa/');
    if (!str_ends_with($ruta, '/')) {
        header('Location: /pwa/', true, 302);
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/pwa/index.html');
});

// El shell viejo ("Control de Asistencias": las listas en papel contra la
// planta maestra) queda en su propia ruta.
$router->get('/control-asistencias', $protegido(function (): void {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/../public/index.html');
}));

$router->dispatch();
