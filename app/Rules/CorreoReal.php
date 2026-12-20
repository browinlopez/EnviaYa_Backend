<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\CorreoParaBold;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

// Un correo mal escrito (sin .com, «.test») deja a la persona sin poder pagar en línea después.
class CorreoReal implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value !== null && $value !== '' && ! CorreoParaBold::valido((string) $value)) {
            $fail('Revisa el correo: «'.trim((string) $value).'» no parece un correo real (por ejemplo, nombre@gmail.com).');
        }
    }
}
