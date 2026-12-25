<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Periodo de un listado del panel: `desde`/`hasta` (AAAA-MM-DD, inclusivos), alias `from`/`to`. */
final class PeriodoDelListado
{
    /** @return array{desde: ?string, hasta: ?string}|null Null sin periodo; 422 si el formato falla o hasta < desde. */
    public static function leer(Request $request): ?array
    {
        $datos = [
            'desde' => $request->query('desde', $request->query('from')),
            'hasta' => $request->query('hasta', $request->query('to')),
        ];

        $validador = Validator::make($datos, [
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d',
        ], [
            'desde.date_format' => 'La fecha «desde» debe tener el formato AAAA-MM-DD.',
            'hasta.date_format' => 'La fecha «hasta» debe tener el formato AAAA-MM-DD.',
        ]);

        $validador->after(function ($v) use ($datos) {
            if ($datos['desde'] && $datos['hasta'] && ! $v->errors()->any() && $datos['hasta'] < $datos['desde']) {
                $v->errors()->add('hasta', 'La fecha «hasta» no puede ser anterior a «desde».');
            }
        });

        $validador->validate();

        if (! $datos['desde'] && ! $datos['hasta']) {
            return null;
        }

        return ['desde' => $datos['desde'] ?: null, 'hasta' => $datos['hasta'] ?: null];
    }

    /** @param  array{desde: ?string, hasta: ?string}|null  $periodo  Con `hasta` incluido entero. */
    public static function aplicar(mixed $consulta, ?array $periodo, string $columna): mixed
    {
        if ($periodo['desde'] ?? null) {
            FiltroDeFechas::desde($consulta, $columna, $periodo['desde']);
        }
        if ($periodo['hasta'] ?? null) {
            FiltroDeFechas::hasta($consulta, $columna, $periodo['hasta']);
        }

        return $consulta;
    }
}
