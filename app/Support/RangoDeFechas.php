<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

// `desde` y `hasta` en AAAA-MM-DD, en días de Colombia y con tope de un año.
class RangoDeFechas
{
    /** @return array{0: Carbon, 1: Carbon}|null null si no llegó ninguna fecha */
    public static function opcional(Request $request): ?array
    {
        $datos = validator($request->query(), [
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d',
        ])->validate();

        if (empty($datos['desde']) && empty($datos['hasta'])) {
            return null;
        }

        $hasta = Carbon::parse($datos['hasta'] ?? 'today', 'America/Bogota')->endOfDay();
        $desde = empty($datos['desde'])
            ? $hasta->copy()->subDays(29)->startOfDay()
            : Carbon::parse($datos['desde'], 'America/Bogota')->startOfDay();

        if ($desde->gt($hasta)) {
            [$desde, $hasta] = [$hasta->copy()->startOfDay(), $desde->copy()->endOfDay()];
        }

        return [$desde->max($hasta->copy()->subDays(365)->startOfDay()), $hasta];
    }

    /** @return array{0: Carbon, 1: Carbon} por defecto, los últimos 30 días */
    public static function de(Request $request): array
    {
        $hoy = Carbon::now('America/Bogota');

        return self::opcional($request) ?? [$hoy->copy()->subDays(29)->startOfDay(), $hoy->copy()->endOfDay()];
    }
}
