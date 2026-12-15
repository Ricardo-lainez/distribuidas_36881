<?php

namespace App\Exceptions;

class SalaNoEncontradaException extends RuletaException
{
    protected string $campo = 'codigo';

    public function __construct(string $mensaje = 'No existe una sala con ese código.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
