<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use DomainException;
use Illuminate\Support\Facades\DB;

// Lo que Bold aprobó sobre un pedido ya soltado o cancelado: se devuelve, se asigna o se descarta.
class CobroSinPedido
{
    // Aprobado sobre un pedido que ya no espera ese cobro: `ConfirmacionDePago::sinCapturar`.
    public const SIN_CAPTURAR = "p.payment_status = 1 AND (o.payment_state = '".OrdersSales::PAGO_RECHAZADO
        ."' OR (o.payment_state = '".OrdersSales::ESPERANDO_PAGO."' AND o.state = ".OrdersSales::CANCELADO.'))';

    // Solo la tarjeta tiene anulación y reembolso en Bold; QR y PSE se devuelven desde su panel.
    private const TARJETA = 2;

    public function __construct(
        private readonly DevolucionDelPedido $devoluciones,
        private readonly ExistenciasDelPedido $existencias,
    ) {}

    /** @return array{resolucion: string, refund_status?: string} */
    public function devolver(int $pagoId, int $porQuien, ?string $nota): array
    {
        return DB::transaction(function () use ($pagoId, $porQuien, $nota) {
            $pago = $this->pendiente($pagoId, Payment::CAPTURA_DEVUELTA);

            if ($pago->captura_resolucion !== null) {
                return ['resolucion' => $pago->captura_resolucion, 'refund_status' => (string) $pago->refund_status];
            }

            if ((int) $pago->methods_id !== self::TARJETA || $pago->provider === 'cash') {
                throw new DomainException('Bold solo devuelve tarjeta. Devuélvelo desde el panel de Bold y usa «Descartar» con la nota.');
            }

            $pedido = OrdersSales::findOrFail($pago->orderSales_id);
            $estado = $this->devoluciones->devolverPago($pedido, $pago, 'Cobro sin pedido: '.($nota ?: 'devuelto desde el panel'));

            // Sin respuesta de Bold no se sabe si devolvió: sigue pendiente para intentarlo otra vez.
            if (! in_array($estado, ['anulada', 'solicitada', 'devuelta'], true)) {
                throw new DomainException('Bold no confirmó la devolución. Intenta otra vez en unos minutos.');
            }

            $this->resolver($pago->refresh(), Payment::CAPTURA_DEVUELTA, $porQuien, $nota);

            return ['resolucion' => Payment::CAPTURA_DEVUELTA, 'refund_status' => $estado];
        });
    }

    /** @return array{resolucion: string, order_id: int} */
    public function asignar(int $pagoId, ?int $pedidoId, int $porQuien, ?string $nota): array
    {
        $resultado = DB::transaction(function () use ($pagoId, $pedidoId, $porQuien, $nota) {
            $pago = $this->pendiente($pagoId, Payment::CAPTURA_ASIGNADA);

            if ($pago->captura_resolucion !== null) {
                return ['resolucion' => $pago->captura_resolucion, 'order_id' => (int) $pago->orderSales_id, 'revivir' => null];
            }

            $origen = OrdersSales::findOrFail($pago->orderSales_id);
            $destino = OrdersSales::whereKey($pedidoId ?? $origen->orderSales_id)->lockForUpdate()->first()
                ?? throw new DomainException('Ese pedido no existe.');
            $this->exigirQueCuadre($pago, $origen, $destino);

            // Se vuelve a apartar lo del pedido (la tienda puede quedar en negativo, como al comprar).
            $this->existencias->descontar($destino);
            $destino->forceFill(['payment_state' => OrdersSales::ESPERANDO_PAGO])->save();
            $pago->forceFill(['orderSales_id' => $destino->orderSales_id]);
            $this->resolver($pago, Payment::CAPTURA_ASIGNADA, $porQuien, $nota);

            return ['resolucion' => Payment::CAPTURA_ASIGNADA, 'order_id' => (int) $destino->orderSales_id, 'revivir' => $destino];
        });

        // Fuera de la transacción, como el aviso de Bold: el pedido aparece y suena en la tienda.
        if ($resultado['revivir'] instanceof OrdersSales) {
            ConfirmacionDePago::confirmar($resultado['revivir']);
        }

        return ['resolucion' => $resultado['resolucion'], 'order_id' => $resultado['order_id']];
    }

    /** @return array{resolucion: string} */
    public function descartar(int $pagoId, int $porQuien, string $nota): array
    {
        return DB::transaction(function () use ($pagoId, $porQuien, $nota) {
            $pago = $this->pendiente($pagoId, Payment::CAPTURA_DESCARTADA);

            if ($pago->captura_resolucion === null) {
                $this->resolver($pago, Payment::CAPTURA_DESCARTADA, $porQuien, $nota);
            }

            return ['resolucion' => (string) $pago->captura_resolucion];
        });
    }

    // Bloqueado; el mismo botón dos veces devuelve lo de la primera y otro botón choca.
    private function pendiente(int $pagoId, string $accion): Payment
    {
        $pago = Payment::whereKey($pagoId)->lockForUpdate()->first()
            ?? throw new DomainException('El pago no existe.');

        if ($pago->captura_resolucion !== null) {
            if ($pago->captura_resolucion !== $accion) {
                throw new DomainException('Este cobro ya se resolvió como «'.$pago->captura_resolucion.'».');
            }

            return $pago;
        }

        $sinCapturar = DB::table('payments as p')
            ->join('orderssales as o', 'o.orderSales_id', '=', 'p.orderSales_id')
            ->where('p.payments_id', $pagoId)->whereRaw(self::SIN_CAPTURAR)->exists();

        if (! $sinCapturar) {
            throw new DomainException('Este pago no es un cobro sin pedido.');
        }

        return $pago;
    }

    // Seguro solo si es el mismo comprador, la misma tienda y el mismo monto, y nada más lo cobró.
    private function exigirQueCuadre(Payment $pago, OrdersSales $origen, OrdersSales $destino): void
    {
        $motivo = match (true) {
            (int) $destino->buyer_id !== (int) $origen->buyer_id => 'el pedido es de otro comprador',
            (int) $destino->busines_id !== (int) $origen->busines_id => 'el pedido es de otra tienda',
            (int) $destino->state === OrdersSales::CANCELADO => 'el pedido está cancelado',
            $destino->payment_state !== OrdersSales::PAGO_RECHAZADO => 'el pedido no está esperando este cobro',
            round((float) ($pago->total ?? $pago->amount), 2) !== round((float) $destino->total, 2) => 'el monto no es el del pedido',
            // El cupón y la promoción se soltaron al rechazar: revivirlos podría pasar su tope.
            $destino->coupon_id !== null || (float) $destino->discount > 0 || (float) $destino->delivery_subsidy > 0 => 'el pedido llevaba descuento',
            Payment::where('orderSales_id', $destino->orderSales_id)->whereKeyNot($pago->getKey())
                ->where(fn ($q) => $q->where('payment_status', 1)->orWhere('status', 'like', 'pending%'))->exists() => 'el pedido tiene otro cobro',
            default => null,
        };

        if ($motivo !== null) {
            throw new DomainException("No se puede asignar: {$motivo}. Devuélvelo o descártalo.");
        }
    }

    private function resolver(Payment $pago, string $como, int $porQuien, ?string $nota): void
    {
        $pago->forceFill([
            'captura_resolucion' => $como,
            'captura_nota' => $nota !== null ? mb_substr($nota, 0, 500) : null,
            'captura_resuelta_por' => $porQuien,
            'captura_resuelta_at' => now(),
        ])->save();
    }
}
