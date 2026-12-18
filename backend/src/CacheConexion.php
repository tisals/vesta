<?php
/**
 * Caché de snapshots de pestaña en disco.
 *
 * La clave es la pestaña + la cantidad de filas del snapshot, así un cambio de
 * tamaño no pisa una entrada vieja sin volver a leer. El TTL (60 s por defecto)
 * acota lo viejo que puede quedar un dato.
 *
 * No se cachea el resultado de un cálculo, solo la lectura cruda: si mañana una
 * fórmula cambia, el snapshot viejo sigue siendo válido.
 */

namespace App;

final class CacheConexion implements ConnectionLayer
{
    private ?array $tabs = null;

    public function __construct(
        private ConnectionLayer $interna,
        private string $dir,
        private int $ttl = 60
    ) {
    }

    public function nombre(): string
    {
        return $this->interna->nombre();
    }

    public function tabs(): array
    {
        if ($this->tabs === null) {
            $this->tabs = $this->interna->tabs();
        }
        return $this->tabs;
    }

    public function leer(string $tab): array
    {
        $slug = self::slug($tab);
        $archivo = $this->masReciente($slug);

        if ($archivo !== null && (time() - (int)filemtime($archivo)) < $this->ttl) {
            $json = json_decode((string)file_get_contents($archivo), true);
            if (is_array($json) && isset($json['encabezado'], $json['filas'])) {
                return ['encabezado' => $json['encabezado'], 'filas' => $json['filas']];
            }
        }

        $datos = $this->interna->leer($tab);
        $this->guardar($slug, $tab, $datos);
        return $datos;
    }

    /**
     * Borra los snapshots de la caché.
     *
     * Se usa cuando alguien agrega filas a la hoja y quiere verlas ya: sin
     * esto, el snapshot viejo (que vive TTL segundos) esconde lo nuevo y los
     * filtros de la PWA siguen mostrando los grupos de antes.
     *
     * @return int cuántos snapshots se borraron.
     */
    public function purgar(): int
    {
        $borrados = 0;
        foreach (glob($this->dir . '/*.json') ?: [] as $archivo) {
            if (@unlink($archivo)) {
                $borrados++;
            }
        }
        return $borrados;
    }

    /**
     * Agrega varias filas de una vez (un solo pedido) y purga la caché.
     *
     * @param string[][] $filas
     */
    public function agregarFilas(string $tab, array $filas): void
    {
        if (!$filas) {
            return;
        }
        if (method_exists($this->interna, 'agregarFilas')) {
            $this->interna->agregarFilas($tab, $filas);
            $this->purgar();
            return;
        }
        foreach ($filas as $fila) {
            $this->agregarFila($tab, $fila);
        }
    }

    /**
     * Actualiza varias filas de una vez (un solo pedido) y purga la caché.
     *
     * @param array<int, array{indice:int, fila:string[]}> $cambios
     */
    public function actualizarFilas(string $tab, array $cambios): void
    {
        if (!$cambios) {
            return;
        }
        if (method_exists($this->interna, 'actualizarFilas')) {
            $this->interna->actualizarFilas($tab, $cambios);
            $this->purgar();
            return;
        }
        foreach ($cambios as $cambio) {
            $this->actualizarFila($tab, (int)$cambio['indice'], $cambio['fila']);
        }
    }

    /** @param string[] $fila */
    public function agregarFila(string $tab, array $fila): void
    {
        if (method_exists($this->interna, 'agregarFila')) {
            $this->interna->agregarFila($tab, $fila);
            $this->purgar();
        }
    }

    /** @param string[] $fila */
    public function actualizarFila(string $tab, int $indiceFilaBase0, array $fila): void
    {
        if (method_exists($this->interna, 'actualizarFila')) {
            $this->interna->actualizarFila($tab, $indiceFilaBase0, $fila);
            $this->purgar();
        }
    }

    public function eliminarFila(string $tab, int $indiceFilaBase0): void
    {
        if (method_exists($this->interna, 'eliminarFila')) {
            $this->interna->eliminarFila($tab, $indiceFilaBase0);
            $this->purgar();
        }
    }

    private function masReciente(string $slug): ?string
    {
        $archivos = glob($this->dir . '/' . $slug . '-*.json') ?: [];
        $masNuevo = null;
        $masReciente = -1;
        foreach ($archivos as $archivo) {
            $mtime = (int)filemtime($archivo);
            if ($mtime > $masReciente) {
                $masReciente = $mtime;
                $masNuevo = $archivo;
            }
        }
        return $masNuevo;
    }

    private function guardar(string $slug, string $tab, array $datos): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0777, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("No se pudo crear el directorio de caché: {$this->dir}");
        }
        $filas = $datos['filas'] ?? [];
        $archivo = $this->dir . '/' . $slug . '-' . count($filas) . '.json';
        $json = json_encode([
            'tab' => $tab,
            'filas' => count($filas),
            'guardadoEn' => time(),
            'encabezado' => $datos['encabezado'] ?? [],
            'filas' => $filas,
        ], JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException("No se pudo serializar el snapshot de '{$tab}'.");
        }
        file_put_contents($archivo, $json);
    }

    private static function slug(string $tab): string
    {
        $slug = strtolower((string)preg_replace('/[^A-Za-z0-9]+/', '-', $tab));
        return trim($slug, '-') ?: 'tab';
    }
}
