<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\OrderStatusUpdated;
use App\Models\Order\OrdersSales;
use App\Services\Ventas\CicloDeLaVenta;
use App\Support\PendienteEnV3;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Deshacer un pedido: soltar lo apartado, anular el pago pendiente y cerrar la entrega, a la vez.
class CancelacionDelPedido
{
    public const COMPRADOR = 'comprador';

    public const TIENDA = 'tienda';

    public const CANCELADO = OrdersSales::CANCELADO;

    public function __construct(
        private readonly CicloDeLaVenta $ciclo,
        private readonly CreditoDeTienda $credito,
        private readonly RedencionDePromociones $promociones,
        private readonly CouponService $cupones,
        private readonly DevolucionDelPedido $devoluciones,
    ) {}

    public function motivoPorDefecto(string $origen): string
    {
        return $origen === self::TIENDA ? 'Cancelado por el negocio' : 'Cancelado por el comprador';
    }

    /** @return array{ya_estaba: bool, motivo: string, devolucion: ?string, aviso: ?string} */
    public function cancelar(OrdersSales $order, int $porQuien, string $origen, ?string $motivo = null): array
    {
        $motivo = trim((string) $motivo) ?: $this->motivoPorDefecto($origen);

        $hecho = DB::transaction(function () use ($order, $porQuien, $motivo) {
            $fresco = OrdersSales::whereKey($order->id)->lockForUpdate()->first();

            if (! $fresco || $fresco->status === 'cancelled') {
                return false;
            }

            // ADR-006 §3: lo cobrado se devuelve antes de cancelar; el fiado al instante, Bold después.
            $this->credito->reversar($fresco, $porQuien, $motivo);
            $this->devoluciones->apartar($fresco, $motivo, $porQuien);
            $this->ciclo->cancelar($fresco, $porQuien, $motivo);

            // Promociones y cupones siguen en MySQL: se deshacen cuando pase mercadeo.
            if (PendienteEnV3::listo(PendienteEnV3::PROMOCIONES)) {
                $this->promociones->devolver($fresco);
                $this->cupones->devolver((int) $fresco->id);
            }

            return true;
        });

        if (! $hecho) {
            return ['ya_estaba' => true, 'motivo' => $motivo, 'devolucion' => null, 'aviso' => null];
        }

        $order->refresh();
        $devolucion = $this->devoluciones->devolver($order, $motivo);
        $aviso = DevolucionDelPedido::queDecirle($devolucion, (float) $order->total);
        $this->avisar($order, $origen, $motivo, $devolucion, $aviso);

        try {
            broadcast(new OrderStatusUpdated($order));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar la cancelación', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }

        return ['ya_estaba' => false, 'motivo' => $motivo, 'devolucion' => $devolucion, 'aviso' => $aviso];
    }

    private function avisar(OrdersSales $order, string $origen, string $motivo, ?string $devolucion, ?string $aviso): void
    {
        $datos = ['order_id' => $order->id, 'motivo' => $motivo, 'devolucion' => $devolucion];

        if ($compradorId = $order->buyer?->user_id) {
            $mensaje = $origen === self::TIENDA
                ? 'El negocio canceló tu pedido #'.$order->id.': '.$motivo
                : 'Tu pedido #'.$order->id.' fue cancelado.';
            Avisos::para($compradorId, 'pedido_cancelado', $mensaje.($aviso ? ' '.$aviso : ''), $datos);
        }

        if ($domiciliarioId = $order->domiciliary?->user_id) {
            Avisos::para($domiciliarioId, 'pedido_cancelado', 'El pedido #'.$order->id.' fue cancelado. No lo recojas.', $datos);
        }

        if ($origen === self::TIENDA) {
            return;
        }

        foreach ($order->business->owners ?? [] as $dueno) {
            if ($dueno->user_id) {
                Avisos::para($dueno->user_id, 'pedido_cancelado', 'El pedido #'.$order->id.' fue cancelado. No lo prepares.', $datos);
            }
        }
    }
}
