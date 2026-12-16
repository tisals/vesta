<?php
/**
 * Alcance — qué clientes puede ver un usuario.
 *
 * La cadena, con el CRM como dueño del alcance:
 *
 *   `entidad_usuario` → `entidad.identificacion` (NIT) → `Empresas.identificacion`
 *   (hoja) → `id_company` de la evaluación → filtro de la API.
 *
 * La hoja tiene una pestaña `Empresas` que ES el registro de clientes: sus
 * NIT son exactamente los `id_company` de las evaluaciones. No hace falta una
 * lista escrita a mano: el registro sale de los datos.
 *
 * El NIT se compara normalizado: el CRM lo guarda a veces con dígito de
 * verificación y a veces sin él (`9019405708` = Aval Valor Compartido en la
 * hoja; en `clientes_facturacion.json` coexisten `8300138028` y `830013802`).
 * Primero el NIT exacto y, si no hay match, los 9 primeros dígitos.
 *
 * Fail closed: sin allowlist no se ve nada. Y lo que no empareja se REPORTA
 * (son datos que faltan, no un error que se pueda tragarse).
 */

namespace App;

final class Alcance
{
    /**
     * NIT comparable: solo dígitos y, si son 10, el último es el dígito de
     * verificación y no cuenta.
     */
    public static function nitNormalizado(?string $nit): string
    {
        $digitos = (string)preg_replace('/\D/', '', (string)$nit);
        if ($digitos === '') {
            return '';
        }
        return strlen($digitos) === 10 ? substr($digitos, 0, 9) : $digitos;
    }

    /**
     * Registro de clientes desde la pestaña `Empresas`.
     *
     * @return array<string, array{nit:string, nombre:string, comercial:string}> nit normalizado → cliente
     */
    public static function registro(ConnectionLayer $conexion): array
    {
        try {
            $tabla = $conexion->leer('Empresas');
        } catch (\Throwable) {
            return [];
        }

        $normalizados = array_map([CoverageService::class, 'normalizarTexto'], $tabla['encabezado'] ?? []);
        $colNit = self::columna($normalizados, ['identificacion', 'nit', 'identificacion de la empresa']);
        $colNombre = self::columna($normalizados, ['company_name', 'company name', 'nombre de la empresa', 'razon social']);
        $colComercial = self::columna($normalizados, ['commercial_name', 'commercial name', 'nombre comercial']);

        $registro = [];
        foreach ($tabla['filas'] ?? [] as $fila) {
            $nit = trim((string)($colNit === null ? '' : ($fila[$colNit] ?? '')));
            $clave = self::nitNormalizado($nit);
            if ($clave === '' || isset($registro[$clave])) {
                continue;
            }
            $registro[$clave] = [
                'nit' => $nit,
                'nombre' => trim((string)($colNombre === null ? '' : ($fila[$colNombre] ?? ''))),
                'comercial' => trim((string)($colComercial === null ? '' : ($fila[$colComercial] ?? ''))),
            ];
        }

        return $registro;
    }

    /**
     * Cruza los NITs del usuario (del CRM) con el registro de clientes.
     *
     * @param array<int,string> $nits
     * @return array{permitidos:array<int,string>, sin_cliente:array<int,string>, sin_crm:array<int,string>}
     */
    public static function resolver(ConnectionLayer $conexion, array $nits): array
    {
        $registro = self::registro($conexion);

        $permitidos = [];
        $sinCliente = [];
        $emparejados = [];

        foreach ($nits as $nit) {
            $clave = self::nitNormalizado($nit);
            if ($clave === '') {
                continue;
            }
            if (!isset($registro[$clave])) {
                if (!in_array($nit, $sinCliente, true)) {
                    $sinCliente[] = $nit;
                }
                continue;
            }
            /* El permitido es el NIT de la hoja: es el que compara con id_company. */
            $permitido = $registro[$clave]['nit'];
            if (!in_array($permitido, $permitidos, true)) {
                $permitidos[] = $permitido;
            }
            $emparejados[$clave] = true;
        }

        $sinCrm = [];
        foreach ($registro as $clave => $cliente) {
            if (!isset($emparejados[$clave])) {
                $sinCrm[] = $cliente['nit'];
            }
        }

        return [
            'permitidos' => $permitidos,
            'sin_cliente' => $sinCliente,
            'sin_crm' => $sinCrm,
        ];
    }

    /** El NIT (`id_company`) de una evaluación, o null si no existe. */
    public static function nitDeEvaluacion(ConnectionLayer $conexion, string $evaluacion): ?string
    {
        $evaluacion = trim($evaluacion);
        if ($evaluacion === '') {
            return null;
        }

        try {
            $tabla = $conexion->leer('Evaluaciones');
        } catch (\Throwable) {
            return null;
        }

        $normalizados = array_map([CoverageService::class, 'normalizarTexto'], $tabla['encabezado'] ?? []);
        $colId = self::columna($normalizados, ['id']);
        $colCompany = self::columna($normalizados, ['id_company', 'company', 'empresa']);

        if ($colId === null || $colCompany === null) {
            return null;
        }

        foreach ($tabla['filas'] ?? [] as $fila) {
            if (trim((string)($fila[$colId] ?? '')) !== $evaluacion) {
                continue;
            }
            $nit = trim((string)($fila[$colCompany] ?? ''));
            return $nit === '' ? null : $nit;
        }

        return null;
    }

    /**
     * ¿El usuario puede ver esta evaluación?
     *
     * @param array<int,string> $permitidos NITs permitidos (los de la hoja).
     */
    public static function puedeVer(ConnectionLayer $conexion, string $evaluacion, array $permitidos): bool
    {
        if ($permitidos === []) {
            return false;
        }
        $nit = self::nitDeEvaluacion($conexion, $evaluacion);
        if ($nit === null) {
            return false;
        }
        $clave = self::nitNormalizado($nit);
        foreach ($permitidos as $permitido) {
            if (self::nitNormalizado($permitido) === $clave) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string[] $normalizados
     * @param string[] $nombres
     */
    private static function columna(array $normalizados, array $nombres): ?int
    {
        foreach ($nombres as $nombre) {
            foreach ($normalizados as $posicion => $encabezado) {
                if ($encabezado === $nombre) {
                    return $posicion;
                }
            }
        }
        return null;
    }
}
