<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Models\Product\ProductBusiness;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Ventas\Pedidos;

// Lo al peso se pesa en la preorden: el cliente paga lo pesado y el pedido no se vuelve a pesar.

/** @param list<array<string, mixed>> $items */
function pesadaMandar(Pedidos $e, array $items, string $de = 'cliente'): TestResponse
{
    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1733100007800, 'de' => $de, 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null], 'items' => $items];
    [$autor, $otro] = $de === 'cliente' ? [$e->vecino, $e->dueno] : [$e->dueno, $e->vecino];
    Sanctum::actingAs($autor);

    return test()->postJson('/v1/chats/send-message', [
        'user_id' => $autor->getKey(), 'recipient_id' => $otro->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ]);
}

function pesadaTarjeta(int $mensaje): array
{
    return json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);
}

/** @param array<int, float> $pesos posición de la línea => kilos */
function pesadaContesta(object $quien, int $mensaje, string $estado, array $pesos = [], ?array $items = null): TestResponse
{
    $tarjeta = pesadaTarjeta($mensaje);
    $items ??= $tarjeta['items'];
    foreach ($pesos as $n => $kg) {
        $items[$n]['peso_kg'] = $kg;
    }
    Sanctum::actingAs($quien);

    return test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje,
        'content' => [...$tarjeta, 'status' => $estado, 'items' => $items]]);
}

function pesadaUltimoMensaje(int $mensaje): string
{
    return (string) DB::table('messages')->where('chat_id', DB::table('messages')->where('id', $mensaje)->value('chat_id'))
        ->orderByDesc('id')->value('content');
}

function pesadaQueso(Pedidos $e, float $libras = 1.5, array $mas = []): array
{
    return ['product_id' => $e->queso->product_id, 'name' => 'Queso', 'image' => null, 'quantity' => 1, 'price' => 9000,
        'sale_unit' => 'libra', 'pedido_por' => 'cantidad', 'requested_qty' => $libras, ...$mas];
}

function pesadaArroz(Pedidos $e): array
{
    return ['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500];
}

function pesadaPechuga(Pedidos $e): ProductBusiness
{
    $pechuga = Surtido::oferta($e->negocio, 12000, 6, ['sale_unit' => 'libra']);
    DB::table($pechuga->getTable())->where('id', $pechuga->id)->update(['allows_value_based_sale' => true]);

    return $pechuga;
}

function pesadaRenglon(int $mensaje, int $productoId): object
{
    return DB::table('preorder_items')->join('preorders', 'preorders.id', '=', 'preorder_items.preorder_id')
        ->where('preorders.message_id', $mensaje)->where('preorder_items.product_id', $productoId)
        ->whereNull('preorder_items.removed_at')->first(['preorder_items.*']);
}

it('pesa igual a lo pedido: se confirma sin ajuste, se paga y el pedido nace pesado y se despacha', function () {
    $e = Pedidos::armar();
    $mensaje = (int) pesadaMandar($e, [pesadaQueso($e), pesadaArroz($e)])->assertCreated()->json('data.message_id');

    // 0,752 kg son 1,504 libras: $13.536, que al 100 son los $13.500 pedidos.
    pesadaContesta($e->dueno, $mensaje, 'confirmed', [0 => 0.752, 1 => 3])->assertOk();

    $carta = pesadaTarjeta($mensaje);
    expect($carta)->toMatchArray(['status' => 'confirmed', 'ajustada' => false, 'total' => 20500])
        ->and($carta['items'][0])->toMatchArray(['pedido_por' => 'cantidad', 'requested_qty' => 1.5,
            'pesado' => ['kg' => 0.752, 'cantidad' => 1.504, 'unidad' => 'libra', 'pedido' => 13500]])
        ->and($carta['items'][0])->not->toHaveKey('peso_kg')
        // Lo que va por unidades no se pesa aunque llegue con peso.
        ->and($carta['items'][1])->not->toHaveKeys(['peso_kg', 'pesado'])
        ->and(pesadaUltimoMensaje($mensaje))->not->toContain('Pesamos');
    $renglon = pesadaRenglon($mensaje, $e->queso->product_id);
    expect($renglon->weighed_qty)->toBe('1.504')->and((int) $renglon->weighed_by)->toBe((int) $e->dueno->getKey())
        ->and($renglon->weighed_at)->not->toBeNull();

    $r = $e->pedir([
        ['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1.5],
        Pedidos::unidades($e->arroz->product_id, 2),
    ], ['preorder_message_id' => $mensaje])->assertCreated();
    $id = (int) $r->json('order.order_id');
    $linea = DB::table('sale_items')->where('sale_id', $id)->where('product_id', $e->queso->product_id)->first();

    expect($r->json('order.weighing_state'))->toBe(OrdersSales::PESADO)
        // El peso real, con las milésimas que dejan cobrar lo pactado exacto.
        ->and((float) $linea->quantity)->toEqualWithDelta(752.0, 0.01)
        ->and((float) $linea->requested_quantity)->toBe(750.0)
        ->and($linea->line_total)->toBe('13500.00')
        ->and($linea->weighed_at)->not->toBeNull()
        ->and((int) $linea->weighed_by)->toBe((int) $e->dueno->getKey())
        ->and((float) DB::table('sales')->where('id', $id)->value('subtotal'))->toBe(20500.0);

    // Pesado en la preorden: aceptar lo confirma y se despacha sin volver a pesar.
    $e->mover($e->dueno, $id, 2)->assertOk();
    expect(Pedidos::enLaV3($id)->status)->toBe('confirmed');
    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/pedidos/pesaje', [
        'order_id' => $id, 'lineas' => [['orderDet_id' => $linea->id, 'qty_final' => 1.6]],
    ])->assertStatus(409);
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
});

it('pesa distinto: queda ajustada, el cliente lee lo pesado y paga el valor nuevo', function () {
    $e = Pedidos::armar();
    $mensaje = (int) pesadaMandar($e, [pesadaQueso($e), pesadaArroz($e)])->assertCreated()->json('data.message_id');

    // 0,85 kg son 1,7 libras: $15.300 en vez de $13.500.
    pesadaContesta($e->dueno, $mensaje, 'confirmed', [0 => 0.85])->assertOk();

    $carta = pesadaTarjeta($mensaje);
    expect($carta)->toMatchArray(['status' => 'confirmed', 'ajustada' => true, 'total' => 22300])
        ->and($carta['items'][0])->toMatchArray(['quantity' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1.7,
            'pesado' => ['kg' => 0.85, 'cantidad' => 1.7, 'unidad' => 'libra', 'pedido' => 13500]])
        ->and(pesadaUltimoMensaje($mensaje))->toContain('Pesamos tu pedido:')
        ->toContain('Queso 1,7 libras · $15.300 (pediste $13.500)')
        ->toContain('«Ir a pagar»')
        ->not->toContain('Cambiamos tu pedido');

    // La app paga lo que dice la tarjeta; lo pedido antes ya no es lo pactado.
    $pagar = fn (float $libras) => $e->pedir([
        ['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => $libras],
        Pedidos::unidades($e->arroz->product_id, 2),
    ], ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null]);
    $pagar(1.9)->assertStatus(409)->assertJsonPath('reason', 'preorden_distinta');

    $id = (int) $pagar(1.7)->assertCreated()->json('order.order_id');
    $linea = DB::table('sale_items')->where('sale_id', $id)->where('product_id', $e->queso->product_id)->first();
    expect((float) DB::table('sales')->where('id', $id)->value('subtotal'))->toBe(22300.0)
        ->and($linea->line_total)->toBe('15300.00')
        ->and((float) $linea->quantity)->toBe(850.0)
        ->and($linea->weighed_at)->not->toBeNull()
        ->and(pesadaTarjeta($mensaje))->toMatchArray(['status' => 'paid', 'order_id' => $id]);
});

it('no confirma lo al peso sin pesar ni con un peso imposible', function () {
    $e = Pedidos::armar();
    $mensaje = (int) pesadaMandar($e, [pesadaQueso($e), pesadaArroz($e)])->assertCreated()->json('data.message_id');

    pesadaContesta($e->dueno, $mensaje, 'confirmed')->assertStatus(422)
        ->assertJsonPath('reason', 'falta_pesar')
        ->assertJsonPath('message', 'Pesa los productos al peso antes de confirmar.');
    pesadaContesta($e->dueno, $mensaje, 'confirmed', [0 => 0])->assertStatus(422)->assertJsonPath('reason', 'peso_invalido');

    // Un `pesado` escrito por el panel no cuenta: solo vale el que calcula el servidor.
    $items = pesadaTarjeta($mensaje)['items'];
    $items[0]['pesado'] = ['kg' => 0.75, 'cantidad' => 1.5, 'unidad' => 'libra'];
    pesadaContesta($e->dueno, $mensaje, 'confirmed', [], $items)->assertStatus(422)->assertJsonPath('reason', 'falta_pesar');

    expect(pesadaTarjeta($mensaje)['status'])->toBe('pending')
        ->and(pesadaRenglon($mensaje, $e->queso->product_id)->weighed_qty)->toBeNull();

    // Cancelar no pide pesar nada.
    pesadaContesta($e->dueno, $mensaje, 'cancelled')->assertOk();
});

it('un peso muy distinto de lo pedido sí se confirma: el cliente ve el valor nuevo antes de pagar', function () {
    $e = Pedidos::armar();
    $mensaje = (int) pesadaMandar($e, [pesadaQueso($e), pesadaArroz($e)])->assertCreated()->json('data.message_id');

    // 1 kg son 2 libras: un 33 % más que la libra y media pedida; antes el tope del 25 % lo frenaba.
    pesadaContesta($e->dueno, $mensaje, 'confirmed', [0 => 1])->assertOk();

    $t = pesadaTarjeta($mensaje);
    expect($t['status'])->toBe('confirmed')->and($t['ajustada'])->toBeTrue()
        ->and((float) $t['items'][0]['pesado']['cantidad'])->toBe(2.0);
});

it('la tarjeta nueva de la tienda va pesada: sin peso no sale y con peso guarda lo pesado', function () {
    $e = Pedidos::armar();

    pesadaMandar($e, [pesadaQueso($e), pesadaArroz($e)], 'negocio')->assertStatus(422)->assertJsonPath('reason', 'falta_pesar');

    $mensaje = (int) pesadaMandar($e, [pesadaQueso($e, 1.5, ['peso_kg' => 0.7]), pesadaArroz($e)], 'negocio')
        ->assertCreated()->json('data.message_id');

    // 0,7 kg son 1,4 libras: $12.600; la tarjeta nueva ya dice lo pesado.
    expect(pesadaTarjeta($mensaje)['items'][0])->toMatchArray(['requested_qty' => 1.4,
        'pesado' => ['kg' => 0.7, 'cantidad' => 1.4, 'unidad' => 'libra', 'pedido' => 13500]])
        ->and(pesadaTarjeta($mensaje)['items'][0])->not->toHaveKey('peso_kg')
        ->and(pesadaTarjeta($mensaje)['total'])->toEqual(19600)
        ->and(pesadaRenglon($mensaje, $e->queso->product_id)->weighed_qty)->toBe('1.400');

    // La del cliente no trae pesos escritos por él.
    $delCliente = (int) pesadaMandar($e, [pesadaQueso($e, 1.5, ['pesado' => ['kg' => 0.75, 'cantidad' => 1.5, 'unidad' => 'libra']])])
        ->assertCreated()->json('data.message_id');
    expect(pesadaTarjeta($delCliente)['items'][0])->not->toHaveKey('pesado')
        ->and(pesadaRenglon($delCliente, $e->queso->product_id)->weighed_qty)->toBeNull();
});

it('lo pedido por valor se pesa: si da igual sigue por valor y un reajuste de solo peso sí entra', function () {
    $e = Pedidos::armar();
    $pechuga = pesadaPechuga($e);
    $linea = ['product_id' => $pechuga->product_id, 'name' => 'Pechuga', 'image' => null, 'quantity' => 1, 'price' => 12000,
        'sale_unit' => 'libra', 'pedido_por' => 'valor', 'requested_value' => 6000];
    $mensaje = (int) pesadaMandar($e, [$linea])->assertCreated()->json('data.message_id');

    // 0,251 kg son 0,502 libras: $6.024, al 100 los $6.000 pedidos.
    pesadaContesta($e->dueno, $mensaje, 'confirmed', [0 => 0.251])->assertOk();
    expect(pesadaTarjeta($mensaje))->toMatchArray(['ajustada' => false, 'total' => 6000])
        ->and(pesadaTarjeta($mensaje)['items'][0])->toMatchArray(['pedido_por' => 'valor', 'requested_value' => 6000,
            'pesado' => ['kg' => 0.251, 'cantidad' => 0.502, 'unidad' => 'libra', 'pedido' => 6000]]);

    // La misma tarjeta otra vez sigue siendo «ya contestada»; cambiar solo el peso es un reajuste.
    pesadaContesta($e->dueno, $mensaje, 'confirmed')->assertStatus(409)->assertJsonPath('reason', 'cerrada');
    pesadaContesta($e->dueno, $mensaje, 'confirmed', [0 => 0.3])->assertOk();

    $carta = pesadaTarjeta($mensaje);
    expect($carta)->toMatchArray(['ajustada' => true, 'total' => 7200])
        ->and($carta['items'][0])->toMatchArray(['pedido_por' => 'cantidad', 'requested_qty' => 0.6,
            'pesado' => ['kg' => 0.3, 'cantidad' => 0.6, 'unidad' => 'libra', 'pedido' => 6000]])
        ->and($carta['items'][0])->not->toHaveKey('requested_value')
        ->and(pesadaUltimoMensaje($mensaje))->toContain('Pechuga 0,6 libras · $7.200 (pediste $6.000)');

    $id = (int) $e->pedir([['product_id' => $pechuga->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 0.6]],
        ['preorder_message_id' => $mensaje, 'pickup' => true, 'address_id' => null])->assertCreated()->json('order.order_id');
    expect(DB::table('sale_items')->where('sale_id', $id)->value('line_total'))->toBe('7200.00')
        ->and((float) DB::table('sale_items')->where('sale_id', $id)->value('quantity'))->toBe(300.0);
});

it('el cliente cambia una línea pesada: esa vuelve a pesarse y la otra conserva su peso', function () {
    $e = Pedidos::armar();
    $pechuga = pesadaPechuga($e);
    $deLaPechuga = ['product_id' => $pechuga->product_id, 'name' => 'Pechuga', 'image' => null, 'quantity' => 1, 'price' => 12000,
        'sale_unit' => 'libra', 'pedido_por' => 'cantidad', 'requested_qty' => 1];
    $mensaje = (int) pesadaMandar($e, [pesadaQueso($e, 1.5, ['peso_kg' => 0.752]), [...$deLaPechuga, 'peso_kg' => 0.502]], 'negocio')
        ->assertCreated()->json('data.message_id');
    $antes = pesadaTarjeta($mensaje)['items'];

    // Sube el queso a 2 libras e intenta dejarle el peso viejo; la pechuga la deja como estaba.
    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...pesadaTarjeta($mensaje),
        'status' => 'pending', 'items' => [[...$antes[0], 'requested_qty' => 2], $antes[1]]]])->assertOk();

    $carta = pesadaTarjeta($mensaje);
    expect($carta['items'][0])->toMatchArray(['requested_qty' => 2])->not->toHaveKey('pesado')
        ->and($carta['items'][1]['pesado'])->toBe($antes[1]['pesado'])
        ->and(pesadaRenglon($mensaje, $e->queso->product_id)->weighed_qty)->toBeNull()
        ->and(pesadaRenglon($mensaje, $pechuga->product_id)->weighed_qty)->toBe('1.004');

    // La tienda pesa solo el queso: la pechuga llega con su `pesado` y lo conserva.
    pesadaContesta($e->dueno, $mensaje, 'confirmed')->assertStatus(422)->assertJsonPath('reason', 'falta_pesar');
    pesadaContesta($e->dueno, $mensaje, 'confirmed', [0 => 1])->assertOk();

    $carta = pesadaTarjeta($mensaje);
    expect($carta)->toMatchArray(['status' => 'confirmed', 'ajustada' => false])
        ->and($carta['items'][0]['pesado'])->toBe(['kg' => 1, 'cantidad' => 2, 'unidad' => 'libra', 'pedido' => 18000])
        ->and($carta['items'][1]['pesado'])->toBe($antes[1]['pesado']);
});

it('el pedido directo de la app con algo al peso se sigue pesando al despachar', function () {
    $e = Pedidos::armar();

    $r = $e->pedir([['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1.5]])
        ->assertCreated();

    expect($r->json('order.weighing_state'))->toBe(OrdersSales::POR_PESAR)
        ->and(DB::table('sale_items')->where('sale_id', $r->json('order.order_id'))->value('weighed_at'))->toBeNull();
});

it('al volver a ajustar, la línea pesada que no cambió conserva su peso con o sin peso_kg', function () {
    $e = Pedidos::armar();
    $mensaje = (int) pesadaMandar($e, [pesadaQueso($e), pesadaArroz($e)])->assertCreated()->json('data.message_id');
    pesadaContesta($e->dueno, $mensaje, 'confirmed', [0 => 0.85])->assertOk();
    $pesado = pesadaTarjeta($mensaje)['items'][0]['pesado'];
    $cuando = pesadaRenglon($mensaje, $e->queso->product_id)->weighed_at;

    // El panel la reenvía con su `pesado` y el mismo peso en `peso_kg`, y sube el arroz.
    $items = pesadaTarjeta($mensaje)['items'];
    $items[1]['quantity'] = 3;
    pesadaContesta($e->dueno, $mensaje, 'confirmed', [0 => $pesado['kg']], $items)->assertOk();
    expect(pesadaTarjeta($mensaje)['items'][0])->toMatchArray(['requested_qty' => 1.7, 'pesado' => $pesado]);

    // Ahora con `pesado` y sin `peso_kg`: el arroz baja y el queso sigue pesado.
    $items = pesadaTarjeta($mensaje)['items'];
    $items[1]['quantity'] = 1;
    pesadaContesta($e->dueno, $mensaje, 'confirmed', [], $items)->assertOk();
    expect(pesadaTarjeta($mensaje))->toMatchArray(['total' => 18800])
        ->and(pesadaTarjeta($mensaje)['items'][0])->toMatchArray(['requested_qty' => 1.7, 'pesado' => $pesado])
        ->and(pesadaRenglon($mensaje, $e->queso->product_id)->weighed_at)->toBe($cuando);
});

it('lo suelto por litro se mide en la preorden: se cobra lo medido y el pedido nace medido', function () {
    $e = Pedidos::armar();
    $granel = Surtido::oferta($e->negocio, 8800, 10, ['sale_unit' => 'litro']);
    $aceite = ['product_id' => $granel->product_id, 'name' => 'Aceite a granel', 'image' => null, 'quantity' => 1, 'price' => 8800,
        'sale_unit' => 'litro', 'pedido_por' => 'cantidad', 'requested_qty' => 1];
    $mensaje = (int) pesadaMandar($e, [$aceite])->assertCreated()->json('data.message_id');

    pesadaContesta($e->dueno, $mensaje, 'confirmed')->assertStatus(422)->assertJsonPath('reason', 'falta_pesar');
    // 1,1 litros a $8.800 son $9.680: al 100, $9.700.
    pesadaContesta($e->dueno, $mensaje, 'confirmed', [0 => 1.1])->assertOk();

    $carta = pesadaTarjeta($mensaje);
    expect($carta)->toMatchArray(['status' => 'confirmed', 'ajustada' => true, 'total' => 9700])
        ->and($carta['items'][0])->toMatchArray(['requested_qty' => 1.1,
            'pesado' => ['kg' => 1.1, 'cantidad' => 1.1, 'unidad' => 'litro', 'pedido' => 8800]])
        ->and(pesadaRenglon($mensaje, $granel->product_id)->weighed_qty)->toBe('1.100');

    $r = $e->pedir([['product_id' => $granel->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1.1]],
        ['preorder_message_id' => $mensaje])->assertCreated();
    expect($r->json('order.weighing_state'))->toBe(OrdersSales::PESADO);
});
