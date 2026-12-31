<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// Una preorden confirmada que no se pudo pagar quedaba «por pagar» para siempre.
it('el comprador retira la preorden confirmada sin pagar; el negocio no, y la pagada tampoco', function () {
    $e = Pedidos::armar();
    $tarjeta = fn (int $id) => [
        'type' => 'preorder', 'preorder_id' => $id, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500]],
        'total' => 7000,
    ];
    $confirmada = function (array $t) use ($e) {
        Sanctum::actingAs($e->vecino);
        $mensaje = (int) $this->postJson('/v1/chats/send-message', [
            'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
            'busines_id' => $e->negocio->id, 'content' => json_encode($t),
        ])->assertCreated()->json('data.message_id');
        Sanctum::actingAs($e->dueno);
        $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$t, 'status' => 'confirmed']])
            ->assertOk();

        return $mensaje;
    };
    $carta = fn (int $m) => json_decode((string) DB::table('messages')->where('id', $m)->value('content'), true);

    $t = $tarjeta(1733100000101);
    $mensaje = $confirmada($t);

    // Decisión del dueño (2026-12-30): la tienda ya puede anularla; aquí la retira el comprador.
    Sanctum::actingAs($e->vecino);
    $this->getJson('/v1/preordenes/pendientes')->assertOk()->assertJsonPath('data.0.que', 'por_pagar');
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$t, 'status' => 'cancelled']])
        ->assertOk()->assertJsonPath('success', true);

    expect($carta($mensaje)['status'])->toBe('cancelled')
        ->and(DB::table('preorders')->where('message_id', $mensaje)->value('status'))->toBe('cancelled');
    $this->getJson('/v1/preordenes/pendientes')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$t, 'status' => 'cancelled']])
        ->assertStatus(409);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null,
    ])->assertStatus(409)->assertJsonPath('reason', 'preorden_sin_confirmar');

    $t2 = $tarjeta(1733100000102);
    $pagada = $confirmada($t2);
    Sanctum::actingAs($e->vecino);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'preorder_message_id' => $pagada, 'pickup' => true, 'address_id' => null,
    ])->assertCreated();
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $pagada, 'content' => [...$t2, 'status' => 'cancelled']])
        ->assertStatus(409);
    expect($carta($pagada)['status'])->toBe('paid')
        ->and(DB::table('notifications')->where('type', 'preorden_respondida')->where('data->status', 'confirmed')->orderByDesc('id')->value('attended_as'))->toBe('pedido_hecho');
});
