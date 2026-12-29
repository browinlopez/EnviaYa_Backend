<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Ventas\Pedidos;

// La tienda agrega productos o sube cantidades; el cliente aprueba antes de pagar.

/** @param list<array<string, mixed>> $items */
function preordenPara(Pedidos $e, array $items, string $de = 'cliente'): array
{
    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1733100000500, 'de' => $de, 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null], 'items' => $items];
    [$autor, $otro] = $de === 'cliente' ? [$e->vecino, $e->dueno] : [$e->dueno, $e->vecino];
    Sanctum::actingAs($autor);
    $mensaje = (int) test()->postJson('/v1/chats/send-message', [
        'user_id' => $autor->getKey(), 'recipient_id' => $otro->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');

    return [$mensaje, $tarjeta];
}

/** @param array<string, mixed> $tarjeta */
function cambiarPreorden(Pedidos $e, int $mensaje, array $tarjeta, string $estado, array $items): TestResponse
{
    Sanctum::actingAs($e->dueno);

    return test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje,
        'content' => [...$tarjeta, 'status' => $estado, 'items' => $items]]);
}

function cartaDe(int $mensaje): array
{
    return json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);
}

function arrozPedido(Pedidos $e, int $cantidad = 2): array
{
    return ['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => $cantidad, 'price' => 3500];
}

it('la tienda agrega un producto y sube una cantidad; el cliente lo ve marcado y paga lo nuevo', function () {
    $e = Pedidos::armar();
    $frijol = Surtido::oferta($e->negocio, 4450, 20);
    DB::table('products')->where('id', $frijol->product_id)->update(['name' => 'Frijol 500 g']);
    [$mensaje, $tarjeta] = preordenPara($e, [arrozPedido($e)]);

    cambiarPreorden($e, $mensaje, $tarjeta, 'confirmed', [
        arrozPedido($e, 3),
        ['product_id' => $frijol->product_id, 'agrega' => true, 'quantity' => 2],
    ])->assertOk();

    $carta = cartaDe($mensaje);
    expect($carta)->toMatchArray(['status' => 'confirmed', 'ajustada' => true])
        ->and($carta['items'][0])->toMatchArray(['product_id' => $e->arroz->product_id, 'quantity' => 3])
        ->and($carta['items'][1])->toMatchArray(['product_id' => $frijol->product_id, 'name' => 'Frijol 500 g',
            'quantity' => 2, 'price' => 4450, 'agrega' => true])
        // 3 × 3.500 + 2 × 4.500 (al 100) = 19.500.
        ->and($carta['cuenta']['total_productos'])->toEqual(19500);

    $resumen = (string) DB::table('messages')->where('chat_id', DB::table('messages')->where('id', $mensaje)->value('chat_id'))
        ->where('id', '>', $mensaje)->orderByDesc('id')->value('content');
    expect($resumen)->toContain('Se agregó: Frijol 500 g ×2 ($9.000)')->toContain('Arroz: 2 → 3');

    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 3), Pedidos::unidades($frijol->product_id, 2)],
        ['preorder_message_id' => $mensaje, 'expected_total' => $carta['cuenta']['total']])->assertCreated()->json('order.order_id');
    expect(cartaDe($mensaje))->toMatchArray(['status' => 'paid', 'order_id' => $venta]);

    // Pagada ya no se cambia.
    cambiarPreorden($e, $mensaje, cartaDe($mensaje), 'confirmed', [...cartaDe($mensaje)['items'],
        ['product_id' => Surtido::oferta($e->negocio, 1000, 5)->product_id, 'agrega' => true, 'quantity' => 1]])->assertStatus(409);
});

it('la tienda agrega a la preorden que ella armó y sigue esperando que el cliente la apruebe', function () {
    $e = Pedidos::armar();
    $frijol = Surtido::oferta($e->negocio, 4000, 20);
    [$mensaje, $tarjeta] = preordenPara($e, [arrozPedido($e)], 'negocio');

    cambiarPreorden($e, $mensaje, $tarjeta, 'pending', [
        arrozPedido($e), ['product_id' => $frijol->product_id, 'agrega' => true, 'quantity' => 1],
    ])->assertOk();

    $carta = cartaDe($mensaje);
    expect($carta)->toMatchArray(['status' => 'pending', 'ajustada' => true])->and($carta['items'])->toHaveCount(2)
        ->and(DB::table('preorders')->where('message_id', $mensaje)->value('confirmed_at'))->toBeNull();

    // El cliente la aprueba tal cual y la paga.
    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$carta, 'status' => 'confirmed']])
        ->assertOk();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2), Pedidos::unidades($frijol->product_id, 1)],
        ['preorder_message_id' => $mensaje, 'expected_total' => cartaDe($mensaje)['cuenta']['total']])->assertCreated();
});

it('no agrega un producto inactivo, de otro precio ni repetido', function () {
    $e = Pedidos::armar();
    $retirado = Surtido::oferta($e->negocio, 3000, 5);
    DB::table($retirado->getTable())->where('id', $retirado->id)->update(['is_active' => false]);
    $frijol = Surtido::oferta($e->negocio, 4000, 20);
    [$mensaje, $tarjeta] = preordenPara($e, [arrozPedido($e)]);

    cambiarPreorden($e, $mensaje, $tarjeta, 'confirmed', [arrozPedido($e),
        ['product_id' => $retirado->product_id, 'agrega' => true, 'quantity' => 1]])
        ->assertStatus(422)->assertJsonPath('reason', 'agregado_no_disponible');
    cambiarPreorden($e, $mensaje, $tarjeta, 'confirmed', [arrozPedido($e),
        ['product_id' => $frijol->product_id, 'agrega' => true, 'quantity' => 1, 'price' => 100]])
        ->assertStatus(422)->assertJsonPath('reason', 'agregado_otro_precio');
    cambiarPreorden($e, $mensaje, $tarjeta, 'confirmed', [arrozPedido($e),
        ['product_id' => $frijol->product_id, 'agrega' => true, 'quantity' => 1],
        ['product_id' => $frijol->product_id, 'agrega' => true, 'quantity' => 2]])
        ->assertStatus(422)->assertJsonPath('reason', 'agregado_repetido');
    cambiarPreorden($e, $mensaje, $tarjeta, 'confirmed', [arrozPedido($e),
        ['product_id' => $frijol->product_id, 'agrega' => true, 'quantity' => 0]])
        ->assertStatus(422)->assertJsonPath('reason', 'cantidad_invalida');
    // Sin `agrega` sigue siendo un producto que el cliente no pidió.
    cambiarPreorden($e, $mensaje, $tarjeta, 'confirmed', [arrozPedido($e),
        ['product_id' => $frijol->product_id, 'quantity' => 1]])
        ->assertStatus(422)->assertJsonPath('reason', 'producto_no_pedido');

    expect(cartaDe($mensaje)['status'])->toBe('pending')->and(cartaDe($mensaje)['items'])->toHaveCount(1);
});

it('al peso se agrega por cantidad o por valor', function () {
    $e = Pedidos::armar();
    [$mensaje, $tarjeta] = preordenPara($e, [arrozPedido($e)]);

    cambiarPreorden($e, $mensaje, $tarjeta, 'confirmed', [arrozPedido($e),
        ['product_id' => $e->queso->product_id, 'agrega' => true, 'pedido_por' => 'cantidad', 'requested_qty' => 0.5, 'peso_kg' => 0.25]])->assertOk();

    // Lo agregado al peso también va pesado: 0,25 kg es la media libra que se agrega.
    expect(cartaDe($mensaje)['items'][1])->toMatchArray(['product_id' => $e->queso->product_id, 'pedido_por' => 'cantidad',
        'requested_qty' => 0.5, 'price' => 9000, 'agrega' => true, 'pesado' => ['kg' => 0.25, 'cantidad' => 0.5, 'unidad' => 'libra', 'pedido' => 4500]]);
});
