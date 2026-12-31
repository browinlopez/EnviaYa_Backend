<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// ADR-006 hechos 3 y 14: lo que Bold no cobró se cierra como rechazo y el pedido sigue escondido.
class LiberacionDelCobroFallido
{
    public function __construct(private readonly BilleteraDeDomicilios $billetera) {}

    public function liberar(Payment $pago, \Throwable|string $motivo): void
    {
        $soltado = DB::transaction(function () use ($pago) {
            $venta = OrdersSales::whereKey($pago->sale_id)->lockForUpdate()->first();
            $fresco = Payment::whereKey($pago->id)->lockForUpdate()->first();

            // Si el pago ya se resolvió (aviso o sondeo), lo decidió Bold y no se toca.
            if ($venta === null || $fresco === null || $fresco->status !== 'pending') {
                return false;
            }

            DB::table('payment_transactions')->where('payment_intent_id', $fresco->payment_intent_id)
                ->where('status', 'pending')->update(['status' => 'failed']);
            DB::table('payment_intents')->where('id', $fresco->payment_intent_id)
                ->whereIn('status', ['pending', 'active'])->update(['status' => 'failed']);
            $fresco->forceFill(['status' => 'failed'])->save();

            if ($venta->status === 'draft') {
                DB::table('inventory_reservations')->where('sale_id', $venta->id)->where('status', 'active')
                    ->update(['status' => 'released']);
                // Sin cobro no hubo compra: el reintento vuelve a ganar la bienvenida, sin duplicarla.
                $this->billetera->devolverDe((int) $venta->id);
                $this->billetera->revocarOtorgadosPor((int) $venta->id);
                app(PreordenDelChat::class)->refrescarPorVenta((int) $venta->id, true);
            }

            return true;
        });

        // Queda el rastro por si Bold alcanzó a cobrar: la referencia apunta a esta venta.
        Log::warning('Cobro con pasarela fallido: pedido liberado', [
            'sale_id' => $pago->sale_id,
            'payment_id' => $pago->id,
            'liberado' => $soltado,
            'error' => is_string($motivo) ? $motivo : $motivo->getMessage(),
        ]);
    }
}
