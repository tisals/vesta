<?php
/**
 * Crea el zip del bundle de Vesta.
 *
 * Se ejecuta DENTRO del container: el montaje de Windows sobre el daemon
 * (gRPC-FUSE) no aguanta 67k archivos pequenos, y `vendor/` de google/apiclient
 * son exactamente eso. Armar el zip en el fs del container y escribir UN solo
 * archivo al host es la unica forma rapida.
 *
 * Uso: php make-zip.php <salida.zip> <directorio origen>
 */

$salida = $argv[1] ?? null;
$origen = rtrim($argv[2] ?? '', '/');

if ($salida === null || $origen === '' || ! is_dir($origen)) {
    fwrite(STDERR, "Uso: php make-zip.php <salida.zip> <directorio>\n");
    exit(1);
}

$zip = new ZipArchive();
if ($zip->open($salida, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "No se pudo abrir el zip: {$salida}\n");
    exit(1);
}

$base = realpath($origen);
$archivos = 0;

$iter = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);

foreach ($iter as $item) {
    $ruta = $item->getPathname();
    $rel = ltrim(substr($ruta, strlen($base)), '/');

    if ($item->isDir()) {
        $zip->addEmptyDir($rel);
        continue;
    }

    $zip->addFile($ruta, $rel);
    $archivos++;
}

$zip->close();

printf(
    "  zip: %s (%d archivos, %s MB)\n",
    $salida,
    $archivos,
    number_format(filesize($salida) / 1024 / 1024, 1)
);
