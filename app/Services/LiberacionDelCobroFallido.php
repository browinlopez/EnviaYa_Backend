<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\FalloDeLaPasarela;
use App\Models\Order\OrdersSales;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// El pedido ya se guardó antes de llamar a Bold: si el cobro no sale, se suelta lo que apartó.
class LiberacionDelCobroFallido
{
    // Lo que queda en el log cuando Bold dice «no» de un cobro que ya dio por bueno.
    public const MARCA_REVISAR = 'Bold rechazó un cobro ya aprobado: revisar a mano.';

    public function __construct(
        private readonly ExistenciasDelPedido $existencias,
        private readonly CouponService $cupones,
        private readonly RedencionDePromociones $promociones,
    ) {}

    // Bold dio el cobro por perdido: si el pedido seguía esperando, se suelta como un fallo.
    public function rechazar(OrdersSales $order, string $estado): void
    {
        if ($order->payment_state === OrdersSales::ESPERANDO_PAGO) {
            $this->liberar($order, new \RuntimeException("Bold respondió {$estado}"));

            return;
        }

        // Un pedido pagado no se esconde por un aviso tardío: puede venir de otro intento.
        if ($order->payment_state === 'paid') {
            Log::warning(self::MARCA_REVISAR, ['order_id' => $order->orderSales_id, 'estado' => $estado]);

            return;
        }

        $order->update(['payment_state' => OrdersSales::PAGO_RECHAZADO]);
    }

    // Sin respuesta, Bold pudo cobrar: un corte de red o un 502-504 no es un «no» y no se suelta.
    public static function sinRespuesta(\Throwable $e): bool
    {
        return $e instanceof ConnectionException
            || ($e instanceof FalloDeLaPasarela && in_array($e->estado(), [502, 503, 504], true));
    }

    public function liberar(OrdersSales $order, \Throwable $motivo): void
    {
        $soltado = DB::transaction(function () use ($order) {
            $fresco = OrdersSales::whereKey($order->getKey())->lockForUpdate()->first();

            // Si el cobro alcanzó a aprobarse, el pedido es de verdad y no se toca.
            if (! $fresco || $fresco->payment_state !== OrdersSales::ESPERANDO_PAGO) {
                return false;
            }

            $this->existencias->devolver($fresco);
            $this->cupones->devolver((int) $fresco->orderSales_id);
            $this->promociones->devolver($fresco);

            // Borrar la constancia deja que el reintento sobre este mismo pedido vuelva a contar el uso.
            DB::table('orders_promotions')
                ->where('orderSales_id', (int) $fresco->orderSales_id)
                ->where('state', RedencionDePromociones::DEVUELTA)
                ->delete();

            $fresco->payment_state = OrdersSales::PAGO_RECHAZADO;
            $fresco->save();

            return true;
        });

        $order->refresh();

        // Queda el rastro por si Bold alcanzó a cobrar algo: el pedido rechazado es dónde apuntarlo.
        Log::warning('Cobro con pasarela fallido: pedido liberado', [
            'order_id' => $order->orderSales_id,
            'liberado' => $soltado,
            'payment_state' => $order->payment_state,
            'error' => $motivo->getMessage(),
        ]);
    }
}
