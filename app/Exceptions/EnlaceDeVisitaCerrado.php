<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

// La web muestra un mensaje distinto por motivo; un enlace que no existe es un 404 aparte.
final class EnlaceDeVisitaCerrado extends RuntimeException
{
    public function __construct(public readonly string $motivo, string $mensaje, public readonly int $estado = 410)
    {
        parent::__construct($mensaje);
    }
}
