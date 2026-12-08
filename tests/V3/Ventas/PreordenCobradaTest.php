<?php

declare(strict_types=1);

use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

it('la tarjeta de una preorden en efectivo dice cobrado solo cuando el pago entra', function () {
    $e = Pedidos::armar();
    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1733100000001, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500]],
        'total' => 7000,
    ];

    Sanctum::actingAs($e->vecino);
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');
    $chat = (int) DB::table('messages')->where('id', $mensaje)->value('chat_id');

    $leer = function () use ($e, $chat): array {
        Sanctum::actingAs($e->vecino);
        $mensajes = $this->postJson('/v1/chats/messages', ['chat_id' => $chat])->assertOk()->json('messages');
        $lista = $this->postJson('/v1/chats/user-chats', ['user_id' => $e->vecino->getKey()])->assertOk()->json('0.last_message');

        return [json_decode((string) $mensajes[0]['content'], true), json_decode((string) $lista, true)];
    };

    [$antes] = $leer();
    expect($antes)->not->toHaveKey('cobrado');

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed']])
        ->assertOk();

    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null,
    ])->assertCreated()->json('order.order_id');

    [$hecho, $enLaLista] = $leer();
    expect($hecho)->toMatchArray(['status' => 'paid', 'order_id' => $id, 'cobrado' => false])
        ->and($enLaLista['cobrado'])->toBeFalse()
        ->and(json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true))
        ->not->toHaveKey('cobrado');

    $e->mover($e->dueno, $id, 2)->assertOk();
    [$preparando] = $leer();
    expect($preparando['cobrado'])->toBeFalse();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    [$cobrado, $enLaLista] = $leer();
    expect($cobrado['cobrado'])->toBeTrue()->and($enLaLista['cobrado'])->toBeTrue();
});
