<?php
/**
 * Codificacion — reparacion del texto doble-codificado que trae el Sheet.
 *
 * La hoja tiene valores que fueron codificados dos veces: "DirecciÃ³n General"
 * en vez de "Dirección General". No es un problema de la API de Google (el
 * JSON llega correcto: la celda contiene los caracteres "Ã³") ni del lector
 * (no toca bytes): el texto esta mal en la hoja, en 296 celdas de Empleados.
 *
 * Sin repararlo, los filtros de la PWA muestran "DirecciÃ³n" y dos grupos que
 * son el mismo se cuentan como dos.
 *
 *   php tests/php/codificacion.test.php
 */

declare(strict_types=1);

require_once __DIR__ . '/harness.php';

use App\Codificacion;

Prueba::grupo('repara el doble UTF-8');

Prueba::igual(
    'Dirección General',
    Codificacion::reparar('DirecciÃ³n General'),
    '"DirecciÃ³n General" vuelve a ser "Dirección General"'
);
Prueba::igual(
    'Gestión Corporativa',
    Codificacion::reparar('GestiÃ³n Corporativa'),
    'también con la "ó" pegada a una consonante'
);
Prueba::igual(
    'Acción',
    Codificacion::reparar('AcciÃ³n'),
    'y con tilde aguda'
);

Prueba::grupo('no toca el texto que ya está bien');

Prueba::igual(
    'Innovación',
    Codificacion::reparar('Innovación'),
    'el texto correcto queda igual'
);
Prueba::igual(
    'Vicepresidencia de Desarrollo de Negocios e Innovación',
    Codificacion::reparar('Vicepresidencia de Desarrollo de Negocios e Innovación'),
    'una etiqueta entera correcta queda intacta'
);
Prueba::igual('Sin acentos', Codificacion::reparar('Sin acentos'), 'texto plano');
Prueba::igual('', Codificacion::reparar(''), 'cadena vacía');
Prueba::igual('1234', Codificacion::reparar('1234'), 'números');

Prueba::grupo('nunca inventa ni corrompe');

Prueba::igual(
    'Ã',
    Codificacion::reparar('Ã'),
    'un "Ã" suelto no se repara: la reconstrucción no sería UTF-8 válido'
);
Prueba::igual(
    'é',
    Codificacion::reparar('Ã©'),
    '"Ã©" sí es un mojibake real de "é"'
);
Prueba::igual(
    'AvVillas × Nota',
    Codificacion::reparar('AvVillas Ã— Nota'),
    '"Ã—" es el mojibake de "×" y se repara'
);
Prueba::igual(
    'DirecciÃ³n 😀',
    Codificacion::reparar('DirecciÃ³n 😀'),
    'si el valor tiene un carácter que no existe en Latin-1, se deja como estaba'
);

Prueba::cerrar();
