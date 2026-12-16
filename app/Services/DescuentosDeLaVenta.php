<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\DescuentoAgotado;
use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Order\OrdersSales;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;

// Las filas de `sale_discounts` de una venta: el pedido de la app, la preorden y el mostrador.
class DescuentosDeLaVenta
{
    // El descuento que ya calculó `EconomiaDelPedido`: una fila por cupón o promoción.
    /** @param array<string, mixed> $cifras */
    public function guardar(OrdersSales $venta, array $cifras): float
    {
        $filas = [];

        $cupon = $cifras['cupon'] ?? null;
        if ($cupon !== null && (float) $cifras['descuentoCupon'] > 0) {
            $filas[] = ['type' => 'coupon', 'coupon_id' => $cupon->id, 'amount' => (float) $cifras['descuentoCupon'],
                'funding_source' => DescuentoDeLaVenta::quienPagaElCupon($cupon->advertiser_id, $cupon->business_id),
                'advertiser_id' => $cupon->advertiser_id ?: null, 'texto' => null];
        }

        foreach ($cifras['promociones'] ?? [] as $promo) {
            $filas[] = ['type' => 'promotion', 'promotion_id' => (int) $promo['promotion_id'],
                'amount' => (float) $promo['ahorro'], 'funding_source' => 'business', 'texto' => $promo['texto'] ?? null];
        }

        // El bono de bienvenida lo paga la plataforma: no se le cobra a la tienda.
        if ((float) ($cifras['descuentoBienvenida'] ?? 0) > 0) {
            $filas[] = ['type' => 'welcome', 'amount' => (float) $cifras['descuentoBienvenida'],
                'funding_source' => 'platform', 'texto' => null];
        }

        // Cupón y promoción juntos no pasan del subtotal: la última fila se recorta al tope ya calculado.
        $queda = round((float) $cifras['descuento'], 2);
        $total = 0.0;
        foreach ($filas as $fila) {
            $fila['amount'] = round(min((float) $fila['amount'], $queda), 2);
            if ($fila['amount'] <= 0) {
                continue;
            }
            $queda = round($queda - $fila['amount'], 2);
            $total += $fila['amount'];
            $this->apuntar($venta, $fila);
        }

        return round($total, 2);
    }

    // El tope lo cierra `guard_sale_discount` con la fila bloqueada: quien llega tarde recibe un 422.
    /** @param array<string, mixed> $fila */
    private function apuntar(OrdersSales $venta, array $fila): void
    {
        $texto = trim((string) Arr::pull($fila, 'texto'));

        try {
            DescuentoDeLaVenta::create($fila + ['sale_id' => $venta->id, 'business_id' => $venta->business_id]);
        } catch (QueryException $e) {
            if ($e->getCode() !== '23514') {
                throw $e;
            }

            throw new DescuentoAgotado(match (true) {
                $fila['type'] === 'coupon' => 'Este cupón ya alcanzó su número máximo de usos o ya no está vigente.',
                $texto !== '' => "La promoción «{$texto}» se acaba de agotar. Vuelve al carrito para ver el precio sin ella.",
                default => 'Una de las promociones de tu pedido se acaba de agotar. Vuelve al carrito para ver el precio sin ella.',
            }, 0, $e);
        }
    }
}
