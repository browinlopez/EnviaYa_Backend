<?php

declare(strict_types=1);

namespace App\Queries;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// POS aparte para no descuadrar la app; solo lo cobrado: el crédito pendiente aún no entró.
class VentasDeMostrador
{
    private static function base(): Builder
    {
        return DB::table('sales')
            ->where('sales.channel', 'pos')
            ->where('sales.status', 'completed');
    }

    /** Aplica los mismos filtros del reporte que tienen sentido para el mostrador. */
    private static function conFiltros(Builder $q, array $f): Builder
    {
        if (! empty($f['business_id'])) {
            $q->where('sales.business_id', $f['business_id']);
        }

        if (! empty($f['municipality_id']) || ! empty($f['business_category'])) {
            $q->join('businesses as b', 'b.id', '=', 'sales.business_id');

            if (! empty($f['municipality_id'])) {
                $q->where('b.municipality_id', $f['municipality_id']);
            }

            if (! empty($f['business_category'])) {
                $q->where('b.business_category_id', $f['business_category']);
            }
        }

        // Como los pedidos (ADR-008); la venta sin comprador queda fuera: no es de nadie del conjunto.
        if (! empty($f['complex_id'])) {
            $q->whereExists(function ($sub) use ($f) {
                $sub->from('complex_unit_memberships as mx')
                    ->join('complex_units as ux', 'ux.id', '=', 'mx.complex_unit_id')
                    ->join('buyers as bx', 'bx.user_id', '=', 'mx.user_id')
                    ->whereColumn('bx.id', 'sales.buyer_id')
                    ->where('ux.complex_id', $f['complex_id'])
                    ->selectRaw('1');
            });
        }

        return $q;
    }

    /** Ingresos y número de ventas de mostrador en una ventana. */
    public static function resumen(Carbon $desde, Carbon $hasta, array $f = []): object
    {
        $q = self::conFiltros(self::base(), $f)
            ->whereBetween('sales.created_at', [$desde, $hasta]);

        $r = $q->selectRaw('COUNT(*) as orders, COALESCE(SUM(sales.total), 0) as revenue')->first();

        return (object) [
            'orders' => (int) ($r->orders ?? 0),
            'revenue' => round((float) ($r->revenue ?? 0), 2),
        ];
    }

    // Solo días con ventas: rellenar huecos con 0 le toca a quien llama, que conoce el rango.
    /**
     * @return array<string, float>
     */
    public static function seriePorDia(Carbon $desde, Carbon $hasta, array $f = []): array
    {
        $filas = self::conFiltros(self::base(), $f)
            ->whereBetween('sales.created_at', [$desde, $hasta])
            ->selectRaw('CAST(sales.created_at AS DATE) as dia, COALESCE(SUM(sales.total), 0) as revenue')
            ->groupBy('dia')
            ->get();

        $serie = [];
        foreach ($filas as $fila) {
            $serie[(string) $fila->dia] = round((float) $fila->revenue, 2);
        }

        return $serie;
    }
}
