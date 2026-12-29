<?php

declare(strict_types=1);

use App\Models\Promotion;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Ventas\Pedidos;

// Regla del dueño (2026-12-20): la tarjeta dice lo que se cobra, con descuentos y domicilio.

function promoDeLaTienda(Pedidos $e, array $datos): int
{
    Sanctum::actingAs($e->dueno);

    return (int) test()->postJson('/v1/negocio/promociones', $datos + ['hasta' => 'semana'])
        ->assertCreated()->json('promocion.promotion_id');
}

/** @param array<string, mixed> $tarjeta */
function mandarTarjeta(Pedidos $e, array $tarjeta, bool $delNegocio): int
{
    [$de, $para] = $delNegocio ? [$e->dueno, $e->vecino] : [$e->vecino, $e->dueno];
    Sanctum::actingAs($de);

    return (int) test()->postJson('/v1/chats/send-message', [
        'user_id' => $de->getKey(), 'recipient_id' => $para->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');
}

function leerTarjeta(int $mensaje): array
{
    return json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);
}

it('reproduce el $17.680 contra $20.940: la tarjeta armada por la tienda cobra lo que dice', function () {
    $e = Pedidos::armar();
    $granel = Surtido::oferta($e->negocio, 8800, 10, ['sale_unit' => 'litro']);
    $girasol = Surtido::oferta($e->negocio, 9800, 10);
    // 20 % en toda la tienda: las líneas al peso no entran al motor de promociones.
    promoDeLaTienda($e, ['texto' => '20% en toda la tienda', 'tipo' => 'porcentaje', 'porcentaje' => 20]);

    // Como la arma el panel: el aceite a granel medido (1 litro), un toque es un litro.
    $items = [
        ['product_id' => $granel->product_id, 'image' => null, 'name' => 'Aceite a granel', 'quantity' => 1, 'price' => 8800,
            'peso_kg' => 1],
        ['product_id' => $girasol->product_id, 'image' => null, 'name' => 'Aceite de girasol 1 L', 'quantity' => 1, 'price' => 9800],
        ['product_id' => $e->arroz->product_id, 'image' => null, 'name' => 'Arroz blanco 500 g', 'quantity' => 1, 'price' => 3500],
    ];
    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1797605775280, 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => $items, 'total' => 22100];
    $mensaje = mandarTarjeta($e, $tarjeta, true);

    $cuenta = leerTarjeta($mensaje)['cuenta'];
    // Sin pasar del 20 %: girasol 9.800 → 7.840 sube a 7.900 (−1.900); arroz 3.500 → 2.800 (−700).
    expect($cuenta)->toMatchArray(['subtotal' => 22100, 'descuento' => 2600, 'descuento_promo' => 2600,
        'total_productos' => 19500, 'address_id' => $e->direccion->id])
        ->and($cuenta['domicilio'])->toBeGreaterThan(0)
        ->and($cuenta['total'])->toEqual(19500 + $cuenta['domicilio'])
        // Lo que ya leía la app: `total` sigue siendo el de productos.
        ->and(leerTarjeta($mensaje))->toMatchArray(['subtotal' => 22100, 'descuento' => 2600, 'total' => 19500]);

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed']])
        ->assertOk();
    expect(leerTarjeta($mensaje)['cuenta'])->toEqual($cuenta);

    // Lo que manda la app al pagar: el producto al peso con su peso pedido.
    $lineas = [
        ['product_id' => $granel->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1],
        Pedidos::unidades($girasol->product_id, 1),
        Pedidos::unidades($e->arroz->product_id, 1),
    ];
    $this->postJson('/v1/orders/cotizar', ['busines_id' => $e->negocio->id, 'address_id' => $e->direccion->id,
        'preorder_message_id' => $mensaje, 'products' => $lineas])
        ->assertOk()->assertJsonPath('total', $cuenta['total'])->assertJsonPath('descuento', 2600);

    $venta = (int) $e->pedir($lineas, ['preorder_message_id' => $mensaje, 'expected_total' => $cuenta['total']])
        ->assertCreated()->json('order.order_id');

    expect(DB::table('sales')->where('id', $venta)->first(['subtotal', 'discount', 'delivery_fee', 'total']))
        ->toEqual((object) ['subtotal' => '22100.00', 'discount' => '2600.00',
            'delivery_fee' => number_format($cuenta['domicilio'], 2, '.', ''), 'total' => number_format($cuenta['total'], 2, '.', '')])
        ->and(leerTarjeta($mensaje)['cuenta'])->toMatchArray(['total' => $cuenta['total'], 'descuento' => 2600])
        ->and(leerTarjeta($mensaje))->toMatchArray(['status' => 'paid', 'order_id' => $venta, 'total' => 19500]);
});

it('con promoción por cantidad, descuento de precio y ajustes del tendero, el total de la tarjeta es el cobrado', function () {
    $e = Pedidos::armar();
    $pan = Surtido::oferta($e->negocio, 2000, 20);
    $leche = Surtido::oferta($e->negocio, 4000, 20);
    promoDeLaTienda($e, ['texto' => 'Lleva 3 panes y paga 2', 'productos' => [$pan->product_id],
        'tipo' => Promotion::NXM, 'lleva' => 3, 'paga' => 2]);
    promoDeLaTienda($e, ['texto' => '10% en la leche y el arroz', 'productos' => [$leche->product_id, $e->arroz->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 10]);

    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1733100000099, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [
            ['product_id' => $pan->product_id, 'name' => 'Pan', 'quantity' => 4, 'price' => 2000],
            ['product_id' => $leche->product_id, 'name' => 'Leche', 'quantity' => 2, 'price' => 4000],
            ['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'quantity' => 2, 'price' => 3500],
        ]];
    $mensaje = mandarTarjeta($e, $tarjeta, false);
    // Pan 4 × 2.000 con 3x2 (−2.000); leche 8.000 −800; arroz 3.500 al 10 % = 3.150 → 3.200, −600.
    expect(leerTarjeta($mensaje)['cuenta'])->toMatchArray(['subtotal' => 23000, 'descuento' => 3400, 'total_productos' => 19600]);

    // El tendero baja el pan a 3, quita el arroz y pone a mano $3.500 a la leche: sin promoción.
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed',
        'items' => [
            ['product_id' => $pan->product_id, 'name' => 'Pan', 'quantity' => 3, 'price' => 2000],
            ['product_id' => $leche->product_id, 'name' => 'Leche', 'quantity' => 2, 'price' => 3500],
        ]]])->assertOk();

    $cuenta = leerTarjeta($mensaje)['cuenta'];
    expect($cuenta)->toMatchArray(['subtotal' => 13000, 'descuento' => 2000, 'total_productos' => 11000])
        ->and($cuenta['total'])->toEqual(11000 + $cuenta['domicilio'])
        ->and(leerTarjeta($mensaje))->toMatchArray(['ajustada' => true, 'total' => 11000]);

    $venta = (int) $e->pedir([Pedidos::unidades($pan->product_id, 3), Pedidos::unidades($leche->product_id, 2)],
        ['preorder_message_id' => $mensaje, 'expected_total' => $cuenta['total']])->assertCreated()->json('order.order_id');

    expect((float) DB::table('sales')->where('id', $venta)->value('total'))->toBe((float) $cuenta['total'])
        ->and((float) DB::table('sales')->where('id', $venta)->value('discount'))->toBe(2000.0);
});

it('si la promoción venció antes de pagar, no cobra otro total en silencio: recotiza la tarjeta y avisa', function () {
    $e = Pedidos::armar();
    $id = promoDeLaTienda($e, ['texto' => '20% de descuento en el arroz', 'productos' => [$e->arroz->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 20]);
    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1733100000098, 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'quantity' => 2, 'price' => 3500]]];
    $mensaje = mandarTarjeta($e, $tarjeta, true);
    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed']])
        ->assertOk();
    expect(leerTarjeta($mensaje))->toMatchArray(['total' => 5600]);

    DB::table('promotions')->where('id', $id)->update(['start_date' => now()->subDays(5), 'end_date' => now()->subDay()]);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null])
        ->assertStatus(409)->assertJsonPath('reason', 'preorden_recotizada')
        ->assertJsonPath('expected', 5600)->assertJsonPath('total', 7000);

    expect(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(0)
        ->and(leerTarjeta($mensaje))->toMatchArray(['status' => 'confirmed', 'total' => 7000])->not->toHaveKey('descuento');

    // Ya con la tarjeta al día, el cliente paga lo que ve.
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)],
        ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null, 'expected_total' => 7000])
        ->assertCreated()->json('order.order_id');
    expect((float) DB::table('sales')->where('id', $venta)->value('total'))->toBe(7000.0);
});
