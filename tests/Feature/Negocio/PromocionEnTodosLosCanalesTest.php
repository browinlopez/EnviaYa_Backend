<?php

use App\Models\Promotion;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

// Decisión del dueño (2026-12-06): la promoción rebaja la app, la preorden del chat y el mostrador.
function mostradorConPromo(array $promo = []): array
{
    Carbon::setTestNow('2026-12-06 10:00:00');
    $e = escenarioDeTope(null);
    $arroz = DB::table('products')->insertGetId(['name' => 'Arroz', 'state' => 1], 'products_id');
    DB::table('products_business')->insert([
        'busines_id' => $e['businessId'], 'products_id' => $arroz, 'price' => 3500,
        'amount' => 10, 'sale_unit' => 'unidad', 'stock_weight' => 0, 'por_valor' => 0, 'costo' => 2000,
    ]);
    $promocion = promoDelArroz($e['businessId'], $arroz, $promo);
    Sanctum::actingAs($e['tendero']);

    return $e + compact('arroz', 'promocion');
}

function promoDelArroz(int $negocio, int $producto, array $datos = []): Promotion
{
    $p = Promotion::create(array_merge([
        'busines_id' => $negocio, 'description' => '20% de descuento en el arroz', 'state' => Promotion::ENVIADA,
        'sent_at' => now(), 'start_date' => now()->subHour(), 'tipo' => Promotion::PORCENTAJE, 'percentage_discount' => 0.20,
    ], $datos));
    $p->products()->sync([$producto]);

    return $p;
}

afterEach(fn () => Carbon::setTestNow());

it('la venta de mostrador cobra con la promoción y la cuenta ve lo rebajado', function () {
    $e = mostradorConPromo();
    $lineas = [['products_id' => $e['arroz'], 'amount' => 2]];

    $this->postJson('/v1/negocio/ventas-mostrador/cotizar', ['lineas' => $lineas])->assertOk()
        ->assertJsonPath('data.subtotal', 7000)->assertJsonPath('data.descuento', 1400)
        ->assertJsonPath('data.total', 5600)->assertJsonPath('data.promociones.0.promotion_id', $e['promocion']->promotion_id);

    $id = $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => $lineas, 'cash_tendered' => 6000])->assertCreated()
        ->assertJsonPath('data.subtotal', 7000)->assertJsonPath('data.descuento', 1400)
        ->assertJsonPath('data.total', 5600)->assertJsonPath('data.change_given', 400)->json('data.venta_id');

    expect(DB::table('ventas_mostrador_promociones')->where('venta_id', $id)->first(['promotion_id', 'ahorro', 'state']))
        ->toEqual((object) ['promotion_id' => $e['promocion']->promotion_id, 'ahorro' => '1400.00', 'state' => 1])
        ->and((int) DB::table('promotions')->where('promotion_id', $e['promocion']->promotion_id)->value('usos'))->toBe(1)
        ->and((float) $this->getJson('/v1/negocio/cuanto-te-queda?periodo=mes')->assertOk()->json('ventas_mostrador'))
        ->toBe(5600.0);
});

it('en el mostrador no rebaja la promoción vencida, ni encima del precio cambiado a mano', function () {
    $e = mostradorConPromo(['end_date' => now()->subDay()]);
    $lineas = [['products_id' => $e['arroz'], 'amount' => 2]];

    $this->postJson('/v1/negocio/ventas-mostrador/cotizar', ['lineas' => $lineas])->assertOk()
        ->assertJsonPath('data.descuento', 0)->assertJsonPath('data.total', 7000);
    $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => $lineas])->assertCreated()
        ->assertJsonPath('data.total', 7000);

    $e['promocion']->update(['end_date' => now()->addWeek()]);
    $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => [[...$lineas[0], 'price' => 3000]]])->assertCreated()
        ->assertJsonPath('data.descuento', 0)->assertJsonPath('data.total', 6000);

    expect(DB::table('ventas_mostrador_promociones')->count())->toBe(0);
});

it('en el mostrador la promoción respeta su tope de usos', function () {
    $e = mostradorConPromo(['max_usos' => 1]);
    $lineas = [['products_id' => $e['arroz'], 'amount' => 1]];

    $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => $lineas])->assertCreated()
        ->assertJsonPath('data.descuento', 700)->assertJsonPath('data.total', 2800);
    $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => $lineas])->assertCreated()
        ->assertJsonPath('data.descuento', 0)->assertJsonPath('data.total', 3500);
});

it('el QR del mostrador que no se paga le devuelve el uso a la promoción', function () {
    $e = mostradorConPromo(['max_usos' => 1]);
    Http::fake([
        '*/v1/payment-intent' => Http::response(['payload' => ['status' => 'CREATED']], 201),
        '*/v1/payment/*' => Http::response(['payload' => ['status' => 'PROCESSING']]),
        '*/v1/payment' => Http::response(['payload' => [
            'transaction_id' => 'TX-1', 'next_actions' => ['qr_payload' => 'iVBORw0KGgoQR', 'expires_in' => 600],
        ]]),
    ]);

    $id = $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e['arroz'], 'amount' => 1]], 'forma_de_pago' => 'qr',
    ])->assertCreated()->assertJsonPath('data.total', 2800)->json('data.venta_id');
    expect((int) $e['promocion']->fresh()->usos)->toBe(1);

    $this->postJson("/v1/negocio/ventas-mostrador/{$id}/cancelar")->assertOk();
    expect((int) $e['promocion']->fresh()->usos)->toBe(0)
        ->and(DB::table('ventas_mostrador_promociones')->where('venta_id', $id)->value('state'))->toBe(0);
});

it('la preorden del chat enseña la promoción en la tarjeta y la cobra al pagarla', function () {
    Queue::fake();
    $e = escenarioPedido();
    Rol::firstOrCreate(['rol_id' => 2], ['name' => 'tendero', 'guard_name' => 'web']);
    $tendero = User::factory()->create(['rol' => 2]);
    $ownerId = DB::table('owner')->insertGetId(['user_id' => $tendero->user_id, 'state' => 1], 'owner_id');
    DB::table('owner_busines')->insert(['owner_id' => $ownerId, 'busines_id' => $e['businessId'], 'state' => 1]);
    $promo = promoDelArroz($e['businessId'], $e['productId']);
    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1795538813259, 'de' => 'cliente', 'status' => 'pending',
        'items' => [['product_id' => $e['productId'], 'name' => 'Arroz', 'quantity' => 2, 'price' => 10000]], 'total' => 20000,
    ];

    Sanctum::actingAs($e['user']);
    $id = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e['user']->user_id, 'recipient_id' => $tendero->user_id,
        'busines_id' => $e['businessId'], 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');
    $leer = fn () => json_decode((string) DB::table('messages')->where('message_id', $id)->value('content'), true);

    expect($leer())->toMatchArray(['subtotal' => 20000, 'descuento' => 4000, 'total' => 16000]);

    Sanctum::actingAs($tendero);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $id, 'content' => [...$tarjeta, 'status' => 'confirmed']])
        ->assertOk();

    Sanctum::actingAs($e['user']);
    $this->postJson('/v1/orders/orders', cuerpoPedido($e, [
        'preorder_message_id' => $id, 'products' => [['product_id' => $e['productId'], 'amount' => 2]],
    ]))->assertSuccessful();

    $pedido = DB::table('orderssales')->latest('orderSales_id')->first();
    expect((float) $pedido->discount)->toBe(4000.0)
        ->and(DB::table('orders_promotions')->where('orderSales_id', $pedido->orderSales_id)->value('promotion_id'))
        ->toBe($promo->promotion_id)
        ->and($leer())->toMatchArray(['status' => 'paid', 'descuento' => 4000]);
});

it('la lista de pedidos del dueño trae el descuento', function () {
    $e = mostradorConPromo();
    $pedido = DB::table('orderssales')->insertGetId([
        'buyer_id' => null, 'busines_id' => $e['businessId'], 'methods_id' => 1, 'subtotal' => 7000,
        'discount' => 1400, 'domicilio' => 0, 'total' => 5600, 'state' => 1, 'sale_date' => now(),
    ], 'orderSales_id');

    $orden = collect($this->getJson('/v1/negocio/pedidos')->assertOk()->json('orders'))->firstWhere('order_id', $pedido);
    expect((float) $orden['discount'])->toBe(1400.0);
});
