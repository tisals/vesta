<?php
/**
 * AlcanceCliente â€” el endpoint del GATEWAY (Mercury) que dice con quÃ©
 * entidades cuenta el usuario para esta app.
 *
 * La app NO habla con el CRM: Mercury es el gateway y reenvÃ­a la consulta a
 * la red interna. AsÃ­ el CRM nunca queda expuesto y lo Ãºnico pÃºblico es
 * Mercury (por el tÃºnel):
 *
 *     vesta â†’ mercury â†’ crm â†’ mercury â†’ vesta
 *
 * Contrato verificado contra el broker (y contra el CRM que el broker
 * consulta por dentro):
 *   GET {MERCURIO_BASE_URL}/me/apps/{slug}/permisos   (auth: bearer)
 *   200 â†’ {success:true, data:{app:{...}, permisos:[{entidad_id,
 *          entidad_nombre, identificacion, estado}], total_entidades:N}}
 *
 * `identificacion` es el NIT de la entidad, y el use case del CRM ya filtra
 * por `app_entidad.estado = 'Activo'`.
 *
 * Si la llamada falla, no hay NITs: la allowlist queda vacÃ­a y el mÃ³dulo
 * sirve sin datos (fail closed). Un 404 significa "el usuario no tiene la app"
 * y no es un error de infraestructura.
 */

namespace App;

final class AlcanceCliente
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
        $url = $base . '/me/apps/' . rawurlencode($this->appSlug) . '/permisos';
        $respuesta = ($this->http)(
            'GET',
            $url,
            ['Authorization' => 'Bearer ' . $sanctumToken, 'Accept' => 'application/json'],
            null
        );

        if ($respuesta === null) {
            return ['ok' => false, 'nits' => [], 'error' => 'sin respuesta del gateway'];
        }

        $estado = $respuesta['estado'];
        if ($estado === 404) {
            return ['ok' => false, 'nits' => [], 'error' => 'el usuario no tiene la app o el gateway no la conoce'];
        }
        if ($estado !== 200) {
            return ['ok' => false, 'nits' => [], 'error' => 'el gateway respondiÃ³ ' . $estado];
        }

        $datos = json_decode($respuesta['cuerpo'], true);
        $data = is_array($datos) ? ($datos['data'] ?? null) : null;
        if (!is_array($data)) {
            return ['ok' => false, 'nits' => [], 'error' => 'respuesta del gateway ilegible'];
        }

        /*
         * El sobre del CRM es {app, permisos[], total_entidades}: las filas
         * viven en data.permisos. (La version anterior iteraba `data` como si
         * fuera una lista, y por eso el alcance salia siempre vacio.)
         */
        $filas = $data['permisos'] ?? $data;
        if (!is_array($filas)) {
            return ['ok' => false, 'nits' => [], 'error' => 'respuesta del gateway ilegible'];
        }

        $nits = [];
        $recibidos = 0;
        $sinIdentificacion = [];
        foreach ($filas as $fila) {
            if (!is_array($fila)) {
                continue;
            }
            $recibidos++;
            $estadoPermiso = strtolower(trim((string)($fila['estado'] ?? '')));
            if ($estadoPermiso !== '' && $estadoPermiso !== 'activo') {
                continue;
            }
            $nit = trim((string)($fila['identificacion'] ?? ''));
            if (Alcance::nitNormalizado($nit) === '') {
                /*
                 * La entidad llegó SIN NIT: no se descarta en silencio. Se
                 * reporta con su nombre, porque el nombre es lo que permite
                 * emparejarla con el registro de clientes de la hoja.
                 */
                $sinIdentificacion[] = [
                    'entidad_id' => trim((string)($fila['entidad_id'] ?? '')),
                    'entidad_nombre' => trim((string)($fila['entidad_nombre'] ?? '')),
                ];
                continue;
            }
            if (!in_array($nit, $nits, true)) {
                $nits[] = $nit;
            }
        }

        return [
            'ok' => true,
            'nits' => $nits,
            'error' => null,
            'recibidos' => $recibidos,
            'sin_identificacion' => $sinIdentificacion,
        ];
    }

    /**
     * Transporte HTTP por defecto (curl a pelo: el server no tiene siempre
     * ext-curl y el allow_url_fopen tampoco esta siempre).
     *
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
                    'content' => $cuerpo,
                    'timeout' => 20,
                    'ignore_errors' => true,
                ],
            ]);

            $cuerpoRespuesta = @file_get_contents($url, false, $contexto);
            $estado = 0;
            foreach ($http_response_header ?? [] as $linea) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $linea, $m)) {
                    $estado = (int) $m[1];
                }
            }

            if ($cuerpoRespuesta === false) {
                return null;
            }

            return ['estado' => $estado, 'cuerpo' => $cuerpoRespuesta];
        };
    }
}
