<?php

use App\Jobs\EnviarAvisoPush;
use App\Models\Chat\Preorden;
use App\Models\Order\OrdersSales;
use App\Models\Rol;
use App\Models\User;
use App\Services\CobroContraEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

// El cliente arma su lista, el negocio la ajusta y confirma, y se cobra lo confirmado.
function preordenDelCliente(): array
{
    $e = escenarioPedido();
    Rol::firstOrCreate(['rol_id' => 2], ['name' => 'tendero', 'guard_name' => 'web']);
    $tendero = User::factory()->create(['rol' => 2, 'name' => 'Dueño']);
    $ownerId = DB::table('owner')->insertGetId(['user_id' => $tendero->user_id, 'state' => 1], 'owner_id');
    DB::table('owner_busines')->insert(['owner_id' => $ownerId, 'busines_id' => $e['businessId'], 'state' => 1]);

    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1795538813258, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e['businessId'], 'name' => 'Tienda del Pedido'],
        'items' => [['product_id' => $e['productId'], 'name' => 'Arroz', 'quantity' => 3, 'price' => 10000]],
        'total' => 30000,
    ];

    return [...$e, 'tendero' => $tendero, 'tarjeta' => $tarjeta];
}

function mandarPreorden(array $e, array $tarjeta, User $quien, User $a): TestResponse
{
    Sanctum::actingAs($quien);

    return test()->postJson('/v1/chats/send-message', [
        'user_id' => $quien->user_id,
        'recipient_id' => $a->user_id,
        'busines_id' => $e['businessId'],
        'content' => json_encode($tarjeta),
    ]);
}

function confirmarComoNegocio(array $e, int $mensaje, array $cambios = []): TestResponse
{
    Sanctum::actingAs($e['tendero']);

    return test()->postJson('/v1/chats/updateMessage', [
        'message_id' => $mensaje,
        'content' => array_replace([...$e['tarjeta'], 'status' => 'confirmed'], $cambios),
    ]);
}

beforeEach(fn () => Queue::fake());

test('el cliente manda su lista y al negocio le llega «Te pidió»', function () {
    $e = preordenDelCliente();

    mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->assertCreated();

    Queue::assertPushed(EnviarAvisoPush::class, fn ($job) => (int) $job->userId === (int) $e['tendero']->user_id
        && str_starts_with($job->cuerpo, 'Te pidió: 1 producto'));
});

test('nadie manda una tarjeta en nombre del otro lado', function () {
    $e = preordenDelCliente();

    mandarPreorden($e, $e['tarjeta'], $e['tendero'], $e['user'])->assertForbidden();
    mandarPreorden($e, [...$e['tarjeta'], 'de' => 'negocio'], $e['user'], $e['tendero'])->assertForbidden();
});

test('el negocio ajusta y confirma, y al cliente le llega que ya puede pagar', function () {
    $e = preordenDelCliente();
    $id = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->json('data.message_id');

    $items = [[...$e['tarjeta']['items'][0], 'quantity' => 2, 'price' => 8000]];
    confirmarComoNegocio($e, $id, ['items' => $items])->assertOk();

    $guardada = json_decode(DB::table('messages')->where('message_id', $id)->value('content'), true);
    expect($guardada['status'])->toBe('confirmed')
        ->and((float) $guardada['total'])->toBe(16000.0)
        ->and($guardada['ajustada'])->toBeTrue();

    Queue::assertPushed(EnviarAvisoPush::class, fn ($job) => (int) $job->userId === (int) $e['user']->user_id
        && $job->datos['tipo'] === 'preorden_respondida'
        && str_contains($job->cuerpo, 'Ya puedes pagar'));
});

test('el negocio no sube cantidades ni agrega lo que no se pidió', function () {
    $e = preordenDelCliente();
    $id = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->json('data.message_id');

    confirmarComoNegocio($e, $id, ['items' => [[...$e['tarjeta']['items'][0], 'quantity' => 9]]])
        ->assertStatus(422)->assertJsonPath('reason', 'cantidad_invalida');
    confirmarComoNegocio($e, $id, ['items' => [[...$e['tarjeta']['items'][0], 'product_id' => 999999]]])
        ->assertStatus(422)->assertJsonPath('reason', 'producto_no_pedido');
});

test('el cliente no confirma su propia lista, solo la retira', function () {
    $e = preordenDelCliente();
    $id = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->json('data.message_id');

    Sanctum::actingAs($e['user']);
    $this->postJson('/v1/chats/updateMessage', [
        'message_id' => $id, 'content' => [...$e['tarjeta'], 'status' => 'confirmed'],
    ])->assertForbidden();
    $this->postJson('/v1/chats/updateMessage', [
        'message_id' => $id, 'content' => [...$e['tarjeta'], 'status' => 'cancelled'],
    ])->assertOk();
});

test('sin confirmar no se paga, y la respuesta dice a qué chat volver', function () {
    $e = preordenDelCliente();
    $envio = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero']);

    Sanctum::actingAs($e['user']);
    $this->postJson('/v1/orders/orders', cuerpoPedido($e, ['preorder_message_id' => $envio->json('data.message_id')]))
        ->assertStatus(409)
        ->assertJsonPath('reason', 'preorden_sin_confirmar')
        ->assertJsonPath('chat_id', $envio->json('chat_id'));
});

test('confirmada, se cobra al precio pactado y no se paga dos veces', function () {
    $e = preordenDelCliente();
    $id = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->json('data.message_id');
    confirmarComoNegocio($e, $id, ['items' => [[...$e['tarjeta']['items'][0], 'quantity' => 2, 'price' => 8000]]]);

    Sanctum::actingAs($e['user']);
    $cuerpo = cuerpoPedido($e, [
        'preorder_message_id' => $id,
        'products' => [['product_id' => $e['productId'], 'amount' => 2]],
    ]);

    $this->postJson('/v1/orders/cotizar', [...$cuerpo, 'busines_id' => $e['businessId']])
        ->assertOk()->assertJsonPath('subtotal', 16000);

    $this->postJson('/v1/orders/orders', $cuerpo)->assertSuccessful();
    expect((float) DB::table('orderssales')->latest('orderSales_id')->value('subtotal'))->toBe(16000.0);

    $this->postJson('/v1/orders/orders', $cuerpo)->assertStatus(409)->assertJsonPath('reason', 'preorden_pagada');
});

test('si Bold falla al cobrar la preorden, se puede reintentar', function () {
    $e = preordenDelCliente();
    $id = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->json('data.message_id');
    confirmarComoNegocio($e, $id, ['items' => [[...$e['tarjeta']['items'][0], 'quantity' => 2, 'price' => 8000]]]);
    DB::table('payment_methods')->insertOrIgnore(['methods_id' => 2, 'name' => 'Tarjeta', 'state' => 1]);
    config(['services.bold.base_url' => 'https://api.bold.test', 'services.bold.api_key' => 'clave-de-prueba']);
    Http::fake([
        '*/v1/payment-intent' => Http::response(['payload' => ['status' => 'ACTIVE']], 201),
        '*/v1/payment' => Http::sequence()
            ->push(['errors' => [['code' => 'X']]], 500)
            ->push(['payload' => ['transaction_id' => 'TX-P', 'status' => 'PROCESSING',
                'next_actions' => ['qr_payload' => 'QR']]], 201),
    ]);

    Sanctum::actingAs($e['user']);
    $cuerpo = cuerpoPedido($e, [
        'preorder_message_id' => $id, 'methods_id' => 2, 'payment_method' => ['type' => 'CARD'],
        'products' => [['product_id' => $e['productId'], 'amount' => 2]],
    ]);

    $this->postJson('/v1/orders/orders', $cuerpo)->assertStatus(422);
    $this->postJson('/v1/orders/orders', $cuerpo)->assertCreated();
});

test('lo que se paga es exactamente lo confirmado', function () {
    $e = preordenDelCliente();
    $id = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->json('data.message_id');
    confirmarComoNegocio($e, $id);

    Sanctum::actingAs($e['user']);
    $this->postJson('/v1/orders/orders', cuerpoPedido($e, [
        'preorder_message_id' => $id,
        'products' => [['product_id' => $e['productId'], 'amount' => 5]],
    ]))->assertStatus(409)->assertJsonPath('reason', 'preorden_distinta');
});

test('otro comprador no paga una preorden ajena', function () {
    $e = preordenDelCliente();
    $id = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->json('data.message_id');
    confirmarComoNegocio($e, $id);

    $otro = escenarioPedido();
    $this->postJson('/v1/orders/orders', cuerpoPedido($otro, [
        'busines_id' => $e['businessId'],
        'preorder_message_id' => $id,
        'products' => [['product_id' => $e['productId'], 'amount' => 3]],
    ]))->assertStatus(409)->assertJsonPath('reason', 'preorden_ajena');
});

test('cada uno ve en su inicio lo que le toca', function () {
    $e = preordenDelCliente();
    $id = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->json('data.message_id');

    Sanctum::actingAs($e['tendero']);
    $this->getJson('/v1/negocio/preordenes/pendientes')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.que', 'por_confirmar');

    Sanctum::actingAs($e['user']);
    $this->getJson('/v1/preordenes/pendientes')->assertJsonPath('data.0.que', 'esperando_al_negocio');

    confirmarComoNegocio($e, $id);

    Sanctum::actingAs($e['tendero']);
    $this->getJson('/v1/negocio/preordenes/pendientes')->assertJsonCount(0, 'data');

    Sanctum::actingAs($e['user']);
    $this->getJson('/v1/preordenes/pendientes')
        ->assertJsonPath('data.0.que', 'por_pagar')
        ->assertJsonPath('data.0.con.nombre', 'Tienda del Pedido');
});

test('la preorden que arma el negocio también se cobra a su precio', function () {
    $e = preordenDelCliente();
    $delNegocio = [...$e['tarjeta'], 'de' => 'negocio',
        'items' => [[...$e['tarjeta']['items'][0], 'price' => 7000]], 'total' => 21000];
    $id = mandarPreorden($e, $delNegocio, $e['tendero'], $e['user'])->json('data.message_id');

    Sanctum::actingAs($e['user']);
    $this->postJson('/v1/chats/updateMessage', [
        'message_id' => $id, 'content' => [...$delNegocio, 'status' => 'confirmed'],
    ])->assertOk();

    $this->postJson('/v1/orders/orders', cuerpoPedido($e, ['preorder_message_id' => $id]))->assertSuccessful();
    expect((float) DB::table('orderssales')->latest('orderSales_id')->value('subtotal'))->toBe(21000.0);
});

test('una preorden vieja, de antes del formato nuevo, no sale como pendiente', function () {
    $e = preordenDelCliente();
    $vieja = [...$e['tarjeta'], 'status' => 'confirmed'];
    unset($vieja['de']);
    $chat = DB::table('chats')->insertGetId(['type' => 'private', 'busines_id' => $e['businessId']], 'chat_id');
    DB::table('chat_participants')->insert([
        ['chat_id' => $chat, 'user_id' => $e['user']->user_id, 'role_id' => 1],
        ['chat_id' => $chat, 'user_id' => $e['tendero']->user_id, 'role_id' => 2],
    ]);
    DB::table('messages')->insert([
        'chat_id' => $chat, 'user_id' => $e['tendero']->user_id, 'role_id' => 2, 'content' => json_encode($vieja),
    ]);

    Sanctum::actingAs($e['user']);
    $this->getJson('/v1/preordenes/pendientes')->assertJsonCount(0, 'data');
});

test('la preorden nace en su tabla, con el total del servidor y no el que manda la app', function () {
    $e = preordenDelCliente();
    $envio = mandarPreorden($e, [...$e['tarjeta'], 'total' => 1], $e['user'], $e['tendero']);

    $fila = Preorden::where('message_id', $envio->json('data.message_id'))->firstOrFail();
    expect($fila->de)->toBe('cliente')
        ->and((int) $fila->buyer_user_id)->toBe((int) $e['user']->user_id)
        ->and((int) $fila->busines_id)->toBe((int) $e['businessId'])
        ->and((float) $fila->total)->toBe(30000.0);

    $tarjeta = json_decode(DB::table('messages')->where('message_id', $fila->message_id)->value('content'), true);
    expect($tarjeta['preorden_id'])->toBe($fila->id)->and((float) $tarjeta['total'])->toBe(30000.0);
});

test('queda el historial: quién la creó, quién la ajustó y cuándo se pagó', function () {
    $e = preordenDelCliente();
    $id = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->json('data.message_id');
    confirmarComoNegocio($e, $id, ['items' => [[...$e['tarjeta']['items'][0], 'quantity' => 2, 'price' => 8000]]]);

    Sanctum::actingAs($e['user']);
    $this->postJson('/v1/orders/orders', cuerpoPedido($e, [
        'preorder_message_id' => $id,
        'products' => [['product_id' => $e['productId'], 'amount' => 2]],
    ]))->assertSuccessful();

    $fila = Preorden::where('message_id', $id)->firstOrFail();
    expect($fila->status)->toBe('paid')
        ->and($fila->order_id)->not->toBeNull()
        ->and($fila->confirmed_at)->not->toBeNull()
        ->and($fila->paid_at)->not->toBeNull()
        ->and($fila->eventos()->orderBy('id')->pluck('accion')->all())->toBe(['creada', 'ajustada', 'pagada'])
        ->and((int) $fila->eventos()->where('accion', 'ajustada')->value('user_id'))->toBe((int) $e['tendero']->user_id);
});

test('una tarjeta de antes, sin fila, pasa a la tabla la primera vez que se contesta', function () {
    $e = preordenDelCliente();
    $chat = DB::table('chats')->insertGetId(['type' => 'private', 'busines_id' => $e['businessId']], 'chat_id');
    DB::table('chat_participants')->insert([
        ['chat_id' => $chat, 'user_id' => $e['user']->user_id, 'role_id' => 1],
        ['chat_id' => $chat, 'user_id' => $e['tendero']->user_id, 'role_id' => 2],
    ]);
    $vieja = [...$e['tarjeta'], 'de' => 'negocio'];
    $id = DB::table('messages')->insertGetId([
        'chat_id' => $chat, 'user_id' => $e['tendero']->user_id, 'role_id' => 2, 'content' => json_encode($vieja),
    ], 'message_id');

    Sanctum::actingAs($e['user']);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $id, 'content' => [...$vieja, 'status' => 'confirmed']])
        ->assertOk();

    $fila = Preorden::where('message_id', $id)->firstOrFail();
    expect($fila->status)->toBe('confirmed')
        ->and((int) $fila->buyer_user_id)->toBe((int) $e['user']->user_id)
        ->and($fila->eventos()->orderBy('id')->pluck('accion')->all())->toBe(['migrada', 'confirmada']);
});

test('no se paga dos veces la misma línea para llevarse el doble al precio pactado', function () {
    $e = preordenDelCliente();
    $id = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->json('data.message_id');
    confirmarComoNegocio($e, $id);
    $linea = ['product_id' => $e['productId'], 'amount' => 3];

    Sanctum::actingAs($e['user']);
    $this->postJson('/v1/orders/cotizar', cuerpoPedido($e, [
        'busines_id' => $e['businessId'], 'preorder_message_id' => $id, 'products' => [$linea, $linea],
    ]))->assertStatus(422)->assertJsonValidationErrors('products.1.product_id');
    $this->postJson('/v1/orders/orders', cuerpoPedido($e, ['preorder_message_id' => $id, 'products' => [$linea, $linea]]))
        ->assertStatus(422)->assertJsonValidationErrors('products.1.product_id');
    expect(DB::table('orderssales')->count())->toBe(0);

    $this->postJson('/v1/orders/orders', cuerpoPedido($e, ['preorder_message_id' => $id, 'products' => [$linea]]))
        ->assertSuccessful();
});

test('lo que va al peso no se paga por más peso o más plata que lo pactado', function (array $pide, int $estado) {
    $e = preordenDelCliente();
    $queso = DB::table('products')->insertGetId(['name' => 'Queso', 'state' => 1], 'products_id');
    DB::table('products_business')->insert([
        'busines_id' => $e['businessId'], 'products_id' => $queso, 'price' => 12000, 'amount' => 0,
        'sale_unit' => 'kg', 'stock_weight' => 10, 'por_valor' => 1,
    ]);
    $e['tarjeta']['items'] = [[
        'product_id' => $queso, 'name' => 'Queso', 'quantity' => 1, 'price' => 12000,
        'pedido_por' => 'cantidad', 'requested_qty' => 0.5,
    ]];
    $e['tarjeta']['total'] = 6000;
    $id = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->json('data.message_id');
    confirmarComoNegocio($e, $id)->assertOk();

    Sanctum::actingAs($e['user']);
    $this->postJson('/v1/orders/orders', cuerpoPedido($e, [
        'preorder_message_id' => $id, 'products' => [['product_id' => $queso, 'amount' => 1] + $pide],
    ]))->assertStatus($estado);
})->with([
    'lo pactado' => [['pedido_por' => 'cantidad', 'requested_qty' => 0.5], 201],
    'más peso' => [['pedido_por' => 'cantidad', 'requested_qty' => 5], 409],
    'más peso sin decir cómo' => [['requested_qty' => 5], 409],
    'más plata' => [['pedido_por' => 'valor', 'requested_value' => 60000], 409],
]);

test('en efectivo la tarjeta no dice cobrado hasta que se cobra en la puerta', function () {
    $e = preordenDelCliente();
    $id = mandarPreorden($e, $e['tarjeta'], $e['user'], $e['tendero'])->json('data.message_id');
    confirmarComoNegocio($e, $id)->assertOk();
    $chat = (int) DB::table('messages')->where('message_id', $id)->value('chat_id');

    $leer = function () use ($e, $chat): array {
        Sanctum::actingAs($e['user']);
        $mensajes = test()->postJson('/v1/chats/messages', ['chat_id' => $chat])->assertOk()->json('messages');
        $lista = test()->postJson('/v1/chats/user-chats', ['user_id' => $e['user']->user_id])->assertOk()->json('0.last_message');

        return [json_decode((string) $mensajes[0]['content'], true), json_decode((string) $lista, true)];
    };
    expect($leer()[0])->not->toHaveKey('cobrado');

    $this->postJson('/v1/orders/orders', cuerpoPedido($e, ['preorder_message_id' => $id]))->assertSuccessful();
    $pedido = OrdersSales::latest('orderSales_id')->firstOrFail();

    [$hecho, $enLaLista] = $leer();
    expect($hecho)->toMatchArray(['status' => 'paid', 'order_id' => $pedido->orderSales_id, 'cobrado' => false])
        ->and($enLaLista['cobrado'])->toBeFalse()
        ->and(json_decode(DB::table('messages')->where('message_id', $id)->value('content'), true))->not->toHaveKey('cobrado');

    app(CobroContraEntrega::class)->registrar($pedido);

    [$cobrado, $enLaLista] = $leer();
    expect($cobrado['cobrado'])->toBeTrue()->and($enLaLista['cobrado'])->toBeTrue();
});
