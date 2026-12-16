<?php
/**
 * CrmCliente — el endpoint del CRM que dice con qué entidades cuenta el
 * usuario para esta app.
 *
 * Contrato verificado en `crm-laravel`:
 *   GET {CRM_BASE_URL}/api/v1/me/apps/{slug}/permisos   (auth:sanctum)
 *   200 → {success:true, data:[{entidad_id, entidad_nombre, identificacion, estado}]}
 *
 * `identificacion` es el NIT de la entidad, y el use case ya filtra por
 * `app_entidad.estado = 'Activo'`. Mercury no proxea este endpoint: lo llama
 * el módulo directo con el `sanctum_token` que devolvió el canje.
 *
 * Si la llamada falla, no hay NITs: la allowlist queda vacía y el módulo
 * sirve sin datos (fail closed). Un 404 significa "el usuario no tiene la app"
 * y no es un error de infraestructura.
 */

namespace App;

final class CrmCliente
{
    /** @var callable(string,string,array<string,string>,?string): array{estado:int,cuerpo:string}|null */
    private $http;

    /**
     * @param callable|null $http transporte alternativo (pruebas).
     */
    public function __construct(
        private string $baseUrl,
        private string $appSlug,
        ?callable $http = null
    ) {
        $this->http = $http ?? self::httpPorDefecto();
    }

    /**
     * NITs de las entidades con acceso a esta app.
     *
     * @return array{ok:bool, nits:array<int,string>, error:?string}
     */
    public function permisosDeApp(string $sanctumToken): array
    {
        $base = rtrim($this->baseUrl, '/');
        $url = $base . '/api/v1/me/apps/' . rawurlencode($this->appSlug) . '/permisos';

        $respuesta = ($this->http)(
            'GET',
            $url,
            ['Authorization' => 'Bearer ' . $sanctumToken, 'Accept' => 'application/json'],
            null
        );
        if ($respuesta === null) {
            return ['ok' => false, 'nits' => [], 'error' => 'sin respuesta del CRM'];
        }

        $estado = $respuesta['estado'];
        if ($estado === 404) {
            /*
             * El CRM responde 404 cuando la app no existe O el usuario no
             * tiene acceso. No es un éxito vacío: es un dato que hay que
             * reportar distinto de "el CRM no respondió".
             */
            return ['ok' => false, 'nits' => [], 'error' => 'el CRM no encontró la app o el usuario no tiene acceso'];
        }
        if ($estado !== 200) {
            return ['ok' => false, 'nits' => [], 'error' => 'el CRM respondió ' . $estado];
        }

        $datos = json_decode($respuesta['cuerpo'], true);
        $filas = is_array($datos) ? ($datos['data'] ?? null) : null;
        if (!is_array($filas)) {
            return ['ok' => false, 'nits' => [], 'error' => 'respuesta del CRM ilegible'];
        }

        $nits = [];
        foreach ($filas as $fila) {
            if (!is_array($fila)) {
                continue;
            }
            $estadoPermiso = strtolower(trim((string)($fila['estado'] ?? '')));
            if ($estadoPermiso !== '' && $estadoPermiso !== 'activo') {
                continue;
            }
            $nit = trim((string)($fila['identificacion'] ?? ''));
            if ($nit !== '' && !in_array($nit, $nits, true)) {
                $nits[] = $nit;
            }
        }

        return ['ok' => true, 'nits' => $nits, 'error' => null];
    }

    /**
     * @return callable(string,string,array<string,string>,?string): array{estado:int,cuerpo:string}|null
     */
    private static function httpPorDefecto(): callable
    {
        return static function (string $metodo, string $url, array $cabeceras, ?string $cuerpo): ?array {
            $lineas = '';
            foreach ($cabeceras as $nombre => $valor) {
                $lineas .= $nombre . ': ' . $valor . "\r\n";
            }

            $contexto = stream_context_create([
                'http' => [
                    'method' => $metodo,
                    'header' => $lineas,
                    'timeout' => 8,
                    'ignore_errors' => true,
                ],
            ]);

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
}
