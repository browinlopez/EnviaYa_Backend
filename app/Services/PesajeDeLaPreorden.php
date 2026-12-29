<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\PesoDeLaPreorden;
use App\Support\Pesos;
use App\Support\UnidadDeVenta;
use Illuminate\Support\Facades\DB;

// Decisión del dueño (2026-12-28): lo al peso se pesa antes de confirmar y se cobra lo pesado.
final class PesajeDeLaPreorden
{
    public const FALTA_PESAR = 'falta_pesar';

    public const FUERA_DE_TOPE = 'peso_fuera_de_tope';

    public const PESO_INVALIDO = 'peso_invalido';

    // Lo que convierte la báscula; el litro suelto se mide y se confirma como antes, sin pesar.
    public const SE_PESAN = [UnidadDeVenta::KILO, UnidadDeVenta::LIBRA, UnidadDeVenta::GRAMO];

    // Mil kilos no caben en una gramera de tienda: una cifra así es un dedo que se resbaló.
    private const MAXIMO_KG = 1000;

    // Con `peso_kg` la línea queda pesada; sin él conserva lo pesado si nada de lo pedido cambió.
    /**
     * @param  list<array<string, mixed>>  $items  Las líneas ya validadas, en el orden de `$mandadas`.
     * @param  list<array<string, mixed>>  $mandadas  Lo que escribió la tienda: de ahí sale `peso_kg`.
     * @param  array<int, array<string, mixed>>  $antes  Las líneas que ya tenía el servidor.
     * @param  bool  $exigir  Confirmar o mandar una tarjeta nueva: todo lo al peso va pesado.
     * @return list<array<string, mixed>>
     *
     * @throws PesoDeLaPreorden
     */
    public function pesar(array $items, array $mandadas, array $antes, int $negocioId, bool $exigir): array
    {
        $unidades = $this->unidades($negocioId, $items);
        $tope = (float) Ajustes::valor('operacion.desvio_peso_max');
        $quedan = [];

        foreach (array_values($items) as $n => $i) {
            $mandada = $mandadas[$n] ?? [];
            $peso = is_array($mandada) ? ($mandada['peso_kg'] ?? null) : null;
            $sigue = self::pesadoQueSigue($i, $antes);
            $original = self::pedidoOriginal($i, $antes);
            // Solo vale el pesado que calcula el servidor: el que llega escrito se ignora.
            unset($i['peso_kg'], $i['pesado']);
            $id = (int) ($i['product_id'] ?? 0);
            $unidad = $unidades[$id] ?? (string) ($i['sale_unit'] ?? UnidadDeVenta::UNIDAD);

            if (! in_array($unidad, self::SE_PESAN, true)) {
                $quedan[] = $i;

                continue;
            }

            $i = match (true) {
                $peso !== null => $this->conPeso($i, $peso, $unidad, $tope, $original),
                $sigue !== null => [...$i, 'pesado' => $sigue],
                default => $i,
            };

            if ($exigir && ! isset($i['pesado'])) {
                throw new PesoDeLaPreorden(self::FALTA_PESAR, 'Pesa los productos al peso antes de confirmar.');
            }

            $quedan[] = $i;
        }

        return $quedan;
    }

    // La tarjeta nueva: la de la tienda va pesada; la del cliente no trae pesos escritos por él.
    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>
     *
     * @throws PesoDeLaPreorden
     */
    public function tarjetaNueva(int $negocioId, array $t, bool $deLaTienda): array
    {
        $items = array_values(array_filter((array) ($t['items'] ?? []), 'is_array'));

        if ($deLaTienda) {
            $pesadas = $this->pesar($items, $items, [], $negocioId, true);
        } else {
            $pesadas = array_map(function (array $i) {
                unset($i['peso_kg'], $i['pesado']);

                return $i;
            }, $items);
        }

        return $pesadas === $items ? $t : [...$t, 'items' => $pesadas, 'total' => PreordenDelChat::total($pesadas)];
    }

    // Lo que ya pesó el servidor sigue valiendo si el producto y lo pedido son los mismos.
    /**
     * @param  array<string, mixed>  $i
     * @param  array<int, array<string, mixed>>  $antes
     * @return array<string, mixed>|null
     */
    public static function pesadoQueSigue(array $i, array $antes): ?array
    {
        $id = (int) ($i['product_id'] ?? 0);
        $era = collect($antes)->first(fn ($a) => is_array($a) && (int) ($a['product_id'] ?? 0) === $id);

        if (! is_array($era) || ! is_array($era['pesado'] ?? null) || ! self::mismoPedido($era, $i)) {
            return null;
        }

        return $era['pesado'];
    }

    // Lo que pidió el cliente antes de la primera pesada: al volver a pesar no se pierde.
    /**
     * @param  array<string, mixed>  $i
     * @param  array<int, array<string, mixed>>  $antes
     */
    private static function pedidoOriginal(array $i, array $antes): ?float
    {
        $id = (int) ($i['product_id'] ?? 0);
        $era = collect($antes)->first(fn ($a) => is_array($a) && (int) ($a['product_id'] ?? 0) === $id);
        $pedido = is_array($era) && is_array($era['pesado'] ?? null) ? ($era['pesado']['pedido'] ?? null) : null;

        return is_numeric($pedido) ? (float) $pedido : null;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    public static function mismoPedido(array $a, array $b): bool
    {
        $forma = fn (array $i) => [
            $i['pedido_por'] ?? null, (float) ($i['quantity'] ?? 0),
            round((float) ($i['requested_qty'] ?? 0), 3), round((float) ($i['requested_value'] ?? 0), 2),
        ];

        return $forma($a) === $forma($b);
    }

    // Igual a lo pedido al 100 se queda como se pidió; si no, se cobra el peso real.
    /**
     * @param  array<string, mixed>  $i
     * @return array<string, mixed>
     */
    private function conPeso(array $i, mixed $peso, string $unidad, float $tope, ?float $original = null): array
    {
        $nombre = (string) ($i['name'] ?? 'ese producto');
        $kg = is_numeric($peso) ? round((float) $peso, 3) : 0.0;
        $cantidad = round(self::enLaUnidad($kg, $unidad), 3);

        if ($kg <= 0 || $kg > self::MAXIMO_KG || $cantidad <= 0) {
            throw new PesoDeLaPreorden(self::PESO_INVALIDO, "Revisa el peso de {$nombre}.");
        }

        $precio = (float) ($i['price'] ?? 0);
        $pedida = self::cantidadPedida($i, $precio);

        // El mismo tope del pesaje del pedido: sin él, $8.000 de queso se volvían $80.000 sin aceptarlo.
        if ($pedida > 0 && $tope > 0 && abs($cantidad - $pedida) / $pedida > $tope) {
            throw new PesoDeLaPreorden(self::FUERA_DE_TOPE, "Ese peso de {$nombre} se aleja mucho de lo pedido.");
        }

        $pedido = Pesos::alCien(PreordenDelChat::importe($i));
        // `pedido`: lo que pidió el cliente, para que la tarjeta diga «(pediste $6.000)».
        $pesado = ['kg' => self::numero($kg), 'cantidad' => self::numero($cantidad), 'unidad' => $unidad,
            'pedido' => self::numero((float) ($original ?? $pedido))];

        if (Pesos::alCien($precio * $cantidad) === $pedido) {
            return [...$i, 'pesado' => $pesado];
        }

        // Al peso `quantity` cuenta toques: lo que se cobra va en `requested_qty`.
        $linea = [...$i, 'quantity' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => self::numero($cantidad), 'pesado' => $pesado];
        unset($linea['requested_value']);

        return $linea;
    }

    // Lo pedido en la unidad de venta: por valor es la plata entre el precio, como al despachar.
    /** @param  array<string, mixed>  $i */
    private static function cantidadPedida(array $i, float $precio): float
    {
        return match (true) {
            ($i['pedido_por'] ?? null) === 'valor' => $precio > 0 ? (float) ($i['requested_value'] ?? 0) / $precio : 0.0,
            ($i['pedido_por'] ?? null) === 'cantidad' && isset($i['requested_qty']) => (float) $i['requested_qty'],
            default => (float) ($i['quantity'] ?? 0),
        };
    }

    // La libra son 500 g (`UnidadDeVenta::GRAMOS_POR_LIBRA`).
    public static function enLaUnidad(float $kg, string $unidad): float
    {
        return match ($unidad) {
            UnidadDeVenta::LIBRA => $kg * 1000 / UnidadDeVenta::GRAMOS_POR_LIBRA,
            UnidadDeVenta::GRAMO => $kg * 1000,
            default => $kg,
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, string> producto => unidad de la app
     */
    private function unidades(int $negocioId, array $items): array
    {
        $ids = array_values(array_filter(array_map(fn ($i) => (int) ($i['product_id'] ?? 0), $items)));

        return DB::table('business_products')->where('business_id', $negocioId)->whereIn('product_id', $ids)
            ->get(['product_id', 'sale_unit', 'display_unit'])
            ->mapWithKeys(fn ($o) => [(int) $o->product_id => UnidadDeVenta::deLaV3($o->sale_unit, $o->display_unit)])
            ->all();
    }

    private static function numero(float $n): int|float
    {
        return $n == floor($n) ? (int) $n : $n;
    }
}
