<?php
/**
 * AsistenciaService — flujo de campo: Programaciones, Sesión abierta y Marcación.
 *
 * Reglas de negocio (AppSheet):
 * - Cada psicólogo ve solo sus sesiones (salvo Admin / Psicólogo líder).
 * - Un psicólogo solo puede tener UNA sesión abierta ("En proceso") a la vez.
 * - Si un participante está en vuelo en otra sesión abierta o ya fue registrado
 *   en la sesión actual, no se puede volver a asignar.
 * - Marcar "No aplicó" elimina la fila únicamente de `Asistencias`.
 * - Cerrar sesión cambia el estado de la programación a Cerrada y asigna
 *   `Fecha_evaluacion = fecha de la programación` en `Empleados`.
 */

namespace App;

final class AsistenciaService
{
    public const ESTADO_PENDIENTE = 'Pendiente';
    public const ESTADO_EN_PROCESO = 'En proceso';
    public const ESTADO_CERRADA = 'Cerrada';

    public function __construct(private ConnectionLayer $conexion)
    {
    }

    /** @return array{programaciones: array<int, array<string, mixed>>, sesionActivaId: ?string} */
    public function listarProgramaciones(?string $emailPsicologo = null, bool $esAdmin = false, ?string $evaluacionId = null): array
    {
        $emailNorm = CoverageService::normalizarTexto((string)$emailPsicologo);
        // Fail closed: un rol no admin sin correo resuelto no ve nada.
        if (!$esAdmin && $emailNorm === '') {
            return ['programaciones' => [], 'sesionActivaId' => null];
        }

        $tabla = $this->leerSeguro('Programaciones');
        $idx = self::indice($tabla['encabezado']);
        $evFiltro = trim((string)$evaluacionId);

        $proveedores = $this->mapaProveedores();
        $lugares = $this->mapaLugares();
        $parametros = $this->mapaParametros();
        $conteos = $this->conteoAsistenciasPorProgramacion();
        $clientesPorEval = $this->mapaClientesPorEvaluacion();

        $programaciones = [];
        $sesionActivaId = null;

        foreach ($tabla['filas'] as $fila) {
            $id = self::campo($fila, $idx, 'id');
            if ($id === '') {
                continue;
            }
            $evId = self::campoAny($fila, $idx, ['id_evaluacion', 'evaluacion_id', 'evaluacion']);
            if ($evFiltro !== '' && $evId !== '' && $evId !== $evFiltro) {
                continue;
            }
            $psicologoKey = self::campo($fila, $idx, 'psicologo');
            $prov = $proveedores[$psicologoKey] ?? null;
            $emailProv = $prov['email'] ?? '';
            $nombrePsicologo = $prov['nombre'] ?? $psicologoKey;

            if (!$esAdmin && CoverageService::normalizarTexto($emailProv) !== $emailNorm) {
                continue;
            }

            $estadoRaw = self::campo($fila, $idx, 'estado');
            $estadoNombre = $parametros[$estadoRaw] ?? $estadoRaw;
            $estado = self::normalizarEstadoProg($estadoNombre);
            if ($estado === self::ESTADO_EN_PROCESO && $sesionActivaId === null) {
                $sesionActivaId = $id;
            }

            $idLugar = self::campo($fila, $idx, 'id_lugar');
            $lugar = $lugares[$idLugar] ?? null;
            $fecha = self::campo($fila, $idx, 'fecha');
            $horaInicio = self::campo($fila, $idx, 'hora_inicio');
            $cliente = self::campoAny($fila, $idx, ['cliente', 'entidad', 'empresa']) ?: ($clientesPorEval[$evId] ?? '');

            $programaciones[] = [
                'id' => $id,
                'evaluacionId' => $evId,
                'fecha' => trim($fecha . ($horaInicio !== '' ? ' ' . $horaInicio : '')),
                'psicologo' => $nombrePsicologo,
                'emailPsicologo' => $emailProv,
                'cliente' => $cliente,
                'sede' => $lugar['area_oficina'] ?? $idLugar,
                'direccion' => $lugar['address'] ?? '',
                'estado' => $estado,
                'estadoTexto' => $estadoNombre !== '' ? $estadoNombre : $estado,
                'conteo' => $conteos[$id] ?? 0,
            ];
        }

        return [
            'programaciones' => $programaciones,
            'sesionActivaId' => $sesionActivaId,
        ];
    }

    /** @return array<string, mixed> */
    public function detalleSesion(string $programacionId): array
    {
        $prog = $this->buscarProgramacion($programacionId);
        if ($prog === null) {
            throw new \RuntimeException("No se encontró la programación '{$programacionId}'.");
        }

        $empleadosPorId = $this->mapaEmpleados();
        $tablaAsist = $this->leerSeguro('Asistencias');
        $idxAsist = self::indice($tablaAsist['encabezado']);

        $participantes = [];
        foreach ($tablaAsist['filas'] as $fila) {
            if (self::campo($fila, $idxAsist, 'id_programacion') !== $programacionId) {
                continue;
            }
            $empId = self::campo($fila, $idxAsist, 'id_empleado');
            $emp = $empleadosPorId[$empId] ?? [];
            $participantes[] = [
                'asistenciaId' => self::campo($fila, $idxAsist, 'id'),
                'empleadoId' => $empId,
                'cedula' => $emp['cedula'] ?? '',
                'nombre' => $emp['nombre_completo'] ?? $empId,
                'cargo' => $emp['desc_cargo'] ?? '',
                'forma' => self::campo($fila, $idxAsist, 'forma_aplicada') ?: ($emp['forma'] ?? ''),
                'estado' => self::campo($fila, $idxAsist, 'estado'),
                'diligencia' => self::campo($fila, $idxAsist, 'diligencia'),
            ];
        }

        return [
            'programacion' => $prog['datos'],
            'asistentes' => count($participantes),
            'participantes' => $participantes,
        ];
    }

    /**
     * Datos de una programación solo si el actor puede operarla (dueño o
     * admin/líder). Lanza AccesoDenegado con código 404 si no existe o 403 si
     * es ajena.
     *
     * @return array<string, mixed>
     */
    public function exigirAcceso(string $programacionId, ?string $emailPsicologo = null, bool $puedeTodo = false): array
    {
        return $this->programacionConAcceso($programacionId, $emailPsicologo, $puedeTodo)['datos'];
    }

    /** @return array{indice:int, idx:array<string,int>, fila:array<int,string>, datos:array<string,mixed>} */
    private function programacionConAcceso(string $programacionId, ?string $emailPsicologo, bool $puedeTodo): array
    {
        $prog = $this->buscarProgramacion($programacionId);
        if ($prog === null) {
            throw new AccesoDenegado("No se encontró la programación '{$programacionId}'.", 404);
        }
        if ($puedeTodo) {
            return $prog;
        }
        $emailNorm = CoverageService::normalizarTexto((string)$emailPsicologo);
        $duenoNorm = CoverageService::normalizarTexto((string)($prog['datos']['emailPsicologo'] ?? ''));
        if ($emailNorm === '' || $duenoNorm === '' || $emailNorm !== $duenoNorm) {
            throw new AccesoDenegado('No tienes acceso a esta programación.', 403);
        }
        return $prog;
    }

    public function abrirSesion(string $programacionId, ?string $emailPsicologo = null, bool $puedeTodo = false): array
    {
        $prog = $this->programacionConAcceso($programacionId, $emailPsicologo, $puedeTodo);
        // Una sesión abierta por psicólogo: se consulta con el dueño de la
        // programación, no con el actor (un admin puede abrir la de otro).
        $listado = $this->listarProgramaciones((string)($prog['datos']['emailPsicologo'] ?? ''), false);
        if ($listado['sesionActivaId'] !== null && $listado['sesionActivaId'] !== $programacionId) {
            throw new \RuntimeException(
                "Ya tienes una sesión abierta ({$listado['sesionActivaId']}). Ciérrala antes de abrir otra."
            );
        }
        $fila = $prog['fila'];
        $colEstado = $prog['idx']['estado'] ?? null;
        if ($colEstado !== null) {
            $fila[$colEstado] = $this->parametroIdPorEstado(['en proceso'], '2');
            $this->actualizarFila('Programaciones', $prog['indice'], $fila);
        }
        return $this->detalleSesion($programacionId);
    }

    /**
     * Busca empleados activos de la evaluación por nombre, cargo o cédula.
     * Marca cuáles ya están en esta sesión o en otra sesión abierta.
     */
    public function buscarEmpleados(
        string $evaluacionId,
        string $programacionId,
        string $query,
        ?string $emailPsicologo = null,
        bool $puedeTodo = false
    ): array {
        $datos = $this->exigirAcceso($programacionId, $emailPsicologo, $puedeTodo);
        if ($evaluacionId !== (string)($datos['evaluacionId'] ?? '')) {
            throw new AccesoDenegado('La evaluación no corresponde a la programación.', 403);
        }
        $q = CoverageService::normalizarTexto($query);
        $enSesionActual = [];
        $enOtraSesion = [];

        $progsAbiertas = [];
        $tablaProg = $this->leerSeguro('Programaciones');
        $idxProg = self::indice($tablaProg['encabezado']);
        foreach ($tablaProg['filas'] as $p) {
            $pid = self::campo($p, $idxProg, 'id');
            if ($pid !== '' && self::normalizarEstadoProg(self::campo($p, $idxProg, 'estado')) === self::ESTADO_EN_PROCESO) {
                $progsAbiertas[$pid] = true;
            }
        }

        $tablaAsist = $this->leerSeguro('Asistencias');
        $idxAsist = self::indice($tablaAsist['encabezado']);
        foreach ($tablaAsist['filas'] as $a) {
            $pid = self::campo($a, $idxAsist, 'id_programacion');
            $eid = self::campo($a, $idxAsist, 'id_empleado');
            if ($eid === '') {
                continue;
            }
            if ($pid === $programacionId) {
                $enSesionActual[$eid] = true;
            } elseif (isset($progsAbiertas[$pid])) {
                $enOtraSesion[$eid] = true;
            }
        }

        $tablaEmp = $this->leerSeguro('Empleados');
        $idxEmp = self::indice($tablaEmp['encabezado']);
        $resultados = [];
        foreach ($tablaEmp['filas'] as $fila) {
            $id = self::campo($fila, $idxEmp, 'id');
            $par = CoverageService::idEmpleado($id);
            $ev = $par['evaluacion_id'] ?? self::campo($fila, $idxEmp, 'evaluacion_id');
            if ($ev !== $evaluacionId || self::campo($fila, $idxEmp, 'estado') !== '1') {
                continue;
            }
            $nombre = self::campo($fila, $idxEmp, 'nombre_completo');
            $cedula = self::campo($fila, $idxEmp, 'cedula');
            $cargo = self::campo($fila, $idxEmp, 'desc_cargo');
            if ($q !== '') {
                $haystack = CoverageService::normalizarTexto("{$nombre} {$cedula} {$cargo}");
                if (!str_contains($haystack, $q)) {
                    continue;
                }
            }
            $resultados[] = [
                'id' => $id,
                'cedula' => $cedula,
                'nombre' => $nombre,
                'cargo' => $cargo,
                'forma' => self::campo($fila, $idxEmp, 'forma'),
                'yaRegistrado' => isset($enSesionActual[$id]),
                'enOtraSesion' => isset($enOtraSesion[$id]),
            ];
            if (count($resultados) >= 50) {
                break;
            }
        }
        return $resultados;
    }

    public function asignarParticipante(
        string $programacionId,
        string $empleadoId,
        ?string $emailPsicologo = null,
        bool $puedeTodo = false
    ): array {
        $datos = $this->exigirAcceso($programacionId, $emailPsicologo, $puedeTodo);
        $emp = $this->mapaEmpleados()[$empleadoId] ?? null;
        if ($emp === null) {
            throw new \RuntimeException("No se encontró el empleado '{$empleadoId}'.");
        }
        $evEmp = (string)($emp['evaluacion_id'] ?? '');
        if ($evEmp === '') {
            $evEmp = (string)(CoverageService::idEmpleado($empleadoId)['evaluacion_id'] ?? '');
        }
        if ($evEmp !== (string)($datos['evaluacionId'] ?? '')) {
            throw new AccesoDenegado('El empleado no pertenece a la evaluación de la programación.', 403);
        }

        $tablaAsist = $this->leerSeguro('Asistencias');
        $idx = self::indice($tablaAsist['encabezado']);
        $nueva = array_fill(0, count($tablaAsist['encabezado']), '');
        $ahora = date('d/m/Y H:i:s');
        self::poner($nueva, $idx, 'id', substr(bin2hex(random_bytes(4)), 0, 8));
        self::poner($nueva, $idx, 'id_empleado', $empleadoId);
        self::poner($nueva, $idx, 'datetime', $ahora);
        self::poner($nueva, $idx, 'forma_aplicada', $emp['forma'] ?? '');
        self::poner($nueva, $idx, 'id_programacion', $programacionId);
        self::poner($nueva, $idx, 'estado', '20');
        self::poner($nueva, $idx, 'diligencia', 'Aplicó');
        self::poner($nueva, $idx, 'created_at', $ahora);

        $this->agregarFila('Asistencias', $nueva);
        return $this->detalleSesion($programacionId);
    }

    public function marcarParticipante(
        string $programacionId,
        string $empleadoId,
        string $accion,
        ?string $emailPsicologo = null,
        bool $puedeTodo = false
    ): array {
        $this->exigirAcceso($programacionId, $emailPsicologo, $puedeTodo);
        $tablaAsist = $this->leerSeguro('Asistencias');
        $idx = self::indice($tablaAsist['encabezado']);
        foreach ($tablaAsist['filas'] as $i => $fila) {
            if (self::campo($fila, $idx, 'id_programacion') === $programacionId
                && self::campo($fila, $idx, 'id_empleado') === $empleadoId) {
                if ($accion === 'no_asistio' || $accion === 'no_aplico') {
                    // Elimina la fila únicamente de Asistencias.
                    $this->eliminarFila('Asistencias', $i);
                } elseif ($accion === 'no_diligencia') {
                    self::poner($fila, $idx, 'estado', '21');
                    self::poner($fila, $idx, 'diligencia', 'No aplicó');
                    self::poner($fila, $idx, 'motivo', 'No diligencia voluntariamente');
                    $this->actualizarFila('Asistencias', $i, $fila);
                } else {
                    self::poner($fila, $idx, 'estado', '20');
                    self::poner($fila, $idx, 'diligencia', 'Aplicó');
                    self::poner($fila, $idx, 'motivo', '');
                    $this->actualizarFila('Asistencias', $i, $fila);
                }
                break;
            }
        }
        return $this->detalleSesion($programacionId);
    }

    public function cerrarSesion(string $programacionId, ?string $emailPsicologo = null, bool $puedeTodo = false): array
    {
        $prog = $this->programacionConAcceso($programacionId, $emailPsicologo, $puedeTodo);
        if ($prog['datos']['estado'] !== self::ESTADO_EN_PROCESO) {
            throw new \RuntimeException("Solo se puede cerrar una programación que esté En proceso.");
        }
        $detalle = $this->detalleSesion($programacionId);
        $aplicaron = 0;
        foreach ($detalle['participantes'] as $p) {
            $est = (string)($p['estado'] ?? '');
            $dil = CoverageService::normalizarTexto((string)($p['diligencia'] ?? ''));
            if ($est === '20' || $est === '1' || $dil === 'aplico') {
                $aplicaron++;
            }
        }
        if ($aplicaron < 1) {
            throw new \RuntimeException("No se puede cerrar la sesión sin al menos 1 asistente en estado Aplicó.");
        }
        $fila = $prog['fila'];
        if (isset($prog['idx']['estado'])) {
            $fila[$prog['idx']['estado']] = $this->parametroIdPorEstado(['finaliz', 'cerrad'], '3');
            $this->actualizarFila('Programaciones', $prog['indice'], $fila);
        }

        // Actualizar Fecha_evaluacion, Observaciones y Estado en Empleados para los asistentes de la sesión.
        $fechaProg = trim((string)($prog['datos']['fecha'] ?? ''));
        $fechaSoloDia = explode(' ', $fechaProg)[0] ?: $fechaProg;
        $porEmpleado = [];
        foreach ($detalle['participantes'] as $p) {
            $porEmpleado[$p['empleadoId']] = $p;
        }
        if ($porEmpleado !== []) {
            $tablaEmp = $this->leerSeguro('Empleados');
            $idxEmp = self::indice($tablaEmp['encabezado']);
            foreach ($tablaEmp['filas'] as $i => $empFila) {
                $empId = self::campo($empFila, $idxEmp, 'id');
                if (!isset($porEmpleado[$empId])) {
                    continue;
                }
                $part = $porEmpleado[$empId];
                self::poner($empFila, $idxEmp, 'fecha_evaluacion', $fechaSoloDia);
                if (!empty($part['observaciones'])) {
                    self::poner($empFila, $idxEmp, 'observaciones', (string)$part['observaciones']);
                }
                if (self::campo($empFila, $idxEmp, 'estado') === '') {
                    self::poner($empFila, $idxEmp, 'estado', '1');
                }
                $this->actualizarFila('Empleados', $i, $empFila);
            }
        }

        return $this->detalleSesion($programacionId);
    }

    /**
     * Crea un empleado nuevo en la evaluación (validando cédula duplicada)
     * y lo asigna a la sesión abierta.
     *
     * @param array{cedula?:string, nombre?:string, cargo?:string, forma?:string} $datos
     */
    public function crearEmpleadoYAsignar(
        string $evaluacionId,
        string $programacionId,
        array $datos,
        ?string $emailPsicologo = null,
        bool $puedeTodo = false
    ): array {
        $prog = $this->programacionConAcceso($programacionId, $emailPsicologo, $puedeTodo);
        if ($evaluacionId !== (string)($prog['datos']['evaluacionId'] ?? '')) {
            throw new AccesoDenegado('La evaluación no corresponde a la programación.', 403);
        }
        $cedula = trim((string)($datos['cedula'] ?? ''));
        $nombre = trim((string)($datos['nombre'] ?? ''));
        $cargo = trim((string)($datos['cargo'] ?? ''));
        $forma = strtoupper(trim((string)($datos['forma'] ?? 'A')));
        if ($cedula === '' || $nombre === '') {
            throw new \RuntimeException('Cédula y nombre completo son obligatorios.');
        }

        $tablaEmp = $this->leerSeguro('Empleados');
        $idxEmp = self::indice($tablaEmp['encabezado']);
        foreach ($tablaEmp['filas'] as $fila) {
            $id = self::campo($fila, $idxEmp, 'id');
            $par = CoverageService::idEmpleado($id);
            $ev = $par['evaluacion_id'] ?? self::campo($fila, $idxEmp, 'evaluacion_id');
            if ($ev === $evaluacionId && self::campo($fila, $idxEmp, 'cedula') === $cedula) {
                throw new \RuntimeException("Ya existe un empleado con la cédula {$cedula} en esta evaluación.");
            }
        }

        $nuevoId = $evaluacionId . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $nueva = array_fill(0, count($tablaEmp['encabezado']), '');
        $ahora = date('d/m/Y H:i:s');
        self::poner($nueva, $idxEmp, 'id', $nuevoId);
        self::poner($nueva, $idxEmp, 'cedula', $cedula);
        self::poner($nueva, $idxEmp, 'nombre_completo', $nombre);
        self::poner($nueva, $idxEmp, 'desc_cargo', $cargo);
        self::poner($nueva, $idxEmp, 'forma', $forma === 'B' ? 'B' : 'A');
        self::poner($nueva, $idxEmp, 'evaluacion_id', $evaluacionId);
        self::poner($nueva, $idxEmp, 'estado', '1');
        self::poner($nueva, $idxEmp, 'created_at', $ahora);

        $this->agregarFila('Empleados', $nueva);
        return $this->asignarParticipante($programacionId, $nuevoId, $emailPsicologo, $puedeTodo);
    }

    public function reabrirSesion(string $programacionId, bool $esAdminOLider): array
    {
        if (!$esAdminOLider) {
            throw new AccesoDenegado('Solo un Admin o Psicólogo líder puede reabrir una programación.', 403);
        }
        $prog = $this->buscarProgramacion($programacionId);
        if ($prog === null) {
            throw new \RuntimeException("No se encontró la programación '{$programacionId}'.");
        }
        if ($prog['datos']['estado'] !== self::ESTADO_CERRADA) {
            throw new \RuntimeException("Solo se puede reabrir una programación que esté Finalizada.");
        }
        $fila = $prog['fila'];
        if (isset($prog['idx']['estado'])) {
            $fila[$prog['idx']['estado']] = $this->parametroIdPorEstado(['en proceso'], '2');
            $this->actualizarFila('Programaciones', $prog['indice'], $fila);
        }
        return $this->detalleSesion($programacionId);
    }

    private function leerSeguro(string $tab): array
    {
        try {
            return $this->conexion->leer($tab);
        } catch (\Throwable) {
            return ['encabezado' => [], 'filas' => []];
        }
    }

    private function agregarFila(string $tab, array $fila): void
    {
        if (method_exists($this->conexion, 'agregarFila')) {
            $this->conexion->agregarFila($tab, $fila);
        }
    }

    private function actualizarFila(string $tab, int $indice, array $fila): void
    {
        if (method_exists($this->conexion, 'actualizarFila')) {
            $this->conexion->actualizarFila($tab, $indice, $fila);
        }
    }

    private function eliminarFila(string $tab, int $indice): void
    {
        if (method_exists($this->conexion, 'eliminarFila')) {
            $this->conexion->eliminarFila($tab, $indice);
        }
    }

    private function buscarProgramacion(string $id): ?array
    {
        $tabla = $this->leerSeguro('Programaciones');
        $idx = self::indice($tabla['encabezado']);
        $proveedores = $this->mapaProveedores();
        $lugares = $this->mapaLugares();
        $parametros = $this->mapaParametros();

        foreach ($tabla['filas'] as $i => $fila) {
            if (self::campo($fila, $idx, 'id') === $id) {
                $psicologoKey = self::campo($fila, $idx, 'psicologo');
                $prov = $proveedores[$psicologoKey] ?? null;
                $idLugar = self::campo($fila, $idx, 'id_lugar');
                $lugar = $lugares[$idLugar] ?? null;
                $estadoRaw = self::campo($fila, $idx, 'estado');
                $estadoNombre = $parametros[$estadoRaw] ?? $estadoRaw;
                $fecha = self::campo($fila, $idx, 'fecha');
                $horaInicio = self::campo($fila, $idx, 'hora_inicio');

                return [
                    'indice' => $i,
                    'idx' => $idx,
                    'fila' => $fila,
                    'datos' => [
                        'id' => $id,
                        'evaluacionId' => self::campoAny($fila, $idx, ['id_evaluacion', 'evaluacion_id', 'evaluacion']),
                        'fecha' => trim($fecha . ($horaInicio !== '' ? ' ' . $horaInicio : '')),
                        'psicologo' => $prov['nombre'] ?? $psicologoKey,
                        'emailPsicologo' => $prov['email'] ?? '',
                        'cliente' => self::campoAny($fila, $idx, ['cliente', 'entidad', 'empresa']),
                        'sede' => $lugar['area_oficina'] ?? $idLugar,
                        'direccion' => $lugar['address'] ?? '',
                        'estado' => self::normalizarEstadoProg($estadoNombre),
                        'estadoTexto' => $estadoNombre !== '' ? $estadoNombre : self::normalizarEstadoProg($estadoNombre),
                    ],
                ];
            }
        }
        return null;
    }

    private function mapaClientesPorEvaluacion(): array
    {
        $empresas = [];
        $tablaEmp = $this->leerSeguro('Empresas');
        $idxEmp = self::indice($tablaEmp['encabezado']);
        foreach ($tablaEmp['filas'] as $f) {
            $nit = self::campo($f, $idxEmp, 'identificacion');
            if ($nit !== '') {
                $empresas[$nit] = self::campoAny($f, $idxEmp, ['commercial_name', 'company_name']) ?: $nit;
            }
        }
        $mapa = [];
        $tablaEv = $this->leerSeguro('Evaluaciones');
        $idxEv = self::indice($tablaEv['encabezado']);
        foreach ($tablaEv['filas'] as $f) {
            $id = self::campo($f, $idxEv, 'id');
            if ($id !== '') {
                $nit = self::campo($f, $idxEv, 'id_company');
                $mapa[$id] = $empresas[$nit] ?? self::campo($f, $idxEv, 'descripcion');
            }
        }
        return $mapa;
    }

    private function parametroIdPorEstado(array $palabras, string $porDefecto): string
    {
        foreach ($this->mapaParametros() as $id => $nombre) {
            $n = CoverageService::normalizarTexto($nombre);
            foreach ($palabras as $p) {
                if (str_contains($n, $p)) {
                    return (string)$id;
                }
            }
        }
        return $porDefecto;
    }

    private function mapaProveedores(): array
    {
        $tabla = $this->leerSeguro('Proveedores');
        $idx = self::indice($tabla['encabezado']);
        $mapa = [];
        foreach ($tabla['filas'] as $fila) {
            $tel = self::campo($fila, $idx, 'telefono');
            if ($tel !== '') {
                $mapa[$tel] = [
                    'nombre' => self::campo($fila, $idx, 'nombre'),
                    'email' => self::campo($fila, $idx, 'email'),
                ];
            }
        }
        return $mapa;
    }

    private function mapaLugares(): array
    {
        $tabla = $this->leerSeguro('Lugares');
        $idx = self::indice($tabla['encabezado']);
        $mapa = [];
        foreach ($tabla['filas'] as $fila) {
            $id = self::campo($fila, $idx, 'id');
            if ($id !== '') {
                $mapa[$id] = [
                    'area_oficina' => self::campo($fila, $idx, 'area_oficina'),
                    'address' => self::campo($fila, $idx, 'address'),
                ];
            }
        }
        return $mapa;
    }

    private function mapaParametros(): array
    {
        $tabla = $this->leerSeguro('Parametros');
        $idx = self::indice($tabla['encabezado']);
        $mapa = [];
        foreach ($tabla['filas'] as $fila) {
            $id = self::campo($fila, $idx, 'id');
            if ($id !== '') {
                $mapa[$id] = self::campo($fila, $idx, 'nombre');
            }
        }
        return $mapa;
    }

    private function conteoAsistenciasPorProgramacion(): array
    {
        $tabla = $this->leerSeguro('Asistencias');
        $idx = self::indice($tabla['encabezado']);
        $conteos = [];
        foreach ($tabla['filas'] as $fila) {
            $pid = self::campo($fila, $idx, 'id_programacion');
            if ($pid !== '') {
                $conteos[$pid] = ($conteos[$pid] ?? 0) + 1;
            }
        }
        return $conteos;
    }

    private function mapaEmpleados(): array
    {
        $tabla = $this->leerSeguro('Empleados');
        $idx = self::indice($tabla['encabezado']);
        $mapa = [];
        foreach ($tabla['filas'] as $fila) {
            $id = self::campo($fila, $idx, 'id');
            if ($id !== '') {
                $par = CoverageService::idEmpleado($id);
                $mapa[$id] = [
                    'cedula' => self::campo($fila, $idx, 'cedula'),
                    'nombre_completo' => self::campo($fila, $idx, 'nombre_completo'),
                    'desc_cargo' => self::campo($fila, $idx, 'desc_cargo'),
                    'forma' => self::campo($fila, $idx, 'forma'),
                    'evaluacion_id' => $par['evaluacion_id'] ?? self::campo($fila, $idx, 'evaluacion_id'),
                ];
            }
        }
        return $mapa;
    }

    private static function normalizarEstadoProg(string $valor): string
    {
        $t = CoverageService::normalizarTexto($valor);
        if ($t === '2' || str_contains($t, 'proceso')) return self::ESTADO_EN_PROCESO;
        if ($t === '3' || str_contains($t, 'cerrad') || str_contains($t, 'finaliz')) return self::ESTADO_CERRADA;
        return self::ESTADO_PENDIENTE;
    }

    private static function indice(array $encabezado): array
    {
        $idx = [];
        foreach ($encabezado as $pos => $nombre) {
            $k = CoverageService::normalizarTexto((string)$nombre);
            if ($k !== '' && !isset($idx[$k])) $idx[$k] = $pos;
        }
        return $idx;
    }

    private static function campo(array $fila, array $idx, string $col): string
    {
        $pos = $idx[$col] ?? null;
        return $pos === null ? '' : trim((string)($fila[$pos] ?? ''));
    }

    private static function campoAny(array $fila, array $idx, array $cols): string
    {
        foreach ($cols as $c) {
            $v = self::campo($fila, $idx, $c);
            if ($v !== '') return $v;
        }
        return '';
    }

    private static function poner(array &$fila, array $idx, string $col, string $valor): void
    {
        if (isset($idx[$col])) {
            $fila[$idx[$col]] = $valor;
        }
    }
}
