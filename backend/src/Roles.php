<?php
/**
 * Reglas de identidad → roles del módulo.
 *
 * La identidad que devuelve `SsoAuth::identidad()` es anidada:
 *   ['usuario' => ['id', 'email', 'name', 'rol_id', 'rol_nombre', ...],
 *    'tenants' => [...], 'permisos' => [...]]
 *
 * El broker entrega `user: {id, email, name, estado, rol_id}`: el **id** del
 * rol llega, el **nombre** no siempre. Y el CRM está revisando que a veces
 * `rol_id` llega en null.
 *
 * POR QUÉ EL MENÚ DE APLICACIÓN ESTÁ OCULTO (L37)
 * -----------------------------------------------
 * Con `rol_id` en null no se puede distinguir a un Cliente de un Psicólogo:
 * el nombre del rol no viene y el id falta. Mostrar el menú "Aplicación" a
 * ciegas le muestra la fase de campo al cliente; ocultarlo a ciegas se lo
 * esconde al psicólogo (que fue el reporte original).
 *
 * Mientras el CRM no exponga el rol de forma confiable, la regla es
 * fail-closed: **nadie** ve el menú de Aplicación. Las rutas de la API
 * siguen protegidas por dueño y alcance de cliente, así que el dato nunca
 * queda expuesto: lo que se apaga es el acceso desde el menú.
 *
 * Cuando el CRM esté listo, se cambia `ROLES_CRM_CONFIABLES` a `true` y la
 * regla pasa a ser la de siempre: rol conocido y no cliente.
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
     * false = fail-closed: el menú de Aplicación no se muestra a nadie
     * (L37). Se prende cuando el CRM devuelva `rol_id` (y nombre) sin nulls.
     */
    public const ROLES_CRM_CONFIABLES = false;

    /** Roles sembrados en el CRM (RoleSeeder). */
    public const ROL_SUPERADMIN = 1;
    public const ROL_CLIENTE = 5;
    public const ROL_PSICOLOGO_LIDER = 6;
    public const ROL_PSICOLOGO = 7;

    /**
     * @param array{usuario?:array<string,mixed>, tenants?:array<int,string>, permisos?:array<int,string>}|null $identidad
     * @param bool|null $rolesConfiables  override de `ROLES_CRM_CONFIABLES` (pruebas)
     * @return array{email:string, rolId:int, rolNombre:string, rol:string, esAdmin:bool,
     *               esLider:bool, esPsicologo:bool, esCliente:bool, rolConocido:bool,
     *               puedeVerAplicacion:bool}
     */
    public static function desdeIdentidad(?array $identidad, bool $ssoHabilitado, ?bool $rolesConfiables = null): array
    {
        $confiables = $rolesConfiables ?? self::ROLES_CRM_CONFIABLES;

        if (!$ssoHabilitado) {
            // Desarrollo local: sin SSO no hay identidad ni restricciones.
            return [
                'email' => '',
                'rolId' => 0,
                'rolNombre' => 'local',
                'rol' => 'local',
                'esAdmin' => true,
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
        $rol = $usuario['rol'] ?? $usuario['role'] ?? null;
        $rolId = (int)($usuario['rol_id'] ?? $usuario['role_id'] ?? (is_array($rol) ? ($rol['id'] ?? 0) : 0));

        $rolNombre = self::texto($usuario['rol_nombre'] ?? null);
        if ($rolNombre === '') {
            if (is_array($rol)) {
                $rolNombre = self::texto($rol['nombre'] ?? $rol['name'] ?? '');
            } elseif (is_string($rol)) {
                $rolNombre = trim($rol);
            }
        }
        $rolNorm = CoverageService::normalizarTexto($rolNombre);
        $emailNorm = CoverageService::normalizarTexto($email);

        $esAdmin = $rolId === self::ROL_SUPERADMIN
            || str_contains($rolNorm, 'admin')
            || str_starts_with($rolNorm, 'super')
            || str_starts_with($emailNorm, 'admin@')
            || in_array('*', array_map('strval', $permisos), true);

        $esLider = $esAdmin
            || $rolId === self::ROL_PSICOLOGO_LIDER
            || str_contains($rolNorm, 'lider');

        $esPsicologo = $esLider
            || $rolId === self::ROL_PSICOLOGO
            || str_contains($rolNorm, 'psicolog');

        $esCliente = !$esAdmin && (
            $rolId === self::ROL_CLIENTE || str_contains($rolNorm, 'cliente')
        );

        $rolConocido = $rolId > 0 || $rolNorm !== '';

        /*
         * El menú de Aplicación se enciende solo cuando el CRM es confiable
         * (ver ROLES_CRM_CONFIABLES). Con los roles a medias no se puede
         * saber quién es cliente, y mostrarlo a ciegas le entrega la fase de
         * campo al cliente.
         */
        $puedeVerAplicacion = $confiables && $rolConocido && !$esCliente;

        return [
            'email' => $emailNorm,
            'rolId' => $rolId,
            'rolNombre' => $rolNombre,
            'rol' => $rolNorm,
            'esAdmin' => $esAdmin,
            'esLider' => $esLider,
            'esPsicologo' => $esPsicologo,
            'esCliente' => $esCliente,
            'rolConocido' => $rolConocido,
            'puedeVerAplicacion' => $puedeVerAplicacion,
        ];
    }

    public static function texto($valor): string
    {
        return is_scalar($valor) ? trim((string)$valor) : '';
    }
}
