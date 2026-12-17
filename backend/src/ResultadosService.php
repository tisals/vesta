<?php
/**
 * ResultadosService — la lectura de la tabulación para la pestaña 2 (gauges).
 *
 * La pestaña `resultados` no trae columna de evaluación: es LA tabulación
 * vigente, que se va llenando por grupos a medida que se tabula (S13). Por eso
 * el filtro es por dimensión (`Grupo Ocupacional`) y grupo (`Descripcion`), y
 * la maestra se calcula contra la evaluación pedida, igual que las aplicadas
 * que ya lee CoverageService de esta misma pestaña.
 *
 * Por fila:
 *  - participantes A/B y aplicadas (A + B), de la tabulación.
 *  - maestra y cobertura CALCULADAS: las columnas EP/ER vienen vacías.
 *    maestra(grupo) = empleados activos (Estado=1) de la evaluación en el
 *    grupo; `General` es toda la evaluación. Dimensión desconocida ⇒ null.
 *  - los 6 gauges: puntaje total y nivel DE CADA dimensión/forma, resueltos
 *    por texto de encabezado. El nivel se normaliza, el puntaje viaja tal cual
 *    con su baremo, y fuera del rango se marca `fueraDeRango` con nivel null:
 *    nunca se clampa en silencio (S12).
 */

namespace App;

final class ResultadosService
{
    /** Dimensión de la tabulación → campo normalizado de `Empleados`. */
    private const CAMPOS_EMPLEADO = [
        'entidad' => 'entidad',
        'area_1' => 'area_1',
        'area_2' => 'area_2',
        'area_3' => 'area_3',
        'area_4' => 'area_4',
        'ciudad' => 'ciudad',
        // La tabulación escribe "Municipio"; la hoja de empleados, "Ciudad".
        'municipio' => 'ciudad',
        'regional' => 'region',
        'region' => 'region',
        'desc_cargo' => 'desc_cargo',
        'cargo' => 'desc_cargo',
    ];

    /** Clave de gauge → palabras que identifican su puntaje total en el encabezado. */
    private const GAUGE_PUNTAJE = [
        'estresA' => ['puntaje total', 'estres', 'forma a', 'puntaje transformado'],
        'estresB' => ['puntaje total', 'estres', 'forma b', 'puntaje transformado'],
        'intralaboralA' => ['puntaje total', 'intralaboral', 'forma a', 'puntaje transformado'],
        'intralaboralB' => ['puntaje total', 'intralaboral', 'forma b', 'puntaje transformado'],
        'extralaboralA' => ['puntaje total', 'extralaboral', 'forma a', 'puntaje transformado'],
        'extralaboralB' => ['puntaje total', 'extralaboral', 'forma b', 'puntaje transformado'],
    ];

    public function __construct(private ConnectionLayer $conexion)
    {
    }

    /**
     * @param string[]|null $permitidos NITs de los clientes que el usuario puede
     *        ver: acotan las entidades que se ofrecen en el filtro.
     * @return array{evaluacion:string, entidades:string[], dimensiones:string[], filas:array<int,array>, notas:string[]}
     */
    public function consultar(
        string $evaluacion,
        ?string $dimension = null,
        ?string $grupo = null,
        ?string $entidad = null,
        ?array $permitidos = null
    ): array
    {
        $evaluacion = trim($evaluacion);
        $notas = [];

        try {
            $tabla = $this->conexion->leer('resultados');
        } catch (\Throwable) {
            $tabla = ['encabezado' => [], 'filas' => []];
        }

        $normalizados = array_map([CoverageService::class, 'normalizarTexto'], $tabla['encabezado']);
        $colDimension = self::buscarColumna($normalizados, static fn(string $n): bool => str_contains($n, 'grupo ocupacional'));
        $colGrupo = self::buscarColumna($normalizados, static fn(string $n): bool => $n === 'descripcion');
        $colEvaluacion = self::buscarColumna($normalizados, static fn(string $n): bool => $n === 'evaluacion_id' || $n === 'evaluacion');
        $colPartA = self::buscarColumna($normalizados, static fn(string $n): bool => str_contains($n, 'numero de participantes') && str_contains($n, 'forma a'));
        $colPartB = self::buscarColumna($normalizados, static fn(string $n): bool => str_contains($n, 'numero de participantes') && str_contains($n, 'forma b'));

        $columnasGauge = [];
        foreach (self::GAUGE_PUNTAJE as $clave => $palabras) {
            $palabrasNivel = array_values(array_diff($palabras, ['puntaje transformado']));
            $columnasGauge[$clave] = [
                'puntaje' => self::buscarColumna($normalizados, static fn(string $n): bool => self::contieneTodas($n, $palabras)),
                'nivel' => self::buscarColumna(
                    $normalizados,
                    static fn(string $n): bool => self::contieneTodas($n, [...$palabrasNivel, 'nivel de riesgo'])
                ),
            ];
        }

        if ($colDimension === null) {
            $notas[] = 'La pestaña resultados no tiene la columna que identifica el agrupamiento '
                . '(Grupo Ocupacional): no se pudo leer la tabulación.';
            return ['evaluacion' => $evaluacion, 'dimensiones' => [], 'filas' => [], 'notas' => $notas];
        }

        if (($tabla['filas'] ?? []) === []) {
            $notas[] = 'Sin datos de tabulación todavía.';
        }

        /*
         * Los empleados, agrupados por evaluación: el join que pediste para el
         * filtro de entidad (`evaluacion_id` → entidad) y el denominador de cada
         * fila (los activos de SU evaluación, no los de la que se pidió).
         */
        $porEvaluacion = $this->empleadosPorEvaluacion();
        $ciudades = $this->ciudadesPorNombre();
        $entidadFiltro = trim((string)$entidad);

        // Entidad de cada evaluación (el nombre con el que viene en la hoja).
        $entidadDeEvaluacion = [];
        foreach ($porEvaluacion as $ev => $empleados) {
            foreach ($empleados as $emp) {
                $entEmp = trim((string)($emp['entidad'] ?? ''));
                if ($entEmp !== '') {
                    $entidadDeEvaluacion[$ev] = $entEmp;
                    break;
                }
            }
        }

        /*
         * Las entidades que puede elegir el filtro: las de las evaluaciones que
         * el usuario puede ver (mismo criterio que el selector de evaluación).
         */
        $entidadesSet = [];
        try {
            $evaluaciones = (new EvaluacionesService($this->conexion))->listar($permitidos);
            foreach ($evaluaciones as $ev) {
                $entEv = trim((string)($ev['entidad'] ?? ''));
                if ($entEv !== '') {
                    $entidadesSet[$entEv] = true;
                }
            }
        } catch (\Throwable) {
            // Sin la hoja de evaluaciones no se listan las entidades; el filtro
            // por join (evaluacion_id -> entidad) sigue funcionando.
        }

        $colEntidad = self::buscarColumna($normalizados, static fn(string $n): bool => $n === 'entidad' || $n === 'empresa');

        $dimensiones = [];
        $filas = [];
        $incoherente = null;
        $sinEntidad = 0;
        foreach ($tabla['filas'] as $fila) {
            $evFila = $colEvaluacion === null ? '' : trim((string)($fila[$colEvaluacion] ?? ''));
            $evaluacionFila = $evFila !== '' ? $evFila : $evaluacion;
            /*
             * Con filtro de entidad, el filtro manda: la fila se decide por el
             * join (evaluacion_id → entidad). Sin filtro, manda la evaluación.
             */
            if ($entidadFiltro === '') {
                if ($evFila !== '' && $evFila !== $evaluacion) {
                    continue;
                }
            } else {
                $entidadFila = $entidadDeEvaluacion[$evaluacionFila] ?? '';
                if ($entidadFila === '') {
                    $sinEntidad++;
                    continue;
                }
                if (!self::coincideEntidad($entidadFila, $entidadFiltro)) {
                    continue;
                }
            }
            $dim = trim((string)($fila[$colDimension] ?? ''));
            if ($dim === '') {
                continue;
            }
            $grupoFila = $colGrupo === null ? '' : trim((string)($fila[$colGrupo] ?? ''));
            if (!in_array($dim, $dimensiones, true)) {
                $dimensiones[] = $dim;
            }

            if ($entidadFiltro !== '' && $colEntidad !== null) {
                /*
                 * La hoja puede venir con columna de entidad: entonces el
                 * filtro descarta las filas de otra entidad.
                 *
                 * Si NO hay columna de entidad (la hoja real: 149 columnas y
                 * ninguna de entidad), el filtro NO descarta filas: la
                 * tabulacion no viene partida por entidad y la fila "General"
                 * de la dimension "Entidad" es el total de la evaluacion.
                 * Descartarla dejaba el selector de grupos vacio ("Sin
                 * grupos") apenas se filtraba por entidad.
                 */
                $entFila = trim((string)($fila[$colEntidad] ?? ''));
                if ($entFila !== '' && !self::coincideEntidad($entFila, $entidadFiltro)) {
                    continue;
                }
            }

            if ($dimension !== null && $dimension !== ''
                && CoverageService::normalizarTexto($dim) !== CoverageService::normalizarTexto($dimension)) {
                continue;
            }
            if ($grupo !== null && $grupo !== ''
                && CoverageService::normalizarTexto($grupoFila) !== CoverageService::normalizarTexto($grupo)) {
                continue;
            }

            $partA = self::entero($colPartA === null ? '' : (string)($fila[$colPartA] ?? ''));
            $partB = self::entero($colPartB === null ? '' : (string)($fila[$colPartB] ?? ''));
            $aplicadas = $partA + $partB;

            /*
             * El denominador de la fila: los empleados de SU evaluacion
             * (evaluacion_id), contados por estado. Activos = maestra;
             * Estado = 2 = inactivos.
             */
            $activos = [];
            $inactivos = [];
            foreach ($porEvaluacion[$evaluacionFila] ?? [] as $emp) {
                $estado = (string)($emp['estado'] ?? '');
                if ($estado === '1') {
                    $activos[] = $emp;
                } elseif ($estado === '2') {
                    $inactivos[] = $emp;
                }
            }
            $totalActivos = count($activos);
            $totalInactivos = count($inactivos);

            $maestra = $this->maestraDelGrupo($activos, $totalActivos, $dim, $grupoFila, $ciudades);
            /*
             * Los "retirados" del cliente (quien se salió del proceso) salen de
             * la tabulación externa, que todavía no llega. Lo que sí se puede
             * contar acá es la gente con Estado=2: INACTIVOS. Se llama así para
             * que nadie lo lea como el dato del cliente.
             */
            $inactivosGrupo = $this->maestraDelGrupo($inactivos, $totalInactivos, $dim, $grupoFila, $ciudades);

            // La tabulación no trae evaluacion_id: si trae más aplicadas que
            // la maestra de la evaluación pedida, es la tabulación de otra
            // evaluación y el porcentaje sería una ficción (2823/41 = 6885 %).
            if ($maestra !== null && $aplicadas > $maestra && $incoherente === null) {
                $incoherente = ['grupo' => $grupoFila, 'aplicadas' => $aplicadas, 'maestra' => $maestra];
            }

            $filas[] = [
                'grupo' => $grupoFila,
                'dimension' => $dim,
                'evaluacion' => $evaluacionFila,
                'entidad' => $entidadDeEvaluacion[$evaluacionFila] ?? '',
                'participantesA' => $partA,
                'participantesB' => $partB,
                'aplicadas' => $aplicadas,
                'maestra' => $maestra,
                'inactivos' => $inactivosGrupo,
                'cobertura' => ($maestra !== null && $maestra > 0 && $aplicadas <= $maestra)
                    ? round(100 * $aplicadas / $maestra, 1)
                    : null,
                'gauges' => $this->gaugesDe($fila, $columnasGauge),
            ];
        }

        if ($incoherente !== null) {
            $notas[] = 'La tabulación vigente trae ' . $incoherente['aplicadas']
                . ' aplicadas para "' . $incoherente['grupo'] . '" pero la maestra de esta evaluación es '
                . $incoherente['maestra'] . ': corresponde a otra evaluación; por eso la cobertura no se calcula.';
        }

        if ($sinEntidad > 0) {
            $notas[] = $sinEntidad . ' fila(s) de la tabulación quedaron fuera: no se pudo resolver la '
                . 'entidad de su evaluación (el join evaluación → entidad).';
        }

        $inactivosDeLaEvaluacion = 0;
        foreach ($porEvaluacion[$evaluacion] ?? [] as $emp) {
            if ((string)($emp['estado'] ?? '') === '2') {
                $inactivosDeLaEvaluacion++;
            }
        }
        if ($inactivosDeLaEvaluacion > 0) {
            $notas[] = 'Los inactivos (Estado=2) no son los retirados del cliente: esos llegan con la '
                . 'tabulación externa, que todavía no está.';
        }

        $entidades = array_keys($entidadesSet);
        sort($entidades, SORT_NATURAL | SORT_FLAG_CASE);

        if ($entidadFiltro !== '' && count($entidades) > 1) {
            $notas[] = 'El filtro de entidad se resuelve por el join evaluación → entidad: la tabulación '
                . 'no viene partida por entidad.';
        }

        return [
            'evaluacion' => $evaluacion,
            'entidades' => $entidades,
            'dimensiones' => $dimensiones,
            'filas' => $filas,
            'notas' => $notas,
        ];
    }

    /**
     * Empleados de TODAS las evaluaciones, agrupados por `evaluacion_id`.
     *
     * Es el join del filtro de entidad (evaluación → entidad) y el
     * denominador de cada fila de la tabulación: cada fila cuenta los
     * empleados de SU evaluación, no los de la que se pidió.
     *
     * @return array<string, array<int, array<string,string>>>
     */
    private function empleadosPorEvaluacion(): array
    {
        $tabla = $this->conexion->leer('Empleados');
        $idx = self::indice($tabla['encabezado']);
        $porEvaluacion = [];

        foreach ($tabla['filas'] as $fila) {
            $id = self::campo($fila, $idx, 'id');
            $par = CoverageService::idEmpleado($id);
            $ev = $par['evaluacion_id'] ?? self::campo($fila, $idx, 'evaluacion_id');
            if ($ev === '') {
                continue;
            }
            $empleado = [];
            foreach ($idx as $clave => $posicion) {
                $empleado[$clave] = trim((string)($fila[$posicion] ?? ''));
            }
            $porEvaluacion[$ev][] = $empleado;
        }

        return $porEvaluacion;
    }

    /**
     * Nombres de ciudad de la hoja de empleados → código de municipio.
     *
     * La tabulación escribe el nombre ("BOGOTÁ D.C", "APARTADÓ - ANTIOQUIA") y
     * la hoja de empleados el código ("11001"): sin este mapa no se puede
     * contar la población de un grupo por ciudad.
     *
     * @return array<string,string> nombre normalizado → código
     */
    private function ciudadesPorNombre(): array
    {
        try {
            $tabla = $this->conexion->leer('Ciudades');
        } catch (\Throwable) {
            return [];
        }
        $idx = self::indice($tabla['encabezado']);
        $mapa = [];
        foreach ($tabla['filas'] as $fila) {
            $codigo = self::campo($fila, $idx, 'cod_municipio');
            $municipio = self::campo($fila, $idx, 'municipio');
            if ($codigo === '' || $municipio === '') {
                continue;
            }
            $clave = CoverageService::normalizarTexto($municipio);
            if ($clave !== '' && !isset($mapa[$clave])) {
                $mapa[$clave] = $codigo;
            }
            // Sin puntuación: la hoja de ciudades escribe "BOGOTÁ. D.C." y la
            // tabulación "BOGOTÁ D.C".
            $compacto = self::compacto($municipio);
            if ($compacto !== '' && !isset($mapa[$compacto])) {
                $mapa[$compacto] = $codigo;
            }
        }
        return $mapa;
    }

    /** Sin acentos (normalizado), sin espacios y sin puntuación. */
    private static function compacto(string $texto): string
    {
        return (string)preg_replace('/[^a-z0-9]/', '', CoverageService::normalizarTexto($texto));
    }

    /**
     * Código de municipio de una etiqueta de ciudad ("APARTADÓ - ANTIOQUIA").
     *
     * @param array<string,string> $mapa nombre normalizado → código
     */
    private function codigoDeCiudad(string $etiqueta, array $mapa): ?string
    {
        $candidatas = [trim($etiqueta)];
        if (str_contains($etiqueta, ' - ')) {
            $candidatas[] = trim(explode(' - ', $etiqueta, 2)[0]);
        }
        foreach ($candidatas as $candidata) {
            if ($candidata === '') {
                continue;
            }
            $codigo = CoverageService::normalizarCiudad($candidata);
            if ($codigo !== null) {
                return $codigo;
            }
            $clave = CoverageService::normalizarTexto($candidata);
            foreach ([$clave, rtrim($clave, '.'), $clave . '.', self::compacto($candidata)] as $variante) {
                if ($variante !== '' && isset($mapa[$variante])) {
                    return CoverageService::normalizarCiudad($mapa[$variante]);
                }
            }
        }
        return null;
    }

    /**
     * Campo de `Empleados` para una dimensión de la tabulación.
     *
     * La tabulación nombra las dimensiones como vienen en la hoja ("Area 1",
     * "Entidad"); la hoja de empleados las nombra con guion bajo ("area_1",
     * "entidad"). Sin traducir una forma en la otra, la maestra del grupo
     * salía "Sin dato" y la cobertura con ella.
     */
    private static function campoDeDimension(string $dimension): ?string
    {
        $normalizado = CoverageService::normalizarTexto($dimension);
        $conGuion = str_replace(' ', '_', $normalizado);
        return self::CAMPOS_EMPLEADO[$conGuion]
            ?? self::CAMPOS_EMPLEADO[$normalizado]
            ?? null;
    }

    /**
     * Maestra del grupo: `General` es toda la evaluación; si no, los activos
     * cuyo campo de la dimensión coincide con la etiqueta. Dimensión que no
     * existe en `Empleados` ⇒ null, nunca un número estimado.
     *
     * @param array<int, array<string,string>> $activos
     * @param array<string,string> $ciudades nombre de ciudad → código
     */
    private function maestraDelGrupo(
        array $activos,
        int $totalActivos,
        string $dimension,
        string $grupo,
        array $ciudades = []
    ): ?int {
        if (CoverageService::normalizarTexto($grupo) === 'general') {
            return $totalActivos;
        }

        $campo = self::campoDeDimension($dimension);
        if ($campo === null) {
            return null;
        }

        $conteo = 0;
        foreach ($activos as $empleado) {
            $valor = $empleado[$campo] ?? ($empleado[str_replace('_', ' ', $campo)] ?? '');
            if ($campo === 'ciudad') {
                /*
                 * La tabulación escribe el nombre de la ciudad y la hoja de
                 * empleados el codigo: se comparan los dos como codigo.
                 */
                $codigoGrupo = $this->codigoDeCiudad($grupo, $ciudades);
                $codigoEmpleado = CoverageService::normalizarCiudad($valor);
                $coincide = ($codigoGrupo !== null && $codigoEmpleado !== null)
                    ? $codigoGrupo === $codigoEmpleado
                    : CoverageService::normalizarTexto($valor) === CoverageService::normalizarTexto($grupo);
            } else {
                $coincide = CoverageService::normalizarTexto($valor) === CoverageService::normalizarTexto($grupo);
            }
            if ($coincide) {
                $conteo++;
            }
        }
        return $conteo;
    }

    /**
     * @param array<string,string> $fila
     * @param array<string, array{puntaje:?int, nivel:?int}> $columnasGauge
     * @return array<string, array{puntaje:?float, nivel:?string, fueraDeRango:bool, baremo:array}>
     */
    private function gaugesDe(array $fila, array $columnasGauge): array
    {
        $gauges = [];
        foreach (Baremos::GAUGE_KEYS as $clave) {
            $cols = $columnasGauge[$clave] ?? ['puntaje' => null, 'nivel' => null];
            $puntaje = $cols['puntaje'] === null
                ? null
                : self::numero((string)($fila[$cols['puntaje']] ?? ''));
            $nivelTexto = $cols['nivel'] === null ? '' : trim((string)($fila[$cols['nivel']] ?? ''));
            $fuera = Baremos::fueraDeRango($clave, $puntaje);

            $gauges[$clave] = [
                'puntaje' => $puntaje,
                'nivel' => $fuera ? null : Baremos::normalizarNivel($nivelTexto),
                'fueraDeRango' => $fuera,
                'baremo' => Baremos::baremo($clave),
            ];
        }
        return $gauges;
    }

    /** @return array<string,int> */
    private static function indice(array $encabezado): array
    {
        $idx = [];
        foreach ($encabezado as $posicion => $nombre) {
            $clave = CoverageService::normalizarTexto((string)$nombre);
            if ($clave !== '' && !isset($idx[$clave])) {
                $idx[$clave] = $posicion;
            }
        }
        return $idx;
    }

    private static function campo(array $fila, array $idx, string $columna): string
    {
        $posicion = $idx[$columna] ?? null;
        return $posicion === null ? '' : trim((string)($fila[$posicion] ?? ''));
    }

    /** @param string[] $normalizados */
    private static function buscarColumna(array $normalizados, callable $predicado): ?int
    {
        foreach ($normalizados as $posicion => $nombre) {
            if ($predicado($nombre)) {
                return $posicion;
            }
        }
        return null;
    }

    /** @param string[] $palabras */
    private static function contieneTodas(string $nombre, array $palabras): bool
    {
        foreach ($palabras as $palabra) {
            if (!str_contains($nombre, $palabra)) {
                return false;
            }
        }
        return true;
    }

    /** Puntaje de la hoja: '28,5' y '28.5' valen lo mismo; vacío no es cero. */
    private static function numero(string $valor): ?float
    {
        $limpio = trim(str_replace(' ', '', $valor));
        if ($limpio === '') {
            return null;
        }
        if (!str_contains($limpio, '.') && str_contains($limpio, ',')) {
            $limpio = str_replace(',', '.', $limpio);
        }
        return is_numeric($limpio) ? (float)$limpio : null;
    }

    private static function coincideEntidad(string $valor, string $buscado): bool
    {
        $v = str_replace(' ', '', CoverageService::normalizarTexto($valor));
        $b = str_replace(' ', '', CoverageService::normalizarTexto($buscado));
        return $b === '' || str_contains($v, $b);
    }

    /** Conteo tolerante al formato de la hoja ('1.234' → 1234). */
    private static function entero(string $valor): int
    {
        $limpio = (string)preg_replace('/[^0-9-]/', '', $valor);
        return ($limpio === '' || $limpio === '-') ? 0 : (int)$limpio;
    }
}
