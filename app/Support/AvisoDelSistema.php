<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Chat\Preorden;
use Illuminate\Support\Facades\DB;

// Lo escribe el sistema y no la tienda: la app y el panel lo pintan como nota centrada y neutra.
final class AvisoDelSistema
{
    private const SIN_PAGAR = 'se anuló porque pasó 1 hora sin pagar. Si aún lo quieres, escríbenos.';

    private const SIN_RESPUESTA = 'se anuló porque pasaron 2 horas sin respuesta. Si aún lo quieres, escríbenos.';

    // Con más productos el aviso se vuelve un párrafo: bastan dos para reconocer el pedido.
    private const PRODUCTOS_A_LA_VISTA = 2;

    /** @var array<string, mixed>|null */
    private static ?array $recuerdo = null;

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

    /**
     * Mientras se arma una lista, el comprador y su nombre se preguntan una vez por chat.
     *
     * Solo dentro de `$armar`: fuera, en un proceso que vive mucho (la cola), un dato
     * guardado se quedaría viejo.
     *
     * @template T
     *
     * @param  callable(): T  $armar
     * @return T
     */
    public static function recordando(callable $armar): mixed
    {
        $antes = self::$recuerdo;
        self::$recuerdo ??= [];
        try {
            return $armar();
        } finally {
            self::$recuerdo = $antes;
        }
    }

    // Reconoce también los de antes, que no decían de cuál pedido eran.
    public static function es(?string $contenido): bool
    {
        return self::partes($contenido) !== null;
    }

    // Se guarda uno solo, en la voz del cliente; quien no es el comprador lo lee en la de la tienda.
    public static function paraQuienLee(mixed $contenido, int $chatId, ?int $lector): mixed
    {
        if (! is_string($contenido) || $lector === null || self::partes($contenido) === null) {
            return $contenido;
        }

        $comprador = self::comprador($chatId);

        return $comprador === null || $comprador === $lector ? $contenido : self::paraLaTienda($contenido, $chatId);
    }

    private static function recordado(string $clave, callable $calcular): mixed
    {
        if (self::$recuerdo === null) {
            return $calcular();
        }

        return array_key_exists($clave, self::$recuerdo) ? self::$recuerdo[$clave] : (self::$recuerdo[$clave] = $calcular());
    }

    // «El pedido de Pedro de $7.000 (Arroz ×2) se anuló: pasó 1 hora sin pagar.»
    public static function paraLaTienda(?string $contenido, int $chatId): ?string
    {
        $partes = self::partes($contenido);
        if ($partes === null) {
            return null;
        }

        $comprador = self::comprador($chatId);
        $nombre = $comprador === null ? '' : self::recordado("nombre:{$comprador}",
            fn () => trim((string) DB::table('users')->where('id', $comprador)->value('name')));
        $de = $nombre === '' ? '' : ' de '.explode(' ', $nombre)[0];
        $porQue = $partes['sin_pagar'] ? 'pasó 1 hora sin pagar.' : 'nadie respondió en 2 horas.';

        return "El pedido{$de}{$partes['de_cual']} se anuló: {$porQue}";
    }

    /** @return array{de_cual: string, sin_pagar: bool}|null */
    private static function partes(?string $contenido): ?array
    {
        $fin = '('.preg_quote(self::SIN_PAGAR, '/').'|'.preg_quote(self::SIN_RESPUESTA, '/').')';

        if (preg_match('/^(?:Tu|Este|El) pedido( .+)? '.$fin.'$/us', trim((string) $contenido), $m) !== 1) {
            return null;
        }

        return ['de_cual' => $m[1], 'sin_pagar' => $m[2] === self::SIN_PAGAR];
    }

    // El chat es de un comprador con una tienda: su preorden dice quién es el comprador.
    private static function comprador(int $chatId): ?int
    {
        $id = self::recordado("comprador:{$chatId}",
            fn () => Preorden::where('chat_id', $chatId)->orderByDesc('id')->value('buyer_user_id'));

        return $id === null ? null : (int) $id;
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
