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
     * @return array{evaluacion:string, entidades:string[], dimensiones:string[], filas:array<int,array>, notas:string[]}
     */
    public function consultar(string $evaluacion, ?string $dimension = null, ?string $grupo = null, ?string $entidad = null): array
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

        $empleadosEval = $this->empleadosDeEvaluacion($evaluacion);
        $entidadFiltro = trim((string)$entidad);
        $entidadesSet = [];
        $activos = [];
        $inactivos = [];
        foreach ($empleadosEval as $emp) {
            $entEmp = trim((string)($emp['entidad'] ?? ''));
            if ($entEmp !== '') {
                $entidadesSet[$entEmp] = true;
            }
            if ($entidadFiltro === '' || self::coincideEntidad($entEmp, $entidadFiltro)) {
                if (($emp['estado'] ?? '') === '1') {
                    $activos[] = $emp;
                } elseif (($emp['estado'] ?? '') === '2') {
                    $inactivos[] = $emp;
                }
            }
        }
        $totalActivos = count($activos);
        $totalInactivos = count($inactivos);
        $colEntidad = self::buscarColumna($normalizados, static fn(string $n): bool => $n === 'entidad' || $n === 'empresa');

        $dimensiones = [];
        $filas = [];
        $incoherente = null;
        foreach ($tabla['filas'] as $fila) {
            if ($colEvaluacion !== null) {
                $evFila = trim((string)($fila[$colEvaluacion] ?? ''));
                if ($evFila !== '' && $evFila !== $evaluacion) {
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

            $maestra = $this->maestraDelGrupo($activos, $totalActivos, $dim, $grupoFila);
            /*
             * Los "retirados" del cliente (quien se salió del proceso) salen de
             * la tabulación externa, que todavía no llega. Lo que sí se puede
             * contar acá es la gente con Estado=2: INACTIVOS. Se llama así para
             * que nadie lo lea como el dato del cliente.
             */
            $inactivosGrupo = $this->maestraDelGrupo($inactivos, $totalInactivos, $dim, $grupoFila);

            // La tabulación no trae evaluacion_id: si trae más aplicadas que
            // la maestra de la evaluación pedida, es la tabulación de otra
            // evaluación y el porcentaje sería una ficción (2823/41 = 6885 %).
            if ($maestra !== null && $aplicadas > $maestra && $incoherente === null) {
                $incoherente = ['grupo' => $grupoFila, 'aplicadas' => $aplicadas, 'maestra' => $maestra];
            }

            $filas[] = [
                'grupo' => $grupoFila,
                'dimension' => $dim,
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

        if ($totalInactivos > 0) {
            $notas[] = 'Los inactivos (Estado=2) no son los retirados del cliente: esos llegan con la '
                . 'tabulación externa, que todavía no está.';
        }

        $entidades = array_keys($entidadesSet);
        sort($entidades, SORT_NATURAL | SORT_FLAG_CASE);

        if ($entidadFiltro !== '' && $colEntidad === null && count($entidades) > 1) {
            $notas[] = 'La tabulación no viene separada por entidad: las aplicadas son las de toda la '
                . 'evaluación y el denominador, el de la entidad filtrada.';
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
     * Empleados activos de la evaluación, con sus campos de dimensión por
     * encabezado normalizado. Mismo criterio que el resto de los servicios:
     * Estado = '1' y evaluacion_id desde el id (`<evaluacion>-<nro>`).
     *
     * @return array<int, array<string,string>>
     */
    private function empleadosDeEvaluacion(string $evaluacion): array
    {
        $tabla = $this->conexion->leer('Empleados');
        $idx = self::indice($tabla['encabezado']);
        $empleados = [];

        foreach ($tabla['filas'] as $fila) {
            $id = self::campo($fila, $idx, 'id');
            $par = CoverageService::idEmpleado($id);
            $ev = $par['evaluacion_id'] ?? self::campo($fila, $idx, 'evaluacion_id');
            if ($ev !== $evaluacion) {
                continue;
            }
            $empleado = [];
            foreach ($idx as $clave => $posicion) {
                $empleado[$clave] = trim((string)($fila[$posicion] ?? ''));
            }
            $empleados[] = $empleado;
        }

        return $empleados;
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
     */
    private function maestraDelGrupo(array $activos, int $totalActivos, string $dimension, string $grupo): ?int
    {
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
                $codigoGrupo = CoverageService::normalizarCiudad($grupo);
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
