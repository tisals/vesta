<?php
/**
 * SincronizarService — cruce de la tabulación publicada contra Empleados y
 * Asistencias de UNA evaluación.
 *
 * Qué hace, sobre la evaluación de la programación destino:
 *
 *   - Escribe `Empleados.Fecha_evaluacion` cuando la tabulación trae FECHA y
 *     la celda está vacía.
 *   - Marca `Empleados.Estado = 2` cuando la tabulación dice que la persona
 *     está en "Cruce con retirados".
 *   - Crea la fila en `Asistencias` de quien tiene fecha en la tabulación y
 *     todavía no tiene ninguna, colgada de la programación destino
 *     (estado 20 = aplicó, 21 = no aplicó).
 *
 * Con `previsualizar()` devuelve el mismo resumen SIN escribir nada; con
 * `ejecutar()` escribe.
 *
 * Dos decisiones que no son negociables:
 *
 *   - El cruce es de UNA evaluación (la de la programación destino). La
 *     tabulación no trae `evaluacion_id`: cruzarla contra todas las
 *     evaluaciones mezclaría personas de clientes distintos que comparten
 *     cédula.
 *   - Las escrituras van por LOTES (un `batchUpdate` y un `append`), no fila
 *     por fila. El script de consola esperaba 1,1 s entre escrituras; en un
 *     request HTTP eso revienta el tiempo máximo de ejecución con cientos de
 *     filas. Por lote, la misma operación entra en el quota de la API.
 */

namespace App;

final class SincronizarService
{
    /** Tope de líneas de detalle que vuelve la respuesta. */
    private const MAX_DETALLES = 200;

    /** @var callable(string,string):string  (sheetId, gid) → texto CSV */
    private $descargarCsv;

    public function __construct(private ConnectionLayer $conexion, ?callable $descargarCsv = null)
    {
        $this->descargarCsv = $descargarCsv ?? static function (string $sheetId, string $gid): string {
            throw new \RuntimeException('No hay forma de leer la tabulación: falta el descargador.');
        };
    }

    /**
     * Previsualiza el cruce sin escribir nada.
     *
     * @return array<string, mixed>
     */
    public function previsualizar(string $sheetId, string $programacionId, string $gid = ''): array
    {
        return $this->cruzar($sheetId, $programacionId, $gid, true);
    }

    /**
     * Ejecuta el cruce escribiendo en la hoja.
     *
     * @return array<string, mixed>
     */
    public function ejecutar(string $sheetId, string $programacionId, string $gid = ''): array
    {
        $resultado = $this->cruzar($sheetId, $programacionId, $gid, false);

        if ($this->conexion instanceof CacheConexion) {
            $this->conexion->purgar();
            $resultado['detalles'][] = 'Caché purgada: los próximos paneles ya leen la hoja nueva.';
        }

        return $resultado;
    }

    /**
     * Núcleo compartido: lee la tabulación, cruza y (opcionalmente) escribe.
     *
     * @return array<string, mixed>
     */
    private function cruzar(string $sheetId, string $programacionId, string $gid, bool $dryRun): array
    {
        $programacionId = trim($programacionId);
        if ($programacionId === '') {
            throw new \RuntimeException('Falta la programación destino.');
        }

        $programacion = $this->buscarProgramacion($programacionId);
        $evaluacionId = $programacion['evaluacionId'];

        $csv = ($this->descargarCsv)($sheetId, $gid);
        $tabulados = TabulacionCsv::tabulados(TabulacionCsv::parsear($csv));

        $yaAsistieron = $this->indexarAsistencias();

        $tablaEmp = $this->leerSeguro('Empleados');
        $idxEmp = self::indice($tablaEmp['encabezado']);

        $actualizaciones = [];
        $nuevasAsistencias = [];
        $detalles = [];
        $fechaAsignada = 0;
        $inactivados = 0;
        $conFechaAntes = 0;
        $enAsistAntes = 0;
        $ahora = date('d/m/Y H:i:s');

        foreach ($tablaEmp['filas'] as $i => $fila) {
            $id = self::campo($fila, $idxEmp, 'id');
            $par = CoverageService::idEmpleado($id);
            $ev = $par['evaluacion_id'] ?? self::campo($fila, $idxEmp, 'evaluacion_id');
            if ($ev !== $evaluacionId) {
                continue;
            }

            if (self::campo($fila, $idxEmp, 'fecha_evaluacion') !== '') {
                $conFechaAntes++;
            }
            if (isset($yaAsistieron[$id])) {
                $enAsistAntes++;
            }

            $cc = TabulacionCsv::soloDigitos(self::campo($fila, $idxEmp, 'cedula'));
            if ($cc === '' || !isset($tabulados[$cc])) {
                continue;
            }

            $dato = $tabulados[$cc];
            $fechaActual = self::campo($fila, $idxEmp, 'fecha_evaluacion');
            $estadoActual = self::campo($fila, $idxEmp, 'estado');
            $necesitaFecha = ($fechaActual === '' && $dato['fecha'] !== '');
            $necesitaInactivar = ($dato['retirado'] && $estadoActual !== '2');

            if ($necesitaFecha || $necesitaInactivar) {
                $acciones = [];
                if ($necesitaFecha) {
                    $acciones[] = 'fecha_evaluacion ← ' . $dato['fecha'];
                    $fechaAsignada++;
                }
                if ($necesitaInactivar) {
                    $acciones[] = 'estado ← 2 (inactivo)';
                    $inactivados++;
                }
                self::detalle($detalles, "Empleado {$id} (CC {$cc}): " . implode(', ', $acciones));

                if ($necesitaFecha && isset($idxEmp['fecha_evaluacion'])) {
                    $fila[$idxEmp['fecha_evaluacion']] = $dato['fecha'];
                }
                if ($necesitaInactivar && isset($idxEmp['estado'])) {
                    $fila[$idxEmp['estado']] = '2';
                }
                $actualizaciones[] = ['indice' => $i, 'fila' => $fila];
            }

            if ($dato['fecha'] !== '' && !isset($yaAsistieron[$id])) {
                $nuevasAsistencias[] = $this->filaAsistencia(
                    $dato,
                    $id,
                    $programacionId,
                    $tablaEmp,
                    $ahora
                );
                $yaAsistieron[$id] = true;
                self::detalle(
                    $detalles,
                    "Nueva asistencia: {$id} (CC {$cc}) → {$programacionId}, forma {$dato['forma']}, "
                    . ($dato['noAplico'] ? 'estado 21 (no aplicó)' : 'estado 20 (aplicó)')
                );
            }
        }

        if (!$dryRun) {
            $this->escribir('Empleados', $actualizaciones, []);
            $this->escribir('Asistencias', [], $nuevasAsistencias);
        }

        $prefijo = $dryRun ? '[Vista previa] ' : '';
        self::detalle($detalles, "Tabulados leídos: " . count($tabulados));
        self::detalle($detalles, "Empleados con Fecha_evaluacion antes: {$conFechaAntes} | en Asistencias antes: {$enAsistAntes}");
        self::detalle($detalles, $prefijo . 'Empleados a actualizar: ' . count($actualizaciones)
            . " (fecha {$fechaAsignada}, inactivos {$inactivados})");
        self::detalle($detalles, $prefijo . 'Asistencias nuevas a insertar: ' . count($nuevasAsistencias));

        return [
            'ok' => true,
            'dryRun' => $dryRun,
            'programacionId' => $programacionId,
            'evaluacionId' => $evaluacionId,
            'tabulados' => count($tabulados),
            'actualizadosEmp' => count($actualizaciones),
            'fechaAsignada' => $fechaAsignada,
            'inactivados' => $inactivados,
            'nuevasAsistencias' => count($nuevasAsistencias),
            'conFechaAntes' => $conFechaAntes,
            'enAsistAntes' => $enAsistAntes,
            'detalles' => $detalles,
        ];
    }

    /**
     * La fila de Asistencias de una persona tabulada.
     *
     * @param array{fecha:string, forma:string, obs:string, noAplico:bool, retirado:bool} $dato
     * @param array{encabezado: string[], filas: array<int, string[]>} $tablaEmp
     * @return string[]
     */
    private function filaAsistencia(array $dato, string $empleadoId, string $programacionId, array $tablaEmp, string $ahora): array
    {
        $tablaAsist = $this->leerSeguro('Asistencias');
        $idxAsist = self::indice($tablaAsist['encabezado']);

        $nueva = array_fill(0, count($tablaAsist['encabezado']), '');
        self::poner($nueva, $idxAsist, 'id', substr(bin2hex(random_bytes(4)), 0, 8));
        self::poner($nueva, $idxAsist, 'id_empleado', $empleadoId);
        self::poner($nueva, $idxAsist, 'datetime', $dato['fecha'] !== '' ? $dato['fecha'] : $ahora);
        self::poner($nueva, $idxAsist, 'forma_aplicada', $dato['forma'] !== '' ? $dato['forma'] : 'A');
        self::poner($nueva, $idxAsist, 'observaciones', $dato['obs']);
        self::poner($nueva, $idxAsist, 'id_programacion', $programacionId);
        self::poner($nueva, $idxAsist, 'estado', $dato['noAplico'] ? '21' : '20');
        self::poner($nueva, $idxAsist, 'diligencia', $dato['noAplico'] ? 'No aplicó' : 'Aplicó');
        if ($dato['noAplico']) {
            self::poner($nueva, $idxAsist, 'motivo', $dato['obs'] !== '' ? $dato['obs'] : 'No diligencia voluntariamente');
        }
        self::poner($nueva, $idxAsist, 'created_at', $ahora);
        return $nueva;
    }

    /**
     * Escribe por lotes cuando la conexión los soporta; si no, fila por fila
     * (con una pausa, para no reventar el quota de la API).
     *
     * @param array<int, array{indice:int, fila:string[]}> $actualizaciones
     * @param string[][] $nuevas
     */
    private function escribir(string $tab, array $actualizaciones, array $nuevas): void
    {
        if ($actualizaciones) {
            if (method_exists($this->conexion, 'actualizarFilas')) {
                $this->conexion->actualizarFilas($tab, $actualizaciones);
            } elseif (method_exists($this->conexion, 'actualizarFila')) {
                foreach ($actualizaciones as $cambio) {
                    $this->conexion->actualizarFila($tab, (int)$cambio['indice'], $cambio['fila']);
                    usleep(1100000);
                }
            } else {
                throw new \RuntimeException('La fuente de datos actual no permite actualizar filas.');
            }
        }

        if ($nuevas) {
            if (method_exists($this->conexion, 'agregarFilas')) {
                $this->conexion->agregarFilas($tab, $nuevas);
            } elseif (method_exists($this->conexion, 'agregarFila')) {
                foreach ($nuevas as $fila) {
                    $this->conexion->agregarFila($tab, $fila);
                    usleep(1100000);
                }
            } else {
                throw new \RuntimeException('La fuente de datos actual no permite agregar filas.');
            }
        }
    }

    /**
     * La programación destino y su evaluación.
     *
     * @return array{id: string, evaluacionId: string}
     */
    private function buscarProgramacion(string $id): array
    {
        $tabla = $this->leerSeguro('Programaciones');
        $idx = self::indice($tabla['encabezado']);
        foreach ($tabla['filas'] as $fila) {
            if (self::campo($fila, $idx, 'id') !== $id) {
                continue;
            }
            $evaluacionId = self::campoAny($fila, $idx, ['id_evaluacion', 'evaluacion_id', 'evaluacion']);
            if ($evaluacionId === '') {
                throw new \RuntimeException("La programación '{$id}' no tiene evaluación: no se puede cruzar.");
            }
            return ['id' => $id, 'evaluacionId' => $evaluacionId];
        }
        throw new \RuntimeException("No se encontró la programación '{$id}'.");
    }

    /** @return array<string, true> ids de empleado que ya tienen asistencia */
    private function indexarAsistencias(): array
    {
        $tabla = $this->leerSeguro('Asistencias');
        $idx = self::indice($tabla['encabezado']);
        $mapa = [];
        foreach ($tabla['filas'] as $fila) {
            $eid = self::campo($fila, $idx, 'id_empleado');
            if ($eid !== '') {
                $mapa[$eid] = true;
            }
        }
        return $mapa;
    }

    /** @return array{encabezado: string[], filas: array<int, string[]>} */
    private function leerSeguro(string $tab): array
    {
        try {
            return $this->conexion->leer($tab);
        } catch (\Throwable) {
            return ['encabezado' => [], 'filas' => []];
        }
    }

    /** @param string[] $detalles */
    private static function detalle(array &$detalles, string $linea): void
    {
        if (count($detalles) < self::MAX_DETALLES) {
            $detalles[] = $linea;
        }
    }

    /** @return array<string, int> */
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

    /** @param array<string, int> $idx */
    private static function campo(array $fila, array $idx, string $col): string
    {
        $pos = $idx[$col] ?? null;
        return $pos === null ? '' : trim((string)($fila[$pos] ?? ''));
    }

    /** @param array<string, int> $idx @param string[] $cols */
    private static function campoAny(array $fila, array $idx, array $cols): string
    {
        foreach ($cols as $col) {
            $v = self::campo($fila, $idx, $col);
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }

    /** @param array<string, int> $idx */
    private static function poner(array &$fila, array $idx, string $col, string $valor): void
    {
        if (isset($idx[$col])) {
            $fila[$idx[$col]] = $valor;
        }
    }
}
