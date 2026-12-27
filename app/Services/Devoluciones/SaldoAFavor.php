<?php

declare(strict_types=1);

namespace App\Services\Devoluciones;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// La plata que la tienda le debe al cliente: no vence y se calcula sumando su libro.
class SaldoAFavor
{
    public function saldo(int $negocioId, int $userId): float
    {
        return round((float) DB::table('v_customer_balances')->where('business_id', $negocioId)
            ->where('user_id', $userId)->value('balance'), 2);
    }

    /** @return array<int, float> saldo por usuario, solo de quien tiene cuenta en la tienda */
    public function deVarios(int $negocioId, array $userIds): array
    {
        return DB::table('v_customer_balances')->where('business_id', $negocioId)->whereIn('user_id', $userIds)
            ->pluck('balance', 'user_id')->map(fn ($v) => round((float) $v, 2))->all();
    }

    /** @return list<array{busines_id: int, tienda: string|null, saldo: float}> */
    public function delCliente(int $userId): array
    {
        return DB::table('v_customer_balances as v')->join('businesses as b', 'b.id', '=', 'v.business_id')
            ->where('v.user_id', $userId)->orderBy('b.name')
            ->get(['v.business_id', 'b.name', 'v.balance'])
            ->map(fn ($f) => ['busines_id' => (int) $f->business_id, 'tienda' => $f->name, 'saldo' => round((float) $f->balance, 2)])
            ->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function movimientos(int $negocioId, int $userId, int $limite = 100): array
    {
        return DB::table('customer_balance_movements as m')
            ->join('customer_balances as b', 'b.id', '=', 'm.customer_balance_id')
            ->where('b.business_id', $negocioId)->where('b.user_id', $userId)
            ->orderByDesc('m.id')->limit($limite)
            ->get(['m.id', 'm.type', 'm.amount', 'm.return_id', 'm.sale_id', 'm.notes', 'm.created_at',
                DB::raw('(SELECT r.sale_id FROM returns r WHERE r.id = m.return_id) as devuelto_de')])
            ->map(fn ($m) => [
                'id' => (int) $m->id,
                'tipo' => (string) $m->type,
                'valor' => round((float) $m->amount, 2),
                'devolucion_id' => $m->return_id !== null ? (int) $m->return_id : null,
                // De qué pedido salió el abono o en cuál se usó.
                'order_id' => $m->sale_id !== null ? (int) $m->sale_id : ($m->devuelto_de !== null ? (int) $m->devuelto_de : null),
                'nota' => $m->notes,
                'fecha' => $m->created_at !== null ? Carbon::parse($m->created_at)->toIso8601String() : null,
            ])->values()->all();
    }

    // Dentro de la transacción de la devolución: la cuenta nace con el primer abono.
    public function abonar(int $negocioId, int $userId, float $monto, int $devolucionId, int $refundId, ?int $porQuien): int
    {
        DB::table('customer_balances')->insertOrIgnore(['business_id' => $negocioId, 'user_id' => $userId]);
        $cuenta = (int) DB::table('customer_balances')->where('business_id', $negocioId)->where('user_id', $userId)->value('id');

        return (int) DB::table('customer_balance_movements')->insertGetId([
            'customer_balance_id' => $cuenta,
            'type' => 'abono',
            'amount' => round($monto, 2),
            'return_id' => $devolucionId,
            'refund_id' => $refundId,
            'event_key' => 'devolucion:'.$refundId,
            'created_by' => $porQuien,
        ]);
    }
}
