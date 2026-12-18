<?php
/**
 * AccesoDenegado — el actor existe (tiene sesión) pero no puede operar sobre
 * el recurso pedido. El código de la excepción es el HTTP que la ruta devuelve
 * (403 para permiso, 404 cuando el recurso no existe).
 */

namespace App;

final class AccesoDenegado extends \RuntimeException
{
}
