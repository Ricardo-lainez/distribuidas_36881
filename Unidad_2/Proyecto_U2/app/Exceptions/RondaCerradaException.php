<?php

namespace App\Exceptions;

class RondaCerradaException extends RuletaException
{
    protected string $campo = 'apuesta';

    public function __construct(string $mensaje = 'El tiempo de apuestas terminó o la ronda no es válida.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
