<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Services\Inventario\InventarioV3;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// Con inventario el cliente no pide lo agotado ni pasa de lo que hay; sin él, como siempre.

function tiendaQueVende(bool $conInventario): Pedidos
{
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['sells_with_inventory' => $conInventario]);
    DB::table('products')->where('id', $e->arroz->product_id)->update(['name' => 'Arroz Diana']);

    return $e;
}

function dejarEn(Pedidos $e, float $cuanto): void
{
    app(InventarioV3::class)->ajustarA($e->arroz->fresh(), $cuanto, null);
}

/** @param list<array<string, mixed>> $items */
function tarjetaDe(Pedidos $e, array $items, string $de = 'cliente'): array
{
    return ['type' => 'preorder', 'preorder_id' => 1733100000900, 'de' => $de, 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null], 'items' => $items];
}

function enviarTarjetaDeInventario(Pedidos $e, array $tarjeta)
{
    [$autor, $otro] = $tarjeta['de'] === 'cliente' ? [$e->vecino, $e->dueno] : [$e->dueno, $e->vecino];
    Sanctum::actingAs($autor);

    return test()->postJson('/v1/chats/send-message', [
        'user_id' => $autor->getKey(), 'recipient_id' => $otro->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ]);
}

function lineaDeArroz(Pedidos $e, int $cantidad): array
{
    return ['product_id' => $e->arroz->product_id, 'name' => 'Arroz Diana', 'image' => null, 'quantity' => $cantidad, 'price' => 3500];
}

it('con inventario la app no pide un agotado: «Arroz Diana se agotó»', function () {
    $e = tiendaQueVende(true);
    dejarEn($e, 0);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertStatus(422)
        ->assertJsonPath('message', 'Arroz Diana se agotó.')
        ->assertJsonPath('reason', 'agotado')
        ->assertJsonPath('product_ids', [(int) $e->arroz->product_id]);

    expect(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(0);
});

it('con inventario la app no pasa de lo que hay, pero sí pide hasta ahí', function () {
    $e = tiendaQueVende(true);
    dejarEn($e, 2);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 3)])->assertStatus(422)
        ->assertJsonPath('message', 'De Arroz Diana solo quedan 2. Baja la cantidad.')
        ->assertJsonPath('disponible', 2);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated();
});

it('con inventario lo que la tienda no lleva por inventario no se frena', function () {
    $e = tiendaQueVende(true);
    $sinSaldo = Surtido::oferta($e->negocio, 2000, 0);

    expect(DB::table('inventory_stocks')->where('business_product_id', $sinSaldo->id)->exists())->toBeFalse();
    $e->pedir([Pedidos::unidades($sinSaldo->product_id, 4)])->assertCreated();
});

it('sin inventario la app pide el agotado y el saldo queda en negativo, como siempre', function () {
    $e = tiendaQueVende(false);
    dejarEn($e, 0);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 3)])->assertCreated();
    expect((float) Surtido::saldo($e->arroz)->reserved)->toBe(3.0);
});

it('con el módulo de inventario apagado la tienda vende como sin inventario', function () {
    $e = tiendaQueVende(true);
    dejarEn($e, 0);
    DB::table('business_disabled_modules')->insert(['business_id' => $e->negocio->id, 'module' => 'inventario']);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated();
});

it('con inventario el cliente no manda una preorden con un agotado', function () {
    $e = tiendaQueVende(true);
    dejarEn($e, 0);

    enviarTarjetaDeInventario($e, tarjetaDe($e, [lineaDeArroz($e, 1)]))->assertStatus(422)
        ->assertJsonPath('message', 'Arroz Diana se agotó.')->assertJsonPath('reason', 'agotado');
    expect(DB::table('preorders')->where('business_id', $e->negocio->id)->count())->toBe(0);
});

it('sin inventario la preorden con un agotado se manda y se paga', function () {
    $e = tiendaQueVende(false);
    dejarEn($e, 0);

    enviarTarjetaDeInventario($e, tarjetaDe($e, [lineaDeArroz($e, 2)]))->assertCreated();
});

it('con inventario la tienda no agrega un agotado ni sube una línea por encima de lo que hay', function () {
    $e = tiendaQueVende(true);
    dejarEn($e, 3);
    $frijol = Surtido::oferta($e->negocio, 4000, 2);
    DB::table('products')->where('id', $frijol->product_id)->update(['name' => 'Frijol Cargamanto']);
    app(InventarioV3::class)->ajustarA($frijol, 0, null);
    $tarjeta = tarjetaDe($e, [lineaDeArroz($e, 2)]);
    $mensaje = (int) enviarTarjetaDeInventario($e, $tarjeta)->assertCreated()->json('data.message_id');

    $ajustar = function (array $items) use ($e, $mensaje, $tarjeta) {
        Sanctum::actingAs($e->dueno);

        return test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje,
            'content' => [...$tarjeta, 'status' => 'confirmed', 'items' => $items]]);
    };

    $ajustar([lineaDeArroz($e, 2), ['product_id' => $frijol->product_id, 'agrega' => true, 'quantity' => 1]])
        ->assertStatus(422)->assertJsonPath('message', 'Frijol Cargamanto se agotó.')->assertJsonPath('reason', 'agotado');
    $ajustar([lineaDeArroz($e, 4)])
        ->assertStatus(422)->assertJsonPath('message', 'De Arroz Diana solo quedan 3. Baja la cantidad.');
    $ajustar([lineaDeArroz($e, 3)])->assertOk();
});

it('con inventario la preorden confirmada no se paga si el producto se agotó mientras tanto', function () {
    $e = tiendaQueVende(true);
    $tarjeta = tarjetaDe($e, [lineaDeArroz($e, 2)]);
    $mensaje = (int) enviarTarjetaDeInventario($e, $tarjeta)->assertCreated()->json('data.message_id');
    Sanctum::actingAs($e->dueno);
    test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed']])
        ->assertOk();
    dejarEn($e, 0);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['preorder_message_id' => $mensaje])
        ->assertStatus(422)->assertJsonPath('message', 'Arroz Diana se agotó.');
});

function venderEnMostrador(Pedidos $e, array $lineas)
{
    Sanctum::actingAs($e->dueno);

    return test()->postJson('/v1/negocio/ventas-mostrador', ['lineas' => $lineas, 'forma_de_pago' => 'efectivo'],
        ['Idempotency-Key' => (string) Str::uuid()]);
}

it('con inventario el Mostrador no vende lo agotado y dice cuál', function () {
    $e = tiendaQueVende(true);
    dejarEn($e, 0);

    venderEnMostrador($e, [['products_id' => $e->arroz->product_id, 'amount' => 2]])
        ->assertStatus(422)
        ->assertJsonPath('reason', 'agotado')
        ->assertJsonPath('message', 'Arroz Diana se agotó.')
        ->assertJsonPath('product_ids', [$e->arroz->product_id]);

    expect((float) Surtido::saldo($e->arroz)->on_hand)->toBe(0.0);
});

it('con inventario el Mostrador suma las líneas del mismo producto contra lo que hay', function () {
    $e = tiendaQueVende(true);
    dejarEn($e, 3);

    venderEnMostrador($e, [
        ['products_id' => $e->arroz->product_id, 'amount' => 2],
        ['products_id' => $e->arroz->product_id, 'amount' => 2],
    ])->assertStatus(422)->assertJsonPath('message', 'De Arroz Diana solo quedan 3. Baja la cantidad.');

    venderEnMostrador($e, [['products_id' => $e->arroz->product_id, 'amount' => 3]])->assertCreated();
    expect((float) Surtido::saldo($e->arroz)->on_hand)->toBe(0.0);
});

it('con inventario la cotización del Mostrador ya avisa del agotado', function () {
    $e = tiendaQueVende(true);
    dejarEn($e, 1);
    Sanctum::actingAs($e->dueno);

    $this->postJson('/v1/negocio/ventas-mostrador/cotizar', ['lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 2]]])
        ->assertStatus(422)->assertJsonPath('reason', 'agotado')->assertJsonPath('disponible', 1);
});

it('sin inventario el Mostrador no se frena: vende lo agotado y el saldo queda en negativo', function () {
    $e = tiendaQueVende(false);
    dejarEn($e, 0);

    venderEnMostrador($e, [['products_id' => $e->arroz->product_id, 'amount' => 2]])->assertCreated();

    expect((float) Surtido::saldo($e->arroz)->on_hand)->toBe(-2.0);
    $this->getJson('/v1/negocio/me')->assertOk()->assertJsonPath('business.vende_con_inventario', false);
});

it('la ficha de la tienda marca el agotado y lo disponible solo si vende con inventario', function () {
    $e = tiendaQueVende(true);
    dejarEn($e, 0);
    $sinSaldo = Surtido::oferta($e->negocio, 2000, 0);
    BusinessUserAffiliation::create(['user_id' => $e->vecino->getKey(), 'busines_id' => $e->negocio->getKey()]);
    Sanctum::actingAs($e->vecino);

    $ver = fn () => test()->postJson('/v1/businesses/show', ['busines_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()])
        ->assertOk();
    $r = $ver();
    $productos = collect($r->json('products'))->keyBy('product_id');

    expect($r->json('vende_con_inventario'))->toBeTrue()
        ->and($productos[(int) $e->arroz->product_id])->toMatchArray(['agotado' => true, 'disponible' => 0])
        ->and($productos[(int) $e->queso->product_id])->toMatchArray(['agotado' => false, 'disponible' => 6])
        ->and($productos[(int) $sinSaldo->product_id])->toMatchArray(['agotado' => false, 'disponible' => null]);

    DB::table('businesses')->where('id', $e->negocio->id)->update(['sells_with_inventory' => false]);
    $r = $ver();
    expect($r->json('vende_con_inventario'))->toBeFalse()
        ->and(collect($r->json('products'))->keyBy('product_id')[(int) $e->arroz->product_id])
        ->toMatchArray(['agotado' => false, 'disponible' => null]);
});

it('el dueño escoge en los ajustes de inventario si vende con inventario', function () {
    $e = tiendaQueVende(false);
    Sanctum::actingAs($e->dueno);

    $this->getJson('/v1/negocio/inventario/ajustes')->assertOk()->assertJsonPath('vende_con_inventario', false);
    $this->putJson('/v1/negocio/inventario/ajustes', ['vende_con_inventario' => true])->assertOk()
        ->assertJsonPath('vende_con_inventario', true);

    expect(DB::table('businesses')->where('id', $e->negocio->id)->value('sells_with_inventory'))->toBeTrue();
});

it('el Administrador lee en la ficha del negocio cómo vende', function () {
    $e = tiendaQueVende(true);
    Sanctum::actingAs(Personas::con(4, ['area' => 'comercial']));

    $this->getJson("/v1/admin/businesses/{$e->negocio->id}")->assertOk()->assertJsonPath('vende_con_inventario', true);
});

it('el catálogo de la app del tendero dice qué lleva por inventario y su mínimo', function () {
    $e = tiendaQueVende(true);
    $sinSaldo = Surtido::oferta($e->negocio, 2000, 0);
    DB::table('business_products')->where('id', $e->arroz->id)->update(['min_stock' => 3]);
    Sanctum::actingAs($e->dueno);

    $lista = collect($this->postJson('/v1/product/index', ['business_id' => $e->negocio->id])->assertOk()->json())
        ->keyBy('product_id');

    expect($lista[(int) $e->arroz->product_id])->toMatchArray(['lleva_inventario' => true, 'min_stock' => 3])
        ->and($lista[(int) $sinSaldo->product_id])->toMatchArray(['lleva_inventario' => false, 'min_stock' => null]);
});
