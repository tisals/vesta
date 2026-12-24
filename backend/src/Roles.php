<?php
/**
 * Reglas de identidad → roles del módulo.
 *
 * La identidad que devuelve `SsoAuth::identidad()` es anidada:
 *   ['usuario' => ['id', 'email', 'name', 'rol_id', 'rol_nombre', ...],
 *    'tenants' => [...], 'permisos' => [...]]
 *
 * El broker entrega `user: {id, email, name, estado, rol_id, rol_nombre}` y,
 * en el mismo bundle, `rol: {id, nombre}` y `apps: [{slug, rol, rol_id, ...}]`.
 *
 * EL ROL SE RESUELVE POR NOMBRE, NO POR NÚMERO (L38)
 * ---------------------------------------------------
 * El CRM manda el nombre del rol: "lo que la app recibe es el NOMBRE del rol
 * que el usuario tiene en esa app (y el global, si no tiene ninguna
 * asignada)" (config/alcance.php del CRM). El `rol_id` global no dice nada de
 * esta app: el 2 es "Comercial" en la base del CRM y "Psicólogo" en la que se
 * sembró antes. Con el número solo, el módulo le negaba el menú a un admin
 * (le llegó 2 y no vio nada).
 *
 * Por eso el orden es: primero el rol que el usuario tiene EN Vesta
 * (`apps[slug=vesta].rol`), y si no hay, el global (`rol.nombre`).
 *
 * Mientras el CRM no resuelva el rol, la regla es fail-closed: el menú de
 * Aplicación solo se muestra a los roles que sabemos que son del equipo
 * (admin, líder, psicólogo). Un rol que no se puede identificar no lo ve, y
 * el Cliente nunca.
 *
 * Las rutas de la API protegen el dato por dueño y alcance de cliente: lo
 * que se apaga es el acceso desde el menú.
 *
 * Este archivo no lee sesiones ni hace I/O: recibe la identidad ya resuelta
 * y devuelve un mapa plano. Se prueba sin red en tests/php/asistencia.test.php.
 */

namespace App;

final class Roles
{
    /**
     * ¿El CRM ya entrega el rol de forma confiable?
     *
     * false = fail-closed por usuario: el menú de Aplicación solo se muestra
     * a los roles que sabemos que son del equipo (admin, líder, psicólogo).
     * Un rol que el CRM no resolvió no ve el menú (L37). Se prende cuando el
     * CRM devuelva `rol_id` y `rol_nombre` sin nulls.
     */
    public const ROLES_CRM_CONFIABLES = false;

    /** Roles sembrados en el CRM (RoleSeeder): solo se usan si NO llega el nombre. */
    public const ROL_SUPERADMIN = 1;
    public const ROL_CLIENTE = 5;
    public const ROL_PSICOLOGO_LIDER = 6;
    public const ROL_PSICOLOGO = 7;

    /**
     * Quién administra Vesta, por NOMBRE de rol.
     *
     * Es la misma lista del CRM (`config/alcance.php`, `rol_por_app.vesta`):
     * el super admin, quien administra la app por concesión y la líder del
     * programa. El CRM manda el nombre del rol que el usuario tiene EN la
     * app, y la app decide qué nombres significan "administro".
     */
    private const ADMIN_DE_LA_APP = [
        'admin',
        'superadmin',
        'administrador de app',
        'psicologo lider',
    ];

    /**
     * Los que administran la app DE VERDAD (sin la líder).
     *
     * El grupo de Administración (Sincronizar) y las acciones de
     * infraestructura (renovar el acceso de Google del server) son de estos:
     * el admin de plataforma y el super admin de la app. La líder del
     * programa administra el programa, no la app.
     */
    private const SUPERADMIN_DE_LA_APP = [
        'admin',
        'superadmin',
        'administrador de app',
    ];

    /**
     * @param array{usuario?:array<string,mixed>, tenants?:array<int,string>, permisos?:array<int,string>,
     *              rol?:array{id:int,nombre:string}, apps?:array<int,array<string,mixed>>}|null $identidad
     * @param bool|null $rolesConfiables  override de `ROLES_CRM_CONFIABLES` (pruebas)
     * @param string $appSlug  la app whose vocabulary is used ('vesta')
     * @return array{email:string, rolId:int, rolNombre:string, rol:string, rolTexto:string,
     *               esAdmin:bool, esSuperAdmin:bool, esLider:bool, esPsicologo:bool, esCliente:bool,
     *               rolConocido:bool, puedeVerAplicacion:bool}
     */
    public static function desdeIdentidad(
        ?array $identidad,
        bool $ssoHabilitado,
        ?bool $rolesConfiables = null,
        string $appSlug = 'vesta'
    ): array {
        $confiables = $rolesConfiables ?? self::ROLES_CRM_CONFIABLES;

        if (!$ssoHabilitado) {
            // Desarrollo local: sin SSO no hay identidad ni restricciones.
            return [
                'email' => '',
                'rolId' => 0,
                'rolNombre' => 'local',
                'rol' => 'local',
                'rolTexto' => 'Administrador',
                'esAdmin' => true,
                'esSuperAdmin' => true,
                'esLider' => true,
                'esPsicologo' => true,
                'esCliente' => false,
                'rolConocido' => true,
                'puedeVerAplicacion' => true,
            ];
        }

        $usuario = is_array($identidad['usuario'] ?? null) ? $identidad['usuario'] : [];
        $permisos = is_array($identidad['permisos'] ?? null) ? $identidad['permisos'] : [];

        $email = self::texto($usuario['email'] ?? $usuario['correo'] ?? '');
        $emailNorm = CoverageService::normalizarTexto($email);

        /*
         * EL ROL SE RESUELVE POR NOMBRE, NO POR NÚMERO.
         *
         * El CRM manda el nombre del rol (es su contrato: "lo que la app
         * recibe es el NOMBRE del rol que el usuario tiene en esa app"). El
         * `rol_id` global no dice nada de esta app: el 2 es "Comercial" en la
         * base del CRM y "Psicólogo" en la que se sembró antes. Con el
         * `rol_id` solo, el módulo le negaba el menú a un admin (L38).
         */
        $rolGlobal = is_array($identidad['rol'] ?? null) ? $identidad['rol'] : [];
        $rolUsuario = $usuario['rol'] ?? null;
        $rolGlobalNombre = self::texto($rolGlobal['nombre'] ?? '');
        if ($rolGlobalNombre === '') {
            $rolGlobalNombre = self::texto($usuario['rol_nombre'] ?? '');
        }
        if ($rolGlobalNombre === '' && is_string($rolUsuario)) {
            // Forma vieja: `rol` como texto.
            $rolGlobalNombre = trim($rolUsuario);
        }
        if ($rolGlobalNombre === '' && is_array($rolUsuario)) {
            $rolGlobalNombre = self::texto($rolUsuario['nombre'] ?? $rolUsuario['name'] ?? '');
        }
        $rolGlobalId = (int)($rolGlobal['id'] ?? $usuario['rol_id'] ?? 0);

        $rolDeLaApp = self::rolDeLaApp($identidad['apps'] ?? [], $appSlug);
        $nombre = $rolDeLaApp['nombre'] !== '' ? $rolDeLaApp['nombre'] : $rolGlobalNombre;
        $rolId = $rolDeLaApp['id'] > 0 ? $rolDeLaApp['id'] : $rolGlobalId;

        $norm = CoverageService::normalizarTexto($nombre);
        $normGlobal = CoverageService::normalizarTexto($rolGlobalNombre);

        /* Sin nombre: se cae al número, con el mapeo del RoleSeeder del CRM. */
        $porNumero = static function (int $id): string {
            return match ($id) {
                self::ROL_SUPERADMIN => 'superadmin',
                self::ROL_CLIENTE => 'cliente',
                self::ROL_PSICOLOGO_LIDER => 'psicologo lider',
                self::ROL_PSICOLOGO => 'psicologo',
                default => '',
            };
        };
        if ($norm === '' && $rolId > 0) {
            $norm = $porNumero($rolId);
        }
        if ($normGlobal === '' && $rolGlobalId > 0) {
            $normGlobal = $porNumero($rolGlobalId);
        }

        $esAdmin = in_array($norm, self::ADMIN_DE_LA_APP, true)
            || in_array($normGlobal, self::ADMIN_DE_LA_APP, true)
            || str_starts_with($emailNorm, 'admin@')
            || in_array('*', array_map('strval', $permisos), true);

        /*
         * El SUPER ADMIN: administra la app de verdad (la líder del programa
         * administra el programa, no la cuenta de Google del server). Es el
         * unico que ve el grupo de Administracion y las acciones de
         * infraestructura.
         */
        $esSuperAdmin = in_array($norm, self::SUPERADMIN_DE_LA_APP, true)
            || in_array($normGlobal, self::SUPERADMIN_DE_LA_APP, true)
            || str_starts_with($emailNorm, 'admin@')
            || in_array('*', array_map('strval', $permisos), true);

        $esLider = $esAdmin
            || str_contains($norm, 'lider')
            || str_contains($normGlobal, 'lider');

        $esPsicologo = $esLider
            || str_contains($norm, 'psicolog')
            || str_contains($normGlobal, 'psicolog');

        $esCliente = str_contains($norm, 'cliente') || str_contains($normGlobal, 'cliente');

        $rolConocido = $nombre !== '' || $rolId > 0;

        /*
         * El menú de Aplicación (la fase de campo) se enciende solo para los
         * roles que sabemos que son del equipo: admin, líder o psicólogo.
         *
         * Con los roles a medias (el CRM manda `rol_id` en null) NO se
         * muestra: no hay forma de saber si quien entra es un cliente, y
         * mostrarlo a ciegas le entrega la fase de campo.
         *
         * Cuando el CRM se ajuste (`ROLES_CRM_CONFIABLES = true`), la regla
         * se ensancha a "rol conocido y no cliente", que es la del CRM.
         */
        $puedeVerAplicacion = $confiables
            ? ($rolConocido && !$esCliente)
            : ($esAdmin || $esLider || $esPsicologo);

        $rolTexto = match (true) {
            str_contains($norm, 'lider') => 'Psicólogo líder',
            $esAdmin => 'Administrador',
            $esPsicologo => 'Psicólogo',
            $esCliente => 'Cliente',
            default => 'Sin rol',
        };

        return [
            'email' => $emailNorm,
            'rolId' => $rolId,
            'rolNombre' => $nombre,
            'rol' => $norm,
            'rolTexto' => $rolTexto,
            'esAdmin' => $esAdmin,
            'esSuperAdmin' => $esSuperAdmin,
            'esLider' => $esLider,
            'esPsicologo' => $esPsicologo,
            'esCliente' => $esCliente,
            'rolConocido' => $rolConocido,
            'puedeVerAplicacion' => $puedeVerAplicacion,
        ];
    }

    /**
     * El rol que el usuario tiene EN una app.
     *
     * El CRM manda, por app, el rol del usuario en ella (`rol`): para Vesta
     * es el que decide si administra o no (el global puede ser "Comercial"
     * y el de la app "Administrador de app").
     *
     * @param array<int,array<string,mixed>> $apps
     * @return array{nombre:string, id:int}
     */
    private static function rolDeLaApp(array $apps, string $slug): array
    {
        foreach ($apps as $app) {
            if (!is_array($app)) {
                continue;
            }
            if (self::texto($app['slug'] ?? '') !== $slug) {
                continue;
            }
            return [
                'nombre' => self::texto($app['rol'] ?? ''),
                'id' => (int)($app['rol_id'] ?? 0),
            ];
        }
        return ['nombre' => '', 'id' => 0];
    }

    public static function texto($valor): string
    {
        return is_scalar($valor) ? trim((string)$valor) : '';
    }
}
