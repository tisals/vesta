<?php
/**
 * Auditoría de sesiones sobre las pestañas que YA existen en la hoja maestra
 * (S11): `login` y `Control_Asistencias`. No se crea una bitácora nueva.
 *
 *   - `login`: rastro de inicio y cierre de sesión (fila Abierto → Cerrado).
 *   - `Control_Asistencias`: quién abre, cierra o consulta una sesión de
 *     campo, con la programación, la evaluación y el dispositivo del login.
 *
 * Dos reglas que importan:
 *
 *   1. Las columnas se resuelven por NOMBRE normalizado, nunca por posición:
 *      la hoja cambia de orden sin avisar.
 *   2. La auditoría NUNCA rompe la acción principal. Si la pestaña no existe,
 *      la cuota de Google falló o la red se cayó, se anota en el log y la
 *      acción sigue; se devuelve null/false para que el llamador lo sepa.
 *
 * La columna `Contraseña` de `login` es heredada de la app vieja y venía en
 * texto plano: acá se escribe SIEMPRE vacía y nunca se copia una credencial.
 */

namespace App;

final class AuditoriaService
{
    public const TAB_LOGIN = 'login';
    public const TAB_CONTROL = 'Control_Asistencias';

    public function __construct(private ConnectionLayer $conexion)
    {
    }

    /**
     * Anota un inicio de sesión en `login` con Estado `Abierto`.
     *
     * @param array<string,mixed> $usuario  identidad.usuario (email, name, ...)
     * @param string $rol  rol legible (rolNombre o rolTexto)
     * @return array{id_login:string,device:string,email:string}|null null si no se pudo escribir
     */
    public function registrarLogin(array $usuario, string $rol, ?string $device = null): ?array
    {
        $email = CoverageService::normalizarTexto(
            (string)($usuario['email'] ?? $usuario['correo'] ?? '')
        );
        if ($email === '') {
            // Sin actor no hay rastro útil: no se inventa una fila.
            return null;
        }

        $idLogin = substr(bin2hex(random_bytes(4)), 0, 8);
        $device = trim((string)$device);
        if ($device === '') {
            $device = self::uuid(false);
        }

        try {
            $tabla = $this->conexion->leer(self::TAB_LOGIN);
            $idx = self::indice($tabla['encabezado']);
            $fila = array_fill(0, count($tabla['encabezado']), '');

            self::poner($fila, $idx, 'id_login', $idLogin);
            self::poner($fila, $idx, 'device', $device);
            // En Vesta el identificador de ingreso es el email (no hay teléfono).
            self::poner($fila, $idx, 'user', $email);
            self::poner($fila, $idx, 'tel', '');
            // NUNCA se escribe una contraseña (la columna heredada queda vacía).
            self::poner($fila, $idx, 'contrasena', '');
            self::poner($fila, $idx, 'email', $email);
            self::poner($fila, $idx, 'fecha login', date('d/m/Y H:i:s'));
            self::poner($fila, $idx, 'fecha logout', '');
            self::poner($fila, $idx, 'rol', trim($rol));
            self::poner($fila, $idx, 'recuperar_contrasena', '');
            self::poner($fila, $idx, 'estado', 'Abierto');
            self::poner($fila, $idx, 'id_programacion_en_foco', '');

            if (!$this->agregarFila(self::TAB_LOGIN, $fila)) {
                return null;
            }
        } catch (\Throwable $e) {
            error_log('asistencia/auditoria login: ' . $e->getMessage());
            return null;
        }

        return ['id_login' => $idLogin, 'device' => $device, 'email' => $email];
    }

    /**
     * Cierra la fila de `login` abierta por `registrarLogin`: escribe la fecha
     * de salida y deja el Estado en `Cerrado`. Actualiza la MISMA fila (no
     * agrega una nueva).
     */
    public function registrarLogout(string $idLogin): bool
    {
        $idLogin = trim($idLogin);
        if ($idLogin === '') {
            return false;
        }

        try {
            if (!method_exists($this->conexion, 'actualizarFila')) {
                return false;
            }
            $tabla = $this->conexion->leer(self::TAB_LOGIN);
            $idx = self::indice($tabla['encabezado']);
            foreach ($tabla['filas'] as $i => $fila) {
                if (self::campo($fila, $idx, 'id_login') !== $idLogin) {
                    continue;
                }
                self::poner($fila, $idx, 'fecha logout', date('d/m/Y H:i:s'));
                self::poner($fila, $idx, 'estado', 'Cerrado');
                $this->conexion->actualizarFila(self::TAB_LOGIN, $i, $fila);
                return true;
            }
        } catch (\Throwable $e) {
            error_log('asistencia/auditoria logout: ' . $e->getMessage());
        }
        return false;
    }

    /**
     * Anota en `Control_Asistencias` que un actor abrió, cerró o consultó una
     * sesión de campo.
     *
     * `$device` es el mismo de la fila de `login` (la columna `Estado` de
     * `Control_Asistencias` guarda ese UUID en la hoja real) y liga la acción
     * con el dispositivo que inició sesión.
     *
     * @return string|null el id_control escrito, o null si no se pudo
     */
    public function registrarControl(
        string $email,
        string $programacionId,
        string $evaluacionId,
        ?string $device = null
    ): ?string {
        $email = CoverageService::normalizarTexto($email);
        $programacionId = trim($programacionId);
        if ($email === '' || $programacionId === '') {
            // Sin actor o sin sesión no hay qué auditar: fail closed.
            return null;
        }

        $idControl = self::uuid(true);
        try {
            $tabla = $this->conexion->leer(self::TAB_CONTROL);
            $idx = self::indice($tabla['encabezado']);
            $fila = array_fill(0, count($tabla['encabezado']), '');

            self::poner($fila, $idx, 'id_control', $idControl);
            self::poner($fila, $idx, 'email', $email);
            self::poner($fila, $idx, 'id_programacion_activa', $programacionId);
            self::poner($fila, $idx, 'id_evaluacion_activa', trim($evaluacionId));
            self::poner($fila, $idx, 'fecha_sesion_activa', date('d/m/Y H:i:s'));
            self::poner($fila, $idx, 'estado', trim((string)$device));

            if (!$this->agregarFila(self::TAB_CONTROL, $fila)) {
                return null;
            }
        } catch (\Throwable $e) {
            error_log('asistencia/auditoria control: ' . $e->getMessage());
            return null;
        }
        return $idControl;
    }

    /** UUID v4; `$mayusculas` imita el formato de `id_control` en la hoja. */
    public static function uuid(bool $mayusculas = false): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $hex = bin2hex($b);
        $uuid = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
            . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
        return $mayusculas ? strtoupper($uuid) : $uuid;
    }

    /** @param string[] $fila */
    private function agregarFila(string $tab, array $fila): bool
    {
        if (!method_exists($this->conexion, 'agregarFila')) {
            return false;
        }
        $this->conexion->agregarFila($tab, $fila);
        return true;
    }

    /** @param string[] $encabezado @return array<string,int> */
    private static function indice(array $encabezado): array
    {
        $idx = [];
        foreach ($encabezado as $pos => $nombre) {
            $k = CoverageService::normalizarTexto((string)$nombre);
            if ($k !== '' && !isset($idx[$k])) {
                $idx[$k] = $pos;
            }
        }
        return $idx;
    }

    /** @param string[] $fila @param array<string,int> $idx */
    private static function campo(array $fila, array $idx, string $col): string
    {
        $pos = $idx[$col] ?? null;
        return $pos === null ? '' : trim((string)($fila[$pos] ?? ''));
    }

    /** @param string[] $fila @param array<string,int> $idx */
    private static function poner(array &$fila, array $idx, string $col, string $valor): void
    {
        if (isset($idx[$col])) {
            $fila[$idx[$col]] = $valor;
        }
    }
}
