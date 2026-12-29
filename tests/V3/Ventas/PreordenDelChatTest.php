<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

it('la preorden del chat se arma, se ajusta, se paga con el precio pactado y responde 409 cuando no toca', function () {
    $e = Pedidos::armar();
    $aceite = Surtido::oferta($e->negocio, 9800, 5);
    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1733100000000, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [
            ['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500],
            ['product_id' => $aceite->product_id, 'name' => 'Aceite', 'image' => null, 'quantity' => 1, 'price' => 9800],
        ],
        'total' => 16800,
    ];

    Sanctum::actingAs($e->vecino);
    $enviado = $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated();
    $mensaje = (int) $enviado->json('data.message_id');

    $fila = DB::table('preorders')->where('message_id', $mensaje)->first();
    $carta = json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);
    expect($fila->status)->toBe('pending')->and($fila->origin)->toBe('cliente')
        ->and($fila->buyer_user_id)->toBe($e->vecino->getKey())
        ->and(DB::table('preorder_items')->where('preorder_id', $fila->id)->count())->toBe(2)
        ->and(array_keys($carta))->toEqualCanonicalizing([...array_keys($tarjeta), 'preorden_id', 'ajustada', 'cuenta'])
        ->and($carta['status'])->toBe('pending')->and($carta['items'][0]['image'])->toBeNull();

    $pagar = fn (int $cantidad = 2) => $e->pedir([Pedidos::unidades($e->arroz->product_id, $cantidad)], [
        'preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null,
    ]);
    $pagar()->assertStatus(409)->assertJsonPath('reason', 'preorden_sin_confirmar');

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/preordenes/pendientes')->assertOk()
        ->assertJsonPath('data.0.message_id', $mensaje)->assertJsonPath('data.0.que', 'por_confirmar');

    // El negocio quita el aceite y deja el arroz a $3.000: es el precio pactado.
    $this->postJson('/v1/chats/updateMessage', [
        'message_id' => $mensaje,
        'content' => [...$tarjeta, 'status' => 'confirmed', 'items' => [[...$tarjeta['items'][0], 'price' => 3000]]],
    ])->assertOk()->assertJsonPath('success', true);

    $fila = DB::table('preorders')->where('message_id', $mensaje)->first();
    $carta = json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);
    expect($fila->status)->toBe('pending')->and($fila->confirmed_at)->not->toBeNull()->and($fila->is_adjusted)->toBeTrue()
        ->and(DB::table('preorder_items')->where('preorder_id', $fila->id)->whereNull('removed_at')->pluck('unit_price')->all())->toBe(['3000.00'])
        ->and($carta['status'])->toBe('confirmed')->and($carta['total'])->toEqual(6000)->and($carta['ajustada'])->toBeTrue();

    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'cancelled']])
        ->assertStatus(409);

    Sanctum::actingAs($e->vecino);
    $this->getJson('/v1/preordenes/pendientes')->assertOk()->assertJsonPath('data.0.que', 'por_pagar');
    $pagar(1)->assertStatus(409)->assertJsonPath('reason', 'preorden_distinta');

    $intruso = Personas::con(1);
    Sanctum::actingAs($intruso);
    $this->postJson('/v1/orders/orders', [
        'user_id' => $intruso->getKey(), 'busines_id' => $e->negocio->id, 'methods_id' => 1, 'pickup' => true,
        'products' => [Pedidos::unidades($e->arroz->product_id, 2)], 'preorder_message_id' => $mensaje,
    ])->assertStatus(409)->assertJsonPath('reason', 'preorden_ajena');

    $pedido = $pagar()->assertCreated();
    $id = (int) $pedido->json('order.order_id');
    expect($pedido->json('order.details.0.unit_price'))->toBe('3000.00')
        ->and(DB::table('sales')->where('id', $id)->value('channel'))->toBe('chat')
        ->and((float) DB::table('sales')->where('id', $id)->value('subtotal'))->toBe(6000.0)
        ->and(DB::table('preorders')->where('message_id', $mensaje)->first(['status', 'sale_id']))
        ->toEqual((object) ['status' => 'confirmed', 'sale_id' => $id])
        ->and(json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true))
        ->toMatchArray(['status' => 'paid', 'order_id' => $id])
        ->and(DB::table('preorder_events')->where('preorder_id', $fila->id)->orderBy('id')->pluck('action')->all())
        // Ajustada, al cliente le llega el resumen por escrito y queda anotado para no repetirlo.
        ->toBe(['creada', 'ajustada', 'aviso_de_ajuste', 'pagada']);

    $pagar()->assertStatus(409)->assertJsonPath('reason', 'preorden_pagada');
    $this->getJson('/v1/preordenes/pendientes')->assertOk()->assertJsonCount(0, 'data');
});
