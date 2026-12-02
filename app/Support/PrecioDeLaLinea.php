<?php

declare(strict_types=1);

namespace App\Support;

// `line_total` es cantidad × precio redondeado: lo pactado se cobra exacto ajustando el precio.
final class PrecioDeLaLinea
{
    private const PASOS = 50;

    // El precio de 4 decimales más cercano con el que la línea suma justo lo pactado.
    public static function unitario(float $importe, float $cantidad): float
    {
        $importe = round($importe, 2);

        if ($cantidad <= 0) {
            return 0.0;
        }

        $base = round($importe / $cantidad, 4);

        for ($i = 0; $i <= self::PASOS; $i++) {
            foreach ([$base + $i / 10000, $base - $i / 10000] as $precio) {
                if ($precio >= 0 && round(round($precio, 4) * $cantidad, 2) === $importe) {
                    return round($precio, 4);
                }
            }
        }

        return $base;
    }

    public static function importe(float $precio, float $cantidad): float
    {
        return round(round($precio, 4) * round($cantidad, 3), 2);
    }
}
