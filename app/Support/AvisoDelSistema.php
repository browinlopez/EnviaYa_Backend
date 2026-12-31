<?php

declare(strict_types=1);

namespace App\Support;

// Lo escribe el sistema y no la tienda: la app y el panel lo pintan como nota centrada y neutra.
final class AvisoDelSistema
{
    private const SIN_PAGAR = 'se anuló porque pasó 1 hora sin pagar. Si aún lo quieres, escríbenos.';

    private const SIN_RESPUESTA = 'se anuló porque pasaron 2 horas sin respuesta. Si aún lo quieres, escríbenos.';

    // Con más productos el aviso se vuelve un párrafo: bastan dos para reconocer el pedido.
    private const PRODUCTOS_A_LA_VISTA = 2;

    /** @param array<string, mixed> $tarjeta */
    public static function sinPagar(array $tarjeta): string
    {
        return 'Tu pedido'.self::deCual($tarjeta).' '.self::SIN_PAGAR;
    }

    /** @param array<string, mixed> $tarjeta */
    public static function sinRespuesta(array $tarjeta): string
    {
        return 'El pedido'.self::deCual($tarjeta).' '.self::SIN_RESPUESTA;
    }

    // Reconoce también los de antes, que no decían de cuál pedido eran.
    public static function es(?string $contenido): bool
    {
        $fin = '(?:'.preg_quote(self::SIN_PAGAR, '/').'|'.preg_quote(self::SIN_RESPUESTA, '/').')';

        return preg_match('/^(?:Tu|Este|El) pedido(?: .+)? '.$fin.'$/us', trim((string) $contenido)) === 1;
    }

    // « de $7.000 (Arroz blanco 500 g ×2)»: bajo otra preorden vigente se sabe cuál se anuló.
    /** @param array<string, mixed> $tarjeta */
    private static function deCual(array $tarjeta): string
    {
        $items = array_values(array_filter((array) ($tarjeta['items'] ?? []), 'is_array'));
        $nombres = array_map(self::nombre(...), array_slice($items, 0, self::PRODUCTOS_A_LA_VISTA));
        $nombres = array_values(array_filter($nombres, fn (string $n) => $n !== ''));
        $resto = count($items) - self::PRODUCTOS_A_LA_VISTA;
        $productos = implode(', ', $nombres).($resto > 0 && $nombres !== [] ? " y {$resto} más" : '');
        $total = (float) ($tarjeta['total'] ?? 0);

        return ($total > 0 ? ' de '.Pesos::texto($total) : '').($productos !== '' ? " ({$productos})" : '');
    }

    /** @param array<string, mixed> $linea */
    private static function nombre(array $linea): string
    {
        $nombre = trim((string) ($linea['name'] ?? ''));
        $cantidad = (float) ($linea['quantity'] ?? 1);
        // Lo que va al peso o por plata no tiene «×2»: la cantidad es 1 y el peso va aparte.
        $alPeso = ! empty($linea['pedido_por']) || ! empty($linea['pesado']);

        return $nombre !== '' && ! $alPeso && $cantidad > 1 ? $nombre.' ×'.(int) $cantidad : $nombre;
    }
}
