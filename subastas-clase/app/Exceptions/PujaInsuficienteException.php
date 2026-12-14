<?php

namespace App\Exceptions;

class PujaInsuficienteException extends PujaException
{
    public function __construct(int $precioActual)
    {
        parent::__construct("La puja debe superar {$precioActual}");
    }
}

