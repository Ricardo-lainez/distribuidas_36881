<?php

namespace App\Exceptions;

class UnColorPorRondaException extends RuletaException
{
    protected string $campo = 'color';

    public function __construct(string $mensaje = 'Solo puedes elegir un color por ronda en esta ruleta.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
