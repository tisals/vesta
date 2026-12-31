<?php
/**
 * SsoAuth — sesión y autorización del módulo.
 *
 * Regla CON-06: nunca firmar JWT propio ni crear login local. La identidad
 * viene del broker (Mercury) y se valida contra `GET {MERCURIO_BASE_URL}/me/identity`.
 *
 * El flujo:
 *   1. El portal de entrada abre la app en `/sso/callback?code=...&return_to=...`.
 *   2. El callback canjea el code por un token (`SsoBroker`), verifica la
 *      firma del token (`SsoToken`) y pide la identidad a `/me/identity`.
 *   3. La identidad (usuario + tenants + permisos) queda en la sesión.
 *   4. Las rutas de datos exigen esa sesión: sin ella, 401 con la URL del
 *      portal para reingresar.
 *
 * Lo que NO hace: no existe cuenta local, no se resuelve el tenant desde el
 * módulo (lo resuelve el token del broker) y no se firman tokens.
 */

namespace App;

final class SsoAuth
{
    public const CLAVE_SESION = 'brp_sso';

    /** Datos de la sesión: identidad, tenants y permisos del usuario. */
    public const TENANT_SESION = 'tenants';
    public const PERMISOS_SESION = 'permisos';

    /** El rol global del usuario y el que tiene en cada app (por nombre). */
    public const ROL_SESION = 'rol';
    public const APPS_SESION = 'apps';

    /**
     * Referencia de auditoría del login actual: `id_login` de la fila en
     * `login` y `device` (el UUID que liga cada acción en
     * `Control_Asistencias`). Vive en la sesión del servidor.
     */
    public const AUDITORIA_SESION = 'brp_auditoria';

    public static function baseUrl(): string
    {
        return rtrim(trim((string)Entorno::leer('MERCURIO_BASE_URL', '')), '/');
    }

    /** El slug que el broker conoce para esta app (aud del token). */
    public static function appSlug(): string
    {
        return trim((string)Entorno::leer('SSO_APP_SLUG', ''));
    }

    /** Secreto HS256 con el que el broker firma el token de esta app. */
    public static function jwtSecreto(): string
    {
        return trim((string)Entorno::leer('SSO_JWT_SECRET', ''));
    }

    /**
     * ¿Está encendida la pantalla de login temporal?
     *
     * `SSO_LOGIN_TEMPORAL=1` hace que el reingreso sea `/sso/login` (pide el
     * identificador —el correo o el teléfono— y la contraseña directamente a
     * Mercury) en vez del portal de entrada. Es un puente, no el flujo final.
     */
    public static function loginTemporalHabilitado(): bool
    {
        return Entorno::booleano('SSO_LOGIN_TEMPORAL');
    }

    /** URL del portal de entrada: a dónde se manda al usuario para reingresar. */
    public static function shellUrl(): string
    {
        return trim((string)Entorno::leer('SSO_SHELL_URL', ''));
    }

    /**
     * Base del GATEWAY (Mercury): donde vive el endpoint del alcance por app.
     *
     * La app NO habla con el CRM: Mercury es el gateway y reenvia la consulta
     * a la red interna. Asi el CRM no queda expuesto y lo unico publico es
     * Mercury (por el tunel).
     */
    public static function gatewayUrl(): string
    {
        return rtrim(trim((string)Entorno::leer('MERCURIO_BASE_URL', '')), '/');
    }

    public static function estaHabilitado(): bool
    {
        return self::baseUrl() !== '' && self::appSlug() !== '';
    }

    /**
     * ¿Las rutas de datos deben exigir sesión?
     *
     * Sí cuando el SSO está configurado. `SSO_REQUIRED=1` lo fuerza aunque el
     * broker no esté configurado (útil para un entorno de pruebas).
     */
    public static function exigirSesionActiva(): bool
    {
        if (self::estaHabilitado()) {
            return true;
        }
        return Entorno::booleano('SSO_REQUIRED');
    }

    /** Secreto HMAC opcional del canje (el broker lo usa si viene). */
    public static function appSecret(): ?string
    {
        $secreto = trim((string)Entorno::leer('SSO_APP_SECRET', ''));
        return $secreto === '' ? null : $secreto;
    }

    /** Días que vive la sesión si el usuario pide que se la recuerde. */
    private const VIDA_MEMORIA = 30 * 24 * 3600;

    /**
     * Sesión con cookie endurecida. En local (http) la cookie no lleva
     * `secure` porque el navegador la descartaría; en producción sí.
     *
     * Con "Recordar este dispositivo" la cookie sobrevive al cierre del
     * navegador y la sesión vive lo mismo (si no, el gc la borra a los 24
     * minutos y el usuario se cae igual).
     */
    public static function asegurarSesion(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $recordar = self::recordarPedido();
        $params = [
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => self::esHttps(),
            'path' => '/',
        ];
        if ($recordar) {
            $params['lifetime'] = self::VIDA_MEMORIA;
            ini_set('session.gc_maxlifetime', (string) self::VIDA_MEMORIA);
        }
        session_set_cookie_params($params);
        session_start();
    }

    /** ¿El pedido pidió que la sesión se recuerde? */
    private static function recordarPedido(): bool
    {
        $valor = $_POST['recordar'] ?? '';
        return is_string($valor) && $valor !== '' && $valor !== '0';
    }

    /**
     * Guarda las credenciales de un login a medio camino.
     *
     * El segundo factor obliga a un segundo intento: entre los dos, las
     * credenciales quedan en la sesion del SERVIDOR (no en la pagina: el
     * navegador no las vuelve a mostrar). Se toman (y borran) en el reintento.
     *
     * El identificador guardado es el que la persona escribio: el correo o el
     * telefono.
     */
    public static function guardarLoginPendiente(string $identificador, string $password): void
    {
        self::asegurarSesion();
        $_SESSION['sso_login_pendiente'] = ['identificador' => $identificador, 'password' => $password];
    }

    /**
     * Toma (y borra) las credenciales del login a medio camino.
     *
     * @return array{identificador:string,password:string}|null
     */
    public static function loginPendiente(): ?array
    {
        self::asegurarSesion();
        $pendiente = $_SESSION['sso_login_pendiente'] ?? null;
        unset($_SESSION['sso_login_pendiente']);

        if (!is_array($pendiente)) {
            return null;
        }
        $identificador = (string)($pendiente['identificador'] ?? '');
        $password = (string)($pendiente['password'] ?? '');
        if ($identificador === '' || $password === '') {
            return null;
        }

        return ['identificador' => $identificador, 'password' => $password];
    }

    private static function esHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        if (($_SERVER['SERVER_PORT'] ?? '') === '443') {
            return true;
        }
        return strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    /**
     * Identidad de la sesión actual, o null.
     *
     * @return array{usuario:array<string,mixed>, tenants:array<int,string>, permisos:array<int,string>,
     *               rol:array{id:int,nombre:string}, apps:array<int,array<string,mixed>>}|null
     */
    public static function identidad(): ?array
    {
        self::asegurarSesion();
        $datos = $_SESSION[self::CLAVE_SESION] ?? null;
        if (!is_array($datos) || ($datos['usuario']['id'] ?? '') === '') {
            return null;
        }
        return [
            'usuario' => $datos['usuario'],
            'tenants' => is_array($datos[self::TENANT_SESION] ?? null) ? $datos[self::TENANT_SESION] : [],
            'permisos' => is_array($datos[self::PERMISOS_SESION] ?? null) ? $datos[self::PERMISOS_SESION] : [],
            // El rol por nombre y el rol que el usuario tiene en cada app:
            // sin esto, la app no puede saber si quien entra administra.
            'rol' => is_array($datos[self::ROL_SESION] ?? null)
                ? $datos[self::ROL_SESION]
                : ['id' => 0, 'nombre' => ''],
            'apps' => is_array($datos[self::APPS_SESION] ?? null) ? $datos[self::APPS_SESION] : [],
        ];
    }

    /**
     * NITs de los clientes que el usuario puede ver.
     *
     * null = sin filtro (el SSO está apagado: desarrollo local). Una lista
     * vacía = el usuario no tiene ningún cliente: fail closed.
     *
     * @return array<int,string>|null
     */
    public static function permitidos(): ?array
    {
        if (!self::exigirSesionActiva()) {
            return null;
        }
        self::asegurarSesion();
        $alcance = $_SESSION[self::CLAVE_SESION]['alcance'] ?? [];
        // La clave que deja `Alcance::resolver()` es `permitidos` (los NITs
        // de los clientes en la forma de la hoja). Leer `nits` dejaba la
        // allowlist siempre vacia y la PWA no mostraba nada.
        $nits = is_array($alcance['permitidos'] ?? null)
            ? $alcance['permitidos']
            : (is_array($alcance['nits'] ?? null) ? $alcance['nits'] : []);
        return array_values($nits);
    }

    /**
     * El token de Mercury con el que se inició sesión (lleva el sanctum del
     * usuario dentro).
     *
     * Se guarda en la sesión para poder **re-resolver el alcance** cuando
     * cambia el CRM: el alcance se cruzaba con la hoja una sola vez, en el
     * login, y cualquier cambio (un NIT nuevo, la app asignada a otra
     * entidad) obligaba a cerrar sesión y volver a entrar.
     */
    public static function token(): ?string
    {
        self::asegurarSesion();
        $t = $_SESSION[self::CLAVE_SESION]['token'] ?? null;
        $t = is_string($t) ? trim($t) : '';
        return $t === '' ? null : $t;
    }

    /**
     * Guarda un alcance nuevo en la sesión (sin rotar el id de sesión: no es
     * un login nuevo, es el mismo usuario con el CRM actualizado).
     */
    public static function guardarAlcance(array $alcance): void
    {
        self::asegurarSesion();
        if (!isset($_SESSION[self::CLAVE_SESION]) || !is_array($_SESSION[self::CLAVE_SESION])) {
            return;
        }
        $_SESSION[self::CLAVE_SESION]['alcance'] = [
            'nits' => array_values($alcance['nits'] ?? $alcance['permitidos'] ?? []),
            'sin_cliente' => array_values($alcance['sin_cliente'] ?? []),
            'sin_crm' => array_values($alcance['sin_crm'] ?? []),
            'sin_identificacion' => array_values($alcance['sin_identificacion'] ?? []),
            'por_nombre' => array_values($alcance['por_nombre'] ?? []),
            'recibidos' => (int)($alcance['recibidos'] ?? 0),
            'error' => $alcance['error'] ?? null,
        ];
        $_SESSION[self::CLAVE_SESION]['alcance_resuelto_en'] = time();
    }

    /**
     * ¿El alcance de la sesión está viejo (o no existe)?
     *
     * Con el CRM cambiando (NITs, asignaciones), un alcance congelado en el
     * login hacía que la app siguiera mostrando el catálogo viejo —o vacío—
     * hasta que el usuario cerrara sesión. Se refresca solo cada pocos
     * minutos.
     */
    public static function alcanceAntiguo(int $ttl = 300): bool
    {
        self::asegurarSesion();
        $datos = $_SESSION[self::CLAVE_SESION] ?? null;
        if (!is_array($datos)) {
            return true;
        }
        $resuelto = (int)($datos['alcance_resuelto_en'] ?? 0);
        if ($resuelto <= 0) {
            return true;
        }
        return (time() - $resuelto) > $ttl;
    }

    /**
     * El alcance completo, para poder reportarlo: a qué clientes tiene
     * acceso, cuáles no se pudieron emparejar y por qué.
     *
     * @return array{nits:array<int,string>, sin_cliente:array<int,string>, sin_crm:array<int,string>, sin_identificacion:array<int,string>, por_nombre:array<int,string>, recibidos:int, error:?string}
     */
    public static function alcance(): array
    {
        $vacio = [
            'nits' => [], 'sin_cliente' => [], 'sin_crm' => [], 'sin_identificacion' => [],
            'por_nombre' => [], 'recibidos' => 0, 'error' => null,
        ];
        if (!self::exigirSesionActiva()) {
            return $vacio;
        }
        self::asegurarSesion();
        $alcance = $_SESSION[self::CLAVE_SESION]['alcance'] ?? [];
        if (!is_array($alcance)) {
            return $vacio;
        }
        return [
            'nits' => is_array($alcance['permitidos'] ?? null)
                ? $alcance['permitidos']
                : (is_array($alcance['nits'] ?? null) ? $alcance['nits'] : []),
            'sin_cliente' => is_array($alcance['sin_cliente'] ?? null) ? $alcance['sin_cliente'] : [],
            'sin_crm' => is_array($alcance['sin_crm'] ?? null) ? $alcance['sin_crm'] : [],
            'sin_identificacion' => is_array($alcance['sin_identificacion'] ?? null)
                ? $alcance['sin_identificacion']
                : [],
            'por_nombre' => is_array($alcance['por_nombre'] ?? null) ? $alcance['por_nombre'] : [],
            'recibidos' => (int)($alcance['recibidos'] ?? 0),
            'error' => isset($alcance['error']) ? (string)$alcance['error'] : null,
        ];
    }

    /**
     * La identidad o una excepción con la URL de reingreso.
     *
     * @return array{usuario:array<string,mixed>, tenants:array<int,string>, permisos:array<int,string>}
     * @throws SsoNoAutenticado
     */
    public static function exigirIdentidad(): array
    {
        $identidad = self::identidad();
        if ($identidad === null) {
            throw new SsoNoAutenticado(self::loginUrl('/'));
        }
        return $identidad;
    }

    /**
     * Guarda la identidad y renueva el id de sesión (evita session fixation).
     *
     * @param array<string,mixed> $usuario
     * @param array<int,string> $tenants
     * @param array<int,string> $permisos
     * @param array{nits?:array<int,string>, sin_cliente?:array<int,string>, sin_crm?:array<int,string>, error?:?string} $alcance
     * @param array{id:int,nombre:string} $rol          el rol global por nombre
     * @param array<int,array<string,mixed>> $apps       el rol del usuario en cada app
     */
    public static function guardarIdentidad(
        array $usuario,
        array $tenants,
        array $permisos,
        array $alcance = [],
        array $rol = ['id' => 0, 'nombre' => ''],
        array $apps = [],
        string $token = ''
    ): void {
        self::asegurarSesion();
        session_regenerate_id(true);
        // Un login nuevo no hereda la referencia de auditoría del anterior:
        // si el registro en `login` falla, no se cierra una fila ajena.
        unset($_SESSION[self::AUDITORIA_SESION]);
        $_SESSION[self::CLAVE_SESION] = [
            'usuario' => $usuario,
            self::TENANT_SESION => array_values($tenants),
            self::PERMISOS_SESION => array_values($permisos),
            self::ROL_SESION => $rol,
            self::APPS_SESION => array_values($apps),
            'alcance' => [
                // `Alcance::resolver()` devuelve la lista bajo `permitidos`;
                // el contrato de la sesion la llama `nits`. Aceptar las dos
                // evita que la allowlist quede vacia (la PWA no mostraba nada).
                'nits' => array_values($alcance['nits'] ?? $alcance['permitidos'] ?? []),
                'sin_cliente' => array_values($alcance['sin_cliente'] ?? []),
                'sin_crm' => array_values($alcance['sin_crm'] ?? []),
                'sin_identificacion' => array_values($alcance['sin_identificacion'] ?? []),
                'por_nombre' => array_values($alcance['por_nombre'] ?? []),
                'recibidos' => (int)($alcance['recibidos'] ?? 0),
                'error' => $alcance['error'] ?? null,
            ],
            // El token con el que se inició sesión: permite re-resolver el
            // alcance cuando el CRM cambia, sin pedir otro login.
            'token' => $token,
            // Cuándo se resolvió el alcance por última vez.
            'alcance_resuelto_en' => time(),
        ];
    }

    /** Cierra la sesión y vuelve a generar el id. */
    public static function cerrarSesion(): void
    {
        self::asegurarSesion();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', (bool)$p['secure'], (bool)$p['httponly']);
        }
        session_regenerate_id(true);
    }

    /**
     * La referencia de auditoría del login actual, o null si esta sesión no
     * nació de un login auditado (por ejemplo, sesión vieja o SSO apagado).
     *
     * @return array{id_login:string, device:string}|null
     */
    public static function auditoria(): ?array
    {
        self::asegurarSesion();
        $a = $_SESSION[self::AUDITORIA_SESION] ?? null;
        if (!is_array($a) || trim((string)($a['id_login'] ?? '')) === '') {
            return null;
        }
        return [
            'id_login' => (string)$a['id_login'],
            'device' => (string)($a['device'] ?? ''),
        ];
    }

    /** Guarda la referencia de auditoría del login recién abierto. */
    public static function guardarAuditoria(string $idLogin, string $device): void
    {
        self::asegurarSesion();
        $_SESSION[self::AUDITORIA_SESION] = [
            'id_login' => trim($idLogin),
            'device' => trim($device),
        ];
    }

    /**
     * El UUID del dispositivo de esta sesión.
     *
     * Es el `device` de la fila de `login` (columna `Estado` de
     * `Control_Asistencias` en la hoja real). Si todavía no hubo login
     * auditado se genera uno y se conserva el resto de la sesión.
     */
    public static function dispositivo(): string
    {
        self::asegurarSesion();
        $a = $_SESSION[self::AUDITORIA_SESION] ?? null;
        $device = is_array($a) ? trim((string)($a['device'] ?? '')) : '';
        if ($device !== '') {
            return $device;
        }
        $device = AuditoriaService::uuid(false);
        $a = is_array($a) ? $a : [];
        $a['id_login'] = (string)($a['id_login'] ?? '');
        $a['device'] = $device;
        $_SESSION[self::AUDITORIA_SESION] = $a;
        return $device;
    }

    /**
     * URL para reingresar: el portal de entrada con `lanzar` y `return_to`.
     *
     * El `return_to` solo puede ser un camino interno: un "//evil.com" o un
     * "https://..." son un redirect abierto.
     *
     * Si el portal de entrada no está configurado, devuelve '': la app no sabe
     * a dónde mandar al usuario, y mandar "/..." sería un loop.
     */
    public static function loginUrl(string $retorno = '/'): string
    {
        $retorno = self::retornoSeguro($retorno);

        if (self::loginTemporalHabilitado()) {
            return '/sso/login?return_to=' . rawurlencode($retorno);
        }

        $shell = self::shellUrl();
        if ($shell === '') {
            return '';
        }

        $separador = str_contains($shell, '?') ? '&' : '?';

        return $shell . $separador . 'lanzar=' . rawurlencode(self::appSlug() !== '' ? self::appSlug() : 'asistencia')
            . '&return_to=' . rawurlencode($retorno);
    }

    /**
     * Un `return_to` que solo puede ser un camino del propio sitio.
     *
     * Y además un camino que la app SIRVE: el portal de entrada abre la app con
     * `return_to` = su propia ruta (`/vesta`), que en la app no existe (la app
     * sirve `/pwa/`). Sin este filtro, el login terminaba en un 404 en vez de
     * dejar al usuario en la PWA.
     */
    public static function retornoSeguro(string $retorno): string
    {
        $retorno = trim($retorno);
        if ($retorno === '' || $retorno[0] !== '/') {
            return '/';
        }
        if (str_starts_with($retorno, '//')) {
            return '/';
        }
        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $retorno) === 1) {
            return '/';
        }
        if (!self::esRutaServida($retorno)) {
            return '/';
        }
        return $retorno;
    }

    /**
     * ¿La app sirve esta ruta? Lo que sirve es lo que tiene sentido como
     * destino de una persona: la PWA y el shell viejo.
     */
    private static function esRutaServida(string $ruta): bool
    {
        $ruta = rtrim($ruta, '/');
        return $ruta === '' || $ruta === '/pwa' || $ruta === '/control-asistencias';
    }
}
