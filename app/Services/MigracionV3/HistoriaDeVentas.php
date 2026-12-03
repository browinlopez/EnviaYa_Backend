<?php

declare(strict_types=1);

namespace App\Services\MigracionV3;

/** Pedidos y ventas de mostrador de MySQL traducidos: el plan de cada uno y sus líneas en la V3. */
final class HistoriaDeVentas
{
    /** @var array<string, int> negocio|producto => oferta */
    private array $ofertas = [];

    /** @var array<int, string|null> pedido => estado del pago en MySQL */
    private array $estadoDelPago = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $lineasPorPedido = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $lineasPorVenta = [];

    public function __construct(private readonly Contexto $c)
    {
        foreach ($c->filas('products_business') as $pb) {
            $this->ofertas[$pb['busines_id'].'|'.$pb['products_id']] = (int) $pb['busines_products_id'];
        }
        foreach ($c->filas('payments') as $p) {
            if ($p['orderSales_id'] !== null) {
                $this->estadoDelPago[(int) $p['orderSales_id']] = $p['status'];
            }
        }
        foreach ($c->filas('orderssales_detail') as $d) {
            $this->lineasPorPedido[(int) $d['orderSales_id']][] = $d;
        }
        foreach ($c->filas('ventas_mostrador_lineas') as $l) {
            $this->lineasPorVenta[(int) $l['venta_id']][] = $l;
        }
    }

    public function oferta(int $negocio, int $producto): ?int
    {
        return $this->ofertas[$negocio.'|'.$producto] ?? null;
    }

    /** @param array<string, mixed> $o */
    public function plan(array $o): array
    {
        return Transformaciones::planDelPedido($o, $this->estadoDelPago[(int) $o['orderSales_id']] ?? null);
    }

    /**
     * @param  array<string, mixed>  $o
     * @return list<array<string, mixed>> con `business_product_id` resuelto (nulo si no hay oferta)
     */
    public function lineasDelPedido(array $o): array
    {
        return array_map(function ($d) use ($o) {
            $pesada = $d['sale_unit'] !== 'unidad' && $d['qty_final'] !== null;
            $cantidad = $d['sale_unit'] === 'unidad' ? (float) $d['amount'] : (float) ($d['qty_final'] ?? $d['qty_requested'] ?? $d['amount']);

            return [
                ...Transformaciones::linea($d['sale_unit'], $cantidad, (float) $d['unit_price'], $d['line_total'] !== null ? (float) $d['line_total'] : null, $d['pedido_por']),
                'id' => (int) $d['orderDet_id'],
                'business_product_id' => $this->oferta((int) $o['busines_id'], (int) $d['product_id']),
                'product_id' => (int) $d['product_id'],
                'requested' => $d['qty_requested'] !== null ? (float) $d['qty_requested'] : null,
                'sale_unit_antes' => $d['sale_unit'],
                'unit_cost' => $d['unit_cost'],
                'weighed_at' => $pesada ? $d['weighed_at'] : null,
                'weighed_by' => $pesada ? $d['weighed_by'] : null,
            ];
        }, $this->lineasPorPedido[(int) $o['orderSales_id']] ?? []);
    }

    /**
     * @param  array<string, mixed>  $v
     * @return list<array<string, mixed>>
     */
    public function lineasDelMostrador(array $v): array
    {
        return array_map(fn ($l) => [
            ...Transformaciones::linea($l['sale_unit'], (float) $l['cantidad'], (float) $l['unit_price'], (float) $l['line_total'], $l['pedido_por']),
            'id' => (int) $l['linea_id'],
            'business_product_id' => $this->oferta((int) $v['busines_id'], (int) $l['products_id']),
            'product_id' => (int) $l['products_id'],
            'name' => $l['nombre'],
            'sale_unit_antes' => $l['sale_unit'],
            'unit_cost' => $l['unit_cost'],
        ], $this->lineasPorVenta[(int) $v['venta_id']] ?? []);
    }

    // Lo que la historia mueve en cada oferta: lo descontado (entregado o pagado) y lo apartado.
    /** @return array<int, array{consumido: float, apartado: float}> */
    public function movimientosPorOferta(): array
    {
        $por = [];
        $sumar = function (array $lineas, string $clave) use (&$por) {
            foreach ($lineas as $l) {
                if ($l['business_product_id'] !== null) {
                    $por[$l['business_product_id']] ??= ['consumido' => 0.0, 'apartado' => 0.0];
                    $por[$l['business_product_id']][$clave] += $l['quantity'];
                }
            }
        };

        foreach ($this->c->filas('orderssales') as $o) {
            $reserva = $this->plan($o)['reserva'];
            if ($reserva !== 'none') {
                $sumar($this->lineasDelPedido($o), $reserva === 'consumed' ? 'consumido' : 'apartado');
            }
        }
        foreach ($this->c->filas('ventas_mostrador') as $v) {
            if ($v['estado_pago'] === 'pagada') {
                $sumar($this->lineasDelMostrador($v), 'consumido');
            }
        }

        return $por;
    }

    // Las ventas de mostrador van después de los pedidos: el id de la V3 es este desfase + su id.
    public function desfaseDelMostrador(): int
    {
        return (int) collect($this->c->filas('orderssales'))->max('orderSales_id');
    }

    public function desfaseDeLineasDelMostrador(): int
    {
        return (int) collect($this->c->filas('orderssales_detail'))->max('orderDet_id');
    }
}
