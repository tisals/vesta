<?php
/**
 * Datos de prueba con la MISMA forma que la hoja real (mismos encabezados),
 * para que la API y las pruebas corran sin credencial.
 *
 * Solo se usa con ASISTENCIA_FIXTURE=1 y la API lo declara en cada respuesta:
 * un dato de fixture que se confunda con uno real es peor que no tener dato.
 */

namespace App;

final class FixtureAdapter implements ConnectionLayer
{
    /** @var array<string, array{encabezado: string[], filas: array<int, string[]>}> */
    private array $tabs;

    private const ENC_EMPLEADOS = [
        'id', 'Cedula', 'Tipo_Doc', 'Nombre_completo', 'Nombre_1', 'Nombre_2', 'Apellido_1', 'Apellido_2',
        'Fecha_Ing', 'Desc_Cargo', 'Entidad', 'Area_1', 'Area_2', 'Area_3', 'Area_4', 'Region', 'Ciudad',
        'Forma', 'Observaciones', 'evaluacion_id', 'Correo_Corporativo', 'Fecha_evaluacion', 'Foto',
        'created_at', 'updated_at', 'Tel', 'Sede', 'Estado',
    ];

    private const ENC_ASISTENCIAS = [
        'id', 'Id_empleado', 'datetime', 'forma_aplicada', 'Observaciones', 'Id_programacion',
        'tipo_asistencia', 'estado', 'Lista_asistencia', 'Diligencia', 'motivo', 'firma', 'created_at',
    ];

    private const ENC_CIUDADES = [
        'cod_municipio', 'Municipio', 'Tipo_municipio', 'Cod_departamento', 'Departamento',
        'Longitud', 'Latitud', 'created_at', 'updated_at',
    ];

    private const ENC_EVALUACIONES = [
        'id', 'Medicion', 'id_company', 'anno', 'descripcion', 'Estado', 'created_at', 'updated_at',
        'Psicologo Lider',
    ];

    private const ENC_EMPRESAS = [
        'identificacion', 'tipo_identificacion', 'Company_name', 'company_Type', 'address',
        'Commercial_Name', 'Ciudad', 'count_employees', 'Estado', 'Email', 'Phone', 'created_at', 'updated_at',
    ];

    private const ENC_PARAMETROS = ['id', 'nombre', 'campo', 'habilitado', 'created_at', 'updated_at'];

    private const ENC_RESULTADOS = [
        'Descripcion', 'Numero de participantes Forma A', 'Numero de participantes Forma B',
        'Maestra', 'Grupo Ocupacional', 'Cobertura',
    ];

    public function __construct()
    {
        $this->tabs = [
            'Evaluaciones' => [
                'encabezado' => self::ENC_EVALUACIONES,
                'filas' => [[
                    'FIXTURE1', 'BRP', '900000001', '2026', 'BRP - FIXTURE (datos de prueba)', '7',
                    '01/01/2026 8:00:00', '01/01/2026 8:00:00', '',
                ]],
            ],
            'Empleados' => ['encabezado' => self::ENC_EMPLEADOS, 'filas' => $this->empleados()],
            'Asistencias' => ['encabezado' => self::ENC_ASISTENCIAS, 'filas' => $this->asistencias()],
            'Ciudades' => ['encabezado' => self::ENC_CIUDADES, 'filas' => $this->ciudades()],
            'Empresas' => [
                'encabezado' => self::ENC_EMPRESAS,
                'filas' => [[
                    '900000001', '14', 'EMPRESA DE PRUEBA S.A.S', '18', 'Calle 0 # 0-00', 'PRUEBA',
                    '11001', '', '1', '', '', '01/01/2026 8:00:00', '01/01/2026 8:00:00',
                ]],
            ],
            'Parametros' => ['encabezado' => self::ENC_PARAMETROS, 'filas' => $this->parametros()],
            'resultados' => ['encabezado' => self::ENC_RESULTADOS, 'filas' => $this->resultados()],
        ];
    }

    public function nombre(): string
    {
        return 'fixture';
    }

    public function tabs(): array
    {
        return array_keys($this->tabs);
    }

    public function leer(string $tab): array
    {
        if (!isset($this->tabs[$tab])) {
            throw new \RuntimeException(
                "La pestaña '{$tab}' no existe. Disponibles: " . implode(', ', $this->tabs())
            );
        }
        return $this->tabs[$tab];
    }

    /** 12 empleados: 10 activos y 2 inactivos. */
    private function empleados(): array
    {
        $filas = [];
        $base = [
            ['1001', 'Dirección Comercial', 'Ventas', 'Bogotá', '11001', 'A', 'ASESOR COMERCIAL', '1'],
            ['1002', 'Dirección Comercial', 'Ventas', 'Bogotá', 'BOGOTA', 'B', 'ASESOR COMERCIAL', '1'],
            ['1003', 'Dirección Comercial', 'Ventas', 'Antioquia', '5001', 'A', 'ANALISTA COMERCIAL', '1'],
            ['1004', 'Dirección Operativa', 'Ventas', 'Antioquia', '5001', 'B', 'SUPERVISOR', '1'],
            ['1005', 'Dirección Operativa', 'Operaciones', 'Atlántico', '8001', 'A', 'OPERARIO', '1'],
            ['1006', 'Dirección Operativa', 'Operaciones', 'Atlántico', '8001', 'B', 'OPERARIO', '1'],
            ['1007', 'Dirección Operativa', 'Operaciones', '', '', 'A', 'OPERARIO', '1'],
            ['1008', 'Dirección Comercial', 'Ventas', 'Bogotá', '11001', 'B', 'ASESOR COMERCIAL', '1'],
            ['1009', 'Dirección Comercial', 'Ventas', 'Antioquia', '5001', 'A', 'ANALISTA COMERCIAL', '1'],
            ['1010', 'Dirección Operativa', 'Operaciones', 'Bogotá', '11001', 'B', 'SUPERVISOR', '1'],
            ['1011', 'Dirección Comercial', 'Ventas', 'Bogotá', '11001', 'A', 'ASESOR COMERCIAL', '2'],
            ['1012', 'Dirección Operativa', 'Operaciones', 'Atlántico', '8001', 'B', 'OPERARIO', '2'],
        ];
        foreach ($base as [$cedula, $area1, $area2, $region, $ciudad, $forma, $cargo, $estado]) {
            $filas[] = [
                'FIXTURE1-' . $cedula,
                $cedula,
                '16',
                'PERSONA DE PRUEBA ' . $cedula,
                'PERSONA', '', 'PRUEBA', '',
                '1/1/2020',
                $cargo,
                'EMPRESA DE PRUEBA S.A.S',
                $area1,
                $area2,
                '',
                '',
                $region,
                $ciudad,
                $forma,
                '',
                'FIXTURE1',
                'prueba' . $cedula . '@ejemplo.com',
                '01/02/2026 8:00:00',
                '',
                '01/02/2026 8:00:00',
                '01/02/2026 8:00:00',
                '3000000' . $cedula,
                'SEDE ' . ($cedula % 2 === 0 ? '1' : '2'),
                $estado,
            ];
        }
        return $filas;
    }

    /** 7 empleados activos distintos con estado 20, más los casos que no cuentan. */
    private function asistencias(): array
    {
        $filas = [];
        $dias = ['01/02/2026 8:00', '02/02/2026 8:00', '03/02/2026 8:00'];
        $activos = ['1001', '1002', '1003', '1004', '1005', '1006', '1007'];
        foreach ($activos as $i => $cedula) {
            $filas[] = [
                'f' . $i, 'FIXTURE1-' . $cedula, $dias[$i % 3], ($i % 2 === 0) ? 'A' : 'B', '',
                'p' . ($i % 2), '23', '20', '', 'TRUE', '', '', '01/02/2026 9:00',
            ];
        }
        // Duplicado del mismo día: no infla el conteo distinto.
        $filas[] = ['fdup', 'FIXTURE1-1001', '01/02/2026 8:00', 'A', '', 'p0', '23', '20', '', 'TRUE', '', '', '01/02/2026 9:05'];
        // No aplicó: no cuenta como asistencia.
        $filas[] = ['fna', 'FIXTURE1-1008', '03/02/2026 8:00', 'B', '', 'p1', '23', '21', '', 'FALSE', '', '', '01/02/2026 9:10'];
        // De un empleado inactivo: no entra en la cobertura.
        $filas[] = ['fin', 'FIXTURE1-1011', '03/02/2026 8:00', 'A', '', 'p0', '23', '20', '', 'TRUE', '', '', '01/02/2026 9:15'];
        return $filas;
    }

    private function ciudades(): array
    {
        return [
            ['5001', 'MEDELLÍN', 'Municipio', '5', 'ANTIOQUIA', '-755', '62', '01/01/2026 8:00:00', '01/01/2026 8:00:00'],
            ['8001', 'BARRANQUILLA', 'Municipio', '8', 'ATLÁNTICO', '-748', '109', '01/01/2026 8:00:00', '01/01/2026 8:00:00'],
            ['11001', 'BOGOTÁ. D.C.', 'Municipio', '11', 'BOGOTÁ. D.C.', '-741', '46', '01/01/2026 8:00:00', '01/01/2026 8:00:00'],
        ];
    }

    private function parametros(): array
    {
        $base = '01/01/2026 8:00';
        return [
            ['1', 'Activo', 'Estado', 'Y', $base, $base],
            ['2', 'Inactivo', 'Estado', 'Y', $base, $base],
            ['20', 'Aplicó', 'Estado_asistencia', 'Y', $base, $base],
            ['21', 'No Aplicó', 'Estado_asistencia', 'Y', $base, $base],
            ['6', 'Pendiente', 'Estado_transaccional', 'Y', $base, $base],
            ['7', 'En proceso', 'Estado_transaccional', 'Y', $base, $base],
            ['9', 'Finalizado', 'Estado_transaccional', 'Y', $base, $base],
        ];
    }

    private function resultados(): array
    {
        return [
            ['General', '4', '6', '', 'Entidad', ''],
            ['Dirección Comercial', '2', '2', '', 'Area_1', ''],
            ['Dirección Operativa', '2', '4', '', 'Area_1', ''],
        ];
    }
}
