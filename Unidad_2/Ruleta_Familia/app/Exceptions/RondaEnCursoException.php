<?php

namespace App\Exceptions;

class RondaEnCursoException extends RuletaException
{
    protected string $campo = 'sala';

    public function __construct(string $mensaje = 'Ya existe una ronda en curso.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
