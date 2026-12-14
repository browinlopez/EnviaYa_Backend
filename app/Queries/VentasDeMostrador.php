<?php

declare(strict_types=1);

namespace App\Queries;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * LAS VENTAS DE MOSTRADOR (POS) PARA EL PANEL.
 *
 * El tendero cobra en su local y registra la venta: son filas de `sales` con
 * `channel = 'pos'`. El resto del panel las ignora a propósito —`PedidosComoAntes`
 * filtra `channel IN ('app','chat')`, así que los reportes y el tablero solo
 * cuentan los pedidos de la app—. Eso dejaba invisible la plata del mostrador.
 *
 * Esta consulta la saca aparte, para SUMARLA como su propio canal sin tocar las
 * cifras de la app: así el desglose por negocio sigue cuadrando con la cifra de
 * la app, y el mostrador aparece al lado, no mezclado.
 *
 * Solo cuenta lo COBRADO (`status = 'completed'`); una venta de mostrador a
 * crédito todavía pendiente no es plata que entró.
 */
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

        // Por el comprador que vive o vivió en el conjunto, igual que los pedidos
        // (ADR-008). Una venta de mostrador a quien pasa por la calle no tiene
        // comprador y, con el filtro de conjunto puesto, queda fuera —que es lo
        // correcto: no es de nadie del conjunto.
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

    /**
     * Ingresos de mostrador por día, indexados por fecha (YYYY-MM-DD). Solo los
     * días con ventas; el que llama rellena los huecos con 0.
     *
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
