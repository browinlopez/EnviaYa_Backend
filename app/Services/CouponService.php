<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Marketing\Coupon;
use RuntimeException;

/**
 * Aplicación de cupones al confirmar un pedido.
 *
 * Está separado del controlador de anuncios porque son dos momentos distintos:
 * `AdsController::validateCoupon` solo dice cuánto valdría el cupón mientras el
 * usuario mira el carrito, y esto lo CONSUME. Mezclarlos haría que revisar el
 * carrito gastara usos, que es el error clásico de este tipo de promoción.
 */
class CouponService
{
    /**
     * Resuelve un código y devuelve el cupón aplicable, o null si no lo hay.
     *
     * Lanza RuntimeException con un mensaje para el usuario cuando el cupón
     * existe pero no procede: es información que quien pide merece ver, y
     * devolver null en ese caso haría que el pedido pasara en silencio sin el
     * descuento que la pantalla anterior le prometió.
     */
    public function resolver(
        ?string $codigo,
        float $subtotal,
        int $usuarioId,
        ?int $negocioId = null,
    ): ?Coupon {
        $codigo = strtoupper(trim((string) $codigo));

        if ($codigo === '') {
            return null;
        }

        $cupon = Coupon::vigente()->where('code', $codigo)->first();

        if (! $cupon) {
            throw new RuntimeException('El cupón no existe o ya no está vigente.');
        }

        if ($cupon->sinComoContarse()) {
            throw new RuntimeException('Este cupón no está disponible por el momento.');
        }

        if ($cupon->agotado()) {
            throw new RuntimeException('Este cupón ya alcanzó su número máximo de usos.');
        }

        if ($subtotal < (float) $cupon->min_order) {
            throw new RuntimeException(
                'Este cupón aplica desde $'.number_format((float) $cupon->min_order, 0, ',', '.').'.'
            );
        }

        if ($cupon->business_id && (int) $cupon->business_id !== (int) $negocioId) {
            throw new RuntimeException('Este cupón solo aplica en otro negocio.');
        }

        // Sin los cancelados: un pedido que la tienda no pudo preparar no gasta el cupón.
        if ($cupon->max_uses_per_user && $cupon->usosDelUsuario($usuarioId) >= $cupon->max_uses_per_user) {
            throw new RuntimeException('Ya usaste este cupón el número máximo de veces.');
        }

        return $cupon;
    }
}
