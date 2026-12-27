<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Conteo a ciegas: lo esperado es el «debes tener» del Cierre, no lo que diga el tendero.
class CuadreDeCaja
{
    /** @return array<string, mixed> */
    public function contar(int $negocio, int $quien, float $contado, ?string $nota): array
    {
        $hoy = now()->startOfDay();
        $esperado = round((float) app(CierreDelDia::class)->de($negocio, $hoy)['caja']['debes_tener'], 2);
        $contado = round($contado, 2);
        $nota = trim((string) $nota) === '' ? null : trim((string) $nota);

        if ($contado !== $esperado && $nota === null) {
            throw ValidationException::withMessages([
                'nota' => $contado < $esperado
                    ? 'Te faltan $'.number_format($esperado - $contado, 0, ',', '.').'. Escribe por qué.'
                    : 'Te sobran $'.number_format($contado - $esperado, 0, ',', '.').'. Escribe por qué.',
            ]);
        }

        $id = (int) DB::table('cash_day_counts')->insertGetId([
            'business_id' => $negocio,
            'day' => $hoy->toDateString(),
            'expected_amount' => $esperado,
            'counted_amount' => $contado,
            'notes' => $nota,
            'counted_by' => $quien,
        ]);

        return $this->conteos($negocio, $hoy)[0] + ['id' => $id];
    }

    // El último primero: el primero de la lista es el que vale.
    /** @return list<array<string, mixed>> */
    public function conteos(int $negocio, CarbonInterface $dia): array
    {
        return DB::table('cash_day_counts as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.counted_by')
            ->where('c.business_id', $negocio)->where('c.day', $dia->toDateString())
            ->orderByDesc('c.id')
            ->get(['c.id', 'c.expected_amount', 'c.counted_amount', 'c.notes', 'c.created_at', 'u.name'])
            ->map(fn ($c) => [
                'id' => (int) $c->id,
                'esperado' => round((float) $c->expected_amount, 2),
                'contado' => round((float) $c->counted_amount, 2),
                'diferencia' => round((float) $c->counted_amount - (float) $c->expected_amount, 2),
                'nota' => $c->notes,
                'quien' => $c->name,
                'at' => $c->created_at,
            ])->values()->all();
    }

    // Para el Administrador: el último conteo de cada día y cuántas veces se contó.
    /** @return list<array<string, mixed>> */
    public function delPeriodo(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $filas = DB::table('cash_day_counts as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.counted_by')
            ->where('c.business_id', $negocio)
            ->whereBetween('c.day', [$desde->toDateString(), $hasta->toDateString()])
            ->orderByDesc('c.day')->orderByDesc('c.id')
            ->get(['c.day', 'c.expected_amount', 'c.counted_amount', 'c.notes', 'c.created_at', 'u.name']);

        return $filas->groupBy('day')->map(fn ($del) => [
            'fecha' => (string) $del->first()->day,
            'esperado' => round((float) $del->first()->expected_amount, 2),
            'contado' => round((float) $del->first()->counted_amount, 2),
            'diferencia' => round((float) $del->first()->counted_amount - (float) $del->first()->expected_amount, 2),
            'nota' => $del->first()->notes,
            'quien' => $del->first()->name,
            'at' => $del->first()->created_at,
            'veces' => $del->count(),
        ])->values()->all();
    }
}
