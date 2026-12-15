<?php

namespace App\Exceptions;

class SaldoInsuficienteException extends RuletaException
{
    protected string $campo = 'saldo';

    public function __construct(string $mensaje = 'No tienes saldo suficiente para participar.', ?string $campo = null)
    {
        parent::__construct($mensaje, $campo);
    }
}
