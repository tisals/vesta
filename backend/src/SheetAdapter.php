<?php
/**
 * SheetAdapter — la implementación de ConnectionLayer que habla con Google
 * Sheets, vía el GoogleClientFactory que ya existe en el módulo.
 *
 * Dos decisiones que el documento de feature fija:
 *
 *   - Las pestañas se resuelven por NOMBRE con spreadsheets()->get(), el mismo
 *     criterio que CruceWriter::tabId(). Nunca por gid: el gid cambia cuando
 *     alguien borra y recrea una pestaña.
 *   - Se lee con valueRenderOption=FORMATTED_VALUE, que es lo que devuelve la
 *     hoja tal como se ve (fechas dd/mm/yyyy hh:mm, números con su formato).
 *     El servicio normaliza después.
 *
 * El cliente de Google se construye recién al leer: construir el adapter no
 * puede fallar por falta de credencial, así el resto de la app sigue viva.
 */

namespace App;

use Google\Service\Sheets;

final class SheetAdapter implements ConnectionLayer
{
    private ?Sheets $sheets = null;

    /** @var string[]|null */
    private ?array $tabs = null;

    public function __construct(
        private GoogleClientFactory $factory,
        private string $spreadsheetId
    ) {
    }

    public function nombre(): string
    {
        return 'sheet';
    }

    public function tabs(): array
    {
        if ($this->tabs !== null) {
            return $this->tabs;
        }
        $this->exigirId();

        $meta = $this->servicio()->spreadsheets->get($this->spreadsheetId);
        $titulos = [];
        foreach ($meta->getSheets() as $hoja) {
            $titulos[] = (string)$hoja->getProperties()->getTitle();
        }
        return $this->tabs = $titulos;
    }

    public function leer(string $tab): array
    {
        $this->exigirId();

        /* El nombre va entre comillas simples; una comilla interna se duplica. */
        $rango = "'" . str_replace("'", "''", $tab) . "'";
        try {
            $respuesta = $this->servicio()->spreadsheets_values->get(
                $this->spreadsheetId,
                $rango,
                ['valueRenderOption' => 'FORMATTED_VALUE']
            );
        } catch (\Throwable $e) {
            /*
             * Sin pedido de metadatos antes de leer: `spreadsheets.get()` para
             * validar la pestaña costaba ~220 ms en CADA lectura fría, además
             * del values.get. Google ya contesta que la pestaña no existe;
             * recién en ese error se consulta la lista para el mensaje.
             */
            $titulos = null;
            try {
                $titulos = $this->tabs();
            } catch (\Throwable) {
                $titulos = null;
            }
            if ($titulos !== null && !in_array($tab, $titulos, true)) {
                throw new \RuntimeException(
                    "La pestaña '{$tab}' no existe en la hoja. Disponibles: " . implode(', ', $titulos),
                    0,
                    $e
                );
            }
            throw $e;
        }

        $valores = $respuesta->getValues() ?: [];
        if (!$valores) {
            return ['encabezado' => [], 'filas' => []];
        }

        $encabezado = array_map([self::class, 'texto'], (array)array_shift($valores));
        $ancho = count($encabezado);
        $filas = [];
        foreach ($valores as $fila) {
            $fila = array_map([self::class, 'texto'], (array)$fila);
            /* La API recorta las celdas vacías del final: se rellena hasta el ancho del encabezado. */
            if (count($fila) < $ancho) {
                $fila = array_pad($fila, $ancho, '');
            }
            $filas[] = $fila;
        }

        return ['encabezado' => $encabezado, 'filas' => $filas];
    }

    /** @param string[] $fila */
    public function agregarFila(string $tab, array $fila): void
    {
        $this->exigirId();
        $rango = "'" . str_replace("'", "''", $tab) . "'";
        $body = new \Google\Service\Sheets\ValueRange(['values' => [array_values($fila)]]);
        $this->servicio()->spreadsheets_values->append(
            $this->spreadsheetId,
            $rango,
            $body,
            ['valueInputOption' => 'USER_ENTERED', 'insertDataOption' => 'INSERT_ROWS']
        );
    }

    /**
     * Agrega varias filas de una vez: un solo pedido a la API.
     *
     * El cruce de tabulación puede escribir cientos de filas. Pedirlas de a
     * una (con una pausa entre cada una, como hace el script de consola)
     * revienta el tiempo máximo de un request HTTP; por lote, la misma
     * operación entra en el quota de escrituras por minuto.
     *
     * @param string[][] $filas
     */
    public function agregarFilas(string $tab, array $filas): void
    {
        if (!$filas) {
            return;
        }
        $this->exigirId();
        $rango = "'" . str_replace("'", "''", $tab) . "'";
        $body = new \Google\Service\Sheets\ValueRange([
            'values' => array_values(array_map(
                static fn(array $fila) => array_values($fila),
                $filas
            )),
        ]);
        $this->servicio()->spreadsheets_values->append(
            $this->spreadsheetId,
            $rango,
            $body,
            ['valueInputOption' => 'USER_ENTERED', 'insertDataOption' => 'INSERT_ROWS']
        );
    }

    /**
     * Actualiza varias filas de una vez: un solo batchUpdate.
     *
     * @param array<int, array{indice:int, fila:string[]}> $cambios
     */
    public function actualizarFilas(string $tab, array $cambios): void
    {
        if (!$cambios) {
            return;
        }
        $this->exigirId();
        $nombre = "'" . str_replace("'", "''", $tab) . "'";
        $data = [];
        foreach ($cambios as $cambio) {
            $numFilaSheet = (int)$cambio['indice'] + 2; // 1 = encabezado
            $data[] = new \Google\Service\Sheets\ValueRange([
                'range' => $nombre . '!A' . $numFilaSheet,
                'values' => [array_values((array)$cambio['fila'])],
            ]);
        }
        $body = new \Google\Service\Sheets\BatchUpdateValuesRequest([
            'valueInputOption' => 'USER_ENTERED',
            'data' => $data,
        ]);
        $this->servicio()->spreadsheets_values->batchUpdate($this->spreadsheetId, $body);
    }

    /**
     * @param int $indiceFilaBase0 índice de la fila de datos (0 = primera fila después del encabezado)
     * @param string[] $fila
     */
    public function actualizarFila(string $tab, int $indiceFilaBase0, array $fila): void
    {
        $this->exigirId();
        $numFilaSheet = $indiceFilaBase0 + 2; // 1 = encabezado
        $rango = "'" . str_replace("'", "''", $tab) . "'!A{$numFilaSheet}";
        $body = new \Google\Service\Sheets\ValueRange(['values' => [array_values($fila)]]);
        $this->servicio()->spreadsheets_values->update(
            $this->spreadsheetId,
            $rango,
            $body,
            ['valueInputOption' => 'USER_ENTERED']
        );
    }

    /**
     * Elimina una fila física de la pestaña (0 = primera fila después del encabezado).
     */
    public function eliminarFila(string $tab, int $indiceFilaBase0): void
    {
        $this->exigirId();
        $sheetId = $this->sheetIdPorNombre($tab);
        $numFilaBase0 = $indiceFilaBase0 + 1; // 0 = encabezado
        $req = new \Google\Service\Sheets\BatchUpdateSpreadsheetRequest([
            'requests' => [[
                'deleteDimension' => [
                    'range' => [
                        'sheetId' => $sheetId,
                        'dimension' => 'ROWS',
                        'startIndex' => $numFilaBase0,
                        'endIndex' => $numFilaBase0 + 1,
                    ],
                ],
            ]],
        ]);
        $this->servicio()->spreadsheets->batchUpdate($this->spreadsheetId, $req);
    }

    private function sheetIdPorNombre(string $tab): int
    {
        $spreadsheet = $this->servicio()->spreadsheets->get($this->spreadsheetId);
        foreach ($spreadsheet->getSheets() as $hoja) {
            $props = $hoja->getProperties();
            if ($props && $props->getTitle() === $tab) {
                return (int)$props->getSheetId();
            }
        }
        throw new \RuntimeException("No se encontró el sheetId para la pestaña '{$tab}'.");
    }

    private function servicio(): Sheets
    {
        if ($this->sheets === null) {
            $this->sheets = new Sheets($this->factory->client());
        }
        return $this->sheets;
    }

    private function exigirId(): void
    {
        if ($this->spreadsheetId === '') {
            throw new \RuntimeException('Falta GOOGLE_SHEET_MAESTRA_ID en el entorno: no se puede leer la hoja.');
        }
    }

    private static function texto($celda): string
    {
        if ($celda === null || is_array($celda) || is_object($celda)) {
            return '';
        }
        /*
         * La hoja guarda parte del texto doble-codificado ("DirecciÃ³n"). Se
         * repara acá, en el único lugar por donde pasa toda celda, para que
         * ni los filtros ni las comparaciones de grupo repitan el problema.
         */
        return Codificacion::reparar((string)$celda);
    }
}
