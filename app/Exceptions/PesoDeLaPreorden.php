<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

// La tienda pesó mal o no pesó lo que va al peso: se le dice qué producto y por qué.
class PesoDeLaPreorden extends RuntimeException
{
    public function __construct(public readonly string $motivo, string $mensaje)
    {
        parent::__construct($mensaje);
    }
}
