<?php

namespace App\Exceptions;

class SubastaCerradaException extends PujaException
{
    public function __construct()
    {
        parent::__construct('La subasta ya está cerrada');
    }
}
