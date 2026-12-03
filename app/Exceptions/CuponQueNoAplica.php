<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

// Hereda de RuntimeException para que el `catch` que ya tenía `store` la siga atrapando.
class CuponQueNoAplica extends RuntimeException
{
    public function __construct(string $mensaje, public readonly int $estado = 422)
    {
        parent::__construct($mensaje);
    }
}
