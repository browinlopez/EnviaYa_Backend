<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Models\Order\DescuentoDeLaVenta;
use App\Services\Conjuntos\UnidadDelConjunto;
use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\HistoriaDeVentas;
use App\Services\MigracionV3\Transformaciones;
use App\Services\PinDeEntrega;
use RuntimeException;

// ADR-005: cada pedido nace `pending` y recorre los pasos de la app; los triggers lo vigilan.
final class Pedidos implements Paso
{
    /** @var array<int, array<string, mixed>> */
    private array $plan = [];

    /** @var array<int, array<string, mixed>> */
    private array $orden = [];

    /** @var array<int, array<string, ?string>> horas de cada venta, ya en UTC */
    private array $hora = [];

    /** @var array<int, array{id: int, intento: int|null, proveedor: string|null}> pago de cada venta */
    private array $pagos = [];

    private Contexto $c;

    public function nombre(): string
    {
        return 'pedidos';
    }

    public function ejecutar(Contexto $c): int
    {
        $this->c = $c;
        $historia = new HistoriaDeVentas($c);
        $compradores = $c->porClave('buyer', 'buyer_id');
        $porPreorden = collect($c->filas('preorders'))->whereNotNull('order_id')->pluck('id', 'order_id')->all();
        $motivos = collect($c->filas('status_history'))->sortBy('history_id')->keyBy('order_id')->all();
        $ventas = [];
        $lineas = [];

        foreach ($c->filas('orderssales') as $o) {
            $id = (int) $o['orderSales_id'];
            $this->orden[$id] = $o;
            $this->plan[$id] = $historia->plan($o);
            $creada = $c->fecha($o['sale_date'] ?? $o['created_at']) ?? $c->momento();
            $lista = $c->fecha($o['ready_at']) ?? $c->fecha($o['dispatched_at']) ?? $creada;
            $salio = $c->fecha($o['dispatched_at']) ?? $lista;
            $cierre = $c->fecha($o['delivery_date']) ?? $c->fecha($o['updated_at']) ?? $salio;
            $this->hora[$id] = [
                'creada' => $creada, 'lista' => max($lista, $creada), 'salio' => max($salio, $creada),
                'llego' => $c->fecha($o['llego_at']), 'cierre' => max($cierre, $creada),
                'cancelada' => max($c->fecha($o['updated_at']) ?? $creada, $creada),
            ];

            $ventas[] = [
                'id' => $id, 'business_id' => $o['busines_id'], 'buyer_id' => $o['buyer_id'],
                'created_by' => $compradores[$o['buyer_id']]['user_id'] ?? null,
                'channel' => isset($porPreorden[$id]) ? 'chat' : 'app',
                'fulfillment_type' => $o['pickup'] ? 'pickup' : 'delivery',
                'status' => $this->plan[$id]['venta'] === 'draft' ? 'draft' : 'pending',
                'currency' => $o['currency'] ?: 'COP', 'subtotal' => $o['subtotal'], 'delivery_fee' => $o['domicilio'],
                'discount' => $o['discount'], 'courier_fee' => $o['domiciliary_fee'], 'platform_fee' => $o['platform_fee'],
                'delivery_subsidy' => $o['delivery_subsidy'], 'created_at' => $creada, 'updated_at' => $creada,
            ];

            foreach ($historia->lineasDelPedido($o) as $l) {
                if ($l['business_product_id'] === null) {
                    throw new RuntimeException("La línea {$l['id']} del pedido {$id} no tiene oferta en su tienda.");
                }
                $lineas[] = [
                    'id' => $l['id'], 'sale_id' => $id, 'business_id' => $o['busines_id'],
                    'business_product_id' => $l['business_product_id'], 'product_id' => $l['product_id'],
                    'product_name' => $c->porClave('products', 'products_id')[$l['product_id']]['name'] ?? 'Producto',
                    'sale_unit' => Transformaciones::unidad($l['sale_unit_antes'])['sale_unit'],
                    'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'],
                    'requested_quantity' => $l['requested'] !== null ? round($l['requested'] * Transformaciones::unidad($l['sale_unit_antes'])['factor'], 3) : null,
                    'requested_by_unit' => $l['requested_by_unit'],
                    'unit_cost' => $l['unit_cost'] !== null ? round((float) $l['unit_cost'] / Transformaciones::unidad($l['sale_unit_antes'])['factor'], 4) : null,
                    'weighed_at' => $c->fecha($l['weighed_at']), 'weighed_by' => $l['weighed_by'],
                ];
            }
        }

        $n = $c->insertar('sales', $ventas) + $c->insertar('sale_items', $lineas);
        $this->revisarSubtotales();
        $n += $this->direcciones() + $this->entregas() + $this->descuentos() + $this->pagos();
        $n += $this->cobrarTemprano() + $this->reservar() + $this->confirmar();
        $n += $this->despachar() + $this->entregar() + $this->fallar() + $this->cancelar($motivos);
        $c->mapear('sales', 'orderssales', array_combine(array_keys($this->orden), array_keys($this->orden)));

        return $n;
    }

    /** @return list<int> */
    private function ids(callable $filtro): array
    {
        return array_keys(array_filter($this->plan, $filtro));
    }

    // `guard_sale` exige subtotal = suma de líneas al confirmar; MySQL no lo exigía.
    private function revisarSubtotales(): void
    {
        $malos = $this->c->db()->select(
            'SELECT s.id FROM app.sales s JOIN app.sale_items i ON i.sale_id = s.id WHERE s.id <= ?'
            .' GROUP BY s.id, s.subtotal HAVING s.subtotal <> sum(i.line_total)',
            [max(array_keys($this->orden) ?: [0])],
        );
        if ($malos !== []) {
            throw new RuntimeException(count($malos).' pedidos tienen un subtotal distinto de la suma de sus líneas.');
        }
    }

    private function direcciones(): int
    {
        $c = $this->c;
        $direcciones = $c->porClave('user_address', 'address_id');
        $conjuntos = $c->porClave('residential_complexes', 'complex_id');
        $usuarios = $c->porClave('user', 'user_id');
        $municipios = $c->db()->table('municipalities')->pluck('name', 'id')->all();
        $filas = [];

        foreach ($this->orden as $id => $o) {
            if ($o['pickup'] || $o['address_id'] === null) {
                continue;
            }
            $d = $direcciones[$o['address_id']] ?? null;
            if ($d === null) {
                throw new RuntimeException("El pedido {$id} apunta a una dirección que no existe.");
            }
            $u = $usuarios[$d['user_id']] ?? [];
            // La copia sale de la dirección guardada hoy: MySQL no guardaba la del momento del pedido.
            $filas[] = [
                'sale_id' => $id, 'user_address_id' => $d['address_id'],
                'address_line' => trim(implode(', ', array_filter([$d['street'], $d['address']]))) ?: 'Sin dirección',
                'municipality_name' => $municipios[$d['municipality_id']] ?? null,
                'complex_name' => $conjuntos[$d['complex_id']]['name'] ?? null,
                'tower' => UnidadDelConjunto::codigoDeTorre($d['tower']), 'apartment' => UnidadDelConjunto::codigoDeApartamento($d['apartment']),
                'latitude' => $d['latitude'], 'longitude' => $d['longitude'],
                'recipient_name' => $u['name'] ?? null, 'recipient_phone' => $u['phone'] ?? null,
                'created_at' => $this->hora[$id]['creada'],
            ];
        }

        return $c->insertar('sale_addresses', $filas);
    }

    private function entregas(): int
    {
        $filas = [];
        foreach ($this->orden as $id => $o) {
            $programada = $o['is_scheduled'] ? ($o['pickup'] ? $o['pickup_time'] : $o['delivery_date']) : ($o['pickup'] ? $o['pickup_time'] : null);
            $filas[] = [
                'sale_id' => $id, 'business_id' => $o['busines_id'], 'type' => $o['pickup'] ? 'pickup' : 'delivery',
                'status' => 'pending', 'scheduled_at' => $this->c->fecha($programada),
                'promised_minutes' => $o['promised_minutes'] > 0 ? $o['promised_minutes'] : null,
                'route_polyline' => $o['route_polyline'], 'route_traced_at' => $this->c->fecha($o['route_traced_at']),
                'pin_attempts' => (int) $o['pin_intentos'], 'reminded_at' => $this->c->fecha($o['recordado_at']),
                'reminded_15_at' => $this->c->fecha($o['recordado_15_at']), 'created_at' => $this->hora[$id]['creada'],
            ];
        }

        return $this->c->insertar('sale_fulfillments', $filas);
    }

    // Cada cupón con lo que dijo su canje; la promoción de la tienda se queda con el resto.
    private function descuentos(): int
    {
        $cupones = $this->c->porClave('coupons', 'id');
        $canjes = collect($this->c->filas('coupon_redemptions'))->where('discount', '>', 0)->sortBy('id')->groupBy('order_id');
        $promociones = collect($this->c->filas('orders_promotions'))->whereNotNull('promotion_id')->sortBy('promOrd_id')
            ->groupBy('orderSales_id');
        $filas = [];

        foreach ($this->orden as $id => $o) {
            // Todas las filas con las mismas columnas: van en un solo INSERT.
            $base = ['sale_id' => $id, 'business_id' => $o['busines_id'], 'coupon_id' => null, 'promotion_id' => null,
                'advertiser_id' => null, 'created_at' => $this->hora[$id]['creada']];
            $deCupones = 0.0;
            foreach ($canjes[$id] ?? [] as $r) {
                $filas[] = array_merge($base, $this->filaDelCupon($id, $o, $cupones[$r['coupon_id']] ?? null, (float) $r['discount']));
                $deCupones = round($deCupones + (float) $r['discount'], 2);
            }

            $resto = round((float) $o['discount'] - $deCupones, 2);
            $promos = collect($promociones[$id] ?? [])->pluck('promotion_id')->unique()->values();
            if ($resto < 0) {
                throw new RuntimeException("Los cupones del pedido {$id} suman {$deCupones}, más que su descuento ({$o['discount']}).");
            }
            if ($resto > 0 && $promos->isEmpty() && $deCupones == 0 && ($o['coupon_id'] ?? null) !== null) {
                // Sin canje pero con el cupón en el pedido: todo el descuento es de ese cupón.
                $filas[] = array_merge($base, $this->filaDelCupon($id, $o, $cupones[$o['coupon_id']] ?? null, $resto));
                $this->c->hallazgo('orderssales', $id, 'cupon_sin_canje', 'el descuento entero va al cupón del pedido');

                continue;
            }
            if ($resto > 0 && $promos->isEmpty()) {
                throw new RuntimeException("El pedido {$id} tiene {$resto} de descuento sin promoción ni cupón que lo expliquen.");
            }
            if ($promos->count() > 1) {
                $this->c->hallazgo('orderssales', $id, 'varias_promociones', 'MySQL no guardó el monto de cada una: el resto va a la primera');
            }
            if ($resto > 0) {
                $filas[] = array_merge($base, ['promotion_id' => $promos[0], 'type' => 'promotion', 'amount' => $resto, 'funding_source' => 'business']);
            } elseif ($promos->isNotEmpty() && (float) $o['discount'] > 0) {
                $this->c->hallazgo('orderssales', $id, 'promocion_sin_monto', 'los cupones cubren todo el descuento: la promoción no deja fila');
            }
        }

        return $this->c->insertar('sale_discounts', $filas);
    }

    /**
     * @param  array<string, mixed>  $o
     * @param  array<string, mixed>|null  $cupon
     * @return array<string, mixed>
     */
    private function filaDelCupon(int $id, array $o, ?array $cupon, float $monto): array
    {
        if ($cupon === null) {
            throw new RuntimeException("El pedido {$id} usó un cupón que no existe en MySQL.");
        }
        if ($cupon['business_id'] !== null && (int) $cupon['business_id'] !== (int) $o['busines_id']) {
            throw new RuntimeException("El pedido {$id} usó el cupón {$cupon['id']}, que es de otra tienda.");
        }

        return ['coupon_id' => $cupon['id'], 'type' => 'coupon', 'amount' => round($monto, 2), 'advertiser_id' => $cupon['advertiser_id'],
            'funding_source' => DescuentoDeLaVenta::quienPagaElCupon($cupon['advertiser_id'], $cupon['business_id'])];
    }

    // ADR-006: un pago por pedido (el de MySQL si existe) e intento/transacción cuando hubo Bold.
    private function pagos(): int
    {
        $c = $this->c;
        $deMysql = collect($c->filas('payments'))->whereNotNull('orderSales_id')->keyBy('orderSales_id')->all();
        $intentos = collect($c->filas('payment_intents'))->sortBy('id')->keyBy('orderSales_id')->all();
        $codigos = $c->db()->table('payment_methods')->pluck('code', 'id')->all();
        $intentosV3 = [];
        $pagos = [];
        $parejas = $c->db()->table('payment_method_forms')->get()->map(fn ($f) => $f->payment_method_id.'|'.$f->payment_form_id)->flip()->all();
        $sinForma = 0;

        foreach ($this->orden as $id => $o) {
            if ((float) $o['total'] <= 0) {
                continue;
            }
            $plan = $this->plan[$id];
            $p = $deMysql[$id] ?? null;
            $i = $intentos[$id] ?? null;
            $estadoDelIntento = match ($plan['pago']) {
                'succeeded', 'refunded' => 'succeeded', 'failed' => 'failed', 'cancelled' => 'cancelled', default => 'pending',
            };

            // Capturar con la venta abierta pide la transacción confirmada (ADR-006 hecho 1).
            if ($i === null && $plan['en_linea'] && $plan['pago'] === 'succeeded' && $plan['venta'] === 'pending') {
                $c->hallazgo('orderssales', $id, 'intento_sintetizado', 'pago en línea sin intento en MySQL: se crea su intento');
                $i = ['id' => null, 'bold_reference_id' => "ORD-{$id}-migracion", 'amount' => $o['total'], 'currency' => 'COP', 'payload' => null, 'response' => null, 'created_at' => $o['sale_date']];
            }

            if ($i !== null) {
                $i['id'] ??= (int) $c->db()->table('payment_intents')->insertGetId([
                    'sale_id' => $id, 'provider' => 'bold', 'provider_reference' => $i['bold_reference_id'],
                    'amount' => $i['amount'], 'currency' => $i['currency'] ?: 'COP', 'status' => $estadoDelIntento,
                    'created_at' => $c->fecha($i['created_at']) ?? $this->hora[$id]['creada'], 'updated_at' => $c->momento(),
                ]);
                if (! isset($intentosV3[$i['id']]) && $c->db()->table('payment_intents')->where('id', $i['id'])->doesntExist()) {
                    $c->insertar('payment_intents', [[
                        'id' => $i['id'], 'sale_id' => $id, 'provider' => 'bold', 'provider_reference' => $i['bold_reference_id'],
                        'amount' => $i['amount'], 'currency' => $i['currency'] ?: 'COP', 'status' => $estadoDelIntento,
                        'payload' => $i['payload'], 'response' => $i['response'],
                        'created_at' => $c->fecha($i['created_at']) ?? $this->hora[$id]['creada'],
                        'updated_at' => $c->fecha($i['updated_at'] ?? null) ?? $c->momento(),
                    ]]);
                }
                $intentosV3[$i['id']] = true;
            }

            // La FK exige una pareja medio–forma de la semilla; la que MySQL no validaba queda sin forma.
            $forma = $p['forms_id'] ?? $o['forms_id'];
            if ($forma !== null && ! isset($parejas[$o['methods_id'].'|'.$forma])) {
                $forma = null;
                $sinForma++;
            }
            $efectivo = (int) $o['methods_id'] === Transformaciones::EFECTIVO;
            $bold = $plan['en_linea'] && ($p['provider'] ?? 'bold') === 'bold';
            $pago = [
                'sale_id' => $id, 'business_id' => $o['busines_id'], 'payment_method_id' => $o['methods_id'],
                'payment_form_id' => $forma, 'payment_intent_id' => $i['id'] ?? null,
                'provider' => $bold ? 'bold' : null, 'provider_payment_id' => $bold ? ($p['provider_payment_id'] ?? null) : null,
                'amount' => $o['total'], 'currency' => $o['currency'] ?: 'COP', 'status' => 'pending',
                'idempotency_key' => $i !== null ? "intento:{$i['id']}" : "pedido:{$id}",
                'created_at' => $this->hora[$id]['creada'], 'updated_at' => $this->hora[$id]['creada'],
            ];
            if ($p !== null) {
                $pago['id'] = $p['payments_id'];
            }
            $pagos[] = $pago;
            $this->plan[$id]['efectivo'] = $efectivo;
            $this->plan[$id]['pagado_en'] = $c->fecha($p['payment_date'] ?? null);
            $this->plan[$id]['paga_con'] = $efectivo && $o['cash_tendered'] !== null && (float) $o['cash_tendered'] >= (float) $o['total'] ? $o['cash_tendered'] : null;
            $this->plan[$id]['respuesta'] = $p !== null && $p['provider_snapshot'] !== null
                ? json_encode([...(json_decode((string) $p['provider_snapshot'], true) ?: []), 'redirect_url' => $p['redirect_url'], 'qr_payload' => $p['qr_payload'], 'qr_expires_at' => $p['qr_expires_at']])
                : null;
            $this->plan[$id]['metodo'] = $codigos[$o['methods_id']] ?? 'cash';
        }

        foreach ($pagos as $pago) {
            $c->db()->table('payments')->insert($pago);
        }
        if ($sinForma > 0) {
            $c->hallazgo('orderssales', null, 'forma_de_pago_invalida', "{$sinForma} pagos con una forma que no va con su medio: forma nula");
        }
        foreach ($c->db()->table('payments')->whereIn('sale_id', array_keys($this->orden))->orderBy('id')->get() as $p) {
            $this->pagos[(int) $p->sale_id] ??= ['id' => (int) $p->id, 'intento' => $p->payment_intent_id, 'proveedor' => $p->provider_payment_id];
        }

        // ADR-006 hecho 3: el rechazo de la pasarela deja el pago fallido y la venta escondida en `draft`.
        $fallidos = array_values(array_filter(array_map(fn ($id) => $this->pagos[$id]['id'] ?? null, $this->ids(fn ($p) => $p['pago'] === 'failed'))));

        return count($pagos) + count($intentosV3) + $c->actualizar('payments', array_map(fn ($id) => ['id' => $id, 'status' => 'failed'], $fallidos));
    }

    // Fiado y pasarela ya confirmada se capturan con la venta aún abierta (ADR-006 hecho 1).
    private function cobrarTemprano(): int
    {
        $ids = $this->ids(fn ($p) => $p['fiado'] && in_array($p['pago'], ['succeeded', 'refunded'], true)
            || ($p['en_linea'] && $p['pago'] === 'succeeded' && $p['venta'] === 'pending'));
        $n = $this->capturar($ids);

        $cuentas = $this->c->db()->table('store_credits')->get()->keyBy(fn ($s) => $s->business_id.'|'.$s->user_id);
        $consumos = collect($this->c->filas('store_credit_movements'))->where('type', 'consumo')->keyBy('order_id')->all();
        $compradores = $this->c->porClave('buyer', 'buyer_id');
        $cargos = [];

        foreach ($ids as $id) {
            if (! $this->plan[$id]['fiado']) {
                continue;
            }
            $o = $this->orden[$id];
            $cuenta = $cuentas[$o['busines_id'].'|'.($compradores[$o['buyer_id']]['user_id'] ?? 0)] ?? null;
            if ($cuenta === null) {
                throw new RuntimeException("El pedido {$id} es fiado y su cliente no tiene cupo en esa tienda.");
            }
            $m = $consumos[$id] ?? null;
            if ($m === null) {
                $this->c->hallazgo('orderssales', $id, 'cargo_sintetizado', 'pedido fiado sin consumo en MySQL: se crea el cargo');
            }
            $cargo = [
                'store_credit_id' => $cuenta->id, 'type' => 'charge', 'amount' => $o['total'], 'sale_id' => $id,
                'payment_id' => $this->pagoDe($id), 'notes' => $m['notes'] ?? null, 'created_by' => $m['created_by'] ?? null,
                'created_at' => $this->c->fecha($m['created_at'] ?? null) ?? $this->hora[$id]['creada'],
                'updated_at' => $this->c->fecha($m['updated_at'] ?? null) ?? $this->hora[$id]['creada'],
            ];
            if ($m !== null) {
                $cargo['id'] = $m['id'];
            }
            $cargos[] = $cargo;
        }

        foreach ($cargos as $cargo) {
            $this->c->db()->table('store_credit_movements')->insert($cargo);
        }

        return $n + count($cargos);
    }

    /** @param list<int> $ids */
    private function capturar(array $ids): int
    {
        $filas = [];
        foreach ($ids as $id) {
            $pagoId = $this->pagoDe($id);
            if ($pagoId === null) {
                continue;
            }
            $plan = $this->plan[$id];
            $pagado = $plan['pagado_en'] ?? $this->hora[$id][$plan['venta'] === 'completed' ? 'cierre' : 'creada'];
            $fila = ['id' => $pagoId, 'status' => 'succeeded', 'paid_at' => $pagado, 'cash_tendered' => $plan['paga_con'] ?? null, 'payment_transaction_id' => null];

            $intento = $this->pagos[$id]['intento'];
            if ($intento !== null) {
                $fila['payment_transaction_id'] = $this->c->db()->table('payment_transactions')->insertGetId([
                    'payment_intent_id' => $intento, 'sale_id' => $id, 'method' => $plan['metodo'], 'status' => 'succeeded',
                    'amount' => $this->orden[$id]['total'], 'currency' => 'COP',
                    'provider_transaction_id' => $this->pagos[$id]['proveedor'],
                    'response' => $plan['respuesta'] ?? null, 'created_at' => $pagado, 'updated_at' => $pagado,
                ]);
            }
            $filas[] = $fila;
        }

        return $this->c->actualizar('payments', $filas);
    }

    private function pagoDe(int $ventaId): ?int
    {
        return $this->pagos[$ventaId]['id'] ?? null;
    }

    // ADR-004 §3: aparta al pedir; lo entregado consume esta reserva más abajo.
    private function reservar(): int
    {
        $ids = $this->ids(fn ($p) => $p['reserva'] !== 'none');
        $vence = $this->c->ahora->addHours(48)->utc()->format('Y-m-d H:i:sP');
        $n = 0;
        foreach (array_chunk($ids, 500) as $lote) {
            $n += $this->c->db()->affectingStatement(
                'INSERT INTO app.inventory_reservations (business_product_id, sale_id, sale_item_id, business_id, product_id,'
                .' quantity, status, expires_at, batch_id, created_at)'
                .' SELECT i.business_product_id, i.sale_id, i.id, i.business_id, i.product_id, i.quantity, \'active\', ?::timestamptz,'
                .' (SELECT b.id FROM app.inventory_batches b WHERE b.business_product_id = i.business_product_id ORDER BY b.id LIMIT 1),'
                .' s.created_at FROM app.sale_items i JOIN app.sales s ON s.id = i.sale_id'
                .' WHERE i.sale_id IN ('.implode(',', array_map('intval', $lote)).') ORDER BY i.id',
                [$vence],
            );
        }

        return $n;
    }

    private function confirmar(): int
    {
        $filas = array_map(fn ($id) => [
            'id' => $id, 'status' => 'confirmed', 'confirmed_at' => $this->hora[$id]['creada'], 'accepted_at' => $this->hora[$id]['creada'],
        ], $this->ids(fn ($p) => in_array($p['venta'], ['confirmed', 'completed'], true)));

        $n = $this->c->actualizar('sales', $filas);

        // Lo pagado en línea de un pedido abierto que ya se aceptó se captura confirmado.
        return $n + $this->capturar($this->ids(fn ($p) => $p['venta'] === 'confirmed' && $p['pago'] === 'succeeded' && ! $p['fiado']));
    }

    private function despachar(): int
    {
        $c = $this->c;
        $listas = $this->ids(fn ($p) => $p['venta'] !== 'cancelled' && $p['entrega'] !== 'pending' && $p['venta'] !== 'draft');
        $n = $c->actualizar('sale_fulfillments', array_map(fn ($id) => ['sale_id' => $id, 'status' => 'ready', 'ready_at' => $this->hora[$id]['lista']], $listas), 'sale_id');

        $domiciliarios = $c->porClave('domiciliary', 'domiciliary_id');
        $asignadas = $this->ids(fn ($p) => $p['asignacion']);
        foreach ($asignadas as $id) {
            $o = $this->orden[$id];
            $usuario = $domiciliarios[$o['domiciliary_id']]['user_id'] ?? null;
            $asignacion = (int) $c->db()->table('delivery_assignments')->insertGetId([
                'sale_id' => $id, 'business_id' => $o['busines_id'], 'courier_id' => $o['domiciliary_id'],
                'assigned_at' => $this->hora[$id]['salio'],
            ]);
            $this->plan[$id]['asignacion_id'] = $asignacion;
            $this->plan[$id]['domiciliario_usuario'] = $usuario;
            $c->insertar('delivery_events', [
                ['delivery_assignment_id' => $asignacion, 'event_type' => 'assigned', 'created_at' => $this->hora[$id]['salio']],
            ]);
            if ($this->plan[$id]['venta'] !== 'cancelled') {
                $c->insertar('delivery_events', [[
                    'delivery_assignment_id' => $asignacion, 'event_type' => 'picked_up', 'actor_id' => $usuario, 'created_at' => $this->hora[$id]['salio'],
                ]]);
            }
            $n += 1;
        }

        $enCamino = array_values(array_filter($asignadas, fn ($id) => $this->plan[$id]['venta'] !== 'cancelled'));
        $n += $c->actualizar('sale_fulfillments', array_map(fn ($id) => ['sale_id' => $id, 'status' => 'dispatched', 'dispatched_at' => $this->hora[$id]['salio']], $enCamino), 'sale_id');

        $llegaron = array_values(array_filter($enCamino, fn ($id) => $this->plan[$id]['llego']));
        foreach ($llegaron as $id) {
            $c->insertar('delivery_events', [[
                'delivery_assignment_id' => $this->plan[$id]['asignacion_id'], 'event_type' => 'arrived',
                'actor_id' => $this->plan[$id]['domiciliario_usuario'], 'created_at' => max($this->hora[$id]['llego'], $this->hora[$id]['salio']),
            ]]);
        }
        $n += $c->actualizar('sale_fulfillments', array_map(fn ($id) => ['sale_id' => $id, 'status' => 'arrived', 'arrived_at' => $this->hora[$id]['llego']], $llegaron), 'sale_id');

        // ADR-005 §3: el PIN se deriva del id; el de MySQL en claro no se pasa.
        $abiertas = array_values(array_filter($enCamino, fn ($id) => $this->plan[$id]['venta'] === 'confirmed' && $this->plan[$id]['entrega'] !== 'failed'));

        return $n + $c->actualizar('sale_fulfillments', array_map(fn ($id) => [
            'sale_id' => $id, 'delivery_pin_hash' => PinDeEntrega::huella($id, PinDeEntrega::de($id)),
        ], $abiertas), 'sale_id');
    }

    // ADR-005 §5 y hecho 6: descuenta, deja el evento, cobra, anota el recaudo y cierra la venta.
    private function entregar(): int
    {
        $c = $this->c;
        $ids = $this->ids(fn ($p) => $p['venta'] === 'completed');
        $n = 0;
        foreach (array_chunk($ids, 500) as $lote) {
            $n += $c->db()->affectingStatement(
                'INSERT INTO app.inventory_movements (business_product_id, batch_id, reservation_id, sale_item_id, movement_type,'
                .' quantity_delta, event_key, created_at)'
                ." SELECT r.business_product_id, r.batch_id, r.id, r.sale_item_id, 'sale', -r.quantity, 'venta:reserva:' || r.id, r.created_at"
                ." FROM app.inventory_reservations r WHERE r.status = 'active' AND r.sale_id IN (".implode(',', array_map('intval', $lote)).') ORDER BY r.id',
            );
        }

        foreach ($ids as $id) {
            if (isset($this->plan[$id]['asignacion_id'])) {
                $c->insertar('delivery_events', [[
                    'delivery_assignment_id' => $this->plan[$id]['asignacion_id'], 'event_type' => 'delivered',
                    'actor_id' => $this->plan[$id]['domiciliario_usuario'], 'created_at' => $this->hora[$id]['cierre'],
                ]]);
            }
        }

        $n += $this->capturar(array_values(array_filter($ids, fn ($id) => ! $this->plan[$id]['fiado'])));
        $n += $this->recaudos($ids);

        $n += $c->actualizar('sale_fulfillments', array_map(fn ($id) => [
            'sale_id' => $id, 'status' => 'fulfilled', 'fulfilled_at' => $this->hora[$id]['cierre'],
        ], $ids), 'sale_id');

        return $n + $c->actualizar('sales', array_map(fn ($id) => [
            'id' => $id, 'status' => 'completed', 'completed_at' => $this->hora[$id]['cierre'],
        ], $ids));
    }

    /** @param list<int> $ids */
    private function recaudos(array $ids): int
    {
        $deMysql = collect($this->c->filas('cash_movements'))->where('type', 'recaudo')->keyBy('order_id')->all();
        $filas = [];
        foreach ($ids as $id) {
            $o = $this->orden[$id];
            if (! ($this->plan[$id]['efectivo'] ?? false) || $o['pickup'] || (float) $o['total'] <= 0) {
                continue;
            }
            $m = $deMysql[$id] ?? null;
            if ($m === null || (float) $m['amount'] !== (float) $o['total'] || (int) $m['domiciliary_id'] !== (int) $o['domiciliary_id']) {
                $this->c->hallazgo('orderssales', $id, 'recaudo_ajustado', 'recaudo ausente o distinto del cobro: se escribe el del cobro');
            }
            $fila = [
                'courier_id' => $o['domiciliary_id'], 'type' => 'collection', 'amount' => $o['total'], 'sale_id' => $id,
                'payment_id' => $this->pagoDe($id), 'notes' => $m['notes'] ?? null, 'created_by' => $m['created_by'] ?? null,
                'created_at' => $this->c->fecha($m['created_at'] ?? null) ?? $this->hora[$id]['cierre'],
                'updated_at' => $this->c->fecha($m['updated_at'] ?? null) ?? $this->hora[$id]['cierre'],
            ];
            if ($m !== null && (float) $m['amount'] === (float) $o['total']) {
                $fila['id'] = $m['id'];
            }
            $filas[] = $fila;
        }
        foreach ($filas as $f) {
            $this->c->db()->table('cash_movements')->insert($f);
        }

        return count($filas);
    }

    private function fallar(): int
    {
        $ids = $this->ids(fn ($p) => $p['entrega'] === 'failed');
        foreach ($ids as $id) {
            if (isset($this->plan[$id]['asignacion_id'])) {
                $this->c->insertar('delivery_events', [[
                    'delivery_assignment_id' => $this->plan[$id]['asignacion_id'], 'event_type' => 'failed',
                    'actor_id' => $this->plan[$id]['domiciliario_usuario'], 'created_at' => $this->hora[$id]['cancelada'],
                ]]);
            }
        }

        return $this->c->actualizar('sale_fulfillments', array_map(fn ($id) => ['sale_id' => $id, 'status' => 'failed'], $ids), 'sale_id');
    }

    /** @param array<int, array<string, mixed>> $motivos último `status_history` de cada pedido */
    private function cancelar(array $motivos): int
    {
        $c = $this->c;
        $ids = $this->ids(fn ($p) => $p['venta'] === 'cancelled');
        $reversos = collect($c->filas('store_credit_movements'))->where('type', 'reverso')->keyBy('order_id')->all();
        $n = 0;

        // ADR-006 §4: el fiado cancelado se devuelve con su reverso antes de cancelar la venta.
        foreach (array_filter($ids, fn ($id) => $this->plan[$id]['fiado']) as $id) {
            $pago = $this->pagoDe($id);
            $cargo = $c->db()->table('store_credit_movements')->where('sale_id', $id)->where('type', 'charge')->first();
            if ($pago === null || $cargo === null) {
                continue;
            }
            $hora = $c->fecha($reversos[$id]['created_at'] ?? null) ?? $this->hora[$id]['cancelada'];
            $devolucion = (int) $c->db()->table('payment_refunds')->insertGetId([
                'payment_id' => $pago, 'amount' => $this->orden[$id]['total'], 'status' => 'succeeded',
                'idempotency_key' => "cancelacion:{$id}", 'reason' => 'Pedido cancelado', 'created_at' => $hora, 'confirmed_at' => $hora,
            ]);
            $reverso = [
                'store_credit_id' => $cargo->store_credit_id, 'type' => 'reversal', 'amount' => -(float) $this->orden[$id]['total'],
                'sale_id' => $id, 'refund_id' => $devolucion, 'notes' => $reversos[$id]['notes'] ?? null,
                'created_by' => $reversos[$id]['created_by'] ?? null, 'created_at' => $hora, 'updated_at' => $hora,
            ];
            if (isset($reversos[$id])) {
                $reverso['id'] = $reversos[$id]['id'];
            } else {
                $c->hallazgo('orderssales', $id, 'reverso_sintetizado', 'fiado cancelado sin reverso en MySQL: se crea');
            }
            $c->db()->table('store_credit_movements')->insert($reverso);
            $n += 2;
        }

        foreach (array_chunk($ids, 500) as $lote) {
            $c->db()->table('payments')->whereIn('sale_id', $lote)->where('status', 'pending')->update(['status' => 'cancelled']);
            $c->db()->table('payment_intents')->whereIn('sale_id', $lote)->whereIn('status', ['pending', 'active'])->update(['status' => 'cancelled']);
        }
        $n += $c->actualizar('sale_fulfillments', array_map(fn ($id) => ['sale_id' => $id, 'status' => 'cancelled'], $ids), 'sale_id');

        foreach ($ids as $id) {
            if (isset($this->plan[$id]['asignacion_id'])) {
                $c->insertar('delivery_events', [['delivery_assignment_id' => $this->plan[$id]['asignacion_id'], 'event_type' => 'cancelled', 'created_at' => $this->hora[$id]['cancelada']]]);
                $c->db()->table('delivery_assignments')->where('id', $this->plan[$id]['asignacion_id'])
                    ->update(['ended_at' => $this->hora[$id]['cancelada'], 'end_reason' => 'cancelled']);
            }
        }

        // ADR-005 hecho 10: el motivo y el autor del último cambio de estado pasan a la venta.
        return $n + $c->actualizar('sales', array_map(function ($id) use ($motivos) {
            $motivo = trim((string) ($motivos[$id]['motivo'] ?? ''));

            return [
                'id' => $id, 'status' => 'cancelled', 'cancelled_at' => $this->hora[$id]['cancelada'],
                'cancellation_reason' => $motivo !== '' ? mb_substr($motivo, 0, 500) : null,
                'cancelled_by' => $motivo !== '' ? ($motivos[$id]['created_by'] ?? null) : null,
            ];
        }, $ids));
    }
}
