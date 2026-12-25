<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

// La tienda vende con inventario y la preorden pide un agotado o más de lo que hay.
class ProductoAgotado extends RuntimeException
{
    /** @param  array{product_id: int, disponible: float, message: string}  $falta */
    public function __construct(public readonly array $falta)
    {
        parent::__construct($falta['message']);
    }
}
