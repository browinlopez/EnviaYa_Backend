<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use Illuminate\Support\Facades\DB;
use RuntimeException;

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

        // Solo el efectivo se cobra en la puerta; un pago en línea sin confirmar no se da por cobrado.
        if ((int) $pago->payment_method_id === PagoEnLinea::DATAFONO) {
            throw new RuntimeException('Falta el pago con datáfono: cóbralo antes de entregar.');
        }

        if ((int) $pago->payment_method_id !== self::EFECTIVO) {
            throw new RuntimeException('El pago en línea de este pedido todavía no está confirmado.');
        }

        $recibido = $pagaCon !== null && $pagaCon >= (float) $pago->amount ? $pagaCon : $pago->cash_tendered;
        $pago->forceFill(['status' => 'succeeded', 'paid_at' => now(), 'cash_tendered' => $recibido])->save();

        // La V3 no cierra un domicilio en efectivo sin el recaudo del domiciliario (`cash_movements`).
        if ($domiciliarioId !== null) {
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
