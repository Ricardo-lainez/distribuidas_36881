<?php

namespace App\Exceptions;

class ApuestaNoEncontradaException extends RuletaException
{
    protected string $campo = 'apuesta';

    public function __construct(string $mensaje = 'Esa apuesta ya no existe o no es tuya.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
