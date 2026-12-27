<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use RuntimeException;

// El borrador era de otro día y se anuló: lo anotado ahí no cuadraría con lo vendido después.
final class ConteoVencido extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Ese conteo era de otro día y se anuló. Empieza uno nuevo.');
    }
}
