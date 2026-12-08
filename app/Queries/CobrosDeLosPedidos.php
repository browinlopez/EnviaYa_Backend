<?php

declare(strict_types=1);

namespace App\Queries;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Los pedidos cobrados en un rango, con la fecha del cobro y lo neto de devoluciones (ADR-009).
final class CobrosDeLosPedidos
{
    /** Las columnas de `PedidosComoAntes` más `payment_date` y `net_paid`, como `p`. */
    public static function entre(mixed $desde, mixed $hasta, string $alias = 'p'): Builder
    {
        // En la V3 solo un pago `succeeded` es plata; antes `payments` traía también los pendientes.
        $cobros = DB::table('payments')->where('status', 'succeeded')
            ->groupBy('sale_id')->select('sale_id', DB::raw('MAX(paid_at) as payment_date'));

        $pedidos = PedidosComoAntes::consulta()
            ->joinSub($cobros, 'pg', 'pg.sale_id', '=', 'sales.id')
            ->join('v_sale_payment_totals as t', 't.sale_id', '=', 'sales.id')
            ->addSelect(['pg.payment_date', 't.net_paid']);

        return DB::query()->fromSub($pedidos, $alias)->whereBetween("{$alias}.payment_date", [$desde, $hasta]);
    }
}
