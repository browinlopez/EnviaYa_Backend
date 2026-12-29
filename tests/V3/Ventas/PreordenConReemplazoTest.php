<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// Si el tendero no tiene un producto ofrece otro; el cliente lo paga o lo retira en el chat.

/** @param list<array<string, mixed>> $items */
function tarjetaParaReemplazar(Pedidos $e, array $items): array
{
    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1733100000300, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => $items];
    Sanctum::actingAs($e->vecino);
    $mensaje = (int) test()->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');

    return [$mensaje, $tarjeta];
}

/** @param list<array<string, mixed>> $items */
function ajustarConReemplazo(Pedidos $e, int $mensaje, array $tarjeta, array $items): TestResponse
{
    Sanctum::actingAs($e->dueno);

    return test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje,
        'content' => [...$tarjeta, 'status' => 'confirmed', 'items' => $items]]);
}

function tarjetaDelReemplazo(int $mensaje): array
{
    return json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);
}

function arrozDelCliente(Pedidos $e): array
{
    return ['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500];
}

it('sin cantidad ni precio, el reemplazo lleva lo pedido al precio de la tienda, y el total sale al 100 con la promoción', function () {
    $e = Pedidos::armar();
    $pan = Surtido::oferta($e->negocio, 2000, 20);
    $frijol = Surtido::oferta($e->negocio, 4450, 20);
    DB::table('products')->where('id', $frijol->product_id)->update(['name' => 'Frijol 500 g', 'image' => 'frijol.jpg']);
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/promociones', ['texto' => '15% en el frijol', 'productos' => [$frijol->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 15, 'hasta' => 'semana'])->assertCreated();

    $panDelCliente = ['product_id' => $pan->product_id, 'name' => 'Pan', 'image' => null, 'quantity' => 1, 'price' => 2000];
    [$mensaje, $tarjeta] = tarjetaParaReemplazar($e, [arrozDelCliente($e), $panDelCliente]);

    // Sin cantidad ni precio se copia lo pedido y se cobra el de lista.
    ajustarConReemplazo($e, $mensaje, $tarjeta, [
        ['product_id' => $frijol->product_id, 'reemplaza' => $e->arroz->product_id],
        $panDelCliente,
    ])->assertOk()->assertJsonPath('success', true);

    $carta = tarjetaDelReemplazo($mensaje);
    expect($carta)->toMatchArray(['status' => 'confirmed', 'ajustada' => true])
        ->and($carta['items'][0])->toMatchArray(['product_id' => $frijol->product_id, 'name' => 'Frijol 500 g',
            'image' => 'frijol.jpg', 'quantity' => 2, 'price' => 4450, 'reemplaza' => $e->arroz->product_id])
        ->and($carta['items'][1])->toMatchArray(['product_id' => $pan->product_id])->not->toHaveKey('reemplaza')
        // Frijol 4.450 → 4.500, con el 15 % sube a 3.900 (no pasa del 15 %); ×2 = 9.000 − 1.200. Pan 2.000.
        ->and($carta['cuenta'])->toMatchArray(['subtotal' => 11000, 'descuento' => 1200, 'total_productos' => 9800])
        ->and($carta['total'])->toEqual(9800)
        ->and($carta['cuenta']['total'])->toEqual(9800 + $carta['cuenta']['domicilio']);

    // El cliente paga lo que ve con la app de hoy: las líneas de la tarjeta y su total.
    $venta = (int) $e->pedir([Pedidos::unidades($frijol->product_id, 2), Pedidos::unidades($pan->product_id, 1)],
        ['preorder_message_id' => $mensaje, 'expected_total' => $carta['cuenta']['total']])
        ->assertCreated()->json('order.order_id');

    expect((float) DB::table('sales')->where('id', $venta)->value('total'))->toBe((float) $carta['cuenta']['total'])
        ->and(tarjetaDelReemplazo($mensaje))->toMatchArray(['status' => 'paid', 'order_id' => $venta]);
    // Lo que pidió antes ya no es lo pactado.
    expect(DB::table('sale_items')->where('sale_id', $venta)->pluck('product_id')->map(fn ($id) => (int) $id)->sort()->values()->all())
        ->toBe(collect([$frijol->product_id, $pan->product_id])->sort()->values()->all());
});

it('el cliente puede retirar la preorden con el reemplazo, y no pagar el producto de antes', function () {
    $e = Pedidos::armar();
    $frijol = Surtido::oferta($e->negocio, 4000, 20);
    [$mensaje, $tarjeta] = tarjetaParaReemplazar($e, [arrozDelCliente($e)]);
    ajustarConReemplazo($e, $mensaje, $tarjeta, [
        ['product_id' => $frijol->product_id, 'reemplaza' => $e->arroz->product_id],
    ])->assertOk();

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null])
        ->assertStatus(409)->assertJsonPath('reason', 'preorden_distinta');

    // Como la app: manda la tarjeta que ve, con el estado cambiado.
    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje,
        'content' => [...tarjetaDelReemplazo($mensaje), 'status' => 'cancelled']])->assertOk();

    expect(tarjetaDelReemplazo($mensaje))->toMatchArray(['status' => 'cancelled', 'cancelada_por' => 'cliente'])
        ->and(DB::table('preorders')->where('message_id', $mensaje)->value('status'))->toBe('cancelled');
});

it('no acepta un reemplazo de otra tienda, inactivo o sin precio', function () {
    $e = Pedidos::armar();
    [, $otraTienda] = Tiendas::conDueno();
    $ajeno = Surtido::oferta($otraTienda, 3000, 5);
    $retirado = Surtido::oferta($e->negocio, 3000, 5);
    DB::table($retirado->getTable())->where('id', $retirado->id)->update(['is_active' => false]);
    $enCero = Surtido::oferta($e->negocio, 3000, 5);
    DB::table($enCero->getTable())->where('id', $enCero->id)->update(['price' => 0]);
    [$mensaje, $tarjeta] = tarjetaParaReemplazar($e, [arrozDelCliente($e)]);

    foreach ([$ajeno, $retirado, $enCero] as $producto) {
        ajustarConReemplazo($e, $mensaje, $tarjeta, [
            ['product_id' => $producto->product_id, 'reemplaza' => $e->arroz->product_id],
        ])->assertStatus(422)->assertJsonPath('reason', 'reemplazo_no_disponible');
    }

    expect(tarjetaDelReemplazo($mensaje))->toMatchArray(['status' => 'pending'])
        ->and(tarjetaDelReemplazo($mensaje)['items'][0]['product_id'])->toBe($e->arroz->product_id);
});

it('una línea nueva que no reemplaza algo que se quita no entra', function () {
    $e = Pedidos::armar();
    $frijol = Surtido::oferta($e->negocio, 4000, 20);
    $lenteja = Surtido::oferta($e->negocio, 4200, 20);
    [$mensaje, $tarjeta] = tarjetaParaReemplazar($e, [arrozDelCliente($e)]);
    $nueva = ['product_id' => $frijol->product_id, 'name' => 'Frijol', 'quantity' => 1, 'price' => 4000];

    // Agregada sin reemplazar nada.
    ajustarConReemplazo($e, $mensaje, $tarjeta, [arrozDelCliente($e), $nueva])
        ->assertStatus(422)->assertJsonPath('reason', 'producto_no_pedido');
    // Dice reemplazar el arroz, pero el arroz se queda: sería sumarle algo.
    ajustarConReemplazo($e, $mensaje, $tarjeta, [arrozDelCliente($e), [...$nueva, 'reemplaza' => $e->arroz->product_id]])
        ->assertStatus(422)->assertJsonPath('reason', 'reemplazo_invalido');
    // Reemplaza algo que el cliente no pidió.
    ajustarConReemplazo($e, $mensaje, $tarjeta, [[...$nueva, 'reemplaza' => $lenteja->product_id]])
        ->assertStatus(422)->assertJsonPath('reason', 'reemplazo_invalido');
    // Dos productos por uno.
    ajustarConReemplazo($e, $mensaje, $tarjeta, [
        [...$nueva, 'reemplaza' => $e->arroz->product_id],
        ['product_id' => $lenteja->product_id, 'reemplaza' => $e->arroz->product_id],
    ])->assertStatus(422)->assertJsonPath('reason', 'reemplazo_invalido');

    expect(tarjetaDelReemplazo($mensaje)['status'])->toBe('pending');
});

it('al peso, el reemplazo lleva el mismo peso en la misma medida', function () {
    $e = Pedidos::armar();
    $quesillo = Surtido::oferta($e->negocio, 10000, 6, ['sale_unit' => 'libra']);
    $queso = ['product_id' => $e->queso->product_id, 'name' => 'Queso', 'image' => null, 'quantity' => 1, 'price' => 9000,
        'pedido_por' => 'cantidad', 'requested_qty' => 1.5];
    [$mensaje, $tarjeta] = tarjetaParaReemplazar($e, [$queso]);

    // Un queso por libra no se cambia por algo que se vende por unidades.
    ajustarConReemplazo($e, $mensaje, $tarjeta, [['product_id' => $e->arroz->product_id, 'reemplaza' => $e->queso->product_id]])
        ->assertStatus(422)->assertJsonPath('reason', 'reemplazo_otra_unidad');

    // Lo al peso se confirma pesado: 0,75 kg es la libra y media pedida.
    ajustarConReemplazo($e, $mensaje, $tarjeta, [['product_id' => $quesillo->product_id, 'reemplaza' => $e->queso->product_id, 'peso_kg' => 0.75]])
        ->assertOk();

    $carta = tarjetaDelReemplazo($mensaje);
    expect($carta['items'][0])->toMatchArray(['product_id' => $quesillo->product_id, 'price' => 10000,
        'pedido_por' => 'cantidad', 'requested_qty' => 1.5, 'reemplaza' => $e->queso->product_id])
        ->and($carta['total'])->toEqual(15000);

    $e->pedir([['product_id' => $quesillo->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1.5]],
        ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null, 'expected_total' => 15000])
        ->assertCreated();
});

it('la tienda le pone al reemplazo otra cantidad y otro precio, y el cliente paga eso', function () {
    $e = Pedidos::armar();
    $frijol = Surtido::oferta($e->negocio, 4000, 20);
    [$mensaje, $tarjeta] = tarjetaParaReemplazar($e, [arrozDelCliente($e)]);

    ajustarConReemplazo($e, $mensaje, $tarjeta, [
        ['product_id' => $frijol->product_id, 'reemplaza' => $e->arroz->product_id, 'quantity' => 3, 'price' => 3500],
    ])->assertOk();

    $carta = tarjetaDelReemplazo($mensaje);
    expect($carta['items'][0])->toMatchArray(['product_id' => $frijol->product_id, 'quantity' => 3, 'price' => 3500,
        'reemplaza' => $e->arroz->product_id])
        ->and($carta['total'])->toEqual(10500);

    $mensajes = DB::table('messages')->where('chat_id', DB::table('messages')->where('id', $mensaje)->value('chat_id'))
        ->where('id', '>', $mensaje)->pluck('content')->implode("\n");
    expect($mensajes)->toContain('×3 ($10.500)');

    $e->pedir([Pedidos::unidades($frijol->product_id, 3)],
        ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null, 'expected_total' => 10500])
        ->assertCreated();
});

it('el reemplazo no acepta cantidades en cero, partidas o absurdas, ni un precio a mano por debajo de $100', function () {
    $e = Pedidos::armar();
    $frijol = Surtido::oferta($e->negocio, 4000, 20);
    [$mensaje, $tarjeta] = tarjetaParaReemplazar($e, [arrozDelCliente($e)]);
    $nueva = ['product_id' => $frijol->product_id, 'reemplaza' => $e->arroz->product_id];

    foreach ([0, 1.5, 1000] as $cantidad) {
        ajustarConReemplazo($e, $mensaje, $tarjeta, [[...$nueva, 'quantity' => $cantidad]])
            ->assertStatus(422)->assertJsonPath('reason', 'cantidad_invalida');
    }
    foreach ([0, 50] as $precio) {
        ajustarConReemplazo($e, $mensaje, $tarjeta, [[...$nueva, 'price' => $precio]])
            ->assertStatus(422)->assertJsonPath('reason', 'precio_invalido');
    }

    expect(tarjetaDelReemplazo($mensaje)['status'])->toBe('pending');
});

it('al peso, la tienda puede cambiar el peso y el precio del reemplazo', function () {
    $e = Pedidos::armar();
    $quesillo = Surtido::oferta($e->negocio, 10000, 6, ['sale_unit' => 'libra']);
    $queso = ['product_id' => $e->queso->product_id, 'name' => 'Queso', 'image' => null, 'quantity' => 1, 'price' => 9000,
        'pedido_por' => 'cantidad', 'requested_qty' => 1.5];
    [$mensaje, $tarjeta] = tarjetaParaReemplazar($e, [$queso]);

    ajustarConReemplazo($e, $mensaje, $tarjeta, [['product_id' => $quesillo->product_id, 'reemplaza' => $e->queso->product_id,
        'requested_qty' => 2, 'price' => 9500, 'peso_kg' => 1]])->assertOk();

    $carta = tarjetaDelReemplazo($mensaje);
    expect($carta['items'][0])->toMatchArray(['product_id' => $quesillo->product_id, 'price' => 9500,
        'pedido_por' => 'cantidad', 'requested_qty' => 2])
        ->and($carta['total'])->toEqual(19000);
});
