<?php
/**
 * Catalogo de fotos.
 *
 * The review table has to SHOW the photo. An operator deciding whether a form
 * was read correctly needs the paper in front of them, not a number.
 *
 * The id the pipeline uses (img-36) is not a file name: it is the position of
 * the photo in the sorted set. images.manifest.json maps id -> prepared file,
 * and prep.ps1 writes a sidecar next to each prepared file with the ORIGINAL
 * name, because the sanitised name cannot be reversed ("(1)" suffixes).
 */

namespace App;

class CatalogoFotos
{
    private array $porId = [];

    public function __construct(string $benchDir)
    {
        $manifest = $benchDir . '/images.manifest.json';
        if (!file_exists($manifest)) {
            return;
        }
        $m = json_decode((string)file_get_contents($manifest), true);
        foreach ($m['imagenes'] ?? [] as $img) {
            $stem = pathinfo($img['file'], PATHINFO_FILENAME);
            $sidecar = $benchDir . '/prepped/' . $stem . '.src.txt';
            $original = file_exists($sidecar) ? trim((string)file_get_contents($sidecar)) : $img['file'];
            $this->porId[$img['id']] = [
                'id' => $img['id'],
                'preparada' => $benchDir . '/prepped/' . $img['file'],
                'original' => $original,
            ];
        }
    }

    public function archivo(string $id): ?array
    {
        return $this->porId[$id] ?? null;
    }

    /** Serve the prepared photo (readable) with the original name as a hint. */
    public function servir(string $id): void
    {
        $f = $this->archivo($id);
        if (!$f || !file_exists($f['preparada'])) {
            http_response_code(404);
            echo 'foto no encontrada';
            return;
        }
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize($f['preparada']));
        header('Cache-Control: private, max-age=3600');
        readfile($f['preparada']);
    }
}
