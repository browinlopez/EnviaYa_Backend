<?php

declare(strict_types=1);

namespace App\Support;

final class Texto
{
    // U+0336 en cada carácter: la app pinta texto plano y así se lee tachado sin actualizarla.
    public static function tachado(string $texto): string
    {
        return implode('', array_map(fn (string $c) => $c."\u{0336}", mb_str_split($texto)));
    }
}
