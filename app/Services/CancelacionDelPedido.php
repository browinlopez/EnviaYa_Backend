<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\OrderStatusUpdated;
use App\Models\Order\OrdersSales;
use App\Services\Devoluciones\SaldoAFavor;
use App\Services\Ventas\CicloDeLaVenta;
use App\Support\Pesos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Deshacer un pedido: soltar lo apartado, anular el pago pendiente y cerrar la entrega, a la vez.
class CancelacionDelPedido
{
    public const COMPRADOR = 'comprador';

    public const TIENDA = 'tienda';

    // La central (Administrador): cancela por el cliente o la tienda y les avisa a los dos.
    public const CENTRAL = 'central';

    public const CANCELADO = OrdersSales::CANCELADO;

    public function __construct(
        private readonly CicloDeLaVenta $ciclo,
        private readonly CreditoDeTienda $credito,
        private readonly DevolucionDelPedido $devoluciones,
    ) {}

    public function motivoPorDefecto(string $origen): string
    {
        return match ($origen) {
            self::TIENDA => 'Cancelado por el negocio',
            self::CENTRAL => 'Cancelado por la central',
            default => 'Cancelado por el comprador',
        };
    }

    /**
     * @param  list<int>  $desde  estados desde los que quien llama puede cancelar; vacío, cualquiera
     * @return array{ya_estaba: bool, cambio: bool, motivo: string, devolucion: ?string, aviso: ?string}
     */
    public function cancelar(OrdersSales $order, int $porQuien, string $origen, ?string $motivo = null, array $desde = []): array
    {
        $motivo = trim((string) $motivo) ?: $this->motivoPorDefecto($origen);

        $hecho = DB::transaction(function () use ($order, $porQuien, $motivo, $desde) {
            $fresco = OrdersSales::whereKey($order->id)->lockForUpdate()->first();

            if (! $fresco || $fresco->status === 'cancelled') {
                return false;
            }

            // Lo leído antes del bloqueo pudo cambiar: la tienda aceptó o despachó mientras tanto.
            if ($desde !== [] && ! in_array($fresco->state, $desde, true)) {
                return 'cambio';
            }

            // ADR-006 §3: lo cobrado se devuelve antes de cancelar; el fiado al instante, Bold después.
            $this->credito->reversar($fresco, $porQuien, $motivo);
            $this->devoluciones->apartar($fresco, $motivo, $porQuien);
            // Los usos de cupones y promociones vuelven solos: `sale_discounts` no cuenta lo cancelado.
            $this->ciclo->cancelar($fresco, $porQuien, $motivo);

            return true;
        });

        if ($hecho !== true) {
            return ['ya_estaba' => $hecho === false, 'cambio' => $hecho === 'cambio', 'motivo' => $motivo, 'devolucion' => null, 'aviso' => null];
        }

        $order->refresh();
        $devolucion = $this->devoluciones->devolver($order, $motivo);
        $aviso = DevolucionDelPedido::queDecirle($devolucion, (float) $order->total);
        $enSaldo = SaldoAFavor::devueltoAlCancelar((int) $order->id);
        if ($enSaldo > 0) {
            $aviso = trim(($aviso ?? '').' Te devolvimos '.Pesos::texto($enSaldo).' a tu saldo a favor en esta tienda.');
        }
        $this->avisar($order, $origen, $motivo, $devolucion, $aviso);

        try {
            broadcast(new OrderStatusUpdated($order));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar la cancelación', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }

        return ['ya_estaba' => false, 'cambio' => false, 'motivo' => $motivo, 'devolucion' => $devolucion, 'aviso' => $aviso];
    }

    private function avisar(OrdersSales $order, string $origen, string $motivo, ?string $devolucion, ?string $aviso): void
    {
        $datos = ['order_id' => $order->id, 'motivo' => $motivo, 'devolucion' => $devolucion];

        if ($compradorId = $order->buyer?->user_id) {
            $mensaje = match ($origen) {
                self::TIENDA => 'El negocio canceló tu pedido #'.$order->id.': '.$motivo,
                self::CENTRAL => "VeciPa'Ya canceló tu pedido #".$order->id.': '.$motivo,
                default => 'Tu pedido #'.$order->id.' fue cancelado.',
            };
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
