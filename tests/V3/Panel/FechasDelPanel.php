<?php

declare(strict_types=1);

namespace Tests\V3\Panel;

use Illuminate\Support\Carbon;

// Lo que manda el selector «Fechas» del panel: hoy en Bogotá, y una fecha que queda fuera.
final class FechasDelPanel
{
    public const FUERA = '2020-01-15 10:00:00';

    public static function hoy(): string
    {
        $dia = Carbon::now('America/Bogota')->toDateString();

        return "desde={$dia}&hasta={$dia}";
    }
}
