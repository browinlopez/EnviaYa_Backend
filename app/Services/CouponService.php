<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\CuponQueNoAplica;
use App\Models\Marketing\Coupon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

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
    // El mismo texto que `AdsController::validateCoupon`: distinguir los casos delata el código.
    public const NO_SIRVE = 'El cupón no existe o ya no está vigente.';

    // Mismo ritmo que el limitador `cupones`; aquí solo cuentan los fallidos para no frenar el carrito.
    private const FALLIDOS_POR_MINUTO = 10;

    // Varias cuentas desde una misma red no suman más intentos, como en `cupones`.
    private const FALLIDOS_POR_IP = 30;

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
        // Cuánto suma el carrito en una categoría: el cupón de una categoría solo cuenta esos productos.
        ?\Closure $subtotalDe = null,
    ): ?Coupon {
        $codigo = strtoupper(trim((string) $codigo));

        if ($codigo === '') {
            return null;
        }

        $intentos = 'cupon-fallido:'.$usuarioId;
        $intentosIp = 'cupon-fallido-ip:'.request()->ip();
        if (RateLimiter::tooManyAttempts($intentos, self::FALLIDOS_POR_MINUTO)
            || RateLimiter::tooManyAttempts($intentosIp, self::FALLIDOS_POR_IP)) {
            throw new CuponQueNoAplica('Probaste muchos cupones seguidos. Espera un minuto.', 429);
        }

        $cupon = Coupon::vigente()->where('code', $codigo)->first();
        $deOtroNegocio = $cupon?->business_id && (int) $cupon->business_id !== (int) $negocioId;

        // Inexistente, vencido, agotado, sin cómo contarse o de otra tienda responden igual y cuentan.
        if (! $cupon || $cupon->sinComoContarse() || $cupon->agotado() || $deOtroNegocio) {
            RateLimiter::hit($intentos, 60);
            RateLimiter::hit($intentosIp, 60);

            throw new CuponQueNoAplica(self::NO_SIRVE);
        }

        if ($cupon->category_id && $subtotalDe) {
            $subtotal = (float) $subtotalDe((int) $cupon->category_id);
            if ($subtotal <= 0) {
                $nombre = DB::table('categories')->where('id', $cupon->category_id)->value('name');
                throw new CuponQueNoAplica('Este cupón es para productos de '.($nombre ?: 'otra categoría').'.');
            }
        }

        if ($subtotal < (float) $cupon->min_order) {
            throw new CuponQueNoAplica(
                'Este cupón aplica desde $'.number_format((float) $cupon->min_order, 0, ',', '.').'.'
            );
        }

        // Sin los cancelados: un pedido que la tienda no pudo preparar no gasta el cupón.
        if ($cupon->max_uses_per_user && $cupon->usosDelUsuario($usuarioId) >= $cupon->max_uses_per_user) {
            throw new CuponQueNoAplica('Ya usaste este cupón el número máximo de veces.');
        }

        return $cupon;
    }
}
