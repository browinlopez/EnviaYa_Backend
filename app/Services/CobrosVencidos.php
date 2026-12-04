<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\FalloDeLaPasarela;
use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Services\Ventas\CicloDeLaVenta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Un QR, PSE o tarjeta que nadie terminó de pagar no aparta inventario ni cupón para siempre.
class CobrosVencidos
{
    public const COBRADO = 'cobrado';

    public const CANCELADO = 'cancelado';

    public const SIN_RESPUESTA = 'sin_respuesta';

    public function __construct(
        private readonly BoldService $bold,
        private readonly ConfirmacionDePago $confirmacion,
        private readonly CicloDeLaVenta $ciclo,
        private readonly CobroDeMostradorConQr $mostrador,
    ) {}

    // Pedidos escondidos y QR del mostrador con el cobro abierto desde antes del plazo de la pasarela.
    /** @return array<string, int> cuántos quedaron de cada forma */
    public function barrer(): array
    {
        $cuenta = [self::COBRADO => 0, self::CANCELADO => 0, self::SIN_RESPUESTA => 0];
        $pagos = Payment::query()
            ->join('sales as s', 's.id', '=', 'payments.sale_id')
            ->where('payments.status', 'pending')
            ->whereNotNull('payments.payment_intent_id')
            ->where('payments.created_at', '<', now()->subMinutes(DescuentoDeLaVenta::MINUTOS_QUE_APARTA_EL_COBRO))
            ->where(fn ($q) => $q->where('s.status', 'draft')->orWhere(fn ($q) => $q->where('s.channel', 'pos')
                ->where('s.status', 'pending')))
            ->orderBy('payments.id')
            ->limit(200)
            ->get(['payments.id', 'payments.sale_id', 'payments.payment_intent_id']);

        foreach ($pagos as $pago) {
            $cuenta[$this->resolver((int) $pago->sale_id, (int) $pago->payment_intent_id)]++;
        }

        return $cuenta;
    }

    // Lo que sigue abierto en un turno de otro día: se resuelve antes de cerrarlo sin arqueo.
    public function resolverTurno(int $turnoId): void
    {
        $abiertas = DB::table('payments as p')->join('sales as s', 's.id', '=', 'p.sale_id')
            ->where('s.cash_register_session_id', $turnoId)->where('s.status', 'pending')
            ->where('p.status', 'pending')->whereNotNull('p.payment_intent_id')
            ->get(['p.sale_id', 'p.payment_intent_id']);

        foreach ($abiertas as $abierta) {
            $this->resolver((int) $abierta->sale_id, (int) $abierta->payment_intent_id);
        }
    }

    // Bold decide: si cobró se captura como siempre; si no, la venta se cancela y suelta todo.
    private function resolver(int $ventaId, int $intentoId): string
    {
        $intento = PaymentIntent::find($intentoId);

        if ($intento === null) {
            return self::SIN_RESPUESTA;
        }

        try {
            $consulta = $this->bold->checkPayment((string) $intento->provider_reference);
        } catch (FalloDeLaPasarela $e) {
            if (! $e->noExiste()) {
                Log::warning('Bold no contestó por un cobro vencido', ['sale_id' => $ventaId, 'codigo' => $e->codigo()]);

                return self::SIN_RESPUESTA;
            }

            $consulta = ['status' => 'EXPIRED'];
        }

        if ($this->confirmacion->aplicar($intento, $consulta) === ConfirmacionDePago::COBRADO) {
            return self::COBRADO;
        }

        $this->cancelar($ventaId);

        return self::CANCELADO;
    }

    private function cancelar(int $ventaId): void
    {
        $venta = OrdersSales::find($ventaId);

        if ($venta === null || in_array($venta->status, ['cancelled', 'completed'], true)) {
            return;
        }

        if ($venta->channel === 'pos') {
            $this->mostrador->cancelar($venta, null);

            return;
        }

        DB::transaction(function () use ($ventaId) {
            $venta = OrdersSales::whereKey($ventaId)->lockForUpdate()->first();

            if ($venta !== null && $venta->status === 'draft') {
                $this->ciclo->cancelar($venta, null, 'No se completó el pago en línea.');
            }
        });
    }
}
