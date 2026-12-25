<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\PagoConDatafono;
use App\Models\Order\OrdersSales;
use App\Models\Payment\PaymentIntent;
use App\Support\Pesos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Al domiciliario de la entrega viva, por su canal y con push: con la app cerrada se entera.
class AvisoDelDatafono
{
    public const APROBADO = 'pago_datafono_aprobado';

    public const RECHAZADO = 'pago_datafono_rechazado';

    public function alDomiciliario(PaymentIntent $intento, bool $pagado): void
    {
        $venta = OrdersSales::withoutEagerLoads()->find($intento->sale_id);
        $usuario = $venta === null ? null : DB::table('delivery_assignments as a')
            ->join('couriers as c', 'c.id', '=', 'a.courier_id')
            ->where('a.sale_id', $venta->id)->whereNull('a.ended_at')->orderByDesc('a.id')->value('c.user_id');

        if ($venta === null || $usuario === null) {
            return;
        }

        $monto = (float) $intento->amount;
        $texto = $pagado
            ? "Pago recibido con datáfono · Pedido #{$venta->id} · ".Pesos::texto($monto).' · ya puedes entregar'
            : "El datáfono rechazó el pago del pedido #{$venta->id}";

        try {
            PagoConDatafono::dispatch((int) $usuario, (int) $venta->id, $pagado, $monto, $texto);
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el pago con datáfono', ['sale_id' => $venta->id, 'error' => $e->getMessage()]);
        }

        Avisos::para((int) $usuario, $pagado ? self::APROBADO : self::RECHAZADO, $texto, [
            'order_id' => (int) $venta->id,
            'amount' => (int) round($monto),
            'paid' => $pagado ? 1 : 0,
        ]);
    }
}
