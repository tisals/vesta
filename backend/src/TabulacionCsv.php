<?php
/**
 * TabulacionCsv — lee el CSV de tabulación y arma el mapa cédula → dato.
 *
 * El CSV lo publica la tabulación (Google Sheets exportado a CSV). Las
 * columnas se buscan por NOMBRE normalizado, nunca por posición: el archivo
 * cambia de orden y de mayúsculas cada vez que lo regeneran.
 *
 * Columnas que se leen (las que usa el cruce de siempre):
 *
 *   Cedula                 con qué se cruza contra Empleados
 *   FECHA                  la fecha de la evaluación
 *   Encuesta               forma A o B
 *   Observacion de aplicacion / Notas   "aplicó" / "no aplicó" / "no diligenció"
 *   Cruce con retirados    la persona está retirada: queda inactiva
 *
 * Lo que no viene NO se inventa: una fecha vacía es fecha vacía, y una fila
 * sin cédula, o sin fecha y sin retiro, no informa nada y se descarta.
 */

namespace App;

final class TabulacionCsv
{
    /** Columnas que el cruce necesita, en el orden en que se leen. */
    private const COL_CEDULA = 'cedula';
    private const COL_FECHA = 'fecha';
    private const COL_ENCUESTA = 'encuesta';
    private const COL_OBSERVACION = 'observacion de aplicacion';
    private const COL_NOTAS = 'notas';
    private const COL_RETIRADO = 'cruce con retirados';

    /**
     * Parsea el CSV: encabezado + filas, con el mismo formato que devuelve
     * la API de Sheets (la primera fila es el encabezado).
     *
     * @return array{encabezado: string[], filas: array<int, string[]>}
     */
    public static function parsear(string $csv): array
    {
        $csv = ltrim($csv, "\xEF\xBB\xBF");
        if (trim($csv) === '') {
            throw new \RuntimeException('La hoja de tabulación vino vacía.');
        }
        if (str_starts_with(ltrim($csv), '<')) {
            throw new \RuntimeException(
                'La hoja de tabulación no devolvió un CSV (vino HTML): revisa que esté publicada '
                . 'o compartida con el enlace.'
            );
        }

        $delimitador = self::detectarDelimitador($csv);
        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            throw new \RuntimeException('No se pudo preparar el CSV en memoria.');
        }
        fwrite($fh, $csv);
        rewind($fh);

        $encabezado = [];
        $filas = [];
        while (($fila = fgetcsv($fh, 0, $delimitador, '"', '')) !== false) {
            if ($fila === [null] || $fila === []) {
                continue; // línea en blanco
            }
            $fila = array_map(
                static fn($celda) => Codificacion::reparar(trim((string)$celda)),
                $fila
            );
            if (!$encabezado) {
                $encabezado = $fila;
                continue;
            }
            if (count($fila) < count($encabezado)) {
                /* La API recorta las vacías del final: se rellena hasta el ancho. */
                $fila = array_pad($fila, count($encabezado), '');
            }
            $filas[] = $fila;
        }
        fclose($fh);

        if (!$encabezado) {
            throw new \RuntimeException('La hoja de tabulación no tiene encabezado.');
        }

        return ['encabezado' => $encabezado, 'filas' => $filas];
    }

    /**
     * Arma el mapa cédula → dato de tabulación.
     *
     * @param array{encabezado: string[], filas: array<int, string[]>} $tabla
     * @return array<string, array{fecha:string, forma:string, obs:string, noAplico:bool, retirado:bool}>
     */
    public static function tabulados(array $tabla): array
    {
        $encabezado = $tabla['encabezado'] ?? [];
        $idx = self::indice($encabezado);
        if (!isset($idx[self::COL_CEDULA])) {
            throw new \RuntimeException(
                'La hoja de tabulación no tiene la columna "Cedula". Columnas que trae: '
                . (implode(', ', $encabezado) ?: 'ninguna')
            );
        }

        $tabulados = [];
        foreach ($tabla['filas'] ?? [] as $fila) {
            $cc = self::soloDigitos(self::campo($fila, $idx, self::COL_CEDULA));
            if ($cc === '') {
                continue;
            }

            $fechaRaw = self::campo($fila, $idx, self::COL_FECHA);
            $obsRaw = self::campo($fila, $idx, self::COL_OBSERVACION);
            $notasRaw = self::campo($fila, $idx, self::COL_NOTAS);
            $retiradoRaw = self::campo($fila, $idx, self::COL_RETIRADO);

            if ($fechaRaw === '' && $retiradoRaw === '') {
                /* Ni fecha ni retiro: la fila no dice nada. */
                continue;
            }

            $textoEstado = CoverageService::normalizarTexto($notasRaw . ' ' . $obsRaw);
            $noAplico = str_contains($textoEstado, 'no aplic') || str_contains($textoEstado, 'no diligenc');

            $tabulados[$cc] = [
                'fecha' => self::fechaEspADdmmyyyy($fechaRaw),
                'forma' => strtoupper(self::campo($fila, $idx, self::COL_ENCUESTA)),
                'obs' => $obsRaw !== '' ? $obsRaw : $notasRaw,
                'noAplico' => $noAplico,
                'retirado' => $retiradoRaw !== '',
            ];
        }

        return $tabulados;
    }

    /** Solo dígitos: la cédula viene con puntos, guiones o como número. */
    public static function soloDigitos(string $valor): string
    {
        return (string)preg_replace('/\D+/', '', $valor);
    }

    /** '15-dic-25' o '15-dic-2025' → '15/12/2025'. Lo demás queda como viene. */
    public static function fechaEspADdmmyyyy(string $valor): string
    {
        $v = trim($valor);
        if ($v === '') {
            return '';
        }
        $meses = [
            'ene' => '01', 'feb' => '02', 'mar' => '03', 'abr' => '04',
            'may' => '05', 'jun' => '06', 'jul' => '07', 'ago' => '08',
            'sep' => '09', 'oct' => '10', 'nov' => '11', 'dic' => '12',
        ];
        if (preg_match('/^(\d{1,2})[\/-]([a-zA-Z]{3})[\/-](\d{2,4})$/', $v, $m) === 1) {
            $mes = $meses[strtolower($m[2])] ?? '01';
            $anio = strlen($m[3]) === 2 ? '20' . $m[3] : $m[3];
            return sprintf('%02d/%s/%s', (int)$m[1], $mes, $anio);
        }
        return $v;
    }

    /** @return array<string, int> nombre normalizado → posición */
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
    private static function campo(array $fila, array $idx, string $columna): string
    {
        $pos = $idx[$columna] ?? null;
        return $pos === null ? '' : trim((string)($fila[$pos] ?? ''));
    }

    /**
     * El delimitador se deduce del encabezado: coma (export de Google),
     * punto y coma (Excel en español) o tabulador.
     */
    private static function detectarDelimitador(string $csv): string
    {
        foreach (explode("\n", $csv) as $linea) {
            $linea = trim($linea);
            if ($linea === '') {
                continue;
            }
            $mejor = ',';
            $maximo = 0;
            foreach ([',', ';', "\t"] as $delimitador) {
                $campos = str_getcsv($linea, $delimitador);
                if (count($campos) > $maximo) {
                    $maximo = count($campos);
                    $mejor = $delimitador;
                }
            }
            return $mejor;
        }
        return ',';
    }
}
