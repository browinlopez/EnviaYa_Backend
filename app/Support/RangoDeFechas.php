<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

// `desde` y `hasta` en AAAA-MM-DD, en días de Colombia y con tope de un año.
class RangoDeFechas
{
    /** @return array{0: Carbon, 1: Carbon}|null null si no llegó ninguna fecha */
    public static function opcional(Request $request, ?int $topeDias = 365): ?array
    {
        $validador = validator($request->query(), [
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d',
        ], [
            'desde.date_format' => 'La fecha «desde» debe tener el formato AAAA-MM-DD.',
            'hasta.date_format' => 'La fecha «hasta» debe tener el formato AAAA-MM-DD.',
        ]);
        // Al revés es un error de quien filtra: voltearlas en silencio mostraba otra cosa.
        $validador->after(function ($v) use ($request) {
            $desde = $request->query('desde');
            $hasta = $request->query('hasta');
            if (is_string($desde) && is_string($hasta) && ! $v->errors()->any() && $hasta < $desde) {
                $v->errors()->add('hasta', 'La fecha «hasta» no puede ser anterior a «desde».');
            }
        });
        $datos = $validador->validate();

        if (empty($datos['desde']) && empty($datos['hasta'])) {
            return null;
        }

        $hasta = Carbon::parse($datos['hasta'] ?? 'today', 'America/Bogota')->endOfDay();
        $desde = empty($datos['desde'])
            ? $hasta->copy()->subDays(29)->startOfDay()
            : Carbon::parse($datos['desde'], 'America/Bogota')->startOfDay();

        // Solo «desde» y en el futuro: el periodo es ese día, no hasta hoy.
        if ($desde->gt($hasta)) {
            $hasta = $desde->copy()->endOfDay();
        }

        if ($topeDias === null) {
            return [$desde, $hasta];
        }

        return [$desde->max($hasta->copy()->subDays($topeDias)->startOfDay()), $hasta];
    }

    /** @return array{0: Carbon, 1: Carbon} por defecto, los últimos 30 días */
    public static function de(Request $request): array
    {
        $hoy = Carbon::now('America/Bogota');

        return self::opcional($request) ?? [$hoy->copy()->subDays(29)->startOfDay(), $hoy->copy()->endOfDay()];
    }

    // Sin tope: el Excel del panel titula con lo elegido y un recorte callado lo desmentiría.
    /** @return array{0: Carbon, 1: Carbon}|null */
    public static function delPanel(Request $request): ?array
    {
        return self::opcional($request, null);
    }

    // Medio abierto, como `FiltroDeFechas`: sigue exacto si la columna gana microsegundos.
    /**
     * @template TConsulta
     *
     * @param  TConsulta  $consulta
     * @param  array{0: Carbon, 1: Carbon}|null  $rango
     * @return TConsulta
     */
    public static function recortar(mixed $consulta, ?array $rango, string $columna): mixed
    {
        if ($rango === null) {
            return $consulta;
        }

        return $consulta->where($columna, '>=', $rango[0])->where($columna, '<', self::finAbierto($rango));
    }

    // Vigente en algún día del rango; sin inicio o sin fin cuenta como abierto, no como fuera.
    /**
     * @template TConsulta
     *
     * @param  TConsulta  $consulta
     * @param  array{0: Carbon, 1: Carbon}|null  $rango
     * @return TConsulta
     */
    public static function cruzar(mixed $consulta, ?array $rango, string $inicio, string $fin): mixed
    {
        if ($rango === null) {
            return $consulta;
        }

        return $consulta
            ->where(fn ($q) => $q->whereNull($inicio)->orWhere($inicio, '<', self::finAbierto($rango)))
            ->where(fn ($q) => $q->whereNull($fin)->orWhere($fin, '>=', $rango[0]->copy()->startOfDay()));
    }

    /** @param array{0: Carbon, 1: Carbon} $rango */
    private static function finAbierto(array $rango): Carbon
    {
        return $rango[1]->copy()->addDay()->startOfDay();
    }
}
