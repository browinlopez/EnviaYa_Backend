<?php

declare(strict_types=1);

namespace App\Services\Devoluciones;

use Illuminate\Support\Facades\DB;

// Lo que el corte resta por devoluciones: del renglón del pedido o, si llegó tarde, como ajuste.
class DevolucionesEnElCorte
{
    // Dentro de la transacción del corte: cada devolución queda tomada por un solo corte vivo.
    /**
     * @param  list<int>  $ventas  los pedidos que entran a este corte
     * @return array{por_venta: array<int, float>, comision: array<int, float>, tarde: float, total: float}
     */
    public function tomar(int $negocioId, int $corteId, array $ventas): array
    {
        $pendientes = DB::table('returns as r')->where('r.business_id', $negocioId)->whereNull('r.settlement_id')
            ->whereIn('r.status', CuentaDeLaDevolucion::HECHAS)->where('r.settlement_adjustment', '<>', 0)
            ->orderBy('r.id')->lockForUpdate()
            ->get(['r.id', 'r.sale_id', 'r.settlement_adjustment', 'r.platform_fee_back', 'r.requested_by']);

        $porVenta = [];
        $comision = [];
        $tarde = 0.0;
        $tomadas = [];

        foreach ($pendientes as $d) {
            $ajuste = (float) $d->settlement_adjustment;

            if (in_array((int) $d->sale_id, $ventas, true)) {
                $porVenta[(int) $d->sale_id] = round(($porVenta[(int) $d->sale_id] ?? 0.0) + $ajuste, 2);
                $comision[(int) $d->sale_id] = round(($comision[(int) $d->sale_id] ?? 0.0) + (float) $d->platform_fee_back, 2);
                $tomadas[] = (int) $d->id;
            } elseif ($this->yaLiquidada((int) $d->sale_id)) {
                $this->ajustar($corteId, $d, $ajuste);
                $tarde = round($tarde + $ajuste, 2);
                $tomadas[] = (int) $d->id;
            }
        }

        if ($tomadas !== []) {
            DB::table('returns')->whereIn('id', $tomadas)->update(['settlement_id' => $corteId]);
        }

        return ['por_venta' => $porVenta, 'comision' => $comision, 'tarde' => $tarde,
            'total' => round(array_sum($porVenta) + $tarde, 2)];
    }

    // Si su pedido no entró aún a un corte, la devolución espera a que entre con él.
    private function yaLiquidada(int $ventaId): bool
    {
        return DB::table('settlement_items as si')->join('settlements as s', 's.id', '=', 'si.settlement_id')
            ->where('si.sale_id', $ventaId)->where('si.settlement_type', 'business')->where('s.status', '<>', 'cancelled')
            ->exists();
    }

    private function ajustar(int $corteId, object $d, float $ajuste): void
    {
        DB::table('settlement_adjustments')->insert([
            'settlement_id' => $corteId,
            'amount' => -$ajuste,
            'reason' => 'Devolución del pedido #'.$d->sale_id.', llegó después de su corte',
            'created_by' => (int) ($this->autorDelCorte($corteId) ?? $d->requested_by),
            'return_id' => (int) $d->id,
        ]);
    }

    private function autorDelCorte(int $corteId): ?int
    {
        $autor = DB::table('settlements')->where('id', $corteId)->value('created_by');

        return $autor === null ? null : (int) $autor;
    }
}
