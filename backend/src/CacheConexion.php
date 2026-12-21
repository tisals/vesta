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

    /**
     * Lo ya leído en ESTE request (por pestaña).
     *
     * Un mismo request pide la misma pestaña varias veces (el `asignar` lee
     * `Empleados` dos veces y `Programaciones` tres): sin esto se decodificaba
     * de nuevo el JSON en cada lectura (1,4 MB y 15 ms por vuelta). Vive solo
     * lo que dura la instancia: una por request.
     *
     * @var array<string, array{encabezado: string[], filas: array<int, string[]>}>
     */
    private array $memoria = [];

    /**
     * Pestañas que NUNCA se escriben en disco. `login` trae la columna
     * `Contraseña` de la app vieja en texto plano: la auditoría la lee para
     * escribir, pero una copia en `storage/cache` no puede quedar. Se memoiza
     * solo lo que dura el request.
     */
    private const SIN_CACHE = ['login'];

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
        if (isset($this->memoria[$tab])) {
            return $this->memoria[$tab];
        }
        if (self::sinCache($tab)) {
            // Un snapshot viejo de esta pestaña pudo quedar de antes: se borra.
            foreach (glob($this->dir . '/' . self::slug($tab) . '-*.json') ?: [] as $archivo) {
                @unlink($archivo);
            }
            return $this->memoria[$tab] = $this->interna->leer($tab);
        }

        $slug = self::slug($tab);
        $archivo = $this->masReciente($slug);

        if ($archivo !== null && (time() - (int)filemtime($archivo)) < $this->ttl) {
            $json = json_decode((string)file_get_contents($archivo), true);
            if (is_array($json) && isset($json['encabezado'], $json['filas'])) {
                return $this->memoria[$tab] = ['encabezado' => $json['encabezado'], 'filas' => $json['filas']];
            }
        }

        $datos = $this->interna->leer($tab);
        $this->guardar($slug, $tab, $datos);
        return $this->memoria[$tab] = $datos;
    }

    /**
     * Borra los snapshots de la caché.
     *
     * Se usa cuando alguien agrega filas a la hoja y quiere verlas ya: sin
     * esto, el snapshot viejo (que vive TTL segundos) esconde lo nuevo y los
     * filtros de la PWA siguen mostrando los grupos de antes.
     *
     * Con `$tab` borra SOLO ese snapshot. Importa: al asignar un participante
     * se escribe en `Asistencias`, y purgar todo obligaba a releer del Google
     * `Empleados` (4.519 filas) para el siguiente searched: la búsqueda que
     * sigue a una asignación pasaba de 140 ms a 1,5 s.
     *
     * @return int cuántos snapshots se borraron.
     */
    public function purgar(?string $tab = null): int
    {
        if ($tab === null) {
            $this->memoria = [];
        } else {
            unset($this->memoria[$tab]);
        }
        $patron = $tab === null ? '*.json' : self::slug($tab) . '-*.json';
        $borrados = 0;
        foreach (glob($this->dir . '/' . $patron) ?: [] as $archivo) {
            if (@unlink($archivo)) {
                $borrados++;
            }
        }
        return $borrados;
    }

    /**
     * Agrega varias filas de una vez (un solo pedido) y actualiza la caché.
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
            if (!$this->snapshotConFilasAgregadas($tab, $filas)) {
                $this->purgar($tab);
            }
            return;
        }
        foreach ($filas as $fila) {
            $this->agregarFila($tab, $fila);
        }
    }

    /**
     * Actualiza varias filas de una vez (un solo pedido) y actualiza la caché.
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
            if (!$this->snapshotConFilasActualizadas($tab, $cambios)) {
                $this->purgar($tab);
            }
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
            /*
             * El snapshot se ACTUALIZA con la fila que acabamos de escribir:
             * releer 3.872 filas de Google para confirmar lo que ya sabemos
             * costaba casi un segundo por asignación. Si no se puede, se
             * purga y la próxima lectura va a la fuente, como siempre.
             */
            if (!$this->snapshotConFilaAgregada($tab, $fila)) {
                $this->purgar($tab);
            }
        }
    }

    /** @param string[] $fila */
    public function actualizarFila(string $tab, int $indiceFilaBase0, array $fila): void
    {
        if (method_exists($this->interna, 'actualizarFila')) {
            $this->interna->actualizarFila($tab, $indiceFilaBase0, $fila);
            if (!$this->snapshotConFilaActualizada($tab, $indiceFilaBase0, $fila)) {
                $this->purgar($tab);
            }
        }
    }

    public function eliminarFila(string $tab, int $indiceFilaBase0): void
    {
        if (method_exists($this->interna, 'eliminarFila')) {
            $this->interna->eliminarFila($tab, $indiceFilaBase0);
            /* Quitar una fila cambia los índices de las que vienen después:
             * acá sí se invalida. */
            $this->purgar($tab);
        }
    }

    /**
     * @param string[] $fila
     */
    private function snapshotConFilaAgregada(string $tab, array $fila): bool
    {
        return $this->snapshotConFilasAgregadas($tab, [$fila]);
    }

    /**
     * @param string[][] $filas
     */
    private function snapshotConFilasAgregadas(string $tab, array $filas): bool
    {
        if (self::sinCache($tab)) {
            if (isset($this->memoria[$tab])) {
                foreach ($filas as $fila) {
                    $this->memoria[$tab]['filas'][] = array_values($fila);
                }
            }
            return true;
        }
        $snapshot = $this->snapshotVivo($tab);
        if ($snapshot === null) {
            return false;
        }
        [$slug, $archivo, $encabezado, $existentes] = $snapshot;
        foreach ($filas as $fila) {
            $existentes[] = array_values($fila);
        }
        $this->escribirSnapshot($slug, $tab, $encabezado, $existentes, $archivo);
        $this->memoria[$tab] = ['encabezado' => $encabezado, 'filas' => $existentes];
        return true;
    }

    /**
     * @param string[] $fila
     */
    private function snapshotConFilaActualizada(string $tab, int $indice, array $fila): bool
    {
        return $this->snapshotConFilasActualizadas($tab, [['indice' => $indice, 'fila' => $fila]]);
    }

    /**
     * @param array<int, array{indice:int, fila:string[]}> $cambios
     */
    private function snapshotConFilasActualizadas(string $tab, array $cambios): bool
    {
        if (self::sinCache($tab)) {
            if (isset($this->memoria[$tab])) {
                foreach ($cambios as $cambio) {
                    $i = (int)$cambio['indice'];
                    if (isset($this->memoria[$tab]['filas'][$i])) {
                        $this->memoria[$tab]['filas'][$i] = array_values($cambio['fila']);
                    }
                }
            }
            return true;
        }
        $snapshot = $this->snapshotVivo($tab);
        if ($snapshot === null) {
            return false;
        }
        [$slug, $archivo, $encabezado, $filas] = $snapshot;
        foreach ($cambios as $cambio) {
            $i = (int)$cambio['indice'];
            if (!isset($filas[$i])) {
                return false;
            }
            $filas[$i] = array_values($cambio['fila']);
        }
        $this->escribirSnapshot($slug, $tab, $encabezado, $filas, $archivo);
        $this->memoria[$tab] = ['encabezado' => $encabezado, 'filas' => $filas];
        return true;
    }

    /**
     * El snapshot en disco de una pestaña, si está vivo.
     *
     * @return array{0:string, 1:string, 2:string[], 3:array<int, string[]>}|null
     */
    private function snapshotVivo(string $tab): ?array
    {
        $slug = self::slug($tab);
        $archivo = $this->masReciente($slug);
        if ($archivo === null || (time() - (int)filemtime($archivo)) >= $this->ttl) {
            /*
             * Un snapshot vencido no se "refresca" agregándole la fila nueva:
             * su contenido puede estar viejo por ediciones de otros y
             * escribir el archivo le daría otros TTL segundos de vida.
             */
            return null;
        }
        $json = json_decode((string)file_get_contents($archivo), true);
        if (!is_array($json) || !isset($json['encabezado'], $json['filas']) || !is_array($json['filas'])) {
            return null;
        }
        return [$slug, $archivo, $json['encabezado'], $json['filas']];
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
        $this->escribirSnapshot($slug, $tab, $datos['encabezado'] ?? [], $datos['filas'] ?? []);
    }

    /**
     * Escribe el snapshot de una pestaña.
     *
     * El archivo lleva la cantidad de filas en el nombre: si la hoja crece,
     * el snapshot nuevo convive con el viejo y el más reciente gana.
     *
     * @param string[] $encabezado
     * @param array<int, string[]> $filas
     */
    private function escribirSnapshot(string $slug, string $tab, array $encabezado, array $filas, ?string $anterior = null): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0777, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("No se pudo crear el directorio de caché: {$this->dir}");
        }
        $archivo = $this->dir . '/' . $slug . '-' . count($filas) . '.json';
        $json = json_encode([
            'tab' => $tab,
            'filas' => count($filas),
            'guardadoEn' => time(),
            'encabezado' => $encabezado,
            'filas' => $filas,
        ], JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \RuntimeException("No se pudo serializar el snapshot de '{$tab}'.");
        }
        file_put_contents($archivo, $json);
        /* El snapshot anterior ya no aplica (su conteo de filas no coincide). */
        if ($anterior !== null && $anterior !== $archivo) {
            @unlink($anterior);
        }
    }

    private static function sinCache(string $tab): bool
    {
        return in_array(strtolower(trim($tab)), self::SIN_CACHE, true);
    }

    private static function slug(string $tab): string
    {
        $slug = strtolower((string)preg_replace('/[^A-Za-z0-9]+/', '-', $tab));
        return trim($slug, '-') ?: 'tab';
    }
}
