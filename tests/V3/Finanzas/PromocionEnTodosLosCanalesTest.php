<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Ventas\Pedidos;

// Decisión del dueño (2026-12-06): la promoción rebaja la app, la preorden del chat y el mostrador.
function promoDelArroz(Pedidos $e, array $extra = []): int
{
    Sanctum::actingAs($e->dueno);

    return (int) test()->postJson('/v1/negocio/promociones', $extra + [
        'texto' => '20% de descuento en el arroz', 'productos' => [$e->arroz->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 20, 'hasta' => 'semana',
    ])->assertCreated()->json('promocion.promotion_id');
}

function ventaConPromo(array $lineas, array $extra = []): TestResponse
{
    return test()->postJson('/v1/negocio/ventas-mostrador', ['lineas' => $lineas] + $extra + ['forma_de_pago' => 'efectivo'],
        ['Idempotency-Key' => (string) Str::uuid()]);
}

it('la venta de mostrador cobra con la promoción y la caja y la cuenta ven lo rebajado', function () {
    // Con la hora real: la base mira la vigencia de la promoción con su propio reloj.
    $e = Pedidos::armar();
    $id = promoDelArroz($e);
    $lineas = [['products_id' => $e->arroz->product_id, 'amount' => 2]];

    $this->postJson('/v1/negocio/ventas-mostrador/cotizar', ['lineas' => $lineas])->assertOk()
        ->assertJsonPath('data.subtotal', 7000)->assertJsonPath('data.descuento', 1400)
        ->assertJsonPath('data.total', 5600)->assertJsonPath('data.promociones.0.promotion_id', $id);

    $venta = ventaConPromo($lineas, ['cash_tendered' => 6000])->assertCreated()
        ->assertJsonPath('data.subtotal', 7000)->assertJsonPath('data.descuento', 1400)
        ->assertJsonPath('data.total', 5600)->assertJsonPath('data.change_given', 400)->json('data.venta_id');

    expect(DB::table('sale_discounts')->where('sale_id', $venta)->first(['type', 'promotion_id', 'amount', 'funding_source']))
        ->toEqual((object) ['type' => 'promotion', 'promotion_id' => $id, 'amount' => '1400.00', 'funding_source' => 'business'])
        ->and((float) DB::table('payments')->where('sale_id', $venta)->value('amount'))->toBe(5600.0)
        ->and((float) DB::table('cash_register_movements')->where('event_key', 'venta:'.$venta)->value('amount_delta'))->toBe(5600.0);

    $this->getJson('/v1/negocio/caja')->assertOk()->assertJsonPath('data.efectivo_esperado', 5600);
    expect((float) $this->getJson('/v1/negocio/cuanto-te-queda?periodo=mes')->assertOk()->json('ventas_mostrador'))->toBe(5600.0);
    $this->getJson('/v1/negocio/promociones')->assertOk()->assertJsonPath('promociones.0.usos', 1);
});

it('en el mostrador no rebaja la promoción vencida, ni encima del precio cambiado a mano', function () {
    $e = Pedidos::armar();
    $id = promoDelArroz($e);
    DB::table('promotions')->where('id', $id)->update(['start_date' => now()->subDays(5), 'end_date' => now()->subDay()]);
    $lineas = [['products_id' => $e->arroz->product_id, 'amount' => 2]];

    $this->postJson('/v1/negocio/ventas-mostrador/cotizar', ['lineas' => $lineas])->assertOk()
        ->assertJsonPath('data.descuento', 0)->assertJsonPath('data.total', 7000);
    $vencida = ventaConPromo($lineas)->assertCreated()->assertJsonPath('data.total', 7000)->json('data.venta_id');

    DB::table('promotions')->where('id', $id)->update(['end_date' => now()->addWeek()]);
    $aMano = ventaConPromo([['products_id' => $e->arroz->product_id, 'amount' => 2, 'price' => 3000]])->assertCreated()
        ->assertJsonPath('data.descuento', 0)->assertJsonPath('data.total', 6000)->json('data.venta_id');

    expect(DB::table('sale_discounts')->whereIn('sale_id', [$vencida, $aMano])->count())->toBe(0);
});

it('en el mostrador la promoción respeta su tope de usos', function () {
    $e = Pedidos::armar();
    promoDelArroz($e, ['max_usos' => 1]);
    $lineas = [['products_id' => $e->arroz->product_id, 'amount' => 1]];

    ventaConPromo($lineas)->assertCreated()->assertJsonPath('data.descuento', 700)->assertJsonPath('data.total', 2800);
    ventaConPromo($lineas)->assertCreated()->assertJsonPath('data.descuento', 0)->assertJsonPath('data.total', 3500);
});

it('la preorden del chat enseña la promoción en la tarjeta y la cobra al pagarla', function () {
    $e = Pedidos::armar();
    $id = promoDelArroz($e);
    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1733100000002, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500]],
        'total' => 7000,
    ];

    Sanctum::actingAs($e->vecino);
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');
    $leer = fn () => json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);

    expect($leer())->toMatchArray(['subtotal' => 7000, 'descuento' => 1400, 'total' => 5600]);

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed']])
        ->assertOk();
    expect($leer())->toMatchArray(['status' => 'confirmed', 'descuento' => 1400, 'total' => 5600]);

    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null, 'expected_total' => 5600,
    ])->assertCreated()->json('order.order_id');

    expect(DB::table('sale_discounts')->where('sale_id', $venta)->first(['promotion_id', 'amount', 'funding_source']))
        ->toEqual((object) ['promotion_id' => $id, 'amount' => '1400.00', 'funding_source' => 'business'])
        ->and((float) DB::table('sales')->where('id', $venta)->value('total'))->toBe(5600.0)
        ->and($leer())->toMatchArray(['status' => 'paid', 'order_id' => $venta, 'descuento' => 1400, 'total' => 5600]);
});

it('la preorden sin promoción vigente no lleva descuento en la tarjeta', function () {
    $e = Pedidos::armar();
    $id = promoDelArroz($e);
    DB::table('promotions')->where('id', $id)->update(['start_date' => now()->subDays(5), 'end_date' => now()->subDay()]);

    Sanctum::actingAs($e->vecino);
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(), 'busines_id' => $e->negocio->id,
        'content' => json_encode(['type' => 'preorder', 'preorder_id' => 1733100000003, 'de' => 'cliente', 'status' => 'pending',
            'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'quantity' => 2, 'price' => 3500]], 'total' => 7000]),
    ])->assertCreated()->json('data.message_id');

    expect(json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true))
        ->toMatchArray(['total' => 7000])->not->toHaveKey('descuento');
});

it('la lista de pedidos del dueño trae el descuento, para enseñar lo que de verdad entra', function () {
    $e = Pedidos::armar();
    promoDelArroz($e);
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');

    Sanctum::actingAs($e->dueno);
    $pedido = collect($this->getJson('/v1/negocio/pedidos')->assertOk()->json('orders'))->firstWhere('order_id', $id);
    expect((float) $pedido['discount'])->toBe(1400.0)->and((float) $pedido['subtotal'])->toBe(7000.0);
});

// El vecino manda la tarjeta y el dueño la confirma con `$ajustes` (producto => precio a mano).
function preordenAjustada(Pedidos $e, array $items, array $ajustes): int
{
    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1733100000004, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null], 'items' => $items];
    Sanctum::actingAs($e->vecino);
    $mensaje = (int) test()->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');

    Sanctum::actingAs($e->dueno);
    $ajustados = array_map(fn ($i) => [...$i, 'price' => $ajustes[$i['product_id']] ?? $i['price']], $items);
    test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje,
        'content' => [...$tarjeta, 'status' => 'confirmed', 'items' => $ajustados]])->assertOk();

    return $mensaje;
}

it('en la preorden la línea con precio a mano no lleva promoción y la que no se tocó sí', function () {
    $e = Pedidos::armar();
    $pan = Surtido::oferta($e->negocio, 2000, 10);
    $id = promoDelArroz($e, ['productos' => [$e->arroz->product_id, $pan->product_id]]);
    $mensaje = preordenAjustada($e, [
        ['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'quantity' => 2, 'price' => 3500],
        ['product_id' => $pan->product_id, 'name' => 'Pan', 'quantity' => 2, 'price' => 2000],
    ], [$e->arroz->product_id => 3000]);
    $leer = fn () => json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);

    expect($leer())->toMatchArray(['status' => 'confirmed', 'subtotal' => 10000, 'descuento' => 800, 'total' => 9200]);

    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2), Pedidos::unidades($pan->product_id, 2)], [
        'preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null, 'expected_total' => 9200,
    ])->assertCreated()->json('order.order_id');

    expect(DB::table('sale_discounts')->where('sale_id', $venta)->first(['promotion_id', 'amount']))
        ->toEqual((object) ['promotion_id' => $id, 'amount' => '800.00'])
        ->and((float) DB::table('sales')->where('id', $venta)->value('total'))->toBe(9200.0)
        ->and($leer())->toMatchArray(['status' => 'paid', 'descuento' => 800, 'total' => 9200]);
});

it('la preorden con el precio a mano no gasta el tope de usos de la promoción', function () {
    $e = Pedidos::armar();
    promoDelArroz($e, ['max_usos' => 1]);
    $mensaje = preordenAjustada($e, [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'quantity' => 1, 'price' => 3500]],
        [$e->arroz->product_id => 3000]);

    expect(json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true))
        ->toMatchArray(['total' => 3000])->not->toHaveKey('descuento');
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null, 'expected_total' => 3000,
    ])->assertCreated()->json('order.order_id');
    expect(DB::table('sale_discounts')->where('sale_id', $venta)->count())->toBe(0);

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/promociones')->assertOk()->assertJsonPath('promociones.0.usos', 0);
    $otra = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    expect((float) DB::table('sales')->where('id', $otra)->value('discount'))->toBe(700.0);
});

// El carrito de la preorden no traía la promoción y su línea salía sin tachar aunque el total la restara.
it('cotizar dice lo que rebaja cada producto; lo puesto a mano no rebaja nada', function () {
    $e = Pedidos::armar();
    $pan = Surtido::oferta($e->negocio, 2000, 10);
    promoDelArroz($e, ['productos' => [$e->arroz->product_id, $pan->product_id]]);
    $mensaje = preordenAjustada($e, [
        ['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'quantity' => 2, 'price' => 3500],
        ['product_id' => $pan->product_id, 'name' => 'Pan', 'quantity' => 2, 'price' => 2000],
    ], [$e->arroz->product_id => 3000]);

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/orders/cotizar', ['busines_id' => $e->negocio->id, 'pickup' => true, 'preorder_message_id' => $mensaje,
        'products' => [Pedidos::unidades($e->arroz->product_id, 2), Pedidos::unidades($pan->product_id, 2)]])
        ->assertOk()->assertJsonPath('descuento_promo', 800)
        ->assertJsonPath('ahorros', [['product_id' => $pan->product_id, 'ahorro' => 800]]);

    $this->postJson('/v1/orders/cotizar', ['busines_id' => $e->negocio->id, 'pickup' => true,
        'products' => [Pedidos::unidades($e->arroz->product_id, 2)]])
        ->assertOk()->assertJsonPath('ahorros', [['product_id' => $e->arroz->product_id, 'ahorro' => 1400]]);
});
