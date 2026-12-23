<?php

declare(strict_types=1);

use App\Services\Inventario\InventarioV3;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

it('las existencias dicen físico, apartado, valor y cuántos van en negativo', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10, producto: Surtido::producto(['name' => 'Arroz Kardex']));
    $panela = Surtido::oferta($negocio, 2000, 2, producto: Surtido::producto(['name' => 'Panela Kardex']));
    $libra = Surtido::oferta($negocio, 9000, 3, ['sale_unit' => 'libra'], Surtido::producto(['name' => 'Queso Kardex']));
    DB::table('business_products')->where('id', $arroz->id)->update(['unit_cost' => 2000]);
    DB::table('business_products')->where('id', $libra->id)->update(['unit_cost' => 10, 'min_stock' => 5]);
    [, $linea] = Surtido::venta($arroz, 4);
    app(InventarioV3::class)->reservar($linea);
    app(InventarioV3::class)->ajustarA($panela, 0, null, fisico: true);
    DB::transaction(fn () => DB::table('inventory_movements')->insert([
        'business_product_id' => $panela->id, 'movement_type' => 'waste', 'quantity_delta' => -3, 'event_key' => 'merma-x',
    ]));
    Sanctum::actingAs($dueno);

    $r = $this->getJson('/v1/negocio/inventario/existencias')->assertOk();
    $filas = collect($r->json('existencias'))->keyBy('products_id');

    expect($filas[(int) $arroz->product_id])->toMatchArray([
        'fisico' => 10, 'apartado' => 4, 'disponible' => 6, 'minimo' => 5, 'costo_promedio' => 2000,
        'valor' => 20000, 'negativo' => false, 'bajo_minimo' => false, 'unidad' => 'unidad',
    ])
        ->and($filas[(int) $panela->product_id])->toMatchArray(['fisico' => -3, 'negativo' => true, 'bajo_minimo' => true, 'valor' => 0])
        // La libra se ve en libras y su costo por libra (500 g × 10).
        ->and($filas[(int) $libra->product_id])->toMatchArray(['fisico' => 3, 'unidad' => 'libra', 'costo_promedio' => 5000,
            'valor' => 15000, 'bajo_minimo' => true]);
    $r->assertJsonPath('totales.valor', 35000)->assertJsonPath('totales.en_negativo', 1)
        ->assertJsonPath('totales.productos', 3)->assertJsonPath('totales.bajo_minimo', 2);

    $this->getJson('/v1/negocio/inventario/existencias?filtro=negativos')->assertOk()
        ->assertJsonCount(1, 'existencias')->assertJsonPath('existencias.0.products_id', (int) $panela->product_id);
    $this->getJson('/v1/negocio/inventario/existencias?q=queso')->assertOk()
        ->assertJsonCount(1, 'existencias')->assertJsonPath('total', 1);
});

it('el kardex trae saldo después, quién y la referencia', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 5, autor: (int) $dueno->getKey());
    Sanctum::actingAs($dueno);
    $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => [['products_id' => $arroz->product_id, 'amount' => 7]]])
        ->assertCreated();
    $conteo = $this->postJson('/v1/negocio/inventario/conteos')->json('conteo.id');
    $this->putJson("/v1/negocio/inventario/conteos/{$conteo}", ['products_id' => $arroz->product_id, 'contado' => 4])->assertOk();
    $this->postJson("/v1/negocio/inventario/conteos/{$conteo}/aprobar")->assertOk();

    $k = $this->getJson("/v1/negocio/inventario/movimientos?producto={$arroz->product_id}")->assertOk();
    $m = $k->json('movimientos');

    expect($k->json('total'))->toBe(3)
        ->and(array_column($m, 'tipo'))->toBe(['adjustment_in', 'sale', 'opening'])
        ->and(array_column($m, 'saldo_despues'))->toEqual([4, -2, 5])
        ->and($m[0]['referencia'])->toBe(['tipo' => 'conteo', 'id' => $conteo])
        ->and($m[1]['referencia']['tipo'])->toBe('venta')
        ->and($m[1]['quien']['id'])->toBe((int) $dueno->getKey())
        ->and($m[2]['referencia'])->toBe(['tipo' => 'apertura', 'id' => null]);

    $this->getJson('/v1/negocio/inventario/movimientos?tipo=sale')->assertOk()->assertJsonPath('total', 1);
    $this->getJson('/v1/negocio/inventario/movimientos?desde='.now()->addDay()->toDateString())->assertOk()->assertJsonPath('total', 0);
});

it('un ajuste manual lleva motivo, merma es waste y la misma clave no repite', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $leche = Surtido::oferta($negocio, 4000, 2);
    Sanctum::actingAs($dueno);
    $merma = ['products_id' => $leche->product_id, 'direccion' => 'salida', 'cantidad' => 5, 'motivo' => 'vencido',
        'nota' => 'Se dañó la nevera', 'clave' => 'ajuste-abc'];

    $this->postJson('/v1/negocio/inventario/ajustes-manuales', $merma)->assertCreated()
        ->assertJsonPath('movimiento.tipo', 'waste')->assertJsonPath('movimiento.motivo', 'vencido')
        ->assertJsonPath('movimiento.cantidad', -5)->assertJsonPath('movimiento.saldo_despues', -3)
        ->assertJsonPath('existencia.negativo', true)->assertJsonPath('repetido', false);
    $this->postJson('/v1/negocio/inventario/ajustes-manuales', $merma)->assertOk()->assertJsonPath('repetido', true);
    expect((float) Surtido::saldo($leche)->on_hand)->toBe(-3.0);

    $this->postJson('/v1/negocio/inventario/ajustes-manuales', ['products_id' => $leche->product_id, 'direccion' => 'salida',
        'cantidad' => 1, 'motivo' => 'consumo_propio', 'clave' => 'ajuste-2'])->assertCreated()->assertJsonPath('movimiento.tipo', 'adjustment_out');
    $this->postJson('/v1/negocio/inventario/ajustes-manuales', ['products_id' => $leche->product_id, 'direccion' => 'entrada',
        'cantidad' => 10, 'motivo' => 'correccion', 'clave' => 'ajuste-3'])->assertCreated()->assertJsonPath('movimiento.saldo_despues', 6);
    $this->postJson('/v1/negocio/inventario/ajustes-manuales', ['products_id' => $leche->product_id, 'direccion' => 'entrada',
        'cantidad' => 1, 'motivo' => 'robo', 'clave' => 'ajuste-4'])->assertUnprocessable();
    $this->postJson('/v1/negocio/inventario/ajustes-manuales', ['products_id' => $leche->product_id, 'direccion' => 'salida',
        'cantidad' => 1, 'motivo' => 'otro', 'clave' => 'ajuste-5'])->assertUnprocessable();
});

it('ninguna tienda ve ni ajusta el inventario de otra', function () {
    [, $negocio] = Tiendas::conDueno();
    [$otro] = Tiendas::conDueno();
    $oferta = Surtido::oferta($negocio, 2000, 3);
    Sanctum::actingAs($otro);

    $this->getJson('/v1/negocio/inventario/existencias')->assertOk()->assertJsonCount(0, 'existencias');
    $this->getJson("/v1/negocio/inventario/movimientos?producto={$oferta->product_id}")->assertOk()->assertJsonPath('total', 0);
    $this->postJson('/v1/negocio/inventario/ajustes-manuales', ['products_id' => $oferta->product_id, 'direccion' => 'salida',
        'cantidad' => 1, 'motivo' => 'merma', 'clave' => 'x'])->assertUnprocessable();
    expect((float) Surtido::saldo($oferta)->on_hand)->toBe(3.0);
});
