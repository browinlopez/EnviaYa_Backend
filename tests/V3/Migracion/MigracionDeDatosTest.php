<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\FuenteEnMemoria;
use App\Services\MigracionV3\MigradorV3;
use App\Services\MigracionV3\Validacion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

// La migración de punta a punta en la base de pruebas, con una «MySQL» inventada que se deshace.

const MIGRADOR = 'pgsql_v3_migrador';

/** @return array<string, list<array<string, mixed>>> */
function mysqlInventada(): array
{
    $t = '2026-11-20 10:00:00';
    $usuario = fn (int $id, int $rol) => [
        'user_id' => $id, 'name' => "Persona {$id}", 'email' => "p{$id}@ejemplo.invalid", 'email_verified_at' => $t,
        'email_verified_by' => null, 'email_verification_token' => null, 'email_verification_expires_at' => null,
        'password' => 'x', 'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null,
        'remember_token' => null, 'phone' => '3000000000', 'address' => null, 'rol' => $rol, 'area_id' => null,
        'access_level' => 'consulta', 'qualification' => '0.00', 'state' => 1, 'created_at' => $t, 'updated_at' => $t,
        'policy_accepted_at' => null, 'policy_version' => null, 'policy_ip' => 'no-es-ip', 'must_change_password' => 0,
    ];
    $oferta = fn (int $id, int $producto, string $unidad, int $amount, string $peso, string $precio) => [
        'busines_products_id' => $id, 'busines_id' => 1, 'products_id' => $producto, 'category_id' => null, 'price' => $precio,
        'sale_unit' => $unidad, 'amount' => $amount, 'stock_weight' => $peso, 'min_qty' => null, 'step_qty' => null,
        'por_valor' => 0, 'expiration_date' => $producto === 2 ? '2026-01-31' : null, 'qualification' => '0.00',
        'created_at' => $t, 'updated_at' => $t, 'costo' => null,
    ];
    $pedido = fn (int $id, int $estado, int $metodo, string $total, ?int $dom, string $pagoEstado) => [
        'orderSales_id' => $id, 'buyer_id' => 1, 'busines_id' => 1, 'domiciliary_id' => $dom, 'address_id' => 1,
        'methods_id' => $metodo, 'forms_id' => 1, 'total' => $total, 'subtotal' => $total, 'domicilio' => '0.00', 'discount' => '0.00',
        'coupon_id' => null, 'domiciliary_fee' => '0.00', 'platform_fee' => '0.00', 'delivery_subsidy' => '0.00', 'cash_due' => '0.00',
        'cash_tendered' => null, 'weighing_state' => 0, 'weighed_at' => null, 'currency' => 'COP', 'sale_date' => $t, 'state' => $estado,
        'has_review' => 0, 'payment_state' => $pagoEstado, 'pickup' => 0, 'pickup_time' => null, 'delivery_date' => $estado === 4 ? '2026-11-20 11:00:00' : null,
        'dispatched_at' => in_array($estado, [3, 4], true) ? '2026-11-20 10:30:00' : null, 'promised_minutes' => null, 'route_polyline' => null,
        'route_traced_at' => null, 'is_scheduled' => 0, 'created_at' => $t, 'updated_at' => '2026-11-20 12:00:00', 'stock_descontado' => 1,
        'pin_entrega' => '123', 'pin_intentos' => 0, 'llego_at' => null, 'cash_received' => null, 'change_given' => null,
        'ready_at' => null, 'recordado_at' => null, 'recordado_15_at' => null,
    ];
    $linea = fn (int $id, int $pedido, int $producto, int $cantidad, string $precio) => [
        'orderDet_id' => $id, 'orderSales_id' => $pedido, 'product_id' => $producto, 'amount' => $cantidad, 'unit_price' => $precio,
        'sale_unit' => 'unidad', 'pedido_por' => null, 'qty_requested' => null, 'qty_final' => null,
        'line_total' => number_format($cantidad * (float) $precio, 2, '.', ''), 'weighed_at' => null, 'weighed_by' => null, 'unit_cost' => null,
    ];
    $movimiento = fn (int $id, string $tipo, string $monto, ?int $pedido) => [
        'id' => $id, 'store_credit_id' => 1, 'type' => $tipo, 'amount' => $monto, 'order_id' => $pedido, 'notes' => null,
        'comprobante_media_id' => null, 'created_by' => 2, 'created_at' => $t, 'updated_at' => $t,
    ];

    return [
        'user' => [$usuario(1, 1), $usuario(2, 2), $usuario(3, 3)],
        'buyer' => [['buyer_id' => 1, 'user_id' => 1, 'qualification' => '0.00', 'belongs_to_complex' => 0, 'state' => 1]],
        'owner' => [['owner_id' => 1, 'user_id' => 2, 'document_type_id' => null, 'document_number' => null, 'birthdate' => null,
            'contact_secondary' => null, 'notes' => null, 'state' => 1, 'profile_photo' => null]],
        'domiciliary' => [['domiciliary_id' => 1, 'user_id' => 3, 'available' => 1, 'document' => null, 'contract_media_id' => null,
            'contract_signed_at' => null, 'contract_city' => null, 'qualification' => '0.00', 'state' => 1, 'registrado_por_negocio' => null]],
        'business' => [['busines_id' => 1, 'name' => 'Tienda inventada', 'phone' => null, 'address' => null, 'qualification' => '0.00',
            'razonSocial_DCD' => null, 'NIT' => null, 'logo' => null, 'description' => null, 'latitude' => null, 'longitude' => null,
            'municipality_id' => null, 'type' => 1, 'max_courier_cash' => null, 'credit_debt_cap' => null, 'state' => 1,
            'accepting_orders' => 1, 'accepting_changed_at' => null, 'accepting_until' => null, 'created_at' => $t, 'updated_at' => $t]],
        'owner_busines' => [['owner_id' => 1, 'busines_id' => 1, 'state' => 1]],
        'business_domiciliary' => [['busines_id' => 1, 'domiciliary_id' => 1, 'state' => 1]],
        'user_address' => [['address_id' => 1, 'user_id' => 1, 'address' => 'Calle inventada 1', 'street' => null, 'complex_id' => null,
            'tower' => null, 'apartment' => null, 'latitude' => null, 'longitude' => null, 'alias_id' => null, 'state' => 1,
            'municipality_id' => null, 'nombre' => null]],
        'business_user_affiliations' => [['id' => 1, 'user_id' => 1, 'busines_id' => 1, 'address_id' => 1]],
        'products' => array_map(fn ($id) => ['products_id' => $id, 'group_id' => null, 'name' => "Producto {$id}", 'barcode' => null,
            'variante' => null, 'content' => null, 'presentation' => null, 'requiere_frio' => 0, 'description' => null, 'brand' => null,
            'category_id' => null, 'image' => null, 'state' => 1, 'origen' => 'equipo', 'busines_id_propietario' => null,
            'en_catalogo_general' => 1, 'revisado_at' => null, 'created_at' => $t, 'updated_at' => $t], [1, 2, 3]),
        // Unidad con saldo negativo, libra con lote vencido y una oferta sin movimiento.
        'products_business' => [$oferta(1, 1, 'unidad', -2, '0.000', '1000.00'), $oferta(2, 2, 'libra', 0, '3.000', '9000.00'),
            $oferta(3, 3, 'unidad', 7, '0.000', '500.00')],
        'orderssales' => [
            $pedido(1, 4, 1, '3000.00', 1, 'paid'), $pedido(2, 5, 7, '1000.00', null, 'store_credit'),
            $pedido(3, 1, 1, '2000.00', null, 'pending_cash'), $pedido(4, 3, 7, '1000.00', 1, 'store_credit'),
        ],
        'orderssales_detail' => [$linea(1, 1, 1, 3, '1000.00'), $linea(2, 2, 1, 1, '1000.00'), $linea(3, 3, 1, 2, '1000.00'),
            $linea(4, 4, 1, 1, '1000.00')],
        'payments' => [['payments_id' => 1, 'orderSales_id' => 1, 'methods_id' => 1, 'forms_id' => 1, 'provider' => 'cash',
            'provider_payment_id' => null, 'amount' => '3000.00', 'payment_status' => 1, 'status' => 'approved', 'refund_status' => null,
            'provider_snapshot' => null, 'payment_date' => '2026-11-20 11:00:00', 'redirect_url' => null, 'qr_payload' => null, 'qr_expires_at' => null]],
        'cash_movements' => [['id' => 1, 'domiciliary_id' => 1, 'type' => 'recaudo', 'amount' => '3000.00', 'order_id' => 1,
            'deposit_id' => null, 'notes' => null, 'created_by' => 3, 'created_at' => '2026-11-20 11:00:00', 'updated_at' => '2026-11-20 11:00:00']],
        'store_credits' => [['id' => 1, 'busines_id' => 1, 'user_id' => 1, 'credit_limit' => '5000.00', 'created_by' => 2, 'created_at' => $t, 'updated_at' => $t]],
        'store_credit_movements' => [$movimiento(1, 'consumo', '1000.00', 2), $movimiento(2, 'reverso', '-1000.00', 2),
            $movimiento(3, 'consumo', '1000.00', 4), $movimiento(4, 'abono', '-400.00', null)],
        'ventas_mostrador' => [['venta_id' => 1, 'busines_id' => 1, 'user_id' => 2, 'total' => '4500.00', 'forma_de_pago' => 'efectivo',
            'estado_pago' => 'pagada', 'bold_referencia' => null, 'bold_transaccion' => null, 'comision_pasarela' => '0.00',
            'settlement_id' => null, 'cash_tendered' => '5000.00', 'vendida_at' => '2026-11-21 09:00:00', 'updated_at' => '2026-11-21 09:00:00']],
        'ventas_mostrador_lineas' => [
            ['linea_id' => 1, 'venta_id' => 1, 'products_id' => 3, 'nombre' => 'Producto 3', 'sale_unit' => 'unidad', 'pedido_por' => null,
                'cantidad' => '1.000', 'unit_price' => '500.00', 'unit_cost' => null, 'line_total' => '500.00'],
            ['linea_id' => 2, 'venta_id' => 1, 'products_id' => 2, 'nombre' => 'Producto 2', 'sale_unit' => 'libra', 'pedido_por' => 'cantidad',
                'cantidad' => '0.500', 'unit_price' => '8000.00', 'unit_cost' => null, 'line_total' => '4000.00'],
        ],
        'settlements' => [['id' => 1, 'type' => 'business', 'business_id' => 1, 'domiciliary_id' => null, 'period_start' => '2026-11-20',
            'period_end' => '2026-11-20', 'gross' => '3000.00', 'delivery_fees' => '0.00', 'discounts' => '0.00', 'platform_fee' => '0.00',
            'credit_sales' => '0.00', 'carried_in' => '0.00', 'carried_from_id' => null, 'counter_cash' => '0.00', 'counter_qr' => '0.00',
            'net_payable' => '3000.00', 'state' => 2, 'approved_at' => $t, 'paid_at' => '2026-11-22 08:00:00', 'payment_reference' => 'TRF-1',
            'notes' => null, 'created_by' => null, 'created_at' => $t, 'updated_at' => $t]],
        'settlement_items' => [['id' => 1, 'settlement_id' => 1, 'order_id' => 1, 'gross' => '3000.00', 'delivery_fee' => '0.00',
            'discount' => '0.00', 'credit' => '0.00', 'net' => '3000.00']],
        'sessions' => [['id' => 'x']],
        // Los atributos por tipo. Dos casos a proposito: una ficha sin producto y otra repetida.
        'pharmacy_products' => [
            ['pharmacy_product_id' => 1, 'products_id' => 1, 'active_ingredient' => 'Acetaminofen',
                'dosage' => '500 mg', 'presentation' => 'Caja', 'expiration_date' => '2027-06-30'],
            ['pharmacy_product_id' => 2, 'products_id' => 2, 'active_ingredient' => 'Ibuprofeno',
                'dosage' => '400 mg', 'presentation' => 'Blister', 'expiration_date' => null],
            ['pharmacy_product_id' => 3, 'products_id' => 2, 'active_ingredient' => 'Repetido',
                'dosage' => null, 'presentation' => null, 'expiration_date' => null],
            ['pharmacy_product_id' => 4, 'products_id' => 99, 'active_ingredient' => 'Huerfano',
                'dosage' => null, 'presentation' => null, 'expiration_date' => null],
        ],
        'grocery_products' => [
            ['grocery_product_id' => 1, 'products_id' => 3, 'brand' => 'Alpina', 'size' => '1 L',
                'expiration_date' => '2027-01-15'],
        ],
        'restaurant_products' => [
            ['restaurant_product_id' => 1, 'products_id' => 1, 'food_type' => 'Italiana', 'portion_size' => 'Grande',
                'is_vegan' => 0, 'is_gluten_free' => 1, 'allergens' => 'lactosa', 'created_at' => $t, 'updated_at' => $t],
        ],
        'car_parts_products' => [
            ['car_part_product_id' => 1, 'products_id' => 2, 'brand' => 'Toyota', 'model' => 'Corolla',
                'year' => '2015', 'oem_code' => 'OEM-1', 'compatibility' => 'Corolla 2013-2018',
                'created_at' => $t, 'updated_at' => $t],
        ],
    ];
}

function migrarInventada(array $tablas): Contexto
{
    $c = new Contexto(new FuenteEnMemoria($tablas), MIGRADOR, CarbonImmutable::now('UTC'));
    (new MigradorV3)->correr($c, null, fn () => null);

    return $c;
}

// Escribe con el dueño del esquema: solo en una base de pruebas, nunca en la de desarrollo.
beforeEach(function () {
    $base = DB::connection(MIGRADOR)->getDatabaseName();
    if (! str_ends_with($base, '_test')) {
        throw new RuntimeException("La prueba de la migración solo corre en una base *_test, no en {$base}.");
    }
    DB::connection(MIGRADOR)->beginTransaction();
});
afterEach(fn () => DB::connection(MIGRADOR)->rollBack());

it('migra la historia inventada y la validación no encuentra diferencias', function () {
    $c = migrarInventada(mysqlInventada());
    $db = $c->db();

    $estados = collect($db->select('SELECT sales.id, ('.OrdersSales::ESTADO_SQL.') AS e FROM app.sales'
        ." LEFT JOIN app.sale_fulfillments f ON f.sale_id = sales.id WHERE sales.channel <> 'pos' ORDER BY sales.id"))->pluck('e', 'id')->all();
    expect($estados)->toBe([1 => 4, 2 => 5, 3 => 1, 4 => 3]);

    $informe = (new Validacion($c))->informe();
    expect(end($informe))->toBe('Diferencias sin explicar: 0');
});

it('deja el vendible de cada oferta como en MySQL, en gramos la libra y vencido el lote', function () {
    $db = migrarInventada(mysqlInventada())->db();
    $vendible = collect($db->select('SELECT business_product_id AS id, on_hand, sellable_available AS s FROM app.v_inventory_availability'))->keyBy('id');

    expect((float) $vendible[1]->s)->toBe(-2.0)
        ->and((float) $vendible[3]->s)->toBe(7.0)
        ->and((float) $vendible[2]->on_hand)->toBe(1500.0)
        ->and((float) $vendible[2]->s)->toBe(0.0)
        ->and($db->table('inventory_batches')->where('business_product_id', 2)->value('expiration_date'))->toBe('2026-01-31');
});

it('conserva ids y deja el mostrador después de los pedidos con su turno cerrado', function () {
    $db = migrarInventada(mysqlInventada())->db();

    expect($db->table('sales')->where('channel', 'pos')->value('id'))->toBe(5)
        ->and($db->table('migracion.id_map')->where('source_table', 'ventas_mostrador')->value('target_id'))->toBe(5)
        ->and($db->table('payments')->where('id', 1)->value('status'))->toBe('succeeded')
        ->and($db->table('cash_register_sessions')->whereNull('closed_at')->count())->toBe(0)
        ->and((float) $db->table('v_store_credit_balances')->value('balance'))->toBe(600.0)
        ->and((float) $db->table('store_credits')->value('credit_limit'))->toBe(5000.0)
        ->and($db->table('payouts')->value('provider_reference'))->toBe('TRF-1')
        ->and($db->table('sale_fulfillments')->where('sale_id', 4)->value('delivery_pin_hash'))->not->toBeNull()
        ->and($db->table('users')->where('id', 1)->value('policy_ip'))->toBeNull();
});

it('la afiliación conserva la dirección desde la que se hizo; sin la columna en MySQL queda nula', function () {
    $db = migrarInventada(mysqlInventada())->db();
    expect($db->table('business_customers')->where('id', 1)->value('address_id'))->toBe(1);

    DB::connection(MIGRADOR)->rollBack();
    DB::connection(MIGRADOR)->beginTransaction();
    $antes = [...mysqlInventada(), 'business_user_affiliations' => [['id' => 1, 'user_id' => 1, 'busines_id' => 1]]];
    expect(migrarInventada($antes)->db()->table('business_customers')->where('id', 1)->value('address_id'))->toBeNull();
});

it('repetirla no duplica nada: cada paso terminado se salta', function () {
    $c = migrarInventada(mysqlInventada());
    $antes = $c->db()->table('sales')->count();
    $saltados = collect((new MigradorV3)->correr($c, null, fn () => null))->where('saltado', true)->count();

    expect($saltados)->toBe(count(MigradorV3::pasos()))->and($c->db()->table('sales')->count())->toBe($antes);
});

it('pasa los atributos de los cuatro tipos de negocio, con la clave que cambia de nombre', function () {
    $db = migrarInventada(mysqlInventada())->db();

    expect($db->table('pharmacy_products')->where('product_id', 1)->value('active_ingredient'))->toBe('Acetaminofen')
        ->and($db->table('grocery_products')->where('product_id', 3)->value('size'))->toBe('1 L')
        ->and($db->table('restaurant_products')->where('product_id', 1)->value('is_gluten_free'))->toBeTrue()
        ->and($db->table('car_parts_products')->where('product_id', 2)->value('oem_code'))->toBe('OEM-1');
});

it('conserva el id de la ficha, que en MySQL se llama <tipo>_product_id', function () {
    $db = migrarInventada(mysqlInventada())->db();

    expect($db->table('pharmacy_products')->where('id', 1)->value('product_id'))->toBe(1);
});

it('deja nulo lo que la V3 anadio y MySQL no tiene, sin inventarselo', function () {
    $db = migrarInventada(mysqlInventada())->db();
    $ficha = $db->table('pharmacy_products')->where('product_id', 1)->first();

    // `content` e `invima_registration` son de la V3; `requires_prescription` tiene default.
    expect($ficha->content)->toBeNull()
        ->and($ficha->invima_registration)->toBeNull()
        ->and($ficha->requires_prescription)->toBeFalse();
});

it('la ficha de un producto que no entro se queda fuera y se anota', function () {
    $c = migrarInventada(mysqlInventada());

    expect($c->db()->table('pharmacy_products')->where('product_id', 99)->exists())->toBeFalse()
        ->and($c->db()->table('migracion.findings')->where('entity', 'pharmacy_products')
            ->where('kind', 'sin_producto')->exists())->toBeTrue();
});

it('de dos fichas del mismo producto entra la primera, porque en la V3 es unica', function () {
    $c = migrarInventada(mysqlInventada());

    expect($c->db()->table('pharmacy_products')->where('product_id', 2)->value('active_ingredient'))->toBe('Ibuprofeno')
        ->and($c->db()->table('pharmacy_products')->where('product_id', 2)->count())->toBe(1)
        ->and($c->db()->table('migracion.findings')->where('kind', 'producto_repetido')->exists())->toBeTrue();
});

it('ya no se niega a correr porque esas tablas traigan datos: el 4-dic dejaron de estar vacias', function () {
    expect(fn () => migrarInventada(mysqlInventada()))->not->toThrow(RuntimeException::class);
});

it('se niega a seguir si el origen trae filas que esta versión no migra', function () {
    $tablas = [...mysqlInventada(), 'banners' => [['id' => 1]]];

    expect(fn () => migrarInventada($tablas))->toThrow(RuntimeException::class, 'banners (1)');
});

// Pedido 1 (3.000) con descuento: `$cupones` son [cupón, monto]; `$promocion`, su id o null.
function conDescuento(string $descuento, array $cupones, ?int $promocion): array
{
    $t = '2026-11-20 10:00:00';
    $tablas = mysqlInventada();
    $tablas['orderssales'][0]['discount'] = $descuento;
    $tablas['orderssales'][0]['total'] = number_format(3000 - (float) $descuento, 2, '.', '');
    $tablas['payments'][0]['amount'] = $tablas['orderssales'][0]['total'];
    $tablas['cash_movements'][0]['amount'] = $tablas['orderssales'][0]['total'];
    $tablas['advertisers'] = [['id' => 1, 'name' => 'Gaseosas', 'business_id' => null, 'contact_name' => null, 'contact_email' => null,
        'contact_phone' => null, 'tax_id' => null, 'notes' => null, 'state' => 1, 'created_at' => $t, 'updated_at' => $t]];
    $cupon = fn (int $id, ?int $negocio, ?int $anunciante) => ['id' => $id, 'code' => "CUPON{$id}", 'description' => null,
        'type' => 'fixed', 'value' => '500.00', 'max_discount' => null, 'min_order' => '0.00', 'max_uses' => 1, 'max_uses_per_user' => 1,
        'uses_count' => 1, 'business_id' => $negocio, 'category_id' => null, 'advertiser_id' => $anunciante,
        'starts_at' => '2026-11-01', 'ends_at' => '2026-11-10', 'state' => 0, 'created_at' => $t, 'updated_at' => $t];
    $tablas['coupons'] = [$cupon(1, null, null), $cupon(2, 1, null), $cupon(3, null, 1)];
    $tablas['coupon_redemptions'] = array_map(fn ($c) => ['id' => $c[0], 'coupon_id' => $c[0], 'user_id' => 1, 'order_id' => 1,
        'discount' => $c[1], 'state' => 1, 'created_at' => $t, 'updated_at' => $t], $cupones);
    $tablas['promotions'] = [['promotion_id' => 1, 'busines_id' => 1, 'code_promotions' => null, 'description' => 'Promo',
        'tipo' => 'porcentaje', 'percentage_discount' => '0.10', 'lleva' => null, 'paga' => null, 'start_date' => '2026-11-01',
        'end_date' => '2026-11-10', 'max_usos' => 1, 'usos' => 1, 'sent_at' => null, 'recipients_count' => 0, 'created_by' => 2,
        'state' => 0, 'created_at' => $t, 'updated_at' => $t]];
    $tablas['orders_promotions'] = $promocion === null ? [] : [['promOrd_id' => 1, 'orderSales_id' => 1, 'promotion_id' => $promocion, 'state' => 1]];

    return $tablas;
}

/** @return array<string, string> fuente => monto de los descuentos del pedido 1 */
function descuentosDelPedido(Contexto $c): array
{
    return $c->db()->table('sale_discounts')->where('sale_id', 1)->groupBy('funding_source')->orderBy('funding_source')
        ->selectRaw('funding_source, sum(amount)::text AS total')->pluck('total', 'funding_source')->all();
}

it('el pedido con solo cupón migra con el origen y quién lo paga, y la validación cuadra', function () {
    $c = migrarInventada(conDescuento('300.00', [[1, '300.00']], null));

    expect($c->db()->table('sale_discounts')->where('sale_id', 1)->first(['type', 'coupon_id', 'amount', 'funding_source']))
        ->toEqual((object) ['type' => 'coupon', 'coupon_id' => 1, 'amount' => '300.00', 'funding_source' => 'platform'])
        ->and($c->db()->table('coupons')->where('id', 1)->first(['status', 'starts_at', 'ends_at', 'max_uses']))
        ->toEqual((object) ['status' => 0, 'starts_at' => '2026-11-01', 'ends_at' => '2026-11-10', 'max_uses' => 1]);
    $informe = (new Validacion($c))->informe();
    expect(end($informe))->toBe('Diferencias sin explicar: 0');
});

it('cupón y promoción en el mismo pedido van en filas aparte: la promoción se queda con el resto', function () {
    $c = migrarInventada(conDescuento('900.00', [[3, '200.00'], [2, '100.00']], 1));

    expect(descuentosDelPedido($c))->toBe(['advertiser' => '200.00', 'business' => '700.00'])
        ->and($c->db()->table('sale_discounts')->where('sale_id', 1)->where('type', 'promotion')->value('amount'))->toBe('600.00')
        ->and($c->db()->table('sale_discounts')->where('coupon_id', 3)->value('advertiser_id'))->toBe(1);
    $informe = (new Validacion($c))->informe();
    expect(end($informe))->toBe('Diferencias sin explicar: 0');
});

it('se niega a seguir si los cupones y la promoción no cuadran con el descuento del pedido', function (string $descuento, array $cupones, ?int $promo, string $mensaje) {
    expect(fn () => migrarInventada(conDescuento($descuento, $cupones, $promo)))->toThrow(RuntimeException::class, $mensaje);
})->with([
    'cupones de más' => ['300.00', [[1, '400.00']], 1, 'más que su descuento'],
    'resto sin promoción' => ['500.00', [[1, '300.00']], null, 'sin promoción ni cupón'],
    'descuento sin origen' => ['500.00', [], null, 'sin promoción ni cupón'],
]);

// Venta de mostrador 1 (líneas por 4.500) con promoción: `$ahorros` son [promoción, ahorro].
function conPromocionEnElMostrador(string $descuento, array $ahorros): array
{
    $tablas = conDescuento('0.00', [], null);
    $tablas['ventas_mostrador'][0]['descuento'] = $descuento;
    $tablas['ventas_mostrador'][0]['total'] = number_format(4500 - (float) $descuento, 2, '.', '');
    $tablas['ventas_mostrador_promociones'] = array_map(fn ($a) => ['id' => $a[0], 'venta_id' => 1, 'promotion_id' => $a[0],
        'ahorro' => $a[1], 'state' => 1], $ahorros);

    return $tablas;
}

it('la promoción del mostrador pasa como descuento de la tienda y la validación cuadra', function () {
    $c = migrarInventada(conPromocionEnElMostrador('450.00', [[1, '450.00']]));
    $db = $c->db();

    expect($db->table('sales')->where('id', 5)->first(['subtotal', 'discount', 'total']))
        ->toEqual((object) ['subtotal' => '4500.00', 'discount' => '450.00', 'total' => '4050.00'])
        ->and($db->table('sale_discounts')->where('sale_id', 5)->first(['type', 'promotion_id', 'amount', 'funding_source']))
        ->toEqual((object) ['type' => 'promotion', 'promotion_id' => 1, 'amount' => '450.00', 'funding_source' => 'business'])
        ->and($db->table('payments')->where('sale_id', 5)->value('amount'))->toBe('4050.00')
        ->and($db->table('migracion.findings')->where('entity', 'ventas_mostrador')->count())->toBe(0);
    $informe = (new Validacion($c))->informe();
    expect(end($informe))->toBe('Diferencias sin explicar: 0');
});

it('una copia sin la columna `descuento` deja el mostrador sin descuento y sin hallazgos', function () {
    $db = migrarInventada(mysqlInventada())->db();

    expect($db->table('sales')->where('id', 5)->first(['subtotal', 'discount']))
        ->toEqual((object) ['subtotal' => '4500.00', 'discount' => '0.00'])
        ->and($db->table('sale_discounts')->where('sale_id', 5)->count())->toBe(0)
        ->and($db->table('migracion.findings')->where('kind', 'total_distinto_de_lineas')->count())->toBe(0);
});

it('se niega a seguir si el descuento del mostrador no tiene promoción', function () {
    expect(fn () => migrarInventada(conPromocionEnElMostrador('450.00', [])))
        ->toThrow(RuntimeException::class, 'sin promoción que lo explique');
});
