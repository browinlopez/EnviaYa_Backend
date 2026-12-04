<?php

declare(strict_types=1);

namespace App\Support;

// `line_total` es cantidad × precio redondeado: lo pactado se cobra exacto ajustando el precio.
final class PrecioDeLaLinea
{
    private const PASOS = 50;

    // Hasta 10 g en una línea de gramos no se nota y deja cuadrar cualquier importe en pesos enteros.
    private const MILESIMAS = 10000;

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

    // Si ningún precio cuadra, correr la cantidad unas milésimas evita cobrar un centavo de más.
    /** @return array{0: float, 1: float} precio y cantidad */
    public static function pactado(float $importe, float $cantidad): array
    {
        $importe = round($importe, 2);

        for ($paso = 0; $paso <= self::MILESIMAS; $paso++) {
            foreach ($paso === 0 ? [0] : [-$paso, $paso] as $corrida) {
                $otra = round($cantidad + $corrida / 1000, 3);
                $precio = $otra > 0 ? self::cercano($importe, $otra) : null;

                if ($precio !== null) {
                    return [$precio, $otra];
                }
            }
        }

        return [self::unitario($importe, $cantidad), $cantidad];
    }

    private static function cercano(float $importe, float $cantidad): ?float
    {
        $base = round($importe / $cantidad, 4);

        foreach ([$base, $base + 0.0001, $base - 0.0001] as $precio) {
            if ($precio >= 0 && self::importe($precio, $cantidad) === $importe) {
                return round($precio, 4);
            }
        }

        return null;
    }

    public static function importe(float $precio, float $cantidad): float
    {
        return round(round($precio, 4) * round($cantidad, 3), 2);
    }
}
