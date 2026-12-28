<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

// `usar_saldo_a_favor`: true usa lo que alcance; un monto, hasta ahí; false o nada, no lo usa.
class SaldoAUsar implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || is_bool($value)) {
            return;
        }

        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 100000000) {
            $fail('El saldo a favor a usar es un valor en pesos, o true para usar todo lo que alcance.');
        }
    }
}
