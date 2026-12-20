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

    // Para el barrido: `expires_in` cuenta desde que Bold abrió el QR, no desde que se mira.
    /** @param array<string, mixed> $siguiente */
    public static function desdeElAlta(array $siguiente, Carbon $alta): Carbon
    {
        if (is_numeric($siguiente['expires_at'] ?? null) && ($absoluta = self::desde(['expires_at' => $siguiente['expires_at']])) !== null) {
            return $absoluta;
        }

        $segundos = $siguiente['expires_in'] ?? ($siguiente['qr']['expires_in'] ?? null);

        return $alta->copy()->addSeconds(is_numeric($segundos) ? (int) $segundos : self::SEGUNDOS_DE_BOLD);
    }

    // ADR-006: el QR de Bold vence a los 10 minutos (medido en el sandbox el 2026-12-20).
    public const SEGUNDOS_DE_BOLD = 600;
}
