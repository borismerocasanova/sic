<?php

namespace App\Services;

/** Venta a crédito que necesita la autorización de un supervisor. */
class CreditoException extends \DomainException
{
    public function __construct(string $m)
    {
        parent::__construct($m, 409);
    }
}
