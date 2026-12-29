<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Business;
use App\Models\Chat\Preorden;
use App\Models\User;
use App\Support\Pesos;
use App\Support\UnidadDeVenta;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Decisión del dueño (2026-12-28): el cliente cambia su pedido antes de pagar; la tienda lo revisa.
final class CambioDelCliente
{
    private const MAXIMO_POR_LINEA = 999;

    private const LARGO_DE_LA_NOTA = 80;

    public function __construct(
        private readonly PreordenDelChat $preordenes,
        private readonly EconomiaDelPedido $economia,
    ) {}

    // La tarjeta vuelve a la tienda como pedido del cliente: así nadie la paga sin que ella la vea.
    /**
     * @param  array<string, mixed>  $antes  La tarjeta guardada, con las líneas de la tabla.
     * @param  array<string, mixed>  $despues
     * @return array<string, mixed>|string
     */
    public function cambiar(Preorden $fila, int $yo, array $antes, array $despues): array|string
    {
        $motivo = $this->noSePuede($fila);

        if ($motivo !== null) {
            return $motivo;
        }

        $negocioId = (int) $fila->business_id;
        $pedidas = collect($antes['items'] ?? [])->keyBy(fn ($i) => (int) ($i['product_id'] ?? 0));
        $items = $this->lineas($pedidas, array_values((array) ($despues['items'] ?? [])), $negocioId);

        if (is_string($items)) {
            return $items;
        }

        if ($this->mismasLineas($antes['items'] ?? [], $items)) {
            return 'sin_cambios';
        }

        $this->preordenes->sinAgotados($negocioId, $items, $pedidas);
        // Contra lo que la tienda vio la última vez: dos cambios seguidos se leen como uno.
        $base = $antes['cambio_del_cliente']['base'] ?? $antes['items'] ?? [];
        $cambio = $this->queCambio($base, $items, $negocioId);
        $nombre = strtok(trim((string) User::whereKey($yo)->value('name')), ' ') ?: 'El cliente';

        return [
            ...$antes,
            'de' => 'cliente',
            'status' => PreordenDelChat::PENDIENTE,
            'items' => $items,
            'total' => PreordenDelChat::total($items),
            'ajustada' => false,
            'cambio_del_cliente' => [...$cambio, 'por' => $nombre, 'texto' => self::aviso($nombre, $cambio), 'base' => $base],
        ];
    }

    // Antes de pagar siempre; pagada, cancelada, con el cobro abierto o la tienda cerrada, no.
    private function noSePuede(Preorden $fila): ?string
    {
        $venta = $fila->sale_id === null ? null : (int) $fila->sale_id;

        $motivo = match (true) {
            $fila->estado() === PreordenDelChat::CANCELADA => 'cerrada',
            $fila->estado() === PreordenDelChat::PAGADA && ! $this->preordenes->cobroFallido($venta) => 'ya_pagada',
            $venta !== null && DB::table('payments')->where('sale_id', $venta)->where('status', 'pending')->exists() => 'pagando',
            default => null,
        };

        $tienda = Business::find($fila->business_id);

        return $motivo ?? ($tienda !== null && ! $tienda->recibiendo_ahora ? 'negocio_cerrado' : null);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $pedidas
     * @param  list<mixed>  $despues
     * @return list<array<string, mixed>>|string
     */
    private function lineas(Collection $pedidas, array $despues, int $negocioId): array|string
    {
        $ids = array_map(fn ($i) => (int) (is_array($i) ? ($i['product_id'] ?? 0) : 0), $despues);
        [, , $surtido] = $this->economia->preciosDelServidor(array_map(fn ($id) => ['product_id' => $id], $ids), $negocioId);
        $vistos = [];
        $quedan = [];

        foreach ($despues as $i) {
            if (! is_array($i)) {
                return 'cantidad_invalida';
            }

            $id = (int) ($i['product_id'] ?? 0);

            if (in_array($id, $vistos, true)) {
                return 'agregado_repetido';
            }

            $vistos[] = $id;
            $original = $pedidas->get($id);
            // El precio lo pone el servidor: el de la tarjeta si sigue, el del catálogo si es nuevo.
            unset($i['price']);
            $linea = $original !== null
                ? $this->queSigue($original, $i, $surtido[$id] ?? null)
                : $this->queAgrega($i, $negocioId);

            if (is_string($linea)) {
                return $linea;
            }

            $nota = $this->nota($i);

            if ($nota === false) {
                return 'nota_larga';
            }

            unset($linea['nota']);
            $quedan[] = $nota === null ? $linea : [...$linea, 'nota' => $nota];
        }

        return $quedan === [] ? 'sin_productos' : $quedan;
    }

    // Lo que ya estaba: el cliente cambia cuánto lleva; el precio pactado con la tienda se queda.
    /**
     * @param  array<string, mixed>  $original
     * @param  array<string, mixed>  $i
     * @return array<string, mixed>|string
     */
    private function queSigue(array $original, array $i, ?object $oferta): array|string
    {
        $unidad = $oferta->sale_unit ?? $original['sale_unit'] ?? UnidadDeVenta::UNIDAD;

        if (! isset($original['pedido_por']) && ! UnidadDeVenta::esPeso($unidad)) {
            $cantidad = (float) ($i['quantity'] ?? $original['quantity'] ?? 0);

            return $cantidad >= 1 && $cantidad <= self::MAXIMO_POR_LINEA && floor($cantidad) === $cantidad
                ? [...$original, 'quantity' => (int) $cantidad]
                : 'cantidad_invalida';
        }

        // Al peso pasa de libras a plata y al revés, como en la hoja al peso de la app.
        $como = ($i['pedido_por'] ?? $original['pedido_por'] ?? 'cantidad') === 'valor' ? 'valor' : 'cantidad';
        $campo = $como === 'valor' ? 'requested_value' : 'requested_qty';
        $valor = (float) ($i[$campo] ?? ($como === ($original['pedido_por'] ?? null) ? $original[$campo] ?? 0 : 0));
        $tope = $como === 'valor' ? 10_000_000 : UnidadDeVenta::maximo($unidad);

        if ($valor <= 0 || $valor > $tope) {
            return 'cantidad_invalida';
        }

        if ($como === 'valor' && $oferta !== null && ! ($oferta->por_valor ?? false)) {
            return 'no_se_pide_asi';
        }

        $linea = [...$original, 'quantity' => 1, 'pedido_por' => $como, $campo => self::numero($valor)];
        unset($linea[$como === 'valor' ? 'requested_qty' : 'requested_value']);

        // Lo que el cliente cambió vuelve a pesarse; lo que dejó igual conserva su peso.
        if (! PesajeDeLaPreorden::mismoPedido($original, $linea)) {
            unset($linea['pesado']);
        }

        return $linea;
    }

    // Lo nuevo sale del catálogo con las reglas de cuando la tienda agrega, marcado del cliente.
    /**
     * @param  array<string, mixed>  $i
     * @return array<string, mixed>|string
     */
    private function queAgrega(array $i, int $negocioId): array|string
    {
        if (($i['agrega'] ?? false) !== true) {
            return 'producto_no_pedido';
        }

        $linea = $this->preordenes->agregado($i, [], $negocioId);

        // Los motivos de la tienda le hablan al tendero: al cliente se le dice con sus palabras.
        if (is_string($linea)) {
            return ['agregado_no_disponible' => 'no_lo_vende', 'agregado_otra_unidad' => 'no_se_pide_asi'][$linea] ?? $linea;
        }

        // `agrega` es «lo puso la tienda»: lo del cliente se marca aparte y sin «Nuevo».
        unset($linea['agrega']);

        return [...$linea, 'agregado_por' => 'cliente'];
    }

    // Null sin nota y false si se pasa: «maduros» o «la más grande», no una carta.
    /** @param  array<string, mixed>  $i */
    private function nota(array $i): string|false|null
    {
        $nota = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($i['nota'] ?? ''))) ?? '');

        if ($nota === '') {
            return null;
        }

        return mb_strlen($nota) > self::LARGO_DE_LA_NOTA ? false : $nota;
    }

    /**
     * @param  array<int, array<string, mixed>>  $a
     * @param  array<int, array<string, mixed>>  $b
     */
    private function mismasLineas(array $a, array $b): bool
    {
        $forma = fn (array $items) => array_map(fn ($i) => [
            (int) ($i['product_id'] ?? 0), (float) ($i['quantity'] ?? 0), $i['pedido_por'] ?? null,
            (float) ($i['requested_qty'] ?? 0), (float) ($i['requested_value'] ?? 0), (string) ($i['nota'] ?? ''),
        ], array_values($items));

        return $forma($a) === $forma($b);
    }

    // Lo que la tienda tiene que mirar, por producto, para marcarlo en la tarjeta.
    /**
     * @param  array<int, array<string, mixed>>  $base
     * @param  list<array<string, mixed>>  $ahora
     * @return array{agregados: list<array<string, mixed>>, quitados: list<array<string, mixed>>, cambiados: list<array<string, mixed>>, notas: list<array<string, mixed>>}
     */
    private function queCambio(array $base, array $ahora, int $negocioId): array
    {
        $antes = collect($base)->keyBy(fn ($i) => (int) ($i['product_id'] ?? 0));
        $siguen = collect($ahora)->keyBy(fn ($i) => (int) ($i['product_id'] ?? 0));
        $unidades = DB::table('business_products')->where('business_id', $negocioId)
            ->whereIn('product_id', $antes->keys()->merge($siguen->keys())->all())->get(['product_id', 'sale_unit', 'display_unit'])
            ->mapWithKeys(fn ($o) => [(int) $o->product_id => UnidadDeVenta::deLaV3($o->sale_unit, $o->display_unit)]);
        $cuanto = fn (array $i) => self::cuanto($i, $unidades[(int) ($i['product_id'] ?? 0)] ?? UnidadDeVenta::UNIDAD);
        $linea = fn (array $i, array $mas = []) => ['product_id' => (int) $i['product_id'], 'name' => (string) ($i['name'] ?? 'Producto'), ...$mas];
        $cambio = ['agregados' => [], 'quitados' => [], 'cambiados' => [], 'notas' => []];

        foreach ($ahora as $i) {
            $era = $antes->get((int) $i['product_id']);

            if ($era === null) {
                $cambio['agregados'][] = $linea($i, ['cuanto' => $cuanto($i)]);
            } elseif ($cuanto($era) !== $cuanto($i)) {
                $cambio['cambiados'][] = $linea($i, ['antes' => $cuanto($era), 'ahora' => $cuanto($i)]);
            }

            if (($i['nota'] ?? null) !== ($era['nota'] ?? null)) {
                $cambio['notas'][] = $linea($i, ['nota' => $i['nota'] ?? null]);
            }
        }

        foreach ($base as $i) {
            if (! $siguen->has((int) ($i['product_id'] ?? 0))) {
                $cambio['quitados'][] = $linea($i, ['cuanto' => $cuanto($i)]);
            }
        }

        return $cambio;
    }

    // «2 libras», «$5.000» o «3»: como lo dice el mostrador.
    /** @param  array<string, mixed>  $i */
    private static function cuanto(array $i, string $unidad): string
    {
        return match ($i['pedido_por'] ?? null) {
            'valor' => Pesos::texto((float) ($i['requested_value'] ?? 0)),
            'cantidad' => UnidadDeVenta::enPalabras((float) ($i['requested_qty'] ?? 0), $unidad),
            default => (string) self::numero($i['quantity'] ?? 1),
        };
    }

    // «Mirian cambió su pedido: agregó Queso 2 libras; Pan de 1 a 2; quitó Azúcar. Revisa…».
    /** @param  array{agregados: list<array<string, mixed>>, quitados: list<array<string, mixed>>, cambiados: list<array<string, mixed>>, notas: list<array<string, mixed>>}  $c */
    public static function aviso(string $nombre, array $c): string
    {
        $veces = fn (array $l) => $l['cuanto'] === '1' ? $l['name'] : $l['name'].' '.(ctype_digit($l['cuanto']) ? '×'.$l['cuanto'] : $l['cuanto']);
        // Por grupos con punto y coma: «Gaseosa, Pan de 1 a 2» se leía como si el pan fuera agregado.
        $partes = array_filter([
            $c['agregados'] !== [] ? 'agregó '.implode(', ', array_map($veces, $c['agregados'])) : null,
            implode(', ', array_map(fn ($l) => "{$l['name']} de {$l['antes']} a {$l['ahora']}", $c['cambiados'])),
            $c['quitados'] !== [] ? 'quitó '.implode(', ', array_map(fn ($l) => $l['name'], $c['quitados'])) : null,
            $c['notas'] !== [] ? 'notas: '.implode(', ', array_map(
                fn ($l) => $l['nota'] === null ? "{$l['name']} sin nota" : "{$l['name']} «{$l['nota']}»", $c['notas'])) : null,
        ]);
        $cierre = $c['agregados'] !== [] ? 'Revisa si tienes lo que agregó y confirma.' : 'Revísalo y confirma.';

        return $partes === []
            ? "{$nombre} cambió su pedido. {$cierre}"
            : "{$nombre} cambió su pedido: ".implode('; ', $partes).". {$cierre}";
    }

    private static function numero(mixed $valor): int|float
    {
        $n = (float) $valor;

        return $n == floor($n) ? (int) $n : $n;
    }
}
