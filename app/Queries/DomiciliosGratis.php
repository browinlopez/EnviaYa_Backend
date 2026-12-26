<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Order\OrdersSales;
use App\Support\RangoDeFechas;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

// Lo que VeciPa'Ya puso para regalar o rebajar el domicilio: el costo de bonos y cupones de envío.
class DomiciliosGratis
{
    private const TOPE_DE_TIENDAS = 100;

    /** @param array{0: Carbon, 1: Carbon}|null $rango */
    public static function pedidos(?array $rango, ?int $negocio = null): Builder
    {
        // Solo el pedido entregado costó: el cancelado no llegó a pagar el domicilio.
        $q = OrdersSales::query()->confirmados()->where('sales.status', 'completed')
            ->where('sales.delivery_subsidy', '>', 0)
            ->when($negocio, fn ($w) => $w->where('sales.business_id', $negocio))
            ->withoutEagerLoads()->toBase()
            ->leftJoin('businesses as b', 'b.id', '=', 'sales.business_id')
            ->leftJoin('buyers as by', 'by.id', '=', 'sales.buyer_id')
            ->leftJoin('users as bu', 'bu.id', '=', 'by.user_id')
            ->select(['sales.id as order_id', 'sales.created_at', 'sales.business_id', 'b.name as business_name',
                'bu.name as buyer_name', 'sales.delivery_fee', 'sales.delivery_subsidy', 'sales.total']);

        return RangoDeFechas::recortar($q, $rango, 'sales.created_at');
    }

    /** @return array{total: float, pedidos: int, porTienda: list<array<string, mixed>>} */
    public static function resumen(Builder $filtrada): array
    {
        $base = clone $filtrada;
        $base->columns = null;
        $base->bindings['select'] = [];
        $base->orders = null;
        $base->bindings['order'] = [];

        $total = (clone $base)->selectRaw('COALESCE(SUM(sales.delivery_subsidy), 0) AS total, COUNT(*) AS n')->first();
        $tiendas = $base->groupBy('sales.business_id', 'b.name')
            ->selectRaw('sales.business_id, b.name AS business_name, SUM(sales.delivery_subsidy) AS total, COUNT(*) AS pedidos')
            ->orderByDesc('total')->limit(self::TOPE_DE_TIENDAS)->get()
            ->map(fn ($t) => ['business_id' => (int) $t->business_id, 'business_name' => $t->business_name,
                'total' => round((float) $t->total, 2), 'pedidos' => (int) $t->pedidos])
            ->all();

        return ['total' => round((float) ($total->total ?? 0), 2), 'pedidos' => (int) ($total->n ?? 0), 'porTienda' => $tiendas];
    }
}
