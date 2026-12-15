<?php

namespace App\Exceptions;

class SalaLlenaException extends RuletaException
{
    protected string $campo = 'sala';

    public function __construct(string $mensaje = 'La sala está llena. Tu saldo se conserva; vuelve cuando haya espacio.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
