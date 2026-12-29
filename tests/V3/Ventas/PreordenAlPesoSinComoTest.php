<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// «Armarle el pedido» del panel manda el queso como unidades: toques y un precio a mano.
function tarjetaDelPanel(Pedidos $e, array $queso): array
{
    return [
        'type' => 'preorder', 'preorder_id' => 1798463615262, 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [
            ['product_id' => $e->arroz->product_id, 'image' => null, 'name' => 'Arroz', 'quantity' => 1, 'price' => 3500],
            // La tienda lo pesa al armarlo: 1,056 kg son 2,112 libras, al 100 los mismos $19.000.
            ['product_id' => $e->queso->product_id, 'image' => null, 'name' => 'Queso costeño', 'peso_kg' => 1.056, ...$queso],
        ],
        'total' => 0,
    ];
}

function mandarDelPanel(Pedidos $e, array $tarjeta)
{
    Sanctum::actingAs($e->dueno);

    return test()->postJson('/v1/chats/send-message', [
        'user_id' => $e->dueno->getKey(), 'recipient_id' => $e->vecino->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ]);
}

function tarjetaGuardada(int $mensaje): array
{
    return json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);
}

// La clienta la confirma tal cual y paga con lo que manda la app publicada.
function confirmarYPagar(Pedidos $e, int $mensaje, array $queso)
{
    Sanctum::actingAs($e->vecino);
    test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...tarjetaGuardada($mensaje), 'status' => 'confirmed']])
        ->assertOk()->assertJsonPath('success', true);
    $lineas = [Pedidos::unidades($e->arroz->product_id, 1), ['product_id' => $e->queso->product_id, 'amount' => 1, ...$queso]];
    test()->postJson('/v1/orders/cotizar', ['busines_id' => $e->negocio->id, 'pickup' => true,
        'preorder_message_id' => $mensaje, 'products' => $lineas])
        ->assertOk()->assertJsonPath('subtotal', 22500);

    return $e->pedir($lineas, ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null]);
}

it('el queso al peso armado como 2 × $9.500 queda por valor de $19.000 y el peso sale del catálogo', function () {
    $e = Pedidos::armar();
    $mensaje = (int) mandarDelPanel($e, tarjetaDelPanel($e, ['quantity' => 2, 'price' => 9500]))
        ->assertCreated()->json('data.message_id');
    $fila = DB::table('preorders')->where('message_id', $mensaje)->first();

    expect(tarjetaGuardada($mensaje)['items'][1])->toMatchArray([
        'quantity' => 1, 'price' => 9000, 'sale_unit' => 'libra', 'pedido_por' => 'valor', 'requested_value' => 19000,
    ])->and(tarjetaGuardada($mensaje)['total'])->toEqual(22500)
        ->and((array) DB::table('preorder_items')->where('preorder_id', $fila->id)->where('product_id', $e->queso->product_id)
            ->first(['quantity', 'unit_price', 'requested_by_unit', 'agreed_amount']))
        ->toBe(['quantity' => '2.111', 'unit_price' => '9000.00', 'requested_by_unit' => 'valor', 'agreed_amount' => '19000.00']);

    $venta = (int) confirmarYPagar($e, $mensaje, ['pedido_por' => 'valor', 'requested_value' => 19000])
        ->assertCreated()->json('order.order_id');

    expect((float) DB::table('sales')->where('id', $venta)->value('subtotal'))->toBe(22500.0)
        ->and(DB::table('sale_items')->where('sale_id', $venta)->where('product_id', $e->queso->product_id)->value('requested_by_unit'))
        ->toBe('valor');
});

it('la preorden vieja con el queso como 1 × $19.000 se paga por valor, sin rehacerla', function () {
    $e = Pedidos::armar();
    $mensaje = (int) mandarDelPanel($e, tarjetaDelPanel($e, ['quantity' => 1, 'price' => 19000]))
        ->assertCreated()->json('data.message_id');
    $fila = DB::table('preorders')->where('message_id', $mensaje)->first();
    // Como quedó la 84 antes del arreglo: la línea y la tarjeta sin cómo se pidió.
    DB::table('preorder_items')->where('preorder_id', $fila->id)->where('product_id', $e->queso->product_id)
        ->update(['quantity' => 1, 'unit_price' => 19000, 'requested_by_unit' => null, 'agreed_amount' => null,
            'weighed_qty' => null, 'weighed_at' => null, 'weighed_by' => null]);
    $vieja = tarjetaGuardada($mensaje);
    $vieja['items'][1] = ['product_id' => $e->queso->product_id, 'image' => null, 'name' => 'Queso costeño', 'quantity' => 1, 'price' => 19000];
    DB::table('messages')->where('id', $mensaje)->update(['content' => json_encode($vieja)]);

    $venta = (int) confirmarYPagar($e, $mensaje, [])->assertCreated()->json('order.order_id');
    $queso = DB::table('sale_items')->where('sale_id', $venta)->where('product_id', $e->queso->product_id)
        ->first(['requested_by_unit', 'quantity']);

    // 19.000 / 9.000 la libra son 2,111 libras: 1.055,5 g en la V3.
    expect((float) DB::table('sales')->where('id', $venta)->value('subtotal'))->toBe(22500.0)
        ->and($queso->requested_by_unit)->toBe('valor')
        ->and(round((float) $queso->quantity))->toBe(1056.0);
});

it('un producto al peso sin precio ni cantidad no se manda: el tendero sabe qué falta', function () {
    $e = Pedidos::armar();

    mandarDelPanel($e, tarjetaDelPanel($e, ['quantity' => 1, 'price' => 0]))
        ->assertStatus(422)->assertJsonPath('reason', 'peso_sin_cantidad')
        ->assertJsonPath('message', 'Di cuánto lleva de Queso costeño: el peso o la plata.');
    expect(DB::table('preorders')->where('business_id', $e->negocio->id)->exists())->toBeFalse();
});
