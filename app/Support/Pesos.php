<?php

declare(strict_types=1);

namespace App\Support;

// Decisión del dueño (2026-12-23): lo que paga el cliente va al 100 más cercano; la comisión no.
final class Pesos
{
    // La mitad sube: $1.150 → $1.200. El round(…, 2) evita que 1149,9999 de coma flotante baje.
    public static function alCien(float $valor): int
    {
        return (int) (round(round($valor, 2) / 100, 0, PHP_ROUND_HALF_UP) * 100);
    }

    // Por unidades se redondea el precio y luego la línea: $1.190 × 3 se cobra $3.600, no $3.570.
    public static function linea(float $precio, float $cantidad): int
    {
        return self::alCien(self::alCien($precio) * $cantidad);
    }

    // Como lo lee el cliente en el chat: $4.200, con punto de miles y sin centavos.
    public static function texto(float $valor): string
    {
        return '$'.number_format($valor, 0, ',', '.');
    }

    // Se redondea lo que queda por pagar y el descuento es la resta: los dos redondos y nunca en 50.
    public static function rebaja(float $base, float $bruto): int
    {
        $base = self::alCien($base);

        return max(0, $base - self::alCien($base - min(max(0.0, $bruto), $base)));
    }
}
