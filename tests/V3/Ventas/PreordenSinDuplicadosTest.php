<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// Lo que se paga de una preorden es lo pactado: ni más unidades ni más peso al mismo precio.

/**
 * @param  list<array<string, mixed>>  $items
 * @param  array<int, float>  $pesos  Lo que la tienda pesa al confirmar, en kilos, por línea.
 */
function preordenConfirmada(Pedidos $e, array $items, array $pesos = []): int
{
    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1733100000001, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => $items, 'total' => 0,
    ];
    Sanctum::actingAs($e->vecino);
    $mensaje = (int) test()->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');
    Sanctum::actingAs($e->dueno);
    $pesadas = array_map(fn ($i, $n) => isset($pesos[$n]) ? [...$i, 'peso_kg' => $pesos[$n]] : $i, $items, array_keys($items));
    test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed', 'items' => $pesadas]])
        ->assertOk();

    return $mensaje;
}

it('no se paga dos veces la misma línea para llevarse el doble al precio pactado', function () {
    $e = Pedidos::armar();
    $mensaje = preordenConfirmada($e, [
        ['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3000],
    ]);
    $pagar = fn (array $lineas) => $e->pedir($lineas, ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null]);

    $pagar([Pedidos::unidades($e->arroz->product_id, 2), Pedidos::unidades($e->arroz->product_id, 2)])->assertStatus(422)
        ->assertJsonValidationErrors('products.1.product_id');
    expect(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(0);

    $pagar([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated();
});

it('en lo que va al peso no se pide más peso que lo pactado', function (array $pide, int $estado) {
    $e = Pedidos::armar();
    $mensaje = preordenConfirmada($e, [[
        'product_id' => $e->queso->product_id, 'name' => 'Queso', 'image' => null, 'quantity' => 1, 'price' => 9000,
        'pedido_por' => 'cantidad', 'requested_qty' => 0.5,
    ]], [0 => 0.25]);

    $e->pedir([['product_id' => $e->queso->product_id, 'amount' => 1] + $pide], [
        'preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null,
    ])->assertStatus($estado);
})->with([
    'lo pactado' => [['pedido_por' => 'cantidad', 'requested_qty' => 0.5], 201],
    'más peso' => [['pedido_por' => 'cantidad', 'requested_qty' => 5], 409],
    'más peso sin decir cómo' => [['requested_qty' => 5], 409],
]);
