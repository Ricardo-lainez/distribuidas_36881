<?php

namespace App\Exceptions;

class ColorOcupadoException extends RuletaException
{
    protected string $campo = 'color';

    public function __construct(string $mensaje = 'Ese color ya fue reservado por otro jugador.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
