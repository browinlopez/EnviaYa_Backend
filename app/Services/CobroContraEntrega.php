<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use Illuminate\Support\Facades\DB;

// Al entregar, el pago pendiente pasa a cobrado; el efectivo queda a cargo del domiciliario.
class CobroContraEntrega
{
    private const EFECTIVO = 1;

    public function registrar(OrdersSales $venta, ?int $domiciliarioId, ?int $porQuien, ?float $pagaCon = null): void
    {
        $pago = Payment::where('sale_id', $venta->id)->where('status', 'pending')->orderByDesc('id')->first();

        if ($pago === null) {
            return;
        }

        $recibido = $pagaCon !== null && $pagaCon >= (float) $pago->amount ? $pagaCon : $pago->cash_tendered;
        $esEfectivo = (int) $pago->payment_method_id === self::EFECTIVO;

        $pago->forceFill([
            'status' => 'succeeded',
            'paid_at' => now(),
            'cash_tendered' => $esEfectivo ? $recibido : null,
        ])->save();

        // La V3 no cierra un domicilio en efectivo sin el recaudo del domiciliario (`cash_movements`).
        if ($esEfectivo && $domiciliarioId !== null) {
            DB::table('cash_movements')->insert([
                'courier_id' => $domiciliarioId,
                'type' => 'collection',
                'amount' => $pago->amount,
                'sale_id' => $venta->id,
                'payment_id' => $pago->id,
                'created_by' => $porQuien,
            ]);
        }
    }
}
