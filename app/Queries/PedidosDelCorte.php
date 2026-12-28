<?php

declare(strict_types=1);

namespace App\Queries;

use App\Services\Devoluciones\SaldoAFavor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Cada renglón con fecha, canal, entrega, medio, comisión y lo devuelto: se lee sin abrir pedidos.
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
            // Con saldo a favor el pedido tiene dos medios: «Saldo a favor + Efectivo».
            ->selectSub(fn ($q) => $q->from('payments as p')->join('payment_methods as m', 'm.id', '=', 'p.payment_method_id')
                ->whereColumn('p.sale_id', 's.id')->where('p.status', 'succeeded')
                ->selectRaw("string_agg(m.name, ' + ' ORDER BY p.id)"), 'medio')
            ->selectRaw(SaldoAFavor::pagadoSql('s.id').' as pagado_con_saldo')
            ->get()->keyBy('id');
        // La comisión que se devolvió con lo devuelto en este mismo corte; lo tardío va como ajuste.
        $devuelta = DB::table('returns')->whereIn('sale_id', $ventas->keys())->whereNotNull('settlement_id')
            ->groupBy('sale_id', 'settlement_id')->selectRaw('sale_id, settlement_id, sum(platform_fee_back) as fee')
            ->get()->mapWithKeys(fn ($r) => [$r->sale_id.':'.$r->settlement_id => (float) $r->fee]);

        return array_map(function (array $i) use ($ventas, $devuelta) {
            $v = $ventas->get((int) $i['order_id']);
            $fee = $devuelta->get($i['order_id'].':'.($i['settlement_id'] ?? ''), 0.0);

            return [...$i,
                'fecha' => $v?->fecha ? Carbon::parse($v->fecha)->toIso8601String() : null,
                'canal' => $v?->channel,
                'entrega' => $v?->fulfillment_type,
                'medio' => $v?->medio,
                'pagado_con_saldo' => round((float) ($v->pagado_con_saldo ?? 0), 2),
                'comision' => $v ? round((float) $v->platform_fee - $fee, 2) : null,
                'devuelto' => round((float) ($i['returned'] ?? 0), 2),
            ];
        }, $items);
    }
}
