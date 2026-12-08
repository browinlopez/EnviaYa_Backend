<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\EntregaDeLaVenta;
use App\Models\Order\OrdersSales;

// ADR-005 §3: el PIN se deriva de la clave de la app; en la base solo queda su huella con clave.
class PinDeEntrega
{
    public const INTENTOS = 5;

    public static function de(int $ventaId): string
    {
        $mezcla = hash_hmac('sha256', 'pin-de-entrega|'.$ventaId, (string) config('app.key'));

        return str_pad((string) (hexdec(substr($mezcla, 0, 8)) % 1000), 3, '0', STR_PAD_LEFT);
    }

    // Con clave y no un SHA simple: con mil PIN posibles, una huella sin clave se adivina.
    public static function huella(int $ventaId, string $pin): string
    {
        return hash_hmac('sha256', 'huella-del-pin|'.$ventaId.'|'.$pin, (string) config('app.key'));
    }

    public static function emitir(EntregaDeLaVenta $entrega): void
    {
        $entrega->forceFill([
            'delivery_pin_hash' => self::huella((int) $entrega->sale_id, self::de((int) $entrega->sale_id)),
            'pin_attempts' => 0,
        ])->save();
    }

    /** @return array{message: string, reason: string, status: int, intentos_restantes?: int}|null */
    public static function comprobar(OrdersSales $pedido, ?string $pin, bool $enLaTienda = false): ?array
    {
        $entrega = $pedido->entrega;

        if ($entrega === null || $entrega->delivery_pin_hash === null) {
            return null;
        }

        // También en el mostrador: sin tope, los mil códigos se probaban uno por uno.
        if ($enLaTienda && $entrega->pin_attempts >= self::INTENTOS) {
            return [
                'message' => 'Se acabaron los intentos del código. Cancela el pedido y que el cliente lo haga de nuevo.',
                'reason' => 'pin_bloqueado',
                'status' => 423,
            ];
        }

        if (! $enLaTienda && $entrega->pin_attempts >= self::INTENTOS) {
            return [
                'message' => 'Se acabaron los intentos del PIN. Pídeselo al negocio: lo ve en el pedido.',
                'reason' => 'pin_bloqueado',
                'status' => 423,
            ];
        }

        $pin = (string) preg_replace('/\D/', '', (string) $pin);

        if ($pin === '') {
            return [
                'message' => $enLaTienda
                    ? 'Pídele el código para recoger: son 3 números que ve en su app.'
                    : 'Pídele al cliente el PIN de entrega: son 3 números que ve en su app.',
                'reason' => 'pin_requerido',
                'status' => 422,
            ];
        }

        if (hash_equals((string) $entrega->delivery_pin_hash, self::huella((int) $pedido->id, $pin))) {
            return null;
        }

        $entrega->forceFill(['pin_attempts' => $entrega->pin_attempts + 1])->save();

        $quedan = self::INTENTOS - $entrega->pin_attempts;

        if ($enLaTienda) {
            return [
                'message' => $quedan > 0
                    ? "Ese código no es. Pídele que lo mire en su pedido, en la app. Te quedan {$quedan} intentos."
                    : 'Ese código no es, y se acabaron los intentos. Cancela el pedido y que lo haga de nuevo.',
                'reason' => 'pin_incorrecto',
                'status' => 422,
            ];
        }

        return [
            'message' => $quedan > 0
                ? "Ese PIN no es. Te quedan {$quedan} intentos."
                : 'Ese PIN no es, y se acabaron los intentos. Pídeselo al negocio.',
            'reason' => 'pin_incorrecto',
            'intentos_restantes' => max(0, $quedan),
            'status' => 422,
        ];
    }
}
