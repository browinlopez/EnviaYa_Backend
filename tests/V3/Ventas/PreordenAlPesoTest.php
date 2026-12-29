<?php

declare(strict_types=1);

use App\Queries\PreordenesDelPanel;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Ventas\Pedidos;

// En la tarjeta `quantity` cuenta toques; lo pactado al peso es el peso o la plata pedida.
it('la preorden al peso y por valor guarda lo pactado y se paga por eso, con la tarjeta igual', function () {
    $e = Pedidos::armar();
    $carne = Surtido::oferta($e->negocio, 12400, 6, ['sale_unit' => 'libra']);
    DB::table($carne->getTable())->where('id', $carne->id)->update(['allows_value_based_sale' => true]);
    $items = [
        ['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500],
        ['product_id' => $e->queso->product_id, 'name' => 'Queso', 'image' => null, 'quantity' => 1, 'price' => 9000,
            'pedido_por' => 'cantidad', 'requested_qty' => 1.5],
        ['product_id' => $carne->product_id, 'name' => 'Carne', 'image' => null, 'quantity' => 1, 'price' => 12400,
            'pedido_por' => 'valor', 'requested_value' => 15200],
    ];
    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1733100000002, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => $items, 'total' => 35700,
    ];

    Sanctum::actingAs($e->vecino);
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');
    $carta = fn () => json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);
    $fila = DB::table('preorders')->where('message_id', $mensaje)->first();

    expect($carta()['items'])->toBe($items)->and($carta()['total'])->toEqual(35700)
        ->and(DB::table('preorder_items')->where('preorder_id', $fila->id)->orderBy('id')
            ->get(['quantity', 'unit_price', 'requested_by_unit', 'agreed_amount'])->map(fn ($l) => (array) $l)->all())
        ->toBe([
            ['quantity' => '2.000', 'unit_price' => '3500.00', 'requested_by_unit' => null, 'agreed_amount' => null],
            ['quantity' => '1.500', 'unit_price' => '9000.00', 'requested_by_unit' => 'cantidad', 'agreed_amount' => '13500.00'],
            ['quantity' => '1.226', 'unit_price' => '12400.00', 'requested_by_unit' => 'valor', 'agreed_amount' => '15200.00'],
        ])
        ->and((float) DB::table('v_preorder_totals')->where('preorder_id', $fila->id)->value('quoted_total'))->toBe(35700.0);

    // La tienda pesa lo pedido: 0,75 kg son 1,5 libras y 0,613 kg dan $15.202, al 100 lo mismo.
    $pesos = [1 => 0.75, 2 => 0.613];
    $pesados = $items;
    $pesados[1]['pesado'] = ['kg' => 0.75, 'cantidad' => 1.5, 'unidad' => 'libra', 'pedido' => 13500];
    $pesados[2]['pesado'] = ['kg' => 0.613, 'cantidad' => 1.226, 'unidad' => 'libra', 'pedido' => 15200];
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed',
        'items' => array_map(fn ($i, $n) => isset($pesos[$n]) ? [...$i, 'peso_kg' => $pesos[$n]] : $i, $items, array_keys($items))]])
        ->assertOk()->assertJsonPath('success', true);
    expect($carta()['items'])->toBe($pesados)->and($carta()['ajustada'])->toBeFalse();

    $pagar = fn (int $valor, float $peso) => $e->pedir([
        Pedidos::unidades($e->arroz->product_id, 2),
        ['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => $peso],
        ['product_id' => $carne->product_id, 'amount' => 1, 'pedido_por' => 'valor', 'requested_value' => $valor],
    ], ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null]);
    $pagar(18000, 1.5)->assertStatus(409)->assertJsonPath('reason', 'preorden_distinta');
    $pagar(15200, 2)->assertStatus(409)->assertJsonPath('reason', 'preorden_distinta');

    $venta = (int) $pagar(15200, 1.5)->assertCreated()->json('order.order_id');
    expect((float) DB::table('sales')->where('id', $venta)->value('subtotal'))->toBe(35700.0)
        ->and($carta())->toMatchArray(['status' => 'paid', 'order_id' => $venta, 'total' => 35700, 'items' => $pesados])
        ->and(json_decode((string) DB::table('preorder_events')->where('preorder_id', $fila->id)
            ->where('action', 'creada')->value('after_data'), true)['total'])->toEqual(35700)
        ->and(app(PreordenesDelPanel::class)->resumen(1)['monto_pagado'])->toEqual(35700);
});
