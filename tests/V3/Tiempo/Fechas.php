<?php

declare(strict_types=1);

namespace Tests\V3\Tiempo;

// El reloj de la base no se congela: una fecha fija que ya pasó vence las reservas del kardex.
final class Fechas
{
    /** Mañana según el reloj de verdad, no el congelado de Carbon. */
    public static function manana(): string
    {
        return date('Y-m-d', time() + 86400);
    }

    /** El próximo día de la semana pedido («wednesday»), desde pasado mañana. */
    public static function proximo(string $dia): string
    {
        return date('Y-m-d', (int) strtotime("next {$dia}", time() + 86400));
    }
}
