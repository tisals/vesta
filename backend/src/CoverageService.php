<?php
/**
 * CoverageService — las fórmulas de cobertura y asistencia, en un solo lugar.
 *
 * Lee de la ConnectionLayer, nunca de Google: cambiar Sheets por MySQL/MariaDB
 * no toca este archivo.
 *
 * Las tres métricas NO se mezclan, porque tienen denominadores distintos:
 *
 *   cobertura de asistencia = asistentes / maestra total
 *       maestra total = TODOS los empleados del grupo (Estado 1 y Estado 2).
 *       No resta retirados: el denominador es la maestra completa del cliente.
 *
 *   Resultados (tabulación) es otra vista: muestra resultados sobre los
 *   ACTIVOS (Estado = 1) y aparta los inactivos (Estado = 2).
 *
 *   cobertura oficial = aplicadas / (meta − retirados)
 *       La meta y los retiros vienen del cliente, no del Sheet. Mientras no
 *       estén cargados, el valor es null y una nota lo dice. Nunca 0.
 *
 *   cobertura bruta = aplicadas / meta
 *       Igual: null mientras no haya meta.
 *
 * Lo que no se puede calcular va en null, nunca en 0 ni NaN: un 0 se lee como
 * "no vino nadie", que es una afirmación distinta y falsa.
 *
 * La respuesta NO lleva datos personales: ni cédulas, ni nombres, ni correos,
 * ni fotos. Solo agregados por día, por municipio y por grupo.
 */

namespace App;

final class CoverageService
{
    /** Nombres de ciudad que llegan escritos en la hoja, sin código. */
    private const ALIAS_CIUDAD = [
        'bogota' => '11001',
        'bogota d.c.' => '11001',
        'bogota dc' => '11001',
        'santafe de bogota' => '11001',
    ];

    /** Etiqueta de la fila cuando el empleado no tiene ciudad. */
    public const SIN_CIUDAD = '(Sin ciudad)';

    /** Etiqueta de la Forma cuando el empleado no la tiene. */
    public const SIN_FORMA = '(sin forma)';

    /** Separador del path de grupo. No puede aparecer en un nombre de área. */
    private const SEPARADOR = ' › ';

    public function __construct(private ConnectionLayer $conexion)
    {
    }

    // ------------------------------------------------------------ normalizar --

    /**
     * Código de municipio, o null si no hay ciudad.
     *
     * La hoja mezcla códigos ('11001', '5001'), nombres ('BOGOTA') y basura
     * ('', 'null', 'Antioquia'). Un texto que no es código ni un alias conocido
     * NO se inventa: es null, y la UI lo rotula "(Sin ciudad)".
     */
    public static function normalizarCiudad(?string $valor): ?string
    {
        $v = trim((string)$valor);
        if ($v === '' || strcasecmp($v, 'null') === 0) {
            return null;
        }
        if (preg_match('/^\d+$/', $v) === 1) {
            $sinCeros = ltrim($v, '0');
            return $sinCeros === '' ? null : $sinCeros;
        }
        $clave = self::normalizarTexto($v);
        return self::ALIAS_CIUDAD[$clave] ?? null;
    }

    /** 'dd/mm/yyyy [hh:mm[:ss]]' → ISO 8601. Null si no es una fecha. */
    public static function fechaIso(?string $valor): ?string
    {
        $v = trim((string)$valor);
        if ($v === '') {
            return null;
        }
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$#', $v, $m) !== 1) {
            return null;
        }
        $dia = (int)$m[1];
        $mes = (int)$m[2];
        $anio = (int)$m[3];
        if (!checkdate($mes, $dia, $anio)) {
            return null;
        }
        if (!isset($m[4]) || $m[4] === '') {
            return sprintf('%04d-%02d-%02d', $anio, $mes, $dia);
        }
        return sprintf(
            '%04d-%02d-%02dT%02d:%02d:%02d',
            $anio,
            $mes,
            $dia,
            (int)$m[4],
            (int)$m[5],
            isset($m[6]) && $m[6] !== '' ? (int)$m[6] : 0
        );
    }

    /**
     * 'Empleados.id' = '<evaluacion_id>-<nro>'. El nro es numérico: si no lo es,
     * el id no es un id y no se inventa.
     *
     * @return array{evaluacion_id:string, nro:string}|null
     */
    public static function idEmpleado(?string $valor): ?array
    {
        $v = trim((string)$valor);
        if ($v === '' || preg_match('/^(.+)-(\d+)$/', $v, $m) !== 1) {
            return null;
        }
        return ['evaluacion_id' => $m[1], 'nro' => $m[2]];
    }

    /**
     * Clave estable de un path de grupo (Area_1 › Area_2 › …).
     *
     * Se serializa como JSON para que un nombre que contenga el separador no
     * colisione con un path de dos niveles.
     */
    public static function claveDeGrupo(array $path): string
    {
        return (string)json_encode(array_values($path), JSON_UNESCAPED_UNICODE);
    }

    // -------------------------------------------------------------- calcular --

    /**
     * @param array{entidad?:string,ciudad?:string,region?:string,area_1?:string,area_2?:string,
     *              area_3?:string,area_4?:string,cargo?:string,sede?:string,forma?:string,
     *              dimension?:string,desde?:string,hasta?:string} $filtros
     */
    public function calcular(string $evaluacion, array $filtros = []): array
    {
        $evaluacion = trim($evaluacion);
        $ciudades = $this->leerCiudades();

        $padron = 0;
        $activosDelPadron = 0;
        /** @var array<string, array<string,string>> $activos */
        $activos = [];
        /** @var array<string, true> $entidadesSet */
        $entidadesSet = [];
        /** @var array<string, array<string, true>> $opcionesFiltros */
        $opcionesFiltros = [
            'region' => [],
            'area_1' => [],
            'area_2' => [],
            'area_3' => [],
            'area_4' => [],
            'cargo' => [],
        ];

        foreach ($this->leerEmpleados() as $empleado) {
            if ($empleado['evaluacion_id'] !== $evaluacion) {
                continue;
            }
            $padron++;
            if ($empleado['estado'] === '1') {
                $activosDelPadron++;
            }
            if ($empleado['entidad'] !== '') {
                $entidadesSet[$empleado['entidad']] = true;
            }
            foreach ($opcionesFiltros as $campo => $_) {
                $val = trim((string)($empleado[$campo] ?? ''));
                if ($val !== '') {
                    $opcionesFiltros[$campo][$val] = true;
                }
            }
            if ($this->pasaFiltros($empleado, $filtros)) {
                $activos[$empleado['id']] = $empleado;
            }
        }
        $entidades = array_keys($entidadesSet);
        sort($entidades, SORT_NATURAL | SORT_FLAG_CASE);
        $filtrosDisponibles = [];
        foreach ($opcionesFiltros as $campo => $set) {
            $lista = array_keys($set);
            sort($lista, SORT_NATURAL | SORT_FLAG_CASE);
            $filtrosDisponibles[$campo] = $lista;
        }

        $asistencias = $this->leerAsistencias($evaluacion, $filtros['desde'] ?? null, $filtros['hasta'] ?? null);

        $asistentes = 0;
        foreach ($activos as $id => $_) {
            if (isset($asistencias[$id])) {
                $asistentes++;
            }
        }

        $denominador = count($activos);
        $coberturaAsistencia = $denominador > 0 ? round(100 * $asistentes / $denominador, 1) : null;

        $resultados = $this->leerResultados();
        $notas = [
            'La meta del cliente y los retiros no están en el Sheet: la cobertura oficial y la bruta '
            . 'no se pueden calcular todavía. Se muestra la cobertura de asistencia contra la maestra '
            . 'total (incluye inactivos, sin restar retiros).',
        ];
        if ($resultados['filas'] === 0) {
            $notas[] = 'Sin datos de tabulación todavía';
        }
        if ($resultados['sinDimension']) {
            $notas[] = 'La pestaña resultados no tiene la columna que identifica el agrupamiento '
                . '(Grupo Ocupacional): no se pudo leer la tabulación.';
        }

        $aplicadas = $resultados['porDimension']['Entidad']['participantes'] ?? null;

        // La tabulación no trae evaluacion_id: si trae más aplicadas que los
        // activos de la evaluación pedida, es de otra evaluación y no se muestra.
        if ($aplicadas !== null && $aplicadas > $activosDelPadron) {
            $notas[] = 'La tabulación vigente trae ' . $aplicadas . ' aplicadas pero los activos de esta '
                . 'evaluación son ' . $activosDelPadron . ': corresponde a otra evaluación; las aplicadas no se muestran.';
            $aplicadas = null;
        }

        return [
            'evaluacion' => $evaluacion,
            'entidades' => $entidades,
            'filtrosDisponibles' => $filtrosDisponibles,
            'padron' => ['filas' => $padron, 'activos' => $activosDelPadron],
            'denominadores' => [
                'asistencia' => $denominador,
                'oficial' => null,
                'bruta' => null,
            ],
            'totales' => ['asistentes' => $asistentes],
            'cobertura' => [
                'asistencia' => $coberturaAsistencia,
                'oficial' => null,
                'bruta' => null,
            ],
            'meta' => [
                'recibidos' => null,
                'aplicadas' => $aplicadas,
                'anuladas' => null,
                'sinDiligencia' => null,
                'retirados' => null,
                'faltantes' => null,
            ],
            'porDia' => $this->porDia($activos, $asistencias),
            'porMunicipio' => $this->porMunicipio($activos, $asistencias, $ciudades),
            'porGrupo' => $this->porGrupo($activos, $asistencias, (string)($filtros['dimension'] ?? 'Area_1')),
            'estadoProceso' => [
                'corteAsistencia' => $this->ultimoDia($asistencias),
                'tabulacion' => $resultados['actualizadoEn'],
                'cierreRetiros' => null,
            ],
            'fuentes' => [
                'resultados' => [
                    'filas' => $resultados['filas'],
                    'actualizadoEn' => $resultados['actualizadoEn'],
                    'porDimension' => $resultados['porDimension'],
                ],
            ],
            'notas' => $notas,
        ];
    }

    // ---------------------------------------------------------------- series --

    /** @param array<string, array<string,string>> $activos @param array<string, array<string,bool>> $asistencias */
    private function porDia(array $activos, array $asistencias): array
    {
        $porDia = [];
        foreach ($activos as $id => $_) {
            foreach (array_keys($asistencias[$id] ?? []) as $dia) {
                $porDia[$dia] = ($porDia[$dia] ?? 0) + 1;
            }
        }
        ksort($porDia);
        $filas = [];
        foreach ($porDia as $fecha => $conteo) {
            $filas[] = ['fecha' => $fecha, 'conteo' => $conteo];
        }
        return $filas;
    }

    /**
     * Una fila por CIUDAD, no por ciudad y Forma.
     *
     * La tabla de la UI no muestra la Forma: si la fila viniera partida, la
     * misma ciudad aparecería dos veces sin que se supiera cuál es cuál. El
     * desglose por Forma se conserva DENTRO de la fila (`formas`) para el
     * detalle A/B de los indicadores, no en la estructura de la tabla.
     *
     * @param array<string, array<string,string>> $activos @param array<string, array<string,bool>> $asistencias
     */
    private function porMunicipio(array $activos, array $asistencias, array $ciudades): array
    {
        $grupos = [];
        foreach ($activos as $id => $empleado) {
            $codigo = self::normalizarCiudad($empleado['ciudad']);
            $forma = $empleado['forma'] !== '' ? strtoupper($empleado['forma']) : self::SIN_FORMA;
            $clave = $codigo ?? 'SIN';
            $asistio = isset($asistencias[$id]);

            if (!isset($grupos[$clave])) {
                $grupos[$clave] = [
                    'codigo' => $codigo,
                    'nombre' => $codigo === null ? self::SIN_CIUDAD : ($ciudades[$codigo] ?? $codigo),
                    'maestros' => 0,
                    'asistentes' => 0,
                    'cobertura' => null,
                    'formas' => [],
                ];
            }
            $grupos[$clave]['maestros']++;
            if ($asistio) {
                $grupos[$clave]['asistentes']++;
            }
            if (!isset($grupos[$clave]['formas'][$forma])) {
                $grupos[$clave]['formas'][$forma] = ['forma' => $forma, 'maestros' => 0, 'asistentes' => 0];
            }
            $grupos[$clave]['formas'][$forma]['maestros']++;
            if ($asistio) {
                $grupos[$clave]['formas'][$forma]['asistentes']++;
            }
        }

        foreach ($grupos as &$grupo) {
            $grupo['cobertura'] = $grupo['maestros'] > 0
                ? round(100 * $grupo['asistentes'] / $grupo['maestros'], 1)
                : null;
            uasort(
                $grupo['formas'],
                static fn(array $a, array $b): int => self::compararForma($a['forma'], $b['forma'])
            );
            $grupo['formas'] = array_values($grupo['formas']);
        }
        unset($grupo);

        usort($grupos, static fn(array $a, array $b): int => $b['maestros'] <=> $a['maestros']);
        return array_values($grupos);
    }

    /** Orden estable del desglose: A, B, el resto y "(sin forma)" al final. */
    private static function compararForma(string $a, string $b): int
    {
        $rango = static function (string $forma): int {
            $forma = strtoupper($forma);
            if ($forma === 'A') {
                return 0;
            }
            if ($forma === 'B') {
                return 1;
            }
            if ($forma === self::SIN_FORMA) {
                return 3;
            }
            return 2;
        };
        $ra = $rango($a);
        $rb = $rango($b);
        return $ra === $rb ? strcmp($a, $b) : $ra <=> $rb;
    }

    /** @param array<string, array<string,string>> $activos @param array<string, array<string,bool>> $asistencias */
    private function porGrupo(array $activos, array $asistencias, string $dimension): array
    {
        $columnas = self::columnasDe($dimension);
        $grupos = [];

        foreach ($activos as $id => $empleado) {
            $path = [];
            foreach ($columnas as $columna) {
                $valor = trim($empleado[strtolower($columna)] ?? '');
                $path[] = $valor !== '' ? $valor : '(sin ' . $columna . ')';
            }
            $clave = self::claveDeGrupo($path);

            if (!isset($grupos[$clave])) {
                $grupos[$clave] = [
                    'dimension' => $dimension,
                    'grupo' => implode(self::SEPARADOR, $path),
                    'maestra' => 0,
                    'asistentes' => 0,
                    'cobertura' => null,
                ];
            }
            $grupos[$clave]['maestra']++;
            if (isset($asistencias[$id])) {
                $grupos[$clave]['asistentes']++;
            }
        }

        foreach ($grupos as &$grupo) {
            $grupo['cobertura'] = $grupo['maestra'] > 0
                ? round(100 * $grupo['asistentes'] / $grupo['maestra'], 1)
                : null;
        }
        unset($grupo);

        usort($grupos, static fn(array $a, array $b): int => $b['maestra'] <=> $a['maestra']);
        return array_values($grupos);
    }

    /**
     * Las dimensiones de agrupamiento son jerárquicas: Area_2 se abre dentro de
     * Area_1, porque el mismo "Comercialización" bajo dos vicepresidencias
     * distintas no es el mismo grupo.
     *
     * @return string[]
     */
    private static function columnasDe(string $dimension): array
    {
        if (preg_match('/^Area_([1-4])$/i', $dimension, $m) === 1) {
            $niveles = [];
            for ($i = 1; $i <= (int)$m[1]; $i++) {
                $niveles[] = 'Area_' . $i;
            }
            return $niveles;
        }
        return [$dimension];
    }

    /** @param array<string, array<string,bool>> $asistencias */
    private function ultimoDia(array $asistencias): ?string
    {
        $ultimo = null;
        foreach ($asistencias as $dias) {
            foreach (array_keys($dias) as $dia) {
                if ($ultimo === null || $dia > $ultimo) {
                    $ultimo = $dia;
                }
            }
        }
        return $ultimo;
    }

    // --------------------------------------------------------------- lectura --

    /** @return array<int, array<string,string>> */
    private function leerEmpleados(): array
    {
        $tabla = $this->leer('Empleados');
        $idx = self::indice($tabla['encabezado']);
        $empleados = [];

        foreach ($tabla['filas'] as $fila) {
            $id = self::campo($fila, $idx, 'id');
            $par = self::idEmpleado($id);
            $empleados[] = [
                'id' => $id,
                'evaluacion_id' => $par['evaluacion_id'] ?? self::campo($fila, $idx, 'evaluacion_id'),
                'estado' => self::campo($fila, $idx, 'estado'),
                'cedula' => self::campo($fila, $idx, 'cedula'),
                'nombre_completo' => self::campo($fila, $idx, 'nombre_completo'),
                'entidad' => self::campo($fila, $idx, 'entidad'),
                'area_1' => self::campo($fila, $idx, 'area_1'),
                'area_2' => self::campo($fila, $idx, 'area_2'),
                'area_3' => self::campo($fila, $idx, 'area_3'),
                'area_4' => self::campo($fila, $idx, 'area_4'),
                'region' => self::campo($fila, $idx, 'region'),
                'ciudad' => self::campo($fila, $idx, 'ciudad'),
                'forma' => self::campo($fila, $idx, 'forma'),
                'cargo' => self::campo($fila, $idx, 'desc_cargo'),
                'sede' => self::campo($fila, $idx, 'sede'),
            ];
        }

        return $empleados;
    }

    /**
     * La MAESTRA completa de una evaluación: TODOS sus empleados (los activos y
     * los inactivos), con si aplicaron, cuándo y los datos de la persona.
     *
     * Es la lista de la pantalla "Maestra Empleados": a diferencia de los
     * pendientes, acá entra todo el mundo de la evaluación, haya aplicado o no.
     *
     * @param array<string,string> $filtros
     * @return array<int, array<string,string>>
     */
    public function maestraDe(string $evaluacion, array $filtros = []): array
    {
        $evaluacion = trim($evaluacion);
        $estados = $this->leerEstadosDeAsistencia($evaluacion);

        $filas = [];
        foreach ($this->leerEmpleados() as $empleado) {
            if ($empleado['evaluacion_id'] !== $evaluacion) {
                continue;
            }
            if (!$this->pasaFiltros($empleado, $filtros)) {
                continue;
            }
            $estado = $estados[$empleado['id']] ?? null;
            $filas[] = [
                'id' => $empleado['id'],
                'cedula' => $empleado['cedula'],
                'nombre_completo' => $empleado['nombre_completo'],
                'cargo' => $empleado['cargo'],
                'entidad' => $empleado['entidad'],
                'ciudad' => $empleado['ciudad'],
                'region' => $empleado['region'],
                'area_1' => $empleado['area_1'],
                'area_2' => $empleado['area_2'],
                'area_3' => $empleado['area_3'],
                'area_4' => $empleado['area_4'],
                'forma' => $empleado['forma'],
                'estado_asistencia' => $estado['estado'] ?? 'Pendiente',
                'fecha_asistencia' => $estado['fecha'] ?? '',
                'activo' => $empleado['estado'] === '1' ? '1' : '',
            ];
        }

        return $filas;
    }

    /**
     * El CSV de la maestra: la MISMA estructura que el de los pendientes
     * (para poder compararlos), pero con TODOS los empleados de la evaluación,
     * apliquen o no.
     *
     * @param array<string,string> $filtros
     */
    public function maestraCsv(string $evaluacion, array $filtros = []): string
    {
        $lineas = [];
        $encabezado = [
            'id', 'cedula', 'nombre_completo', 'entidad', 'ciudad', 'region',
            'area_1', 'area_2', 'area_3', 'area_4', 'cargo', 'forma',
        ];
        $lineas[] = self::filaCsv($encabezado);

        foreach ($this->maestraDe($evaluacion, $filtros) as $empleado) {
            $lineas[] = self::filaCsv([
                $empleado['id'],
                $empleado['cedula'],
                $empleado['nombre_completo'],
                $empleado['entidad'],
                $empleado['ciudad'],
                $empleado['region'],
                $empleado['area_1'],
                $empleado['area_2'],
                $empleado['area_3'],
                $empleado['area_4'],
                $empleado['cargo'],
                $empleado['forma'],
            ]);
        }

        return "\xEF\xBB\xBF" . implode("\r\n", $lineas) . "\r\n";
    }

    /**
     * El estado de cada persona en la evaluación: si aplicó (20), si no aplicó
     * (21) o si no tiene registro (pendiente), con la fecha.
     *
     * @return array<string, array{estado:string, fecha:string}> id => estado
     */
    private function leerEstadosDeAsistencia(string $evaluacion): array
    {
        $evaluacion = trim($evaluacion);
        if ($evaluacion === '') {
            return [];
        }

        try {
            $tabla = $this->leer('Asistencias');
        } catch (\Throwable) {
            return [];
        }
        $idx = self::indice($tabla['encabezado']);
        $mapa = [];

        foreach ($tabla['filas'] as $fila) {
            $id = self::campo($fila, $idx, 'id_empleado');
            $par = self::idEmpleado($id);
            if ($par === null || $par['evaluacion_id'] !== $evaluacion) {
                continue;
            }
            $fecha = self::fechaIso(self::campo($fila, $idx, 'datetime'));
            if ($fecha === null) {
                continue;
            }
            $codigo = self::campo($fila, $idx, 'estado');
            $estado = $codigo === '21' ? 'No aplicó' : 'Aplicó';
            // Si hay varias filas, gana la más reciente: el estado actual.
            $previa = $mapa[$id] ?? null;
            if ($previa === null || $fecha > $previa['fecha']) {
                $mapa[$id] = ['estado' => $estado, 'fecha' => $fecha];
            }
        }

        return $mapa;
    }

    /**
     * Asistencias que cuentan: estado 20 (Aplicó), de la evaluación pedida, con
     * fecha válida. Se deduplica por (empleado, día): dos registros del mismo
     * día son la misma persona, no dos.
     *
     * @return array<string, array<string,bool>> id => [día ISO => true]
     */
    private function leerAsistencias(string $evaluacion, ?string $desde, ?string $hasta): array
    {
        $tabla = $this->leer('Asistencias');
        $idx = self::indice($tabla['encabezado']);
        $mapa = [];

        foreach ($tabla['filas'] as $fila) {
            if (self::campo($fila, $idx, 'estado') !== '20') {
                continue;
            }
            $id = self::campo($fila, $idx, 'id_empleado');
            $par = self::idEmpleado($id);
            if ($par === null || $par['evaluacion_id'] !== $evaluacion) {
                continue;
            }
            $fecha = self::fechaIso(self::campo($fila, $idx, 'datetime'));
            if ($fecha === null) {
                continue;
            }
            $dia = substr($fecha, 0, 10);
            if ($desde !== null && $desde !== '' && $dia < $desde) {
                continue;
            }
            if ($hasta !== null && $hasta !== '' && $dia > $hasta) {
                continue;
            }
            $mapa[$id][$dia] = true;
        }

        return $mapa;
    }

    /** @return array<string, string> código de municipio → nombre */
    private function leerCiudades(): array
    {
        try {
            $tabla = $this->leer('Ciudades');
        } catch (\Throwable) {
            return [];
        }
        $idx = self::indice($tabla['encabezado']);
        $mapa = [];
        foreach ($tabla['filas'] as $fila) {
            $codigo = self::normalizarCiudad(self::campo($fila, $idx, 'cod_municipio'));
            $nombre = trim(self::campo($fila, $idx, 'municipio'));
            if ($codigo !== null && $nombre !== '') {
                $mapa[$codigo] = $nombre;
            }
        }
        return $mapa;
    }

    /**
     * La pestaña `resultados`, leída por TEXTO de encabezado (los nombres traen
     * saltos de línea y cambian de posición). La dimensión del agrupamiento está
     * en la columna que contiene "Grupo Ocupacional"; la etiqueta del grupo, en
     * "Descripcion". La columna `Area` NO es fuente de nada.
     *
     * @return array{filas:int, actualizadoEn:?string, porDimension:array<string,array{participantes:int,grupos:string[]}>, sinDimension:bool}
     */
    private function leerResultados(): array
    {
        $vacio = ['filas' => 0, 'actualizadoEn' => null, 'porDimension' => [], 'sinDimension' => false];
        try {
            $tabla = $this->leer('resultados');
        } catch (\Throwable) {
            return $vacio;
        }

        $filas = $tabla['filas'];
        if ($filas === []) {
            return $vacio;
        }

        $normalizados = array_map([self::class, 'normalizarTexto'], $tabla['encabezado']);
        $colDimension = self::buscarColumna($normalizados, static fn(string $n): bool => str_contains($n, 'grupo ocupacional'));
        $colEtiqueta = self::buscarColumna($normalizados, static fn(string $n): bool => $n === 'descripcion');
        $colParticipantesA = self::buscarColumna(
            $normalizados,
            static fn(string $n): bool => str_contains($n, 'numero de participantes') && str_contains($n, 'forma a')
        );
        $colParticipantesB = self::buscarColumna(
            $normalizados,
            static fn(string $n): bool => str_contains($n, 'numero de participantes') && str_contains($n, 'forma b')
        );
        $colFecha = self::buscarColumna(
            $normalizados,
            static fn(string $n): bool => str_contains($n, 'fecha') && str_contains($n, 'tabul')
        );

        if ($colDimension === null) {
            return ['filas' => count($filas), 'actualizadoEn' => null, 'porDimension' => [], 'sinDimension' => true];
        }

        $porDimension = [];
        $actualizadoEn = null;

        foreach ($filas as $fila) {
            $dimension = trim((string)($fila[$colDimension] ?? ''));
            if ($dimension === '') {
                continue;
            }
            $etiqueta = $colEtiqueta === null ? '' : trim((string)($fila[$colEtiqueta] ?? ''));
            $participantes = self::entero($colParticipantesA === null ? '' : ($fila[$colParticipantesA] ?? ''))
                + self::entero($colParticipantesB === null ? '' : ($fila[$colParticipantesB] ?? ''));

            if (!isset($porDimension[$dimension])) {
                $porDimension[$dimension] = ['participantes' => 0, 'grupos' => []];
            }
            $porDimension[$dimension]['participantes'] += $participantes;
            if ($etiqueta !== '') {
                $porDimension[$dimension]['grupos'][] = $etiqueta;
            }

            if ($colFecha !== null) {
                $fecha = self::fechaIso((string)($fila[$colFecha] ?? ''));
                if ($fecha !== null) {
                    $dia = substr($fecha, 0, 10);
                    if ($actualizadoEn === null || $dia > $actualizadoEn) {
                        $actualizadoEn = $dia;
                    }
                }
            }
        }

        return [
            'filas' => count($filas),
            'actualizadoEn' => $actualizadoEn,
            'porDimension' => $porDimension,
            'sinDimension' => false,
        ];
    }

    /**
     * Genera un CSV (con BOM UTF-8 para Excel) de los empleados activos que
     * pasan los filtros y aún no tienen asistencia registrada.
     *
     * @param array<string, string> $filtros
     */
    public function faltantesCsv(string $evaluacion, array $filtros = []): string
    {
        $evaluacion = trim($evaluacion);
        $asistencias = $this->leerAsistencias($evaluacion, $filtros['desde'] ?? null, $filtros['hasta'] ?? null);
        $dimension = (string)($filtros['dimension'] ?? 'Area_1');
        $grupoBuscado = trim((string)($filtros['grupo'] ?? ''));

        $lineas = [];
        $encabezado = [
            'id', 'cedula', 'nombre_completo', 'entidad', 'ciudad', 'region',
            'area_1', 'area_2', 'area_3', 'area_4', 'cargo', 'forma',
        ];
        $lineas[] = self::filaCsv($encabezado);

        foreach ($this->leerEmpleados() as $empleado) {
            if ($empleado['evaluacion_id'] !== $evaluacion || $empleado['estado'] !== '1') {
                continue;
            }
            if (!$this->pasaFiltros($empleado, $filtros)) {
                continue;
            }
            if ($grupoBuscado !== '') {
                $valorGrupo = $this->etiquetaGrupo($empleado, $dimension);
                if (self::normalizarTexto($valorGrupo) !== self::normalizarTexto($grupoBuscado)) {
                    continue;
                }
            }
            if (isset($asistencias[$empleado['id']])) {
                continue;
            }
            $lineas[] = self::filaCsv([
                $empleado['id'],
                $empleado['cedula'],
                $empleado['nombre_completo'],
                $empleado['entidad'],
                $empleado['ciudad'],
                $empleado['region'],
                $empleado['area_1'],
                $empleado['area_2'],
                $empleado['area_3'],
                $empleado['area_4'],
                $empleado['cargo'],
                $empleado['forma'],
            ]);
        }

        return "\xEF\xBB\xBF" . implode("\r\n", $lineas) . "\r\n";
    }

    /**
     * La etiqueta del grupo al que pertenece un empleado, para una dimensión.
     *
     * Es la misma construcción que usa `porGrupo()`: la ruta de columnas de la
     * dimensión (Area_2 es Area_1 › Area_2) y, donde no hay valor, el
     * "(sin columna)". Así el filtro por grupo del CSV casa con las filas que
     * la tabla muestra.
     */
    private function etiquetaGrupo(array $empleado, string $dimension): string
    {
        $path = [];
        foreach (self::columnasDe($dimension) as $columna) {
            $valor = trim($empleado[strtolower($columna)] ?? '');
            $path[] = $valor !== '' ? $valor : '(sin ' . $columna . ')';
        }
        return implode(self::SEPARADOR, $path);
    }

    /** @param string[] $campos */
    private static function filaCsv(array $campos): string
    {
        return implode(',', array_map(static function (string $c): string {
            $escapado = str_replace('"', '""', $c);
            return '"' . $escapado . '"';
        }, $campos));
    }

    private function leer(string $tab): array
    {
        return $this->conexion->leer($tab);
    }

    // --------------------------------------------------------------- filtros --

    private function pasaFiltros(array $empleado, array $filtros): bool
    {
        foreach (['entidad', 'region', 'area_1', 'area_2', 'area_3', 'area_4', 'cargo', 'sede', 'forma'] as $campo) {
            $buscado = trim((string)($filtros[$campo] ?? ''));
            if ($buscado === '') {
                continue;
            }
            $valorNorm = self::normalizarTexto($empleado[$campo] ?? '');
            $buscadoNorm = self::normalizarTexto($buscado);
            /*
             * "(sin forma)" y "(sin area_1)" no son valores: son la etiqueta
             * que la UI pone a las filas sin ese dato. Filtrar por ahí tiene
             * que traer a los que NO lo tienen, no a ninguno.
             */
            if (self::esMarcaSin($buscado)) {
                if (trim((string)($empleado[$campo] ?? '')) !== '') {
                    return false;
                }
                continue;
            }
            if ($campo === 'entidad') {
                $valorCompacto = str_replace(' ', '', $valorNorm);
                $buscadoCompacto = str_replace(' ', '', $buscadoNorm);
                if (!str_contains($valorCompacto, $buscadoCompacto)) {
                    return false;
                }
            } elseif ($valorNorm !== $buscadoNorm) {
                return false;
            }
        }

        $ciudad = trim((string)($filtros['ciudad'] ?? ''));
        if ($ciudad !== '') {
            if (self::esMarcaSin($ciudad)) {
                /* "(Sin ciudad)": los empleados sin ciudad, no ninguno. */
                if (self::normalizarCiudad($empleado['ciudad']) !== null) {
                    return false;
                }
            } else {
                $buscada = self::normalizarCiudad($ciudad);
                if ($buscada === null || self::normalizarCiudad($empleado['ciudad']) !== $buscada) {
                    return false;
                }
            }
        }

        return true;
    }

    /** ¿La etiqueta es una de las marcas "(sin ...)" que pone la UI? */
    private static function esMarcaSin(string $valor): bool
    {
        $v = trim($valor);
        return str_starts_with(strtolower($v), '(sin ') && str_ends_with($v, ')');
    }

    // ------------------------------------------------------------- utilidades --

    /** @return array<string, int> nombre normalizado → posición */
    private static function indice(array $encabezado): array
    {
        $idx = [];
        foreach ($encabezado as $posicion => $nombre) {
            $clave = self::normalizarTexto((string)$nombre);
            if ($clave !== '' && !isset($idx[$clave])) {
                $idx[$clave] = $posicion;
            }
        }
        return $idx;
    }

    private static function campo(array $fila, array $idx, string $columna): string
    {
        $posicion = $idx[$columna] ?? null;
        if ($posicion === null) {
            return '';
        }
        return trim((string)($fila[$posicion] ?? ''));
    }

    private static function buscarColumna(array $normalizados, callable $predicado): ?int
    {
        foreach ($normalizados as $posicion => $nombre) {
            if ($predicado($nombre)) {
                return $posicion;
            }
        }
        return null;
    }

    /** Minúsculas, sin acentos, sin saltos de línea y con espacios colapsados. */
    public static function normalizarTexto(string $texto): string
    {
        $texto = strtr($texto, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        ]);
        $texto = (string)preg_replace('/\s+/u', ' ', $texto);
        return strtolower(trim($texto));
    }

    /** Conteo tolerante al formato de la hoja ('1.234' → 1234). */
    private static function entero(string $valor): int
    {
        $limpio = (string)preg_replace('/[^0-9-]/', '', $valor);
        return ($limpio === '' || $limpio === '-') ? 0 : (int)$limpio;
    }
}
