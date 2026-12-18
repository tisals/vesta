<?php
/**
 * EvaluacionesService — el selector de evaluación de la PWA.
 *
 * Devuelve una fila por evaluación con lo mínimo para elegir sin adivinar:
 * qué medición es, de qué entidad, de qué año y cuánta gente tiene. Los
 * conteos salen de `Empleados` y `Asistencias`, no de una columna copiada:
 * así no hay un número que pueda quedar viejo respecto del padrón real.
 *
 * Las columnas de `Evaluaciones` se resuelven por texto de encabezado y no por
 * posición: la hoja agrega columnas (por ejemplo `Psicologo Lider`) y con
 * índices fijos la evaluación se leería con el nombre equivocado.
 */

namespace App;

final class EvaluacionesService
{
    public function __construct(private ConnectionLayer $conexion)
    {
    }

    /**
     * @return array<int, array{id:string, medicion:string, entidad:string, anno:string,
     *                          descripcion:string, estado:string, padron:int, activos:int, asistentes:int}>
     */
    /**
     * @param array<int,string>|null $permitidos NITs de los clientes que el
     *        usuario puede ver (del CRM). null = sin filtro (SSO apagado).
     * @return array<int, array<string, mixed>>
     */
    public function listar(?array $permitidos = null): array
    {
        $permitidosNorm = [];
        foreach (($permitidos ?? []) as $nit) {
            $clave = Alcance::nitNormalizado((string)$nit);
            if ($clave !== '') {
                $permitidosNorm[$clave] = true;
            }
        }

        ['conteo' => $porEvaluacion, 'activos' => $activosPorEvaluacion] = $this->agregarEmpleados();
        $asistentes = $this->contarAsistentes($activosPorEvaluacion);

        $tabla = $this->leer('Evaluaciones');
        $idx = $this->indice($tabla['encabezado']);

        $empresas = [];
        try {
            $tablaEmpresas = $this->leer('Empresas');
            $idxEmp = $this->indice($tablaEmpresas['encabezado']);
            foreach ($tablaEmpresas['filas'] as $empFila) {
                $nit = $this->campo($empFila, $idxEmp, 'identificacion');
                if ($nit !== '') {
                    $empresas[$nit] = $this->campo($empFila, $idxEmp, 'company_name')
                        ?: $this->campo($empFila, $idxEmp, 'commercial_name');
                }
            }
        } catch (\Throwable) {
        }

        $evaluaciones = [];
        foreach ($tabla['filas'] as $fila) {
            $id = $this->campo($fila, $idx, 'id');
            if ($id === '') {
                continue;
            }
            if ($permitidos !== null) {
                /* Fuera del alcance del usuario: ni se cuenta ni se muestra. */
                $clave = Alcance::nitNormalizado($this->campo($fila, $idx, 'id_company'));
                if ($clave === '' || !isset($permitidosNorm[$clave])) {
                    continue;
                }
            }
            $conteo = $porEvaluacion[$id] ?? ['padron' => 0, 'activos' => 0, 'entidad' => ''];
            $idCompany = $this->campo($fila, $idx, 'id_company');
            $entidad = ($idCompany !== '' && !empty($empresas[$idCompany])) ? $empresas[$idCompany] : $conteo['entidad'];
            $evaluaciones[] = [
                'id' => $id,
                'medicion' => $this->campo($fila, $idx, 'medicion'),
                'entidad' => $entidad,
                'anno' => $this->campo($fila, $idx, 'anno'),
                'descripcion' => $this->campo($fila, $idx, 'descripcion'),
                'estado' => $this->campo($fila, $idx, 'estado'),
                'meta' => self::metaDe($this->campo($fila, $idx, 'meta')),
                'padron' => $conteo['padron'],
                'activos' => $conteo['activos'],
                'asistentes' => $asistentes[$id] ?? 0,
            ];
        }

        usort($evaluaciones, static function (array $a, array $b): int {
            return [$b['anno'], $b['descripcion']] <=> [$a['anno'], $a['descripcion']];
        });

        return $evaluaciones;
    }

    /**
     * Una sola pasada por `Empleados` devuelve las dos cosas que hacen falta:
     * el padrón por evaluación y el conjunto de ids activos, que es el
     * denominador real de la cobertura.
     *
     * @return array{conteo: array<string, array{padron:int, activos:int, entidad:string}>,
     *               activos: array<string, array<string, true>>}
     */
    private function agregarEmpleados(): array
    {
        $tabla = $this->leer('Empleados');
        $idx = $this->indice($tabla['encabezado']);
        $conteo = [];
        $activos = [];

        foreach ($tabla['filas'] as $fila) {
            $id = $this->campo($fila, $idx, 'id');
            $par = CoverageService::idEmpleado($id);
            $evaluacion = $par['evaluacion_id'] ?? $this->campo($fila, $idx, 'evaluacion_id');
            if ($evaluacion === '') {
                continue;
            }
            if (!isset($conteo[$evaluacion])) {
                $conteo[$evaluacion] = ['padron' => 0, 'activos' => 0, 'entidad' => ''];
            }
            $conteo[$evaluacion]['padron']++;
            if ($this->campo($fila, $idx, 'estado') === '1') {
                $conteo[$evaluacion]['activos']++;
                $activos[$evaluacion][$id] = true;
            }
            if ($conteo[$evaluacion]['entidad'] === '') {
                $conteo[$evaluacion]['entidad'] = $this->campo($fila, $idx, 'entidad');
            }
        }

        return ['conteo' => $conteo, 'activos' => $activos];
    }

    /**
     * Asistentes = personas ACTIVAS de esa evaluación con estado 20 (aplicó).
     *
     * Se cuenta sobre el padrón activo, igual que la cobertura: si un inactivo
     * tiene asistencia registrada, sumarlo al numerador infla la cobertura y
     * promete más de lo que el denominador permite. El número del selector y el
     * de la pestaña de cobertura tienen que ser el mismo.
     *
     * @param array<string, array<string, true>> $activosPorEvaluacion evaluación → [id => true]
     * @return array<string, int> evaluación → asistentes distintos
     */
    private function contarAsistentes(array $activosPorEvaluacion): array
    {
        $tabla = $this->leer('Asistencias');
        $idx = $this->indice($tabla['encabezado']);
        $vistos = [];

        foreach ($tabla['filas'] as $fila) {
            if ($this->campo($fila, $idx, 'estado') !== '20') {
                continue;
            }
            $id = $this->campo($fila, $idx, 'id_empleado');
            $par = CoverageService::idEmpleado($id);
            if ($par === null || !isset($activosPorEvaluacion[$par['evaluacion_id']][$id])) {
                continue;
            }
            $vistos[$par['evaluacion_id']][$id] = true;
        }

        $conteo = [];
        foreach ($vistos as $evaluacion => $empleados) {
            $conteo[$evaluacion] = count($empleados);
        }
        return $conteo;
    }

    private function leer(string $tab): array
    {
        return $this->conexion->leer($tab);
    }

    /** @return array<string, int> */
    private function indice(array $encabezado): array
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

    private function campo(array $fila, array $idx, string $columna): string
    {
        $posicion = $idx[$columna] ?? null;
        return $posicion === null ? '' : trim((string)($fila[$posicion] ?? ''));
    }

    /**
     * Meta de cobertura de la evaluación, tal como la trae la hoja.
     *
     * En `Evaluaciones` la columna `Meta` viene como fracción ("0.8") o como
     * porcentaje ("80%"). Cuando la celda está VACÍA no hay meta: se devuelve
     * null, no un 80 inventado. Un umbral que nadie definió, pintado como si
     * fuera del cliente, hace que la cobertura se vea bien o mal sin motivo.
     */
    private static function metaDe(string $valor): ?float
    {
        $limpio = trim(str_replace(['%', ','], ['', '.'], $valor));
        if ($limpio === '' || !is_numeric($limpio)) {
            return null;
        }
        $num = (float)$limpio;
        if ($num <= 0.0) {
            return null;
        }
        return $num <= 1.0 ? $num * 100.0 : $num;
    }
}
