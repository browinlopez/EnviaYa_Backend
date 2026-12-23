<?php

declare(strict_types=1);

use App\Models\Chat\Message;
use App\Support\Texto;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Mientras el cliente no pague, la tienda puede volver a cambiar el pedido si él pide otra cosa.

/** @return array{0: Pedidos, 1: int, 2: array<string, mixed>, 3: array<string, object>} */
function preordenAjustadaParaReajustar(): array
{
    $e = Pedidos::armar();
    $p = ['leche' => Surtido::oferta($e->negocio, 4200, 10), 'gaseosa' => Surtido::oferta($e->negocio, 5500, 10),
        'cola' => Surtido::oferta($e->negocio, 6000, 10)];
    DB::table('products')->where('id', $p['gaseosa']->product_id)->update(['name' => 'Gaseosa 1,5 L']);
    DB::table('products')->where('id', $p['cola']->product_id)->update(['name' => 'Cola 1,5 L']);
    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1733100000500, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [
            ['product_id' => $p['leche']->product_id, 'name' => 'Leche entera 1 L', 'image' => null, 'quantity' => 1, 'price' => 4200],
            ['product_id' => $e->arroz->product_id, 'name' => 'Arroz blanco 500 g', 'image' => null, 'quantity' => 2, 'price' => 3500],
        ]];
    Sanctum::actingAs($e->vecino);
    $mensaje = (int) test()->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');
    reajustarLaPreorden($e, $mensaje, [
        ['product_id' => $p['gaseosa']->product_id, 'reemplaza' => $p['leche']->product_id],
        $tarjeta['items'][1],
    ])->assertOk();

    return [$e, $mensaje, $tarjeta, $p];
}

/** @param list<array<string, mixed>> $items */
function reajustarLaPreorden(Pedidos $e, int $mensaje, array $items): TestResponse
{
    $actual = json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);
    Sanctum::actingAs($e->dueno);

    // Como el panel: la tarjeta que ve, con las líneas nuevas.
    return test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje,
        'content' => [...$actual, 'status' => 'confirmed', 'items' => $items]]);
}

function lineasDeLaTarjeta(int $mensaje): array
{
    return json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true)['items'];
}

/** @return list<string> */
function avisosDeAjuste(int $mensaje): array
{
    return Message::where('chat_id', Message::whereKey($mensaje)->value('chat_id'))
        ->where('id', '>', $mensaje)->orderBy('id')->pluck('content')->all();
}

function boldConCobroAbierto(): void
{
    config(['services.bold.base_url' => 'https://bold.prueba', 'services.bold.webhook_secret' => Bold::SECRETO,
        'services.bold.entorno' => 'produccion']);
    Http::fake(fn (Request $r) => parse_url($r->url(), PHP_URL_PATH) === '/v1/payment-intent'
        ? Http::response(['payload' => ['status' => 'ACTIVE']], 201)
        : Http::response(['payload' => ['transaction_id' => 'TX-1', 'status' => 'PROCESSING',
            'next_actions' => ['qr_payload' => 'QR-1', 'expires_in' => 600]]]));
}

it('reajusta una confirmada sin pagar, avisa por cada reajuste y el cliente paga el último total', function () {
    [$e, $mensaje, , $p] = preordenAjustadaParaReajustar();
    $gaseosa = lineasDeLaTarjeta($mensaje)[0];

    // El cliente pidió cola en vez de gaseosa, y una sola bolsa de arroz.
    reajustarLaPreorden($e, $mensaje, [
        ['product_id' => $p['cola']->product_id, 'reemplaza' => $gaseosa['product_id']],
        [...lineasDeLaTarjeta($mensaje)[1], 'quantity' => 1],
    ])->assertOk();

    $carta = json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);
    expect($carta)->toMatchArray(['status' => 'confirmed', 'ajustada' => true, 'total' => 9500])
        ->and($carta['items'][0])->toMatchArray(['product_id' => $p['cola']->product_id, 'reemplaza' => $gaseosa['product_id']]);

    $avisos = avisosDeAjuste($mensaje);
    // Cada reajuste se compara con la versión que vio el cliente, no con la primera.
    expect($avisos)->toHaveCount(2)
        ->and(explode("\n", $avisos[1]))->toBe([
            'Cambiamos tu pedido:',
            Texto::tachado('Gaseosa 1,5 L ($5.500)').' → Cola 1,5 L ($6.000)',
            'Arroz blanco 500 g: 2 → 1',
            'Antes $12.500 · Ahora $9.500',
            'Si estás de acuerdo, toca «Ir a pagar». Si no, «Ya no lo quiero».',
            'Si prefieres otra cosa, escríbenos aquí y lo cambiamos.',
        ]);

    // La tarjeta de antes ya no se paga; la del último ajuste, sí.
    $e->pedir([Pedidos::unidades($gaseosa['product_id'], 1), Pedidos::unidades($e->arroz->product_id, 2)],
        ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null])
        ->assertStatus(409)->assertJsonPath('reason', 'preorden_distinta');
    $venta = (int) $e->pedir([Pedidos::unidades($p['cola']->product_id, 1), Pedidos::unidades($e->arroz->product_id, 1)],
        ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null, 'expected_total' => 9500])
        ->assertCreated()->json('order.order_id');
    expect((float) DB::table('sales')->where('id', $venta)->value('total'))->toBe(9500.0);
});

it('reenviar la misma tarjeta no es un reajuste ni manda otro aviso', function () {
    [$e, $mensaje] = preordenAjustadaParaReajustar();

    reajustarLaPreorden($e, $mensaje, lineasDeLaTarjeta($mensaje))->assertStatus(409);

    expect(avisosDeAjuste($mensaje))->toHaveCount(1);
});

it('ya pagada no se reajusta', function () {
    [$e, $mensaje] = preordenAjustadaParaReajustar();
    $lineas = lineasDeLaTarjeta($mensaje);
    $e->pedir([Pedidos::unidades($lineas[0]['product_id'], 1), Pedidos::unidades($e->arroz->product_id, 2)],
        ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null])->assertCreated();

    reajustarLaPreorden($e, $mensaje, [[...$lineas[1], 'quantity' => 1]])
        ->assertStatus(409)->assertJsonPath('reason', 'preorden_pagada')
        ->assertJsonPath('message', 'El cliente ya pagó este pedido: ya no se puede cambiar.');

    expect(avisosDeAjuste($mensaje))->toHaveCount(1);
});

it('con un cobro en curso se rechaza, y si el cobro falló se reajusta y la venta escondida se anula', function () {
    boldConCobroAbierto();
    [$e, $mensaje] = preordenAjustadaParaReajustar();
    $lineas = lineasDeLaTarjeta($mensaje);
    $venta = (int) $e->pedir([Pedidos::unidades($lineas[0]['product_id'], 1), Pedidos::unidades($e->arroz->product_id, 2)],
        ['preorder_message_id' => $mensaje, 'methods_id' => 5])->assertCreated()->json('order.order_id');

    reajustarLaPreorden($e, $mensaje, [[...$lineas[1], 'quantity' => 1]])
        ->assertStatus(409)->assertJsonPath('reason', 'cobro_en_curso');

    DB::table('payments')->where('sale_id', $venta)->update(['status' => 'failed']);
    reajustarLaPreorden($e, $mensaje, [$lineas[0], [...$lineas[1], 'quantity' => 1]])->assertOk();

    $carta = json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);
    expect($carta['status'])->toBe('confirmed')
        ->and($carta)->not->toHaveKey('order_id')
        ->and(DB::table('sales')->where('id', $venta)->value('status'))->toBe('cancelled')
        ->and(DB::table('preorders')->where('message_id', $mensaje)->value('sale_id'))->toBeNull()
        ->and(avisosDeAjuste($mensaje))->toHaveCount(2);
});
