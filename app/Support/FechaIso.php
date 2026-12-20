<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Carbon;

// PostgreSQL da «2026-12-20 11:22:52-05» y el navegador no lo lee: sale en ISO, como el resto.
final class FechaIso
{
    public static function de(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $fecha = $valor instanceof DateTimeInterface ? Carbon::instance($valor) : Carbon::parse((string) $valor);

        return $fecha->setTimezone(config('app.timezone'))->toIso8601String();
    }
}
