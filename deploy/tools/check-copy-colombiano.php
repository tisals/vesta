<?php
/**
 * Gate de copy: la app habla español colombiano, sin voseo.
 *
 * La app la usan clientes en Colombia: un "Ingresá" o un "Volvé a autorizar"
 * en pantalla delata que el copy se escribió en rioplatense. Este gate falla
 * el deploy si aparece una forma de voseo en el código de la app.
 *
 *   php deploy/tools/check-copy-colombiano.php [raiz]
 *
 * Salida: 0 si no hay voseo, 1 si hay (con la lista de archivos y líneas).
 */
declare(strict_types=1);

$raiz = $argv[1] ?? dirname(__DIR__, 2) . '/backend';
$extensiones = ['php', 'mjs', 'js', 'html', 'md'];

/** Formas del voseo: imperativos con acento final y pronombres. */
const FORMAS = [
    // imperativos
    'volvé', 'poné', 'ingresá', 'revisá', 'copiá', 'probá', 'elegí', 'abrí', 'publicá',
    'usá', 'mirá', 'contame', 'anotá', 'comprobá', 'verificá', 'seleccioná', 'tocá',
    'presioná', 'arrancá', 'continuá', 'guardá', 'borrá', 'marcá', 'evitá', 'cargá',
    'descargá', 'subí', 'bajá', 'entrá', 'salí', 'cerrá', 'hacé', 'dejá', 'enviá',
    'confirmá', 'aceptá', 'cancelá', 'buscá', 'limpiá', 'necesitás', 'debés', 'podés',
    'querés', 'sabés', 'tenés', 'fijate', 'intentalo',
    // sustantivos y formas que solo existen en el voseo
    'vos', 'voseo', 'voseando',
];

$patron = '/\b(' . implode('|', array_map(static fn(string $f): string => preg_quote($f, '/'), FORMAS)) . ')\b/iu';

$hallazgos = [];
$iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS));
foreach ($iter as $archivo) {
    if (!$archivo->isFile()) {
        continue;
    }
    $ruta = str_replace('\\', '/', $archivo->getPathname());
    if (str_contains($ruta, '/vendor/') || str_contains($ruta, '/node_modules/')) {
        continue;
    }
    if (!in_array(strtolower($archivo->getExtension()), $extensiones, true)) {
        continue;
    }
    $lineas = file($ruta, FILE_IGNORE_NEW_LINES) ?: [];
    foreach ($lineas as $numero => $linea) {
        if (preg_match($patron, $linea, $m)) {
            $hallazgos[] = sprintf('%s:%d  %s', $ruta, $numero + 1, trim($linea));
        }
    }
}

if ($hallazgos === []) {
    echo "copy colombiano: OK (sin voseo en " . realpath($raiz) . ")\n";
    exit(0);
}

echo "copy colombiano: FALLA - hay voseo\n";
foreach ($hallazgos as $h) {
    echo '  ' . $h . "\n";
}
echo "La app es para Colombia: se usa 'tu' e imperativo (Ingresa, Vuelve, Pon, Copia...).\n";
exit(1);
