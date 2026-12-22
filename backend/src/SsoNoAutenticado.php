<?php
/**
 * SsoNoAutenticado — la ruta pide sesión y no la hay.
 *
 * Lleva la URL a la que hay que mandar al usuario (el portal de entrada) para
 * que la respuesta diga dónde volver a empezar, no solo que falta algo.
 */

namespace App;

final class SsoNoAutenticado extends \RuntimeException
{
    public function __construct(private string $loginUrl)
    {
        parent::__construct('No autenticado.');
    }

    public function loginUrl(): string
    {
        return $this->loginUrl;
    }
}
