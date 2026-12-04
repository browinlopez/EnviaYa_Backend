<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// `POST /v1/orders/user` recibía el user_id en el cuerpo sin compararlo con la sesión.

it('nadie lee el historial de pedidos de otra cuenta', function () {
    $e = Pedidos::armar();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated();

    Sanctum::actingAs(Personas::con(1));
    $r = $this->postJson('/v1/orders/user', ['user_id' => $e->vecino->getKey()]);

    $r->assertForbidden()->assertJsonMissingPath('orders');
});

it('cada quien sigue viendo sus propios pedidos', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/orders/user', ['user_id' => $e->vecino->getKey()])
        ->assertOk()
        ->assertJsonCount(1, 'orders')
        ->assertJsonPath('orders.0.order_id', $id);
});

it('el equipo interno conserva su alcance', function () {
    $e = Pedidos::armar();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated();

    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/orders/user', ['user_id' => $e->vecino->getKey()])
        ->assertOk()
        ->assertJsonCount(1, 'orders');
});
