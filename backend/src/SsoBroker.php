<?php
/**
 * SsoBroker — cliente del broker de SSO (Mercury).
 *
 * El contrato real del broker, no el que se suponía:
 *
 *   POST {MERCURIO_BASE_URL}/auth/exchange-code
 *        body: {code, app_slug}  (+ app_secret opcional = HMAC_SHA256(secret, code))
 *        200:  {success:true, data:{access_token, sanctum_token, identity, redirect_uri}, tx_id}
 *        401:  code inválido, ya usado, slug distinto o token vencido
 *
 *   GET  {MERCURIO_BASE_URL}/me/identity
 *        Authorization: Bearer <jwt>
 *        200:  {success:true, data:{user:{id,email,name,estado,rol_id}, apps, tenants, permissions}, scope_label}
 *
 * El `app_secret` es opcional desde D-52: si se manda, tiene que coincidir con
 * HMAC_SHA256(secreto, code) en hexadecimal.
 *
 * Reintentos: los 4xx no se reintentan (el code ya está mal); los 5xx sí, con
 * espera corta. Un 5xx que trae `data.access_token` se acepta como éxito: el
 * broker ya emitió el token y falló al armar la respuesta.
 *
 * El transporte HTTP es inyectable para poder probar el contrato sin red.
 */

namespace App;

final class SsoBroker
{
    /** @var callable(string,string,array<string,string>,?string): array{estado:int,cuerpo:string} */
    private $http;

    private const REINTENTOS = 2;
    private const ESPERA_MS = 200;

    /**
     * @param callable|null $http transporte alternativo (pruebas).
     */
    public function __construct(
        private string $baseUrl,
        private string $appSlug,
        private ?string $appSecret = null,
        ?callable $http = null
    ) {
        $this->http = $http ?? self::httpPorDefecto();
    }

    /**
     * Canjea el `code` por un token.
     *
     * @return array{ok:bool, estado:int, token:?string, claims:array<string,mixed>,
     *               identidad:?array, error:?string, codigo:string}
     */
    public function intercambiarCode(string $code, ?string $jwtSecreto = null): array
    {
        $code = trim($code);
        if ($code === '') {
            return self::fallo(400, 'CODE_MISSING', 'Falta el código de inicio de sesión.');
        }

        $payload = ['code' => $code, 'app_slug' => $this->appSlug];
        if ($this->appSecret !== null && $this->appSecret !== '') {
            $payload['app_secret'] = hash_hmac('sha256', $code, $this->appSecret);
        }

        $cuerpo = json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}';
        $respuesta = $this->enviar('POST', '/auth/exchange-code', ['Content-Type' => 'application/json'], $cuerpo);

        if ($respuesta === null) {
            return self::fallo(503, 'SSO_BROKER_UNAVAILABLE', 'El servicio de inicio de sesión no respondió.');
        }

        $estado = $respuesta['estado'];
        $crudo = $respuesta['cuerpo'];
        $datos = json_decode($crudo, true);
        $token = is_array($datos) ? ($datos['data']['access_token'] ?? null) : null;
        $token = is_string($token) && $token !== '' ? $token : null;
        /* El sanctum_token es lo que permite preguntar al CRM por los permisos. */
        $sanctum = is_array($datos) ? ($datos['data']['sanctum_token'] ?? null) : null;
        $sanctum = is_string($sanctum) && $sanctum !== '' ? $sanctum : null;

        /* 5xx con token: el broker emitió el token y falló después. */
        if ($estado >= 500 && $token !== null) {
            return $this->respuestaExitosa($estado, $token, $sanctum, $jwtSecreto);
        }

        if ($estado === 401) {
            return self::fallo(401, 'SSO_CODE_INVALID', 'El código de inicio de sesión no es válido.');
        }
        if ($estado === 503) {
            $codigo = is_array($datos) ? (string)($datos['error'] ?? 'SSO_DISABLED') : 'SSO_DISABLED';
            return self::fallo(503, $codigo, 'El inicio de sesión no está disponible ahora.');
        }
        if ($estado !== 200) {
            return self::fallo($estado >= 500 ? 503 : $estado, 'SSO_BROKER_ERROR', 'El servicio de inicio de sesión falló.');
        }
        if ($token === null) {
            return self::fallo(502, 'SSO_TOKEN_MISSING', 'El servicio de inicio de sesión no devolvió un token.');
        }

        return $this->respuestaExitosa($estado, $token, $sanctum, $jwtSecreto);
    }

    /**
     * Cambia identificador y contrasena por el JWT de sesion del broker.
     *
     * Es el POST /auth/login del broker: devuelve el access_token que trae el
     * `crm_token` en sus claims (y que aceptan /me/identity y
     * /me/apps/{slug}/permisos). Sirve para el login temporal de Vesta, que
     * pregunta el identificador y la contrasena directamente.
     *
     * El identificador es el CORREO o el TELEFONO de la persona: el broker
     * decide en que campo va (el CRM lo resuelve y lo normaliza).
     *
     * El segundo factor (codigo de correo) hace que el login tenga dos pasos:
     * el primero sin codigo (el broker lo pide) y el segundo con el codigo.
     *
     * @return array{ok:bool, token:?string, error:?string, challenge:bool}
     */
    public function login(string $identificador, string $password, ?string $code = null): array
    {
        $identificador = trim($identificador);
        if ($identificador === '' || $password === '') {
            return ['ok' => false, 'token' => null, 'error' => 'Completa el correo o el teléfono y la contrasena.', 'challenge' => false];
        }
        // El identificador va en el campo que le corresponde: el broker (y
        // el CRM) lo resuelven.
        $payload = strpos($identificador, '@') !== false
            ? ['email' => $identificador]
            : ['telefono' => $identificador];
        $payload['password'] = $password;
        $code = $code !== null ? trim($code) : '';
        if ($code !== '') {
            // El codigo solo viaja en el reintento: el primer intento es el que
            // lo pide.
            $payload['code'] = $code;
        }
        $cuerpo = json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}';
        $respuesta = $this->enviar(
            'POST',
            '/auth/login',
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            $cuerpo
        );
        if ($respuesta === null) {
            return ['ok' => false, 'token' => null, 'error' => 'El servicio de inicio de sesion no respondio.', 'challenge' => false];
        }
        $datos = json_decode((string)$respuesta['cuerpo'], true);
        $data = is_array($datos) ? ($datos['data'] ?? null) : null;
        $token = is_array($data) ? ($data['access_token'] ?? null) : null;

        /*
         * El broker pide el codigo del segundo factor: NO es una contrasena
         * incorrecta, es un paso mas del login.
         */
        $errorBroker = is_array($datos) ? (string)($datos['error'] ?? '') : '';
        if ($errorBroker === 'two_factor_rate_limited') {
            // El limite de envios: NO se mando ningun codigo, hay que esperar.
            $mensaje = is_array($datos) ? (string)($datos['message'] ?? '') : '';

            return [
                'ok' => false,
                'token' => null,
                'error' => $mensaje !== '' ? $mensaje : 'Demasiados envios de codigo. Intenta en unos minutos.',
                'challenge' => false,
            ];
        }
        if ($errorBroker === 'two_factor_required') {
            $mensaje = is_array($datos) ? (string)($datos['message'] ?? '') : '';

            return [
                'ok' => false,
                'token' => null,
                'error' => $mensaje !== '' ? $mensaje : 'Te enviamos un codigo a tu correo.',
                'challenge' => true,
            ];
        }

        if ($respuesta['estado'] !== 200 || !is_string($token) || $token === '') {
            return ['ok' => false, 'token' => null, 'error' => 'Credenciales incorrectas.', 'challenge' => false];
        }
        return ['ok' => true, 'token' => $token, 'error' => null, 'challenge' => false];
    }

    /**
     * Identidad del portador del token.
     *
     * @return array{ok:bool, usuario:array<string,mixed>, tenants:array<int,string>,
     *               permisos:array<int,string>, error:?string}
     */
    public function identidad(string $token): array
    {
        $respuesta = $this->enviar(
            'GET',
            '/me/identity',
            ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
            null
        );

        if ($respuesta === null) {
            return ['ok' => false, 'usuario' => [], 'tenants' => [], 'permisos' => [], 'error' => 'sin respuesta'];
        }

        $estado = $respuesta['estado'];
        $crudo = $respuesta['cuerpo'];
        if ($estado !== 200) {
            return ['ok' => false, 'usuario' => [], 'tenants' => [], 'permisos' => [], 'error' => 'identidad rechazada'];
        }

        $datos = json_decode($crudo, true);
        $data = is_array($datos) ? ($datos['data'] ?? null) : null;
        if (!is_array($data)) {
            return ['ok' => false, 'usuario' => [], 'tenants' => [], 'permisos' => [], 'error' => 'identidad ilegible'];
        }

        $usuario = $data['user'] ?? $data['usuario'] ?? [];
        if (!is_array($usuario) || ($usuario['id'] ?? '') === '') {
            return ['ok' => false, 'usuario' => [], 'tenants' => [], 'permisos' => [], 'error' => 'identidad incompleta'];
        }

        return [
            'ok' => true,
            'usuario' => $usuario,
            'tenants' => self::listaDeTexto($data['tenants'] ?? []),
            'permisos' => self::listaDeTexto($data['permissions'] ?? []),
            /*
             * El ROL por nombre y el rol que el usuario tiene EN CADA APP.
             *
             * El CRM manda el nombre del rol (no el número): "Lo que la app
             * recibe es el NOMBRE del rol que el usuario tiene en esa app (y
             * el global, si no tiene ninguna asignada)" (config/alcance.php
             * del CRM). El `rol_id` global no dice nada de esta app: el
             * número 2 puede ser "Comercial" en el CRM y "Psicólogo" en la
             * base que se sembró antes. Con el nombre no hay ambigüedad.
             *
             * `apps` trae, por app, el rol del usuario EN ELLA
             * (`rol`): para Vesta es el que decide si administra o no.
             */
            'rol' => self::rolGlobal($data),
            'apps' => self::appsConRol($data),
            'error' => null,
        ];
    }

    /**
     * El rol global del usuario: {id, nombre}.
     *
     * @param array<string,mixed> $data
     * @return array{id:int, nombre:string}
     */
    private static function rolGlobal(array $data): array
    {
        $rol = $data['rol'] ?? null;
        if (is_array($rol)) {
            return [
                'id' => (int)($rol['id'] ?? 0),
                'nombre' => trim((string)($rol['nombre'] ?? $rol['name'] ?? '')),
            ];
        }
        $usuario = is_array($data['user'] ?? null) ? $data['user'] : (is_array($data['usuario'] ?? null) ? $data['usuario'] : []);
        return [
            'id' => (int)($usuario['rol_id'] ?? 0),
            'nombre' => trim((string)($usuario['rol_nombre'] ?? '')),
        ];
    }

    /**
     * Las apps del usuario, con el rol que tiene en cada una.
     *
     * @param array<string,mixed> $data
     * @return array<int, array{slug:string, nombre:string, rol:string, rol_id:int}>
     */
    private static function appsConRol(array $data): array
    {
        $apps = $data['apps'] ?? [];
        if (!is_array($apps)) {
            return [];
        }
        $salida = [];
        foreach ($apps as $app) {
            if (!is_array($app)) {
                continue;
            }
            $slug = trim((string)($app['slug'] ?? ''));
            if ($slug === '') {
                continue;
            }
            $salida[] = [
                'slug' => $slug,
                'nombre' => trim((string)($app['nombre'] ?? $app['name'] ?? '')),
                'rol' => trim((string)($app['rol'] ?? '')),
                'rol_id' => (int)($app['rol_id'] ?? 0),
            ];
        }
        return $salida;
    }

    /**
     * @return array{ok:bool, estado:int, token:?string, claims:array<string,mixed>,
     *               identidad:?array, error:?string, codigo:string}
     */
    private function respuestaExitosa(int $estado, string $token, ?string $sanctum, ?string $jwtSecreto): array
    {
        if ($jwtSecreto !== null && $jwtSecreto !== '') {
            $verificacion = SsoToken::verificar($token, $jwtSecreto, $this->appSlug);
            if (!$verificacion['ok']) {
                return self::fallo(401, 'SSO_TOKEN_INVALID', 'El token de inicio de sesión no es válido.');
            }
            return [
                'ok' => true,
                'estado' => $estado,
                'token' => $token,
                'sanctum_token' => $sanctum,
                'claims' => $verificacion['claims'],
                'identidad' => null,
                'error' => null,
                'codigo' => 'OK',
            ];
        }

        return [
            'ok' => true,
            'estado' => $estado,
            'token' => $token,
            'sanctum_token' => $sanctum,
            'claims' => [],
            'identidad' => null,
            'error' => null,
            'codigo' => 'OK',
        ];
    }

    /**
     * @return array{ok:bool, estado:int, token:?string, claims:array<string,mixed>,
     *               identidad:?array, error:?string, codigo:string}
     */
    private static function fallo(int $estado, string $codigo, string $mensaje): array
    {
        return [
            'ok' => false,
            'estado' => $estado,
            'token' => null,
            'sanctum_token' => null,
            'claims' => [],
            'identidad' => null,
            'error' => $mensaje,
            'codigo' => $codigo,
        ];
    }

    /**
     * @param array<string,string> $cabeceras
     * @return array{estado:int,cuerpo:string}|null
     */
    private function enviar(string $metodo, string $ruta, array $cabeceras, ?string $cuerpo): ?array
    {
        $url = rtrim($this->baseUrl, '/') . $ruta;
        $intento = 0;

        while (true) {
            $respuesta = ($this->http)($metodo, $url, $cabeceras, $cuerpo);
            if ($respuesta === null) {
                return null;
            }
            $estado = $respuesta['estado'];
            $cuerpoRespuesta = $respuesta['cuerpo'];

            if ($estado >= 500 && $intento < self::REINTENTOS) {
                $intento++;
                usleep(self::ESPERA_MS * 1000);
                continue;
            }

            return ['estado' => $estado, 'cuerpo' => $cuerpoRespuesta];
        }
    }

    /**
     * @param callable(string,string,array<string,string>,?string): array{estado:int,cuerpo:string} $http
     */
    private static function httpPorDefecto(): callable
    {
        return static function (string $metodo, string $url, array $cabeceras, ?string $cuerpo): ?array {
            $lineas = '';
            foreach ($cabeceras as $nombre => $valor) {
                $lineas .= $nombre . ': ' . $valor . "\r\n";
            }

            $opciones = [
                'method' => $metodo,
                'header' => $lineas,
                'timeout' => 8,
                'ignore_errors' => true,
            ];
            if ($cuerpo !== null) {
                $opciones['content'] = $cuerpo;
            }

            $contexto = stream_context_create(['http' => $opciones]);
            $crudo = @file_get_contents($url, false, $contexto);
            if ($crudo === false) {
                return null;
            }

            $estado = 0;
            foreach ($http_response_header ?? [] as $linea) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $linea, $m) === 1) {
                    $estado = (int)$m[1];
                }
            }

            return ['estado' => $estado, 'cuerpo' => $crudo];
        };
    }

    /**
     * @param mixed $valor
     * @return array<int,string>
     */
    private static function listaDeTexto($valor): array
    {
        if (!is_array($valor)) {
            return $valor === null || $valor === '' ? [] : [(string)$valor];
        }
        $lista = [];
        foreach ($valor as $item) {
            if (is_array($item)) {
                $id = $item['id'] ?? $item['tenant_id'] ?? $item['codigo'] ?? null;
                if ($id !== null) {
                    $lista[] = (string)$id;
                }
                continue;
            }
            if ($item !== null && $item !== '') {
                $lista[] = (string)$item;
            }
        }
        return $lista;
    }
}
