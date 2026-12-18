<?php
/**
 * Reglas de identidad → roles del módulo.
 *
 * La identidad que devuelve `SsoAuth::identidad()` es anidada:
 *   ['usuario' => ['id', 'email', 'name', 'rol_id', 'rol_nombre', ...],
 *    'tenants' => [...], 'permisos' => [...]]
 *
 * El CRM puede entregar el rol incompleto: `rol_id` en null y sin
 * `rol_nombre` (lo está revisando el CRM). Por eso el rol desconocido NO
 * oculta el menú de Aplicación: la visibilidad del menú no es autorización —
 * las rutas igual exigen dueño o alcance de cliente. El rol Cliente (5) sí
 * queda fuera del menú de Aplicación.
 *
 * Este archivo no lee sesiones ni hace I/O: recibe la identidad ya resuelta
 * y devuelve un mapa plano. Se prueba sin red en tests/php/asistencia.test.php.
 */

namespace App;

final class Roles
{
    /** Roles sembrados en el CRM (RoleSeeder). */
    public const ROL_SUPERADMIN = 1;
    public const ROL_CLIENTE = 5;
    public const ROL_PSICOLOGO_LIDER = 6;
    public const ROL_PSICOLOGO = 7;

    /**
     * @param array{usuario?:array<string,mixed>, tenants?:array<int,string>, permisos?:array<int,string>}|null $identidad
     * @return array{email:string, rolId:int, rolNombre:string, rol:string, esAdmin:bool,
     *               esLider:bool, esPsicologo:bool, esCliente:bool, rolConocido:bool,
     *               puedeVerAplicacion:bool}
     */
    public static function desdeIdentidad(?array $identidad, bool $ssoHabilitado): array
    {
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
            // El menú de Aplicación se oculta solo al Cliente. Un rol
            // desconocido (CRM con rol null) lo muestra: las rutas protegen
            // los datos con dueño + alcance, no con el menú.
            'puedeVerAplicacion' => !$esCliente,
        ];
    }

    public static function texto($valor): string
    {
        return is_scalar($valor) ? trim((string)$valor) : '';
    }
}
