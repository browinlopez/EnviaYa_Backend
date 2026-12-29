<?php

declare(strict_types=1);

use App\Models\Business;
use App\Services\Inventario\InventarioV3;
use App\Services\Negocios\HorarioDelNegocio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// El cliente cambia su pedido antes de pagar: vuelve a la tienda y no se paga hasta que confirme.

/** @param list<array<string, mixed>> $items */
function pedidoQueCambia(Pedidos $e, array $items, string $de = 'negocio'): int
{
    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1733100007700, 'de' => $de, 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null], 'items' => $items];
    [$autor, $otro] = $de === 'cliente' ? [$e->vecino, $e->dueno] : [$e->dueno, $e->vecino];
    Sanctum::actingAs($autor);

    return (int) test()->postJson('/v1/chats/send-message', [
        'user_id' => $autor->getKey(), 'recipient_id' => $otro->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');
}

function tarjetaQueCambia(int $mensaje): array
{
    return json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true);
}

/** @param list<array<string, mixed>> $items */
function elClienteCambia(Pedidos $e, int $mensaje, array $items): TestResponse
{
    Sanctum::actingAs($e->vecino);

    return test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje,
        'content' => [...tarjetaQueCambia($mensaje), 'status' => 'pending', 'items' => $items]]);
}

function contestaQuien(object $quien, int $mensaje, string $estado, ?array $items = null): TestResponse
{
    Sanctum::actingAs($quien);
    $tarjeta = tarjetaQueCambia($mensaje);

    return test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje,
        'content' => [...$tarjeta, 'status' => $estado, 'items' => $items ?? $tarjeta['items']]]);
}

function arrozQueCambia(Pedidos $e, int $cantidad = 1, array $mas = []): array
{
    return ['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => $cantidad, 'price' => 3500, ...$mas];
}

function ultimoMensajeDe(int $mensaje): string
{
    return (string) DB::table('messages')->where('chat_id', DB::table('messages')->where('id', $mensaje)->value('chat_id'))
        ->orderByDesc('id')->value('content');
}

it('el cliente cambia la tarjeta pendiente de la tienda: vuelve a ella, le avisa y no se paga', function () {
    $e = Pedidos::armar();
    $azucar = Surtido::oferta($e->negocio, 2800, 10);
    DB::table('products')->where('id', $azucar->product_id)->update(['name' => 'Azúcar']);
    DB::table('users')->where('id', $e->vecino->getKey())->update(['name' => 'Mirian Ríos']);
    $mensaje = pedidoQueCambia($e, [arrozQueCambia($e), ['product_id' => $azucar->product_id, 'name' => 'Azúcar', 'quantity' => 1, 'price' => 2800]]);

    elClienteCambia($e, $mensaje, [arrozQueCambia($e, 2, ['nota' => 'el de bolsa roja'])])->assertOk();

    $carta = tarjetaQueCambia($mensaje);
    expect($carta)->toMatchArray(['de' => 'cliente', 'status' => 'pending', 'ajustada' => false, 'total' => 7000])
        ->and($carta['items'])->toHaveCount(1)
        ->and($carta['items'][0])->toMatchArray(['quantity' => 2, 'price' => 3500, 'nota' => 'el de bolsa roja'])
        ->and($carta['cambio_del_cliente'])->toMatchArray([
            'por' => 'Mirian',
            'cambiados' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'antes' => '1', 'ahora' => '2']],
            'quitados' => [['product_id' => $azucar->product_id, 'name' => 'Azúcar', 'cuanto' => '1']],
        ])
        ->and(ultimoMensajeDe($mensaje))
        ->toBe('Mirian cambió su pedido: Arroz de 1 a 2; quitó Azúcar; notas: Arroz «el de bolsa roja». Revísalo y confirma.');

    $fila = DB::table('preorders')->where('message_id', $mensaje)->first();
    expect($fila)->origin->toBe('cliente')->confirmed_at->toBeNull()
        ->and(DB::table('preorder_events')->where('preorder_id', $fila->id)->where('action', 'cambio_del_cliente')->exists())->toBeTrue();

    // La tienda la ve entre lo que le falta contestar, y el cliente la ve esperando a la tienda.
    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/preordenes/pendientes')
        ->assertOk()->assertJsonPath('data.0.message_id', $mensaje);
    Sanctum::actingAs($e->vecino);
    $this->getJson('/v1/preordenes/pendientes')->assertOk()->assertJsonPath('data.0.que', 'esperando_al_negocio');

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['preorder_message_id' => $mensaje])
        ->assertStatus(409)->assertJsonPath('reason', 'preorden_sin_confirmar');
    // Ya no es suya de confirmar: la confirma la tienda.
    contestaQuien($e->vecino, $mensaje, 'confirmed')->assertStatus(403);

    // La tienda confirma tal cual y el cliente paga lo nuevo.
    contestaQuien($e->dueno, $mensaje, 'confirmed')->assertOk();
    expect(tarjetaQueCambia($mensaje))->toMatchArray(['status' => 'confirmed', 'ajustada' => false])
        ->not->toHaveKey('cambio_del_cliente');
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['preorder_message_id' => $mensaje,
        'expected_total' => tarjetaQueCambia($mensaje)['cuenta']['total']])->assertCreated();
    expect(tarjetaQueCambia($mensaje)['status'])->toBe('paid');
});

it('la confirmada sin pagar también se cambia y deja de poderse pagar', function () {
    $e = Pedidos::armar();
    $mensaje = pedidoQueCambia($e, [arrozQueCambia($e, 2)], 'cliente');
    contestaQuien($e->dueno, $mensaje, 'confirmed')->assertOk();

    elClienteCambia($e, $mensaje, [arrozQueCambia($e, 3)])->assertOk();

    expect(tarjetaQueCambia($mensaje))->toMatchArray(['status' => 'pending', 'de' => 'cliente'])
        ->and(DB::table('preorders')->where('message_id', $mensaje)->value('confirmed_at'))->toBeNull();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 3)], ['preorder_message_id' => $mensaje])
        ->assertStatus(409)->assertJsonPath('reason', 'preorden_sin_confirmar');

    // La que el cliente armó y la tienda no ha contestado también se cambia, y se puede retirar.
    elClienteCambia($e, $mensaje, [arrozQueCambia($e, 1)])->assertOk();
    expect(tarjetaQueCambia($mensaje)['cambio_del_cliente']['cambiados'][0])->toMatchArray(['antes' => '2', 'ahora' => '1']);
    contestaQuien($e->vecino, $mensaje, 'cancelled')->assertOk();
    expect(tarjetaQueCambia($mensaje))->toMatchArray(['status' => 'cancelled', 'cancelada_por' => 'cliente']);
});

it('la que armó la tienda y el cliente ya aprobó también se cambia antes de pagar', function () {
    $e = Pedidos::armar();
    $mensaje = pedidoQueCambia($e, [arrozQueCambia($e, 2)]);
    contestaQuien($e->vecino, $mensaje, 'confirmed')->assertOk();

    elClienteCambia($e, $mensaje, [arrozQueCambia($e, 1)])->assertOk();

    expect(tarjetaQueCambia($mensaje))->toMatchArray(['status' => 'pending', 'de' => 'cliente']);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['preorder_message_id' => $mensaje])
        ->assertStatus(409)->assertJsonPath('reason', 'preorden_sin_confirmar');
});

it('agrega del catálogo por unidades, al peso y por valor, con el precio de la tienda', function () {
    $e = Pedidos::armar();
    $carne = Surtido::oferta($e->negocio, 12400, 6, ['sale_unit' => 'libra']);
    DB::table($carne->getTable())->where('id', $carne->id)->update(['allows_value_based_sale' => true]);
    $pan = Surtido::oferta($e->negocio, 500, 40);
    DB::table('products')->where('id', $e->queso->product_id)->update(['name' => 'Queso costeño']);
    DB::table('products')->where('id', $carne->product_id)->update(['name' => 'Carne']);
    DB::table('products')->where('id', $pan->product_id)->update(['name' => 'Pan']);
    $mensaje = pedidoQueCambia($e, [arrozQueCambia($e)]);

    elClienteCambia($e, $mensaje, [
        arrozQueCambia($e),
        ['product_id' => $e->queso->product_id, 'agrega' => true, 'pedido_por' => 'cantidad', 'requested_qty' => 2, 'nota' => 'blandito'],
        ['product_id' => $carne->product_id, 'agrega' => true, 'pedido_por' => 'valor', 'requested_value' => 10000, 'price' => 1],
        ['product_id' => $pan->product_id, 'agrega' => true, 'quantity' => 4, 'price' => 1],
    ])->assertOk();

    $items = tarjetaQueCambia($mensaje)['items'];
    expect($items[1])->toMatchArray(['name' => 'Queso costeño', 'price' => 9000, 'pedido_por' => 'cantidad', 'requested_qty' => 2,
        'sale_unit' => 'libra', 'agregado_por' => 'cliente', 'nota' => 'blandito'])->not->toHaveKey('agrega')
        ->and($items[2])->toMatchArray(['price' => 12400, 'pedido_por' => 'valor', 'requested_value' => 10000, 'agregado_por' => 'cliente'])
        ->and($items[3])->toMatchArray(['price' => 500, 'quantity' => 4, 'agregado_por' => 'cliente']);

    $aviso = ultimoMensajeDe($mensaje);
    expect($aviso)->toContain('agregó Queso costeño 2 libras, Carne $10.000, Pan ×4')
        ->toContain('; notas: Queso costeño «blandito»')->toEndWith('Revisa si tienes lo que agregó y confirma.');

    $lineas = DB::table('preorder_items')->where('preorder_id', DB::table('preorders')->where('message_id', $mensaje)->value('id'))
        ->orderBy('id')->get(['unit_price', 'requested_by_unit', 'agreed_amount'])->map(fn ($l) => (array) $l)->all();
    expect($lineas[1])->toBe(['unit_price' => '9000.00', 'requested_by_unit' => 'cantidad', 'agreed_amount' => '18000.00'])
        ->and($lineas[2])->toBe(['unit_price' => '12400.00', 'requested_by_unit' => 'valor', 'agreed_amount' => '10000.00']);

    // Al peso se pasa de libras a plata como en la hoja al peso; sin peso no vale.
    $sigue = tarjetaQueCambia($mensaje)['items'];
    elClienteCambia($e, $mensaje, [$sigue[0], [...$sigue[1], 'pedido_por' => 'valor', 'requested_value' => 5000], $sigue[2], $sigue[3]])
        ->assertStatus(422)->assertJsonPath('reason', 'no_se_pide_asi');
    elClienteCambia($e, $mensaje, [$sigue[0], $sigue[1], [...$sigue[2], 'pedido_por' => 'cantidad', 'requested_qty' => 0], $sigue[3]])
        ->assertStatus(422)->assertJsonPath('reason', 'cantidad_invalida');
    elClienteCambia($e, $mensaje, [$sigue[0], $sigue[1], [...$sigue[2], 'pedido_por' => 'cantidad', 'requested_qty' => 1.5], $sigue[3]])
        ->assertOk();
    expect(tarjetaQueCambia($mensaje)['items'][2])->toMatchArray(['pedido_por' => 'cantidad', 'requested_qty' => 1.5])
        ->not->toHaveKey('requested_value');
    // Lo de la tienda se compara con lo que ella vio: la carne sigue saliendo como agregada.
    expect(collect(tarjetaQueCambia($mensaje)['cambio_del_cliente']['agregados'])->pluck('cuanto')->all())
        ->toBe(['2 libras', '1,5 libras', '4']);
});

it('el cliente no cambia precios: el pactado por la tienda se queda', function () {
    $e = Pedidos::armar();
    // La tienda le dejó el arroz a $3.000 en la tarjeta que le armó.
    $mensaje = pedidoQueCambia($e, [arrozQueCambia($e, 1, ['price' => 3000])]);

    elClienteCambia($e, $mensaje, [arrozQueCambia($e, 2, ['price' => 100])])->assertOk();

    expect(tarjetaQueCambia($mensaje)['items'][0])->toMatchArray(['quantity' => 2, 'price' => 3000])
        ->and((float) DB::table('preorder_items')->where('preorder_id', DB::table('preorders')->where('message_id', $mensaje)->value('id'))
            ->value('unit_price'))->toBe(3000.0);

    // La misma tarjeta otra vez no es un cambio, y vaciarla tampoco: para eso está «Ya no lo quiero».
    elClienteCambia($e, $mensaje, tarjetaQueCambia($mensaje)['items'])->assertStatus(422)->assertJsonPath('reason', 'sin_cambios');
    elClienteCambia($e, $mensaje, [])->assertStatus(422)->assertJsonPath('reason', 'sin_productos');
    elClienteCambia($e, $mensaje, [arrozQueCambia($e, 2, ['nota' => str_repeat('a', 81)])])
        ->assertStatus(422)->assertJsonPath('reason', 'nota_larga');
    elClienteCambia($e, $mensaje, [arrozQueCambia($e, 2), ['product_id' => $e->queso->product_id, 'quantity' => 1]])
        ->assertStatus(422)->assertJsonPath('reason', 'producto_no_pedido');
});

it('no se cambia una pagada ni una ajena', function () {
    $e = Pedidos::armar();
    $mensaje = pedidoQueCambia($e, [arrozQueCambia($e, 2)], 'cliente');
    contestaQuien($e->dueno, $mensaje, 'confirmed')->assertOk();

    $intruso = Personas::con(1);
    Sanctum::actingAs($intruso);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje,
        'content' => [...tarjetaQueCambia($mensaje), 'status' => 'pending', 'items' => [arrozQueCambia($e, 9)]]])
        ->assertStatus(403);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['preorder_message_id' => $mensaje,
        'expected_total' => tarjetaQueCambia($mensaje)['cuenta']['total']])->assertCreated();
    elClienteCambia($e, $mensaje, [arrozQueCambia($e, 3)])->assertStatus(409)->assertJsonPath('reason', 'ya_pagada');

    expect(tarjetaQueCambia($mensaje))->toMatchArray(['status' => 'paid'])->and(tarjetaQueCambia($mensaje)['items'][0]['quantity'])->toBe(2);
});

it('la tienda ajusta lo que cambió el cliente y el cliente lo aprueba pagando', function () {
    $e = Pedidos::armar();
    $pan = Surtido::oferta($e->negocio, 500, 40);
    DB::table('products')->where('id', $pan->product_id)->update(['name' => 'Pan']);
    $mensaje = pedidoQueCambia($e, [arrozQueCambia($e)]);
    elClienteCambia($e, $mensaje, [arrozQueCambia($e), ['product_id' => $pan->product_id, 'agrega' => true, 'quantity' => 6]])->assertOk();

    // No tenía tanto pan: deja cuatro.
    $items = tarjetaQueCambia($mensaje)['items'];
    contestaQuien($e->dueno, $mensaje, 'confirmed', [$items[0], [...$items[1], 'quantity' => 4]])->assertOk();

    $carta = tarjetaQueCambia($mensaje);
    expect($carta)->toMatchArray(['status' => 'confirmed', 'ajustada' => true])->not->toHaveKey('cambio_del_cliente')
        ->and($carta['items'][1])->toMatchArray(['quantity' => 4, 'agregado_por' => 'cliente'])
        ->and(ultimoMensajeDe($mensaje))->toContain('Pan')->toContain('6 → 4');

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1), Pedidos::unidades($pan->product_id, 4)],
        ['preorder_message_id' => $mensaje, 'expected_total' => $carta['cuenta']['total']])->assertCreated();
});

it('con la tienda cerrada el cliente no cambia su pedido', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-27 21:10', 'America/Bogota'));
    $e = Pedidos::armar();
    $mensaje = pedidoQueCambia($e, [arrozQueCambia($e)]);
    app(HorarioDelNegocio::class)->guardar((int) $e->negocio->getKey(), array_fill_keys(range(1, 7), [['abre' => '07:00', 'cierra' => '09:30']]));
    expect(Business::find($e->negocio->id)->recibiendo_ahora)->toBeFalse();

    elClienteCambia($e, $mensaje, [arrozQueCambia($e, 2)])->assertStatus(422)->assertJsonPath('reason', 'negocio_cerrado')
        ->assertJsonPath('message', 'La tienda está cerrada por ahora. Abre mañana a las 7:00 a. m.');
    expect(tarjetaQueCambia($mensaje))->toMatchArray(['de' => 'negocio'])->and(tarjetaQueCambia($mensaje)['items'][0]['quantity'])->toBe(1);
    Carbon::setTestNow();
});

it('con inventario el cliente no agrega lo agotado ni sube de lo que hay', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['sells_with_inventory' => true]);
    DB::table('products')->where('id', $e->arroz->product_id)->update(['name' => 'Arroz Diana']);
    app(InventarioV3::class)->ajustarA($e->arroz->fresh(), 3, null);
    $frijol = Surtido::oferta($e->negocio, 4000, 2);
    DB::table('products')->where('id', $frijol->product_id)->update(['name' => 'Frijol Cargamanto']);
    app(InventarioV3::class)->ajustarA($frijol, 0, null);
    $mensaje = pedidoQueCambia($e, [arrozQueCambia($e, 2)]);

    elClienteCambia($e, $mensaje, [arrozQueCambia($e, 2), ['product_id' => $frijol->product_id, 'agrega' => true, 'quantity' => 1]])
        ->assertStatus(422)->assertJsonPath('reason', 'agotado')->assertJsonPath('message', 'Frijol Cargamanto se agotó.');
    elClienteCambia($e, $mensaje, [arrozQueCambia($e, 4)])
        ->assertStatus(422)->assertJsonPath('message', 'De Arroz Diana solo quedan 3. Baja la cantidad.');
    elClienteCambia($e, $mensaje, [arrozQueCambia($e, 3)])->assertOk();
});
