<?php

namespace App\Exceptions;

class ColorInvalidoException extends RuletaException
{
    protected string $campo = 'color';

    public function __construct(string $mensaje = 'Selecciona un color válido.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
