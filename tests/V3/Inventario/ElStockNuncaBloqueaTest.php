<?php

declare(strict_types=1);

use App\Services\Inventario\InventarioV3;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

it('un pedido de la web aparta y se entrega aunque no haya stock', function () {
    $oferta = Surtido::oferta(Tiendas::crear(), 2000, 0);
    $inventario = app(InventarioV3::class);
    [$venta, $linea] = Surtido::venta($oferta, 3);
    DB::table('sales')->where('id', $venta)->update(['channel' => 'web']);

    $inventario->reservar($linea);
    expect((float) Surtido::saldo($oferta)->reserved)->toBe(3.0);

    Surtido::confirmar($venta);
    $inventario->consumir($linea, null);
    expect((float) Surtido::saldo($oferta)->on_hand)->toBe(-3.0)
        ->and((float) Surtido::saldo($oferta)->reserved)->toBe(0.0);
});

it('una merma o un ajuste hacia abajo no choca con lo apartado', function () {
    $oferta = Surtido::oferta(Tiendas::crear(), 2000, 5);
    [, $linea] = Surtido::venta($oferta, 4);
    app(InventarioV3::class)->reservar($linea);

    DB::transaction(fn () => DB::table('inventory_movements')->insert([
        'business_product_id' => $oferta->id, 'movement_type' => 'waste', 'quantity_delta' => -3,
        'event_key' => 'merma-de-prueba',
    ]));
    expect((float) Surtido::saldo($oferta)->on_hand)->toBe(2.0);

    app(InventarioV3::class)->ajustarA($oferta, 0, null, fisico: true);
    expect((float) Surtido::saldo($oferta)->on_hand)->toBe(0.0)
        ->and((float) Surtido::saldo($oferta)->reserved)->toBe(4.0);
});

it('el conteo es físico: contar 10 con 2 apartados deja 10, no 12', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $oferta = Surtido::oferta($negocio, 2000, 10);
    $otra = Surtido::oferta($negocio, 2000, 10);
    [, $linea] = Surtido::venta($oferta, 2);
    [, $linea2] = Surtido::venta($otra, 2);
    app(InventarioV3::class)->reservar($linea);
    app(InventarioV3::class)->reservar($linea2);
    Sanctum::actingAs($dueno);

    $id = $this->postJson('/v1/negocio/inventario/conteos')->assertCreated()->json('conteo.id');
    $this->putJson("/v1/negocio/inventario/conteos/{$id}", ['products_id' => $oferta->product_id, 'contado' => 10])->assertOk();
    $renglones = collect($this->putJson("/v1/negocio/inventario/conteos/{$id}", ['products_id' => $otra->product_id, 'contado' => 7])
        ->assertOk()->json('conteo.renglones'))->keyBy('products_id');
    expect($renglones[(int) $oferta->product_id]['esperado'])->toEqual(10)
        ->and($renglones[(int) $oferta->product_id]['diferencia'])->toEqual(0)
        ->and($renglones[(int) $otra->product_id]['diferencia'])->toEqual(-3)
        ->and($renglones[(int) $otra->product_id]['cambio_mientras_contaba'])->toBeFalse();

    $this->postJson("/v1/negocio/inventario/conteos/{$id}/aprobar")->assertOk()->assertJsonPath('ajustados', 1);
    expect((float) Surtido::saldo($oferta)->on_hand)->toBe(10.0)
        ->and((float) Surtido::saldo($oferta)->reserved)->toBe(2.0)
        ->and((float) Surtido::saldo($otra)->on_hand)->toBe(7.0)
        ->and((float) Surtido::saldo($otra)->reserved)->toBe(2.0);
});

it('«tengo N» de Productos sigue contando lo libre', function () {
    $oferta = Surtido::oferta(Tiendas::crear(), 2000, 10);
    [, $linea] = Surtido::venta($oferta, 2);
    app(InventarioV3::class)->reservar($linea);

    app(InventarioV3::class)->ajustarA($oferta, 10, null);
    expect((float) Surtido::saldo($oferta)->on_hand)->toBe(12.0);
});
