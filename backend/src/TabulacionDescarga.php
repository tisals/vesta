<?php
/**
 * TabulacionDescarga — baja el CSV de la hoja de tabulación.
 *
 * El administrador pega el id de la hoja (o la URL de la hoja, o el id de una
 * publicación "Publicar en la web") y el módulo se encarga del resto:
 *
 *   1. CSV por HTTP: la forma más simple y la que funciona con una hoja
 *      publicada o compartida con el enlace. Si el libro tiene varias
 *      pestañas y la de tabulación no es la primera, el administrador puede
 *      indicar el gid.
 *   2. API de Sheets: si la hoja no se puede bajar por HTTP (es privada, pero
 *      la credencial del módulo tiene acceso), se lee con la API y se elige la
 *      pestaña cuyo encabezado parece de tabulación (tiene Cédula).
 *
 * Si ninguna de las dos funciona, el error dice qué revisar: no se adivina ni
 * se devuelve un CSV vacío.
 */

namespace App;

use Google\Service\Sheets;

final class TabulacionDescarga
{
    /** Tamaño máximo del CSV: una tabulación de BRP pesa megabytes, no gigas. */
    private const MAX_BYTES = 32 * 1024 * 1024;

    /**
     * Saca el id de la hoja y el gid de lo que pegó el administrador.
     *
     * Acepta: el id pelado, la URL de la hoja (`/spreadsheets/d/<id>/edit`) y
     * la URL de una publicación (`/spreadsheets/d/e/<id>/pubhtml`).
     *
     * @return array{id: string, gid: string}
     */
    public static function interpretar(string $entrada): array
    {
        $texto = trim($entrada);
        $id = '';
        $gid = '';

        if (preg_match('#/spreadsheets/d/e/([A-Za-z0-9_-]+)#', $texto, $m) === 1) {
            $id = $m[1];
        } elseif (preg_match('#/spreadsheets/d/([A-Za-z0-9_-]+)#', $texto, $m) === 1) {
            $id = $m[1];
        } else {
            $id = $texto;
        }

        /*
         * El gid puede venir en la query (?gid=) o en el fragmento (#gid=).
         * Cuando vienen los dos, gana el fragmento: es el de la pestaña que
         * el administrador tenía abierta.
         */
        if (preg_match('~#gid=(\d+)~', $texto, $m) === 1) {
            $gid = $m[1];
        } elseif (preg_match('~\?gid=(\d+)~', $texto, $m) === 1) {
            $gid = $m[1];
        }

        if ($id === '' || preg_match('/^[A-Za-z0-9_-]{5,}$/', $id) !== 1) {
            throw new \RuntimeException(
                'El id de la hoja de tabulación no es válido. Copiá el id largo de la URL '
                . '(https://docs.google.com/spreadsheets/d/<ID>/edit).'
            );
        }

        return ['id' => $id, 'gid' => $gid];
    }

    /**
     * URL de exportación CSV de una hoja.
     *
     * Las publicaciones ("Publicar en la web") tienen su propio prefijo
     * (`2PACX-`) y su propia ruta de exportación.
     */
    public static function urlCsv(string $id, string $gid = ''): string
    {
        if (str_starts_with($id, '2PACX-')) {
            $url = 'https://docs.google.com/spreadsheets/d/e/' . rawurlencode($id) . '/pub?output=csv&single=true';
        } else {
            $url = 'https://docs.google.com/spreadsheets/d/' . rawurlencode($id) . '/export?format=csv';
        }
        if ($gid !== '') {
            $url .= '&gid=' . rawurlencode($gid);
        }
        return $url;
    }

    /**
     * Baja el CSV de la hoja de tabulación.
     *
     * @param string $entrada  id o URL de la hoja
     * @param string $gid      gid de la pestaña (opcional)
     * @return string          el CSV crudo
     */
    public static function descargar(string $entrada, string $gid = '', ?GoogleClientFactory $factory = null): string
    {
        $partes = self::interpretar($entrada);
        $id = $partes['id'];
        $gid = trim($gid) !== '' ? trim($gid) : $partes['gid'];

        $errorHttp = null;
        try {
            $csv = self::descargarHttp(self::urlCsv($id, $gid));
            if (trim($csv) !== '') {
                return $csv;
            }
            $errorHttp = 'la hoja respondió vacío';
        } catch (\Throwable $e) {
            $errorHttp = $e->getMessage();
        }

        if ($factory !== null) {
            try {
                return self::leerConApi($id, $gid, $factory);
            } catch (\Throwable $e) {
                $errorHttp .= ' | con la API: ' . $e->getMessage();
            }
        }

        throw new \RuntimeException(
            'No se pudo leer la hoja de tabulación (' . $errorHttp . '). Publicá la hoja en la web '
            . 'o compartila con el enlace, y revisá que el id sea el de la hoja de tabulación.'
        );
    }

    /** Descarga por HTTP (curl si está; si no, streams). */
    private static function descargarHttp(string $url): string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new \RuntimeException('no se pudo iniciar la descarga');
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_USERAGENT => 'Vesta-Asistencia/1.0',
            ]);
            $respuesta = curl_exec($ch);
            $codigo = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($respuesta === false) {
                throw new \RuntimeException('error de red: ' . $error);
            }
            if ($codigo < 200 || $codigo >= 300) {
                throw new \RuntimeException('Google respondió HTTP ' . $codigo);
            }
            return (string)$respuesta;
        }

        $contexto = stream_context_create([
            'http' => [
                'timeout' => 30,
                'ignore_errors' => true,
                'user_agent' => 'Vesta-Asistencia/1.0',
            ],
        ]);
        $respuesta = @file_get_contents($url, false, $contexto);
        if ($respuesta === false) {
            throw new \RuntimeException('no se pudo descargar la hoja');
        }
        return (string)$respuesta;
    }

    /**
     * Lee la hoja con la API de Sheets y arma el CSV de la pestaña de
     * tabulación (la primera cuyo encabezado tiene Cédula).
     */
    private static function leerConApi(string $id, string $gid, GoogleClientFactory $factory): string
    {
        $sheets = new Sheets($factory->client());
        $meta = $sheets->spreadsheets->get($id);

        $pestanas = [];
        foreach ($meta->getSheets() as $hoja) {
            $props = $hoja->getProperties();
            if ($props === null) {
                continue;
            }
            $pestanas[] = [
                'titulo' => (string)$props->getTitle(),
                'sheetId' => (string)$props->getSheetId(),
            ];
        }
        if (!$pestanas) {
            throw new \RuntimeException('la hoja no tiene pestañas');
        }

        $elegida = null;
        if ($gid !== '') {
            foreach ($pestanas as $pestana) {
                if ($pestana['sheetId'] === $gid) {
                    $elegida = $pestana;
                    break;
                }
            }
        }

        if ($elegida === null) {
            foreach ($pestanas as $pestana) {
                $encabezado = self::encabezadoDe($sheets, $id, $pestana['titulo']);
                if (self::pareceTabulacion($encabezado)) {
                    $elegida = $pestana;
                    break;
                }
            }
        }
        if ($elegida === null) {
            $elegida = $pestanas[0];
        }

        $valores = $sheets->spreadsheets_values->get(
            $id,
            "'" . str_replace("'", "''", $elegida['titulo']) . "'",
            ['valueRenderOption' => 'FORMATTED_VALUE']
        )->getValues() ?: [];
        if (!$valores) {
            throw new \RuntimeException("la pestaña '{$elegida['titulo']}' está vacía");
        }

        return self::aCsv($valores);
    }

    /** @return string[] la primera fila de la pestaña */
    private static function encabezadoDe(Sheets $sheets, string $id, string $titulo): array
    {
        try {
            $rango = "'" . str_replace("'", "''", $titulo) . "'!A1:AZ1";
            $valores = $sheets->spreadsheets_values->get(
                $id,
                $rango,
                ['valueRenderOption' => 'FORMATTED_VALUE']
            )->getValues() ?: [];
        } catch (\Throwable) {
            return [];
        }
        if (!$valores) {
            return [];
        }
        return array_map(
            static fn($celda) => is_scalar($celda) ? (string)$celda : '',
            (array)$valores[0]
        );
    }

    /** @param string[] $encabezado */
    private static function pareceTabulacion(array $encabezado): bool
    {
        $idx = [];
        foreach ($encabezado as $pos => $nombre) {
            $k = CoverageService::normalizarTexto((string)$nombre);
            if ($k !== '' && !isset($idx[$k])) {
                $idx[$k] = $pos;
            }
        }
        if (!isset($idx['cedula'])) {
            return false;
        }
        return isset($idx['fecha']) || isset($idx['notas']) || isset($idx['cruce con retirados']);
    }

    /** @param array<int, array<int, mixed>> $valores */
    private static function aCsv(array $valores): string
    {
        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            throw new \RuntimeException('no se pudo preparar el CSV en memoria');
        }
        foreach ($valores as $fila) {
            fputcsv($fh, array_map(
                static fn($celda) => is_scalar($celda) ? (string)$celda : '',
                (array)$fila
            ), ',', '"', '');
        }
        rewind($fh);
        $csv = (string)stream_get_contents($fh);
        fclose($fh);
        return $csv;
    }
}
