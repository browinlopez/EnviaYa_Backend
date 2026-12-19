<?php

declare(strict_types=1);

namespace App\Support;

// Bold contesta «COP (Colombian Pesos)» y el pedido guarda «COP»: se comparan las tres letras.
final class Moneda
{
    public static function codigo(string $moneda): string
    {
        return preg_match('/[A-Za-z]{3}/', $moneda, $m) === 1 ? strtoupper($m[0]) : strtoupper(trim($moneda));
    }
}
