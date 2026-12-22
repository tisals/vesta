<?php
/**
 * Arnés mínimo de pruebas para el backend de Asistencia.
 *
 * No hay PHPUnit en este módulo (composer.json solo trae google/apiclient y
 * phpdotenv), así que las pruebas son scripts PHP planos con asserts y un
 * resumen al final. Cada archivo de prueba se corre solo:
 *
 *   php tests/php/cobertura.test.php
 *
 * Salida: una línea por assert y un resumen. Código de salida 1 si algo falló.
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);

spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\')) {
        $p = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (file_exists($p)) {
            require_once $p;
        }
    }
});

/*
 * Las dependencias reales (google/apiclient, phpdotenv) hacen falta para
 * construir el SheetAdapter de verdad: sin el autoloader, la constante
 * Google\Service\Sheets::SPREADSHEETS ni siquiera existe.
 */
$autoload = $root . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

final class Prueba
{
    public static int $ok = 0;
    /** @var string[] */
    public static array $fallos = [];
    public static string $grupo = '';

    public static function grupo(string $nombre): void
    {
        self::$grupo = $nombre;
        echo PHP_EOL . '== ' . $nombre . PHP_EOL;
    }

    public static function afirmar(bool $condicion, string $mensaje): void
    {
        if ($condicion) {
            self::$ok++;
            echo '  ok    ' . $mensaje . PHP_EOL;
            return;
        }
        self::$fallos[] = self::$grupo . ' · ' . $mensaje;
        echo '  FALLA ' . $mensaje . PHP_EOL;
    }

    public static function igual($esperado, $actual, string $mensaje): void
    {
        $ok = ($esperado === $actual);
        if (!$ok) {
            $mensaje .= ' (esperado ' . var_export($esperado, true) . ', actual ' . var_export($actual, true) . ')';
        }
        self::afirmar($ok, $mensaje);
    }

    public static function nulo($actual, string $mensaje): void
    {
        self::afirmar($actual === null, $mensaje . ' (actual ' . var_export($actual, true) . ')');
    }

    public static function cerca(float $esperado, $actual, float $tolerancia, string $mensaje): void
    {
        $ok = is_numeric($actual) && abs(((float)$actual) - $esperado) <= $tolerancia;
        self::afirmar($ok, $mensaje . ' (esperado ~' . $esperado . ', actual ' . var_export($actual, true) . ')');
    }

    public static function contiene(string $aguja, string $pajar, string $mensaje): void
    {
        self::afirmar(str_contains($pajar, $aguja), $mensaje);
    }

    public static function cerrar(): void
    {
        echo PHP_EOL . '--- ' . self::$ok . ' ok, ' . count(self::$fallos) . ' fallas ---' . PHP_EOL;
        if (self::$fallos) {
            foreach (self::$fallos as $f) {
                echo '  * ' . $f . PHP_EOL;
            }
            exit(1);
        }
        exit(0);
    }
}

/**
 * Conexión en memoria con la MISMA forma que devuelve la API de Sheets:
 * la primera fila es el encabezado y las siguientes son datos, con celdas
 * vacías representadas como cadena vacía.
 */
final class ConexionEnMemoria implements \App\ConnectionLayer
{
    /**
     * Las pestañas del fixture.
     *
     * Es pública a propósito: una prueba necesita poblar una pestaña DESPUÉS
     * de crear la conexión (la tabulación, por ejemplo). Con la propiedad
     * privada, `$con->tablas['x']['filas'] = [...]` fallaba en silencio y la
     * prueba无从 a generar un no-op que después se.erraba al servicio.
     *
     * @var array<string, array{encabezado: string[], filas: array<int, string[]>}>
     */
    public array $tablas;

    public function __construct(array $tabs)
    {
        $this->tablas = $tabs;
    }

    public function nombre(): string
    {
        return 'memoria';
    }

    public function tabs(): array
    {
        return array_keys($this->tablas);
    }

    public function leer(string $tab): array
    {
        if (!isset($this->tablas[$tab])) {
            throw new \RuntimeException("La pestaña '{$tab}' no existe. Disponibles: " . implode(', ', $this->tabs()));
        }
        return $this->tablas[$tab];
    }

    /** @param string[] $fila */
    public function agregarFila(string $tab, array $fila): void
    {
        if (!isset($this->tablas[$tab])) {
            throw new \RuntimeException("La pestaña '{$tab}' no existe.");
        }
        $this->tablas[$tab]['filas'][] = array_values($fila);
    }

    /** @param string[] $fila */
    public function actualizarFila(string $tab, int $indiceFilaBase0, array $fila): void
    {
        if (!isset($this->tablas[$tab])) {
            throw new \RuntimeException("La pestaña '{$tab}' no existe.");
        }
        $this->tablas[$tab]['filas'][$indiceFilaBase0] = array_values($fila);
    }

    /**
     * Escritura por lotes (una sola llamada), como hace SheetAdapter.
     *
     * @param string[] $filas
     */
    public function agregarFilas(string $tab, array $filas): void
    {
        foreach ($filas as $fila) {
            $this->agregarFila($tab, $fila);
        }
    }

    /** @param array<int, array{indice:int, fila:string[]}> $cambios */
    public function actualizarFilas(string $tab, array $cambios): void
    {
        foreach ($cambios as $cambio) {
            $this->actualizarFila($tab, (int)$cambio['indice'], $cambio['fila']);
        }
    }
}
