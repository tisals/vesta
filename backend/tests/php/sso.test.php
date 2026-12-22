<?php
/**
 * SSO — el contrato real con el broker.
 *
 * Lo que se verifica acá:
 *  - El canje usa el endpoint y los nombres de campo REALES del broker
 *    (`/auth/exchange-code`, `app_slug`, envelope `data.access_token`).
 *  - Un 4xx no se reintenta; un 5xx sí; un 5xx con token es éxito.
 *  - El token se verifica por firma, audiencia y vencimiento.
 *  - `return_to` no puede ser un redirect abierto.
 *
 *   php tests/php/sso.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\SsoBroker;
use App\SsoToken;
use App\SsoAuth;

/** Construye un JWT HS256 como lo emite el broker. */
function jwtDePrueba(array $claims, string $secreto, string $algoritmo = 'HS256'): string
{
    $cabecera = ['alg' => $algoritmo, 'typ' => 'JWT'];
    $b64 = static fn(array $d): string => rtrim(strtr(base64_encode((string)json_encode($d)), '+/', '-_'), '=');
    $firma = hash_hmac('sha256', $b64($cabecera) . '.' . $b64($claims), $secreto, true);
    return $b64($cabecera) . '.' . $b64($claims) . '.' . rtrim(strtr(base64_encode($firma), '+/', '-_'), '=');
}

/** Transporte falso: responde por ruta y registra lo que le pidieron. */
function httpFalso(array $respuestas, array &$registro = []): callable
{
    return static function (string $metodo, string $url, array $cabeceras, ?string $cuerpo) use ($respuestas, &$registro): ?array {
        $registro[] = ['metodo' => $metodo, 'url' => $url, 'cabeceras' => $cabeceras, 'cuerpo' => $cuerpo];
        $ruta = parse_url($url, PHP_URL_PATH) ?? $url;
        $respuesta = $respuestas[$ruta] ?? null;
        return $respuesta === null
            ? null
            : ['estado' => $respuesta[0], 'cuerpo' => $respuesta[1]];
    };
}

const SECRETO = 'secreto-de-prueba';

Prueba::grupo('el canje usa el contrato real del broker');

$registro = [];
$broker = new SsoBroker('https://mercurio.test/', 'asistencia', null, httpFalso([
    '/auth/exchange-code' => [200, (string)json_encode([
        'success' => true,
        'data' => ['access_token' => 'token-falso', 'identity' => ['id' => 'u-1']],
        'tx_id' => 'tx-1',
    ])],
], $registro));

$respuesta = $broker->intercambiarCode('code-123');

Prueba::afirmar($respuesta['ok'], 'el canje es exitoso');
Prueba::igual('token-falso', $respuesta['token'], 'el token sale de data.access_token');
Prueba::igual('https://mercurio.test/auth/exchange-code', $registro[0]['url'], 'el endpoint es /auth/exchange-code');

$cuerpo = json_decode((string)$registro[0]['cuerpo'], true);
Prueba::igual('code-123', $cuerpo['code'] ?? null, 'manda el code');
Prueba::igual('asistencia', $cuerpo['app_slug'] ?? null, 'manda app_slug');
Prueba::afirmar(!array_key_exists('app_secret', $cuerpo), 'sin app_secret configured, no lo manda');
Prueba::afirmar(!array_key_exists('client_id', $cuerpo), 'no manda client_id: ese nombre no existe');

Prueba::grupo('el app_secret es el HMAC del code');

$registro = [];
$brokerConSecreto = new SsoBroker('https://mercurio.test', 'asistencia', 'secreto-app', httpFalso([
    '/auth/exchange-code' => [200, (string)json_encode(['success' => true, 'data' => ['access_token' => 't']])],
], $registro));
$brokerConSecreto->intercambiarCode('code-abc');
$cuerpo = json_decode((string)$registro[0]['cuerpo'], true);
Prueba::igual(
    hash_hmac('sha256', 'code-abc', 'secreto-app'),
    $cuerpo['app_secret'] ?? null,
    'app_secret = HMAC_SHA256(secreto, code)'
);

Prueba::grupo('los errores del broker se traducen sin filtrar');

$broker401 = new SsoBroker('https://mercurio.test', 'asistencia', null, httpFalso([
    '/auth/exchange-code' => [401, (string)json_encode(['success' => false, 'error' => 'CODE_ALREADY_CONSUMED'])],
]));
$r401 = $broker401->intercambiarCode('code-vencido');
Prueba::igual(false, $r401['ok'], 'un 401 del broker no es éxito');
Prueba::igual('SSO_CODE_INVALID', $r401['codigo'], 'el código público no filtra el del broker');

$brokerVacio = new SsoBroker('https://mercurio.test', 'asistencia', null, httpFalso([]));
$rVacio = $brokerVacio->intercambiarCode('code');
Prueba::igual(false, $rVacio['ok'], 'sin respuesta del broker no es éxito');
Prueba::igual('SSO_BROKER_UNAVAILABLE', $rVacio['codigo'], 'y se distingue de un code inválido');

$sinCode = (new SsoBroker('https://mercurio.test', 'asistencia', null, httpFalso([])))->intercambiarCode('  ');
Prueba::igual('CODE_MISSING', $sinCode['codigo'], 'sin code, se dice CODE_MISSING');

Prueba::grupo('reintentos');

$llamadas = 0;
$broker5xx = new SsoBroker('https://mercurio.test', 'asistencia', null, static function () use (&$llamadas): array {
    $llamadas++;
    return ['estado' => 503, 'cuerpo' => (string)json_encode(['success' => false, 'error' => 'SSO_DISABLED'])];
});
$broker5xx->intercambiarCode('code');
Prueba::igual(3, $llamadas, 'un 5xx se reintenta (1 + 2 reintentos)');

$llamadas401 = 0;
$broker4xx = new SsoBroker('https://mercurio.test', 'asistencia', null, static function () use (&$llamadas401): array {
    $llamadas401++;
    return ['estado' => 401, 'cuerpo' => '{}'];
});
$broker4xx->intercambiarCode('code');
Prueba::igual(1, $llamadas401, 'un 4xx NO se reintenta');

Prueba::grupo('un 5xx con token es éxito');

$brokerSoft = new SsoBroker('https://mercurio.test', 'asistencia', null, httpFalso([
    '/auth/exchange-code' => [500, (string)json_encode(['success' => false, 'data' => ['access_token' => 'token-ok']])],
]));
$rSoft = $brokerSoft->intercambiarCode('code');
Prueba::afirmar($rSoft['ok'], 'el broker ya emitió el token: se acepta');
Prueba::igual('token-ok', $rSoft['token'], 'y el token es ese');

Prueba::grupo('la identidad se lee del envelope correcto');

$brokerIdentidad = new SsoBroker('https://mercurio.test', 'asistencia', null, httpFalso([
    '/me/identity' => [200, (string)json_encode([
        'success' => true,
        'data' => [
            'user' => ['id' => 'u-9', 'email' => 'ana@tecnoinnsoft.com', 'name' => 'Ana', 'rol_id' => 2],
            'tenants' => ['901307114', '830057687'],
            'permissions' => ['consulta'],
        ],
    ])],
]));
$identidad = $brokerIdentidad->identidad('jwt');
Prueba::afirmar($identidad['ok'], 'la identidad se resuelve');
Prueba::igual('u-9', $identidad['usuario']['id'] ?? null, 'el usuario sale de data.user');
Prueba::igual(['901307114', '830057687'], $identidad['tenants'], 'los tenants son los del usuario');
Prueba::igual(['consulta'], $identidad['permisos'], 'y los permisos');

/*
 * El rol por NOMBRE y el rol que el usuario tiene en cada app (L38).
 *
 * El CRM los manda en el mismo bundle: `rol: {id, nombre}` y
 * `apps: [{slug, rol, rol_id}]`. Sin ellos, la app no puede saber si quien
 * entra administra Vesta.
 */
$brokerConRol = new SsoBroker('https://mercurio.test', 'asistencia', null, httpFalso([
    '/me/identity' => [200, (string)json_encode([
        'success' => true,
        'data' => [
            'user' => ['id' => 'u-10', 'email' => 'direccion.tis@gmail.com', 'name' => 'Jaime'],
            'rol' => ['id' => 2, 'nombre' => 'Comercial'],
            'apps' => [
                ['slug' => 'vesta', 'nombre' => 'Vesta', 'rol' => 'Administrador de app', 'rol_id' => 8],
                ['slug' => 'otra', 'nombre' => 'Otra', 'rol' => 'Psicólogo', 'rol_id' => 7],
            ],
            'tenants' => ['901307114'],
            'permissions' => [],
        ],
    ])],
]));
$conRol = $brokerConRol->identidad('jwt');
Prueba::afirmar($conRol['ok'], 'la identidad con rol se resuelve');
Prueba::igual('Comercial', $conRol['rol']['nombre'] ?? null, 'el rol global se conserva por nombre');
Prueba::igual(2, $conRol['rol']['id'] ?? null, 'y con su id');
Prueba::igual(2, count($conRol['apps'] ?? []), 'las apps del usuario se conservan');
Prueba::igual(
    'Administrador de app',
    $conRol['apps'][0]['rol'] ?? null,
    'cada app trae el rol que el usuario tiene en ella'
);
Prueba::igual('vesta', $conRol['apps'][0]['slug'] ?? null, 'con su slug');

$brokerSinRol = new SsoBroker('https://mercurio.test', 'asistencia', null, httpFalso([
    '/me/identity' => [200, (string)json_encode([
        'success' => true,
        'data' => ['user' => ['id' => 'u-11', 'email' => 'x@y.z', 'rol_id' => 7]],
    ])],
]));
$sinRol = $brokerSinRol->identidad('jwt');
Prueba::igual('', $sinRol['rol']['nombre'] ?? null, 'sin bundle de rol, el nombre queda vacío');
Prueba::igual([], $sinRol['apps'] ?? null, 'y no hay apps');

$brokerSinId = new SsoBroker('https://mercurio.test', 'asistencia', null, httpFalso([
    '/me/identity' => [200, (string)json_encode(['success' => true, 'data' => ['user' => ['email' => 'x@y.z']]])],
]));
$sinId = $brokerSinId->identidad('jwt');
Prueba::afirmar(!$sinId['ok'], 'sin id no hay identidad: se rechaza');

Prueba::grupo('el token se verifica por firma, audiencia y vencimiento');

$claims = ['sub' => 'u-1', 'aud' => 'asistencia', 'iss' => 'mercurio-sso-broker', 'exp' => time() + 600];
$jwt = jwtDePrueba($claims, SECRETO);

$ok = SsoToken::verificar($jwt, SECRETO, 'asistencia');
Prueba::afirmar($ok['ok'], 'un token bien firmado y vigente pasa');
Prueba::igual('u-1', $ok['claims']['sub'] ?? null, 'y trae sus claims');

Prueba::afirmar(!SsoToken::verificar($jwt, 'otro-secreto', 'asistencia')['ok'], 'con otro secreto, se rechaza');
Prueba::afirmar(!SsoToken::verificar($jwt, SECRETO, 'otra-app')['ok'], 'con otra audiencia, se rechaza');
Prueba::afirmar(!SsoToken::verificar($jwt, SECRETO, '')['ok'], 'sin slug configurado, se rechaza');

$vencido = jwtDePrueba(['aud' => 'asistencia', 'exp' => time() - 10], SECRETO);
Prueba::afirmar(!SsoToken::verificar($vencido, SECRETO, 'asistencia')['ok'], 'un token vencido se rechaza');

$sinFirma = jwtDePrueba(['aud' => 'asistencia', 'exp' => time() + 600], SECRETO) . 'x';
Prueba::afirmar(!SsoToken::verificar($sinFirma, SECRETO, 'asistencia')['ok'], 'una firma manipulada se rechaza');

$algDistinto = jwtDePrueba(['aud' => 'asistencia'], SECRETO, 'none');
Prueba::afirmar(!SsoToken::verificar($algDistinto, SECRETO, 'asistencia')['ok'], 'el algoritmo "none" no se acepta');

Prueba::afirmar(!SsoToken::verificar('no-es-un-jwt', SECRETO, 'asistencia')['ok'], 'un texto cualquiera se rechaza');
Prueba::afirmar(!SsoToken::verificar($jwt, '', 'asistencia')['ok'], 'sin secreto, se rechaza (fail-closed)');

Prueba::grupo('el return_to no puede ser un redirect abierto');

Prueba::igual('/pwa/', SsoAuth::retornoSeguro('/pwa/'), 'un camino interno pasa');
Prueba::igual('/', SsoAuth::retornoSeguro('//evil.example.com'), 'un protocolo-relativo se corta');
Prueba::igual('/', SsoAuth::retornoSeguro('https://evil.example.com'), 'una URL absoluta se corta');
Prueba::igual('/', SsoAuth::retornoSeguro(''), 'vacío vuelve a la raíz');
Prueba::igual('/', SsoAuth::retornoSeguro('pwa'), 'un camino sin barra se corta');
Prueba::igual('/', SsoAuth::retornoSeguro('/vesta'), 'un camino que la app no sirve (el del portal) vuelve a la raiz');
Prueba::igual('/control-asistencias', SsoAuth::retornoSeguro('/control-asistencias'), 'un camino que la app si sirve pasa');

Prueba::grupo('el login temporal pide el JWT al broker (/auth/login)');

$registroLogin = [];
$brokerLogin = new SsoBroker('https://mercurio.test', 'asistencia', null, httpFalso([
    '/auth/login' => [200, (string)json_encode([
        'success' => true,
        'data' => ['access_token' => 'jwt-login-1'],
    ])],
], $registroLogin));
$rLogin = $brokerLogin->login('ana@tecnoinnsoft.com', 'password');
Prueba::afirmar($rLogin['ok'], 'un 200 con access_token es éxito');
Prueba::igual('jwt-login-1', $rLogin['token'], 'el token sale de data.access_token');
Prueba::igual('POST', $registroLogin[0]['metodo'] ?? null, 'el método es POST');
Prueba::igual('https://mercurio.test/auth/login', $registroLogin[0]['url'] ?? null, 'el endpoint es /auth/login');
$cuerpoLogin = json_decode((string)($registroLogin[0]['cuerpo'] ?? ''), true);
Prueba::igual('ana@tecnoinnsoft.com', $cuerpoLogin['email'] ?? null, 'manda el email');
Prueba::igual('password', $cuerpoLogin['password'] ?? null, 'manda la contraseña');

$brokerLogin401 = new SsoBroker('https://mercurio.test', 'asistencia', null, httpFalso([
    '/auth/login' => [401, (string)json_encode(['success' => false, 'error' => 'invalid_credentials'])],
]));
$rLogin401 = $brokerLogin401->login('ana@x.com', 'mala');
Prueba::afirmar(!$rLogin401['ok'], 'un 401 del broker no es éxito');
Prueba::igual('Credenciales incorrectas.', $rLogin401['error'], 'el error no filtra la respuesta del broker');

/* El identificador tambien puede ser el telefono. */
$registroTelefono = [];
$brokerTelefono = new SsoBroker('https://mercurio.test', 'asistencia', null, httpFalso([
    '/auth/login' => [200, (string)json_encode([
        'success' => true,
        'data' => ['access_token' => 'jwt-telefono'],
    ])],
], $registroTelefono));
$rTelefono = $brokerTelefono->login('3134941237', 'password');
Prueba::afirmar($rTelefono['ok'], 'con el telefono tambien entra');
$cuerpoTelefono = json_decode((string)($registroTelefono[0]['cuerpo'] ?? ''), true);
Prueba::igual('3134941237', $cuerpoTelefono['telefono'] ?? null, 'el telefono viaja en telefono');
Prueba::afirmar(!array_key_exists('email', $cuerpoTelefono), 'y no en email');

$registroVacio = [];
$brokerLoginVacio = new SsoBroker('https://mercurio.test', 'asistencia', null, httpFalso([], $registroVacio));
$rLoginVacio = $brokerLoginVacio->login('  ', '');
Prueba::afirmar(!$rLoginVacio['ok'], 'sin email ni contraseña no se intenta');
Prueba::igual(0, count($registroVacio), 'ni siquiera se llama al broker');

Prueba::grupo('con SSO_LOGIN_TEMPORAL el reingreso es la pantalla local');

$shellPrevio = $_ENV['SSO_SHELL_URL'] ?? null;
$temporalPrevio = $_ENV['SSO_LOGIN_TEMPORAL'] ?? null;
$_ENV['SSO_SHELL_URL'] = 'https://portal.test';
$_ENV['SSO_LOGIN_TEMPORAL'] = '1';
Prueba::afirmar(SsoAuth::loginTemporalHabilitado(), 'el flag enciende el login temporal');
Prueba::igual(
    '/sso/login?return_to=%2Fpwa%2F',
    SsoAuth::loginUrl('/pwa/'),
    'loginUrl manda a la pantalla local y conserva el return_to'
);
Prueba::igual(
    '/sso/login?return_to=%2F',
    SsoAuth::loginUrl('https://evil.example.com'),
    'y sigue sanitizando el return_to'
);

unset($_ENV['SSO_LOGIN_TEMPORAL']);
Prueba::afirmar(!SsoAuth::loginTemporalHabilitado(), 'sin flag, el login temporal queda apagado');
Prueba::igual(
    'https://portal.test?lanzar=asistencia&return_to=%2Fpwa%2F',
    SsoAuth::loginUrl('/pwa/'),
    'sin flag, loginUrl sigue siendo el portal de entrada'
);

if ($shellPrevio === null) { unset($_ENV['SSO_SHELL_URL']); } else { $_ENV['SSO_SHELL_URL'] = $shellPrevio; }
if ($temporalPrevio === null) { unset($_ENV['SSO_LOGIN_TEMPORAL']); } else { $_ENV['SSO_LOGIN_TEMPORAL'] = $temporalPrevio; }

Prueba::grupo('la pantalla de login temporal');

$htmlLogin = \App\SsoLoginPage::render('<script>alert(1)</script>', '/pwa/?x=1');
Prueba::afirmar(str_contains($htmlLogin, 'action="/sso/login"'), 'el form postea a /sso/login');
Prueba::afirmar(str_contains($htmlLogin, 'name="identificador"'), 'tiene campo identificador');
Prueba::afirmar(str_contains($htmlLogin, 'Correo o teléfono'), 'y dice que acepta correo o teléfono');
Prueba::afirmar(str_contains($htmlLogin, 'name="password"'), 'tiene campo password');
Prueba::afirmar(!str_contains($htmlLogin, '<script>alert(1)</script>'), 'el error se escapa (no es HTML crudo)');
Prueba::afirmar(str_contains($htmlLogin, 'name="return_to"'), 'conserva el return_to en un campo oculto');

Prueba::grupo('el segundo factor por correo');

/* El broker pide el codigo: NO es una contrasena incorrecta. */
$registro2FA = [];
$broker2FA = new SsoBroker('https://mercurio.test/', 'asistencia', null, httpFalso([
    '/auth/login' => [401, (string)json_encode([
        'success' => false,
        'error' => 'two_factor_required',
        'message' => 'Se envio un codigo de verificacion al correo.',
    ])],
], $registro2FA));

$desafio = $broker2FA->login('ana@tecnoinnsoft.dev', 'la-clave');
Prueba::afirmar(!$desafio['ok'], 'sin codigo no hay sesion');
Prueba::afirmar($desafio['challenge'] === true, 'el broker pide el codigo (no es "contrasena incorrecta")');
Prueba::afirmar(str_contains((string)$desafio['error'], 'codigo'), 'el mensaje habla del codigo');
$cuerpoPrimerIntento = json_decode((string)$registro2FA[0]['cuerpo'], true);
Prueba::afirmar(!array_key_exists('code', $cuerpoPrimerIntento), 'el primer intento no manda codigo');

/* El reintento manda el codigo. */
$registro2FARetry = [];
$broker2FARetry = new SsoBroker('https://mercurio.test/', 'asistencia', null, httpFalso([
    '/auth/login' => [200, (string)json_encode([
        'success' => true,
        'data' => ['access_token' => 'token-con-codigo'],
    ])],
], $registro2FARetry));

$conCodigo = $broker2FARetry->login('ana@tecnoinnsoft.dev', 'la-clave', '123456');
Prueba::afirmar($conCodigo['ok'], 'con el codigo entra');
Prueba::igual('token-con-codigo', $conCodigo['token'], 'el token sale de data.access_token');
$cuerpoReintento = json_decode((string)$registro2FARetry[0]['cuerpo'], true);
Prueba::igual('123456', $cuerpoReintento['code'] ?? null, 'el reintento manda el codigo');

/* Una contrasena incorrecta sigue siendo una contrasena incorrecta. */
$brokerMalo = new SsoBroker('https://mercurio.test/', 'asistencia', null, httpFalso([
    '/auth/login' => [401, (string)json_encode([
        'success' => false,
        'error' => 'invalid_credentials',
    ])],
]));
$malo = $brokerMalo->login('ana@tecnoinnsoft.dev', 'la-clave-mala');
Prueba::afirmar(!$malo['ok'], 'una contrasena mala no entra');
Prueba::afirmar($malo['challenge'] === false, 'y no pide codigo');

/* El limite de envios: no se mando ningun codigo, hay que esperar. */
$brokerLimite = new SsoBroker('https://mercurio.test/', 'asistencia', null, httpFalso([
    '/auth/login' => [429, (string)json_encode([
        'success' => false,
        'error' => 'two_factor_rate_limited',
        'message' => 'Demasiados envios de codigo. Intenta en unos minutos.',
    ])],
]));
$limite = $brokerLimite->login('ana@tecnoinnsoft.dev', 'la-clave');
Prueba::afirmar(!$limite['ok'], 'con el limite no hay sesion');
Prueba::afirmar($limite['challenge'] === false, 'y NO pide un codigo que no se mando');
Prueba::afirmar(str_contains((string)$limite['error'], 'Demasiados'), 'avisa que hay que esperar');

/* La pantalla del codigo. */
$htmlCodigo = \App\SsoLoginPage::render('Se envio un codigo', '/pwa/', true, 'ana@tecnoinnsoft.dev');
Prueba::afirmar(str_contains($htmlCodigo, 'name="code"'), 'pide el codigo');
Prueba::afirmar(str_contains($htmlCodigo, 'ana@tecnoinnsoft.dev'), 'dice a quien se lo mando');
Prueba::afirmar(!str_contains($htmlCodigo, 'name="password"'), 'no vuelve a pedir la contrasena');

Prueba::cerrar();
