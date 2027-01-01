<?php

declare(strict_types=1);

use App\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

it('al pagar la preorden la tarjeta se anuncia en vivo al chat abierto', function () {
    $e = Pedidos::armar();
    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1733100000002, 'de' => 'negocio', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500]],
        'total' => 7000,
    ];

    Sanctum::actingAs($e->dueno);
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->dueno->getKey(), 'recipient_id' => $e->vecino->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed']])
        ->assertOk();

    Event::fake([MessageSent::class]);

    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null,
    ])->assertCreated()->json('order.order_id');

    $chat = (int) DB::table('messages')->where('id', $mensaje)->value('chat_id');
    Event::assertDispatched(MessageSent::class, function (MessageSent $ev) use ($mensaje, $chat, $id): bool {
        $datos = $ev->broadcastWith();
        $canales = array_map(fn ($c) => $c->name, $ev->broadcastOn());
        $contenido = json_decode((string) $datos['content'], true);

        return (int) $datos['message_id'] === $mensaje
            && in_array('private-chat.'.$chat, $canales, true)
            && $contenido['status'] === 'paid'
            && (int) $contenido['order_id'] === $id;
    });
});

it('si el pedido no se crea, la tarjeta no se anuncia', function () {
    $e = Pedidos::armar();
    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1733100000003, 'de' => 'negocio', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500]],
        'total' => 7000,
    ];

    Sanctum::actingAs($e->dueno);
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->dueno->getKey(), 'recipient_id' => $e->vecino->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');

    Event::fake([MessageSent::class]);

    // Sin confirmar, la preorden no se paga: el pedido se rechaza y nada se anuncia.
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null,
    ])->assertConflict();

    Event::assertNotDispatched(MessageSent::class);
});
