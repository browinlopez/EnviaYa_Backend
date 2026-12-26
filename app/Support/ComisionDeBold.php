<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Payment\Payment;
use App\Services\Ajustes;
use App\Services\PagoEnLinea;

// Bold no informa su comisión ni en la consulta ni en el aviso: se estima con la tarifa del panel.
final class ComisionDeBold
{
    // El medio de cada método con pasarela; lo demás no pasa por Bold y no tiene comisión.
    private const MEDIOS = [
        Payment::METODO_TARJETA => 'tarjeta',
        PagoEnLinea::PSE => 'pse',
        PagoEnLinea::QR => 'qr',
        PagoEnLinea::NEQUI => 'nequi',
        PagoEnLinea::DATAFONO => 'datafono',
    ];

    public static function estimar(int $metodoId, float $monto): float
    {
        $medio = self::MEDIOS[$metodoId] ?? null;

        if ($medio === null || $monto <= 0) {
            return 0.0;
        }

        $base = $monto * (float) Ajustes::valor("pasarela.bold_{$medio}_porcentaje")
            + (float) Ajustes::valor("pasarela.bold_{$medio}_fijo");
        $conIva = $base * (1 + (float) Ajustes::valor('pasarela.bold_iva'));

        // Nunca más que el pago: una tarifa mal puesta no deja un neto negativo.
        return round(min($conIva, $monto), 2);
    }
}
