<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\Carbon;

// Bold manda `expires_at` en nanosegundos (o `expires_in` en segundos): la unidad sale del tamaño.
final class CaducidadDelQr
{
    /** @param array<string, mixed> $siguiente */
    public static function desde(array $siguiente): ?Carbon
    {
        $crudo = $siguiente['expires_at'] ?? null;

        if (is_numeric($crudo)) {
            foreach ([1_000_000_000, 1_000_000, 1_000, 1] as $divisor) {
                $segundos = intdiv((int) $crudo, $divisor);

                // Una fecha creíble (2020–2096); con la zona de la app, o la cuenta atrás se corre 5 horas.
                if ($segundos > 1_600_000_000 && $segundos < 4_000_000_000) {
                    return Carbon::createFromTimestamp($segundos, config('app.timezone'));
                }
            }
        }

        $segundos = $siguiente['expires_in'] ?? ($siguiente['qr']['expires_in'] ?? null);

        return is_numeric($segundos) ? now()->addSeconds((int) $segundos) : null;
    }
}
