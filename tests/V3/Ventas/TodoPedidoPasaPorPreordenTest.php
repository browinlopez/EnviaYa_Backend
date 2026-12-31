<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// Decisión del dueño: nada se paga sin que la tienda lo haya confirmado en una preorden.
it('el pedido directo de la app se rechaza y el de una preorden confirmada se paga', function () {
    config(['pedidos.solo_con_preorden' => true]);
    $e = Pedidos::armar();

    Sanctum::actingAs($e->vecino);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['pickup' => true, 'address_id' => null])
        ->assertStatus(409)->assertJsonPath('reason', 'preorden_requerida');

    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1733100000001, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500]],
        'total' => 7000,
    ];
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed']])
        ->assertOk();

    Sanctum::actingAs($e->vecino);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null,
    ])->assertCreated();
});
