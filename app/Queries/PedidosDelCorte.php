<?php

declare(strict_types=1);

namespace App\Queries;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Cada renglón con fecha, canal, entrega, medio y comisión: el corte se lee sin abrir pedidos.
class PedidosDelCorte
{
    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public static function de(array $items): array
    {
        $ventas = DB::table('sales as s')
            ->whereIn('s.id', array_map(fn ($i) => (int) $i['order_id'], $items))
            ->select('s.id', 's.channel', 's.fulfillment_type', 's.platform_fee')
            ->selectRaw('coalesce(s.completed_at, s.created_at) as fecha')
            ->selectSub(fn ($q) => $q->from('payments as p')->join('payment_methods as m', 'm.id', '=', 'p.payment_method_id')
                ->whereColumn('p.sale_id', 's.id')->where('p.status', 'succeeded')
                ->orderByDesc('p.id')->limit(1)->select('m.name'), 'medio')
            ->get()->keyBy('id');

        return array_map(function (array $i) use ($ventas) {
            $v = $ventas->get((int) $i['order_id']);

            return [...$i,
                'fecha' => $v?->fecha ? Carbon::parse($v->fecha)->toIso8601String() : null,
                'canal' => $v?->channel,
                'entrega' => $v?->fulfillment_type,
                'medio' => $v?->medio,
                'comision' => $v ? round((float) $v->platform_fee, 2) : null,
            ];
        }, $items);
    }
}
