<?php
/**
 * CruceWriter — writes the cruce into the spreadsheet.
 *
 * Two tabs:
 *   Cruce     one row per programacion, with the idProgramacion that ties it
 *             back to the master. This is the view the operator consults.
 *   Correcciones  the rows the operator changed in the review table.
 *
 * Both are written with the same valueInputOption as the rest of the stack
 * (RAW), and both are preceded by a header row, so the tab can be filtered
 * and sorted without any further work.
 */

namespace App;

use Google\Service\Sheets;

class CruceWriter
{
    private Sheets $sheets;
    private string $spreadsheetId;

    public function __construct(Sheets $sheets, string $spreadsheetId)
    {
        $this->sheets = $sheets;
        $this->spreadsheetId = $spreadsheetId;
    }

    public static function fromEnv(GoogleClientFactory $factory): self
    {
        $client = $factory->client();
        $id = $_ENV['GOOGLE_SHEET_REGISTRO_ID'] ?? null;
        if (!$id) {
            throw new \RuntimeException('Falta GOOGLE_SHEET_REGISTRO_ID');
        }
        return new self(new Sheets($client), $id);
    }

    /** The sheet id is the long string between /d/ and /edit. */
    private function tabId(string $name): ?string
    {
        $meta = $this->sheets->spreadsheets()->get($this->spreadsheetId);
        foreach ($meta->getSheets() as $s) {
            $p = $s->getProperties();
            if ($p->getTitle() === $name) {
                return (string)$p->getSheetId();
            }
        }
        return null;
    }

    /** Create the tab if it is not there yet. */
    public function ensureTab(string $name, array $header): string
    {
        $existing = $this->tabId($name);
        if ($existing !== null) {
            return $existing;
        }
        $body = new \Google\Service\Sheets\Request([
            'properties' => ['title' => $name],
        ]);
        $res = $this->sheets->spreadsheets()->batchUpdate($this->spreadsheetId, [
            'requests' => ['addSheet' => $body],
        ]);
        $added = $res->getReplies()[0]->getAddSheet()->getProperties();
        $this->sheets->spreadsheets()->values()->update(
            $this->spreadsheetId,
            "'" . $name . "'!A1",
            ['valueInputOption' => 'RAW', 'body' => ['values' => [$header]]]
        );
        return (string)$added->getSheetId();
    }

    /**
     * Replace the whole tab. The cruce is a snapshot, not an append: a stale
     * row is worse than no row, because it looks like data.
     */
    public function replace(string $tab, array $header, array $rows): void
    {
        $this->ensureTab($tab, $header);
        $values = array_merge([$header], $rows);
        $this->sheets->spreadsheets()->values()->update(
            $this->spreadsheetId,
            "'" . $tab . "'!A1",
            ['valueInputOption' => 'RAW', 'body' => ['values' => $values]]
        );
    }

    public function append(string $tab, array $rows): void
    {
        if (!$rows) {
            return;
        }
        $this->sheets->spreadsheets()->values()->append(
            $this->spreadsheetId,
            "'" . $tab . "'!A1",
            ['valueInputOption' => 'RAW', 'insertDataOption' => 'INSERT_ROWS', 'body' => ['values' => $rows]]
        );
    }

    public function spreadsheetId(): string
    {
        return $this->spreadsheetId;
    }
}
