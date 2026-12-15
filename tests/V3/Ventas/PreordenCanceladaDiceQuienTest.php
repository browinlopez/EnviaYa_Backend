<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// La tarjeta del vecino que la retiraba decía «El negocio no pudo atenderlo»: ahora dice quién fue.
it('la tarjeta cancelada dice si la canceló el cliente o el negocio', function () {
    $e = Pedidos::armar();
    $tarjeta = fn (int $id) => [
        'type' => 'preorder', 'preorder_id' => $id, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500]],
        'total' => 7000,
    ];
    $mandar = function (array $t) use ($e) {
        Sanctum::actingAs($e->vecino);

        return (int) $this->postJson('/v1/chats/send-message', [
            'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
            'busines_id' => $e->negocio->id, 'content' => json_encode($t),
        ])->assertCreated()->json('data.message_id');
    };
    $carta = fn (int $m) => json_decode((string) DB::table('messages')->where('id', $m)->value('content'), true);

    $t = $tarjeta(1733100000201);
    $retirada = $mandar($t);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $retirada, 'content' => [...$t, 'status' => 'cancelled']])
        ->assertOk()->assertJsonPath('success', true);
    expect($carta($retirada)['cancelada_por'])->toBe('cliente');

    $t2 = $tarjeta(1733100000202);
    $rechazada = $mandar($t2);
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $rechazada, 'content' => [...$t2, 'status' => 'cancelled']])
        ->assertOk();
    expect($carta($rechazada)['cancelada_por'])->toBe('negocio');

    // Ni lo pide el cliente ni sale en las que siguen vivas.
    $t3 = $tarjeta(1733100000203);
    $confirmada = $mandar([...$t3, 'cancelada_por' => 'negocio']);
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $confirmada, 'content' => [...$t3, 'status' => 'confirmed']])
        ->assertOk();
    expect($carta($confirmada))->not->toHaveKey('cancelada_por');
});
