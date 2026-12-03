<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\HistoriaDeVentas;
use App\Services\MigracionV3\Transformaciones;
use App\Services\Ventas\CajaAutomatica;
use Carbon\CarbonImmutable;
use RuntimeException;

// ADR-005 §2: caja `principal` y un turno por día con ventas; un turno abierto por caja a la vez.
final class Mostrador implements Paso
{
    private Contexto $c;

    private HistoriaDeVentas $historia;

    private int $desfase;

    private int $desfaseDeLineas;

    public function nombre(): string
    {
        return 'mostrador';
    }

    public function ejecutar(Contexto $c): int
    {
        $this->c = $c;
        $this->historia = new HistoriaDeVentas($c);
        $this->desfase = $this->historia->desfaseDelMostrador();
        $this->desfaseDeLineas = $this->historia->desfaseDeLineasDelMostrador();
        $hoy = $c->ahora->setTimezone($c->zonaDelOrigen)->toDateString();
        $porDia = [];

        foreach ($c->filas('ventas_mostrador') as $v) {
            $dia = CarbonImmutable::parse((string) $v['vendida_at'], $c->zonaDelOrigen)->toDateString();
            $porDia[$dia][(int) $v['busines_id']][] = $v;
        }
        ksort($porDia);

        $n = 0;
        foreach ($porDia as $dia => $negocios) {
            foreach ($negocios as $negocio => $ventas) {
                usort($ventas, fn ($a, $b) => [$a['vendida_at'], $a['venta_id']] <=> [$b['vendida_at'], $b['venta_id']]);
                $n += $this->turno($negocio, $ventas, $dia < $hoy);
            }
        }

        $c->mapear('sales', 'ventas_mostrador', collect($c->filas('ventas_mostrador'))
            ->mapWithKeys(fn ($v) => [(int) $v['venta_id'] => $this->desfase + (int) $v['venta_id']])->all());

        return $n;
    }

    /** @param list<array<string, mixed>> $ventas las de un negocio en un día, en orden */
    private function turno(int $negocio, array $ventas, bool $cerrar): int
    {
        $c = $this->c;
        $c->db()->table('cash_registers')->insertOrIgnore(['business_id' => $negocio, 'code' => CajaAutomatica::CODIGO, 'name' => 'Principal']);
        $cajaId = (int) $c->db()->table('cash_registers')->where('business_id', $negocio)->where('code', CajaAutomatica::CODIGO)->value('id');
        $abre = (string) $c->fecha($ventas[0]['vendida_at']);
        $quien = (int) ($ventas[0]['user_id'] ?? 0);
        if ($quien === 0) {
            throw new RuntimeException("La venta de mostrador {$ventas[0]['venta_id']} no dice quién vendió.");
        }

        $turno = (int) $c->db()->table('cash_register_sessions')->insertGetId([
            'cash_register_id' => $cajaId, 'business_id' => $negocio, 'opened_by' => $quien, 'opening_amount' => 0, 'opened_at' => $abre,
        ]);

        $n = 1;
        $planes = [];
        foreach ($ventas as $v) {
            $id = $this->desfase + (int) $v['venta_id'];
            $hora = (string) $c->fecha($v['vendida_at']);
            $planes[$id] = [...Transformaciones::planDelMostrador((string) $v['estado_pago'], ! $cerrar), 'hora' => $hora, 'v' => $v];
            $c->insertar('sales', [[
                'id' => $id, 'business_id' => $negocio, 'created_by' => $v['user_id'], 'channel' => 'pos',
                'fulfillment_type' => 'immediate', 'status' => 'pending', 'currency' => 'COP', 'subtotal' => $v['total'],
                'cash_register_session_id' => $turno, 'created_at' => $hora, 'updated_at' => $hora,
            ]]);
            $n += 1 + $this->lineas($id, $v);
        }

        $vendidas = array_keys(array_filter($planes, fn ($p) => $p['venta'] === 'completed'));
        $n += $c->actualizar('sales', array_map(fn ($id) => ['id' => $id, 'status' => 'confirmed', 'confirmed_at' => $planes[$id]['hora']], $vendidas));

        // ADR-005, excepción: el mostrador descuenta sin apartar y puede dejar el saldo en negativo.
        if ($vendidas !== []) {
            $n += $c->db()->affectingStatement(
                'INSERT INTO app.inventory_movements (business_product_id, batch_id, sale_item_id, movement_type, quantity_delta, event_key, created_by, created_at)'
                .' SELECT i.business_product_id, (SELECT b.id FROM app.inventory_batches b WHERE b.business_product_id = i.business_product_id ORDER BY b.id LIMIT 1),'
                ." i.id, 'sale', -i.quantity, 'mostrador:linea:' || i.id, s.created_by, s.created_at"
                .' FROM app.sale_items i JOIN app.sales s ON s.id = i.sale_id WHERE i.sale_id IN ('.implode(',', $vendidas).') ORDER BY i.id',
            );
        }

        $n += $this->pagos($negocio, $turno, $planes);
        $n += $c->actualizar('sales', array_map(fn ($id) => ['id' => $id, 'status' => 'completed', 'completed_at' => $planes[$id]['hora']], $vendidas));

        $caidas = array_keys(array_filter($planes, fn ($p) => $p['venta'] === 'cancelled'));
        $n += $c->actualizar('sales', array_map(fn ($id) => [
            'id' => $id, 'status' => 'cancelled', 'cancelled_at' => max((string) ($c->fecha($planes[$id]['v']['updated_at']) ?? $planes[$id]['hora']), $planes[$id]['hora']),
        ], $caidas));

        return $n + ($cerrar ? $this->cerrar($turno, $quien, (string) end($planes)['hora']) : 0);
    }

    /** @param array<string, mixed> $v */
    private function lineas(int $ventaId, array $v): int
    {
        $filas = [];
        $lineas = $this->historia->lineasDelMostrador($v);
        foreach ($lineas as $l) {
            if ($l['business_product_id'] === null) {
                throw new RuntimeException("La línea {$l['id']} del mostrador no tiene oferta en su tienda.");
            }
            $u = Transformaciones::unidad($l['sale_unit_antes']);
            $filas[] = [
                'id' => $this->desfaseDeLineas + $l['id'], 'sale_id' => $ventaId, 'business_id' => $v['busines_id'],
                'business_product_id' => $l['business_product_id'], 'product_id' => $l['product_id'],
                'product_name' => trim((string) $l['name']) !== '' ? $l['name'] : 'Producto', 'sale_unit' => $u['sale_unit'],
                'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'],
                'requested_quantity' => $l['requested_by_unit'] !== null ? $l['quantity'] : null, 'requested_by_unit' => $l['requested_by_unit'],
                'unit_cost' => $l['unit_cost'] !== null ? round((float) $l['unit_cost'] / $u['factor'], 4) : null,
            ];
        }

        $total = round(array_sum(array_column($lineas, 'line_total')), 2);
        if ($total !== round((float) $v['total'], 2)) {
            $this->c->hallazgo('ventas_mostrador', $v['venta_id'], 'total_distinto_de_lineas', 'el subtotal V3 es la suma de las líneas');
            $this->c->db()->table('sales')->where('id', $ventaId)->update(['subtotal' => $total]);
        }

        return $this->c->insertar('sale_items', $filas);
    }

    /** @param array<int, array<string, mixed>> $planes */
    private function pagos(int $negocio, int $turno, array $planes): int
    {
        $c = $this->c;
        $n = 0;
        foreach ($planes as $id => $p) {
            $v = $p['v'];
            $total = (float) $c->db()->table('sales')->where('id', $id)->value('total');
            if ($total <= 0) {
                continue;
            }
            $forma = (string) $v['forma_de_pago'];
            $efectivo = $forma === 'efectivo';
            $intento = null;
            if ($v['bold_referencia'] !== null) {
                $intento = (int) $c->db()->table('payment_intents')->insertGetId([
                    'sale_id' => $id, 'provider' => 'bold', 'provider_reference' => $v['bold_referencia'], 'amount' => $total,
                    'currency' => 'COP', 'status' => $p['pago'] === 'succeeded' ? 'succeeded' : $p['pago'], 'created_at' => $p['hora'], 'updated_at' => $p['hora'],
                ]);
            }
            $pago = (int) $c->db()->table('payments')->insertGetId([
                'sale_id' => $id, 'business_id' => $negocio, 'payment_method_id' => Transformaciones::MEDIOS_DEL_MOSTRADOR[$forma] ?? 1,
                'payment_intent_id' => $intento, 'provider' => $intento !== null ? 'bold' : null,
                'provider_payment_id' => $intento !== null ? $v['bold_transaccion'] : null, 'amount' => $total, 'currency' => 'COP',
                'status' => 'pending', 'idempotency_key' => "mostrador:{$id}", 'created_at' => $p['hora'], 'updated_at' => $p['hora'],
            ]);
            $c->db()->table('payments')->where('id', $pago)->update(match ($p['pago']) {
                'succeeded' => [
                    'status' => 'succeeded', 'paid_at' => $p['hora'], 'gateway_fee' => (float) $v['comision_pasarela'],
                    'cash_tendered' => $efectivo && $v['cash_tendered'] !== null && (float) $v['cash_tendered'] >= $total ? $v['cash_tendered'] : null,
                ],
                default => ['status' => $p['pago']],
            });
            $n += 2;

            if ($efectivo && $p['pago'] === 'succeeded') {
                $c->insertar('cash_register_movements', [[
                    'cash_register_session_id' => $turno, 'business_id' => $negocio, 'payment_id' => $pago, 'movement_type' => 'sale',
                    'amount_delta' => $total, 'event_key' => "venta:{$id}", 'created_by' => $v['user_id'], 'created_at' => $p['hora'],
                ]]);
                $n++;
            }
        }

        return $n;
    }

    // ADR-009 §3: sin arqueo del dueño se cierra con lo esperado y la nota fija de la app.
    private function cerrar(int $turno, int $quien, string $hora): int
    {
        $esperado = (float) $this->c->db()->table('cash_register_movements')->where('cash_register_session_id', $turno)->sum('amount_delta');
        $this->c->insertar('cash_register_closures', [[
            'cash_register_session_id' => $turno, 'expected_amount' => $esperado, 'counted_amount' => max(0, $esperado),
            'notes' => CajaAutomatica::NOTA_SIN_ARQUEO, 'created_at' => $hora,
        ]]);
        $this->c->db()->table('cash_register_sessions')->where('id', $turno)->update(['closed_at' => $hora, 'closed_by' => $quien]);

        return 2;
    }
}
