<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

function tiendaConCompras(): array
{
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);
    test()->putJson('/v1/negocio/inventario/ajustes', ['purchases' => true])->assertOk();
    $proveedor = (int) test()->postJson('/v1/negocio/inventario/proveedores', ['name' => 'Distribuidora Promedio'])->json('id');

    return [$dueno, $negocio, $proveedor];
}

/** @return array{0: int, 1: int} [compra, renglón] */
function comprarYRecibir(int $proveedor, int $producto, float $cantidad, float $precio, string $ref): array
{
    $compra = test()->postJson('/v1/negocio/inventario/compras', [
        'supplier_id' => $proveedor, 'lineas' => [['products_id' => $producto, 'cantidad' => $cantidad, 'precio' => $precio]],
    ])->assertCreated();
    $id = (int) $compra->json('compra.id');
    $linea = (int) $compra->json('compra.lineas.0.id');
    test()->postJson("/v1/negocio/inventario/compras/{$id}/recibir", ['referencia' => $ref, 'lineas' => [['id' => $linea, 'cantidad' => $cantidad]]])
        ->assertOk();

    return [$id, $linea];
}

it('dos compras a precios distintos dan el promedio ponderado y la venta lo congela', function () {
    [$dueno, $negocio, $proveedor] = tiendaConCompras();
    $arroz = Surtido::oferta($negocio, 3500, 0);

    comprarYRecibir($proveedor, (int) $arroz->product_id, 10, 1000, 'r1');
    comprarYRecibir($proveedor, (int) $arroz->product_id, 30, 2000, 'r2');
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    // (10 × 1000 + 30 × 2000) / 40 = 1750; el costo de referencia no se toca sin el interruptor.
    $fila = DB::table('business_products')->where('id', $arroz->id)->first(['avg_cost', 'unit_cost']);
    expect((float) $fila->avg_cost)->toBe(1750.0)->and($fila->unit_cost)->toBeNull();

    $venta = $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => [['products_id' => $arroz->product_id, 'amount' => 2]]])
        ->assertCreated();
    expect((float) DB::table('sale_items')->where('sale_id', $venta->json('data.venta_id'))->value('unit_cost'))->toBe(1750.0);

    $this->getJson('/v1/negocio/inventario/existencias')->assertOk()
        ->assertJsonPath('existencias.0.costo_promedio', 1750)->assertJsonPath('totales.valor', 38 * 1750);
});

it('un stock negativo cuenta como cero al promediar', function () {
    [, $negocio, $proveedor] = tiendaConCompras();
    $arroz = Surtido::oferta($negocio, 3500, 0);
    DB::table('business_products')->where('id', $arroz->id)->update(['unit_cost' => 5000]);
    $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => [['products_id' => $arroz->product_id, 'amount' => 4]]])
        ->assertCreated();

    comprarYRecibir($proveedor, (int) $arroz->product_id, 10, 1200, 'r1');
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect((float) DB::table('business_products')->where('id', $arroz->id)->value('avg_cost'))->toBe(1200.0)
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(6.0);
});

it('una compra en borrador se edita, se confirma y luego ya no se edita al llegar', function () {
    [, $negocio, $proveedor] = tiendaConCompras();
    $arroz = Surtido::oferta($negocio, 3500, 0);
    $panela = Surtido::oferta($negocio, 2000, 0);

    $id = $this->postJson('/v1/negocio/inventario/compras', [
        'supplier_id' => $proveedor, 'borrador' => true, 'forma_de_pago' => 'credito',
        'lineas' => [['products_id' => $arroz->product_id, 'cantidad' => 5, 'precio' => 1000]],
    ])->assertCreated()->assertJsonPath('compra.status', 'borrador')->assertJsonPath('compra.forma_de_pago', 'credito')->json('compra.id');

    $this->putJson("/v1/negocio/inventario/compras/{$id}", [
        'forma_de_pago' => 'transferencia', 'notes' => 'Llega el lunes',
        'lineas' => [['products_id' => $arroz->product_id, 'cantidad' => 8, 'precio' => 1000], ['products_id' => $panela->product_id, 'cantidad' => 2, 'precio' => 1500]],
    ])->assertOk()->assertJsonPath('compra.total', 11000)->assertJsonPath('compra.forma_de_pago', 'transferencia')
        ->assertJsonCount(2, 'compra.lineas')->assertJsonPath('compra.notes', 'Llega el lunes');

    $this->postJson("/v1/negocio/inventario/compras/{$id}/confirmar")->assertOk()->assertJsonPath('compra.status', 'pedido');
    $this->postJson("/v1/negocio/inventario/compras/{$id}/confirmar")->assertOk();
    $this->getJson('/v1/negocio/inventario/compras')->assertOk()->assertJsonPath('compras.0.forma_de_pago', 'transferencia');

    $linea = $this->getJson("/v1/negocio/inventario/compras/{$id}")->json('compra.lineas.0.id');
    $this->postJson("/v1/negocio/inventario/compras/{$id}/recibir", ['referencia' => 'r', 'lineas' => [['id' => $linea, 'cantidad' => 1]]])->assertOk();
    $this->putJson("/v1/negocio/inventario/compras/{$id}", ['notes' => 'tarde'])->assertConflict();
    $this->postJson("/v1/negocio/inventario/compras/{$id}/confirmar")->assertConflict();
});

it('la devolución al proveedor baja el stock, no pasa de lo recibido y no se repite', function () {
    [, $negocio, $proveedor] = tiendaConCompras();
    $arroz = Surtido::oferta($negocio, 3500, 0);
    [$compra, $linea] = comprarYRecibir($proveedor, (int) $arroz->product_id, 10, 1000, 'r1');

    $dev = ['clave' => 'dev-1', 'nota' => 'Venían rotos', 'lineas' => [['id' => $linea, 'cantidad' => 3]]];
    $this->postJson("/v1/negocio/inventario/compras/{$compra}/devolver", $dev)->assertOk()
        ->assertJsonPath('devueltos', 1)->assertJsonPath('compra.lineas.0.devuelto', 3)->assertJsonPath('compra.total_devuelto', 3000);
    $this->postJson("/v1/negocio/inventario/compras/{$compra}/devolver", $dev)->assertOk()->assertJsonPath('repetida', true);
    $this->postJson("/v1/negocio/inventario/compras/{$compra}/devolver", ['clave' => 'dev-2', 'lineas' => [['id' => $linea, 'cantidad' => 8]]])
        ->assertUnprocessable();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    expect((float) Surtido::saldo($arroz)->on_hand)->toBe(7.0);
    $k = $this->getJson("/v1/negocio/inventario/movimientos?producto={$arroz->product_id}&tipo=return_out")->assertOk();
    expect($k->json('movimientos.0.motivo'))->toBe('devolucion_proveedor')
        ->and($k->json('movimientos.0.referencia'))->toBe(['tipo' => 'compra', 'id' => $compra]);

    $borrador = $this->postJson('/v1/negocio/inventario/compras', ['supplier_id' => $proveedor, 'borrador' => true,
        'lineas' => [['products_id' => $arroz->product_id, 'cantidad' => 1, 'precio' => 1]]])->json('compra');
    $this->postJson("/v1/negocio/inventario/compras/{$borrador['id']}/devolver", ['clave' => 'x', 'lineas' => [['id' => $borrador['lineas'][0]['id'], 'cantidad' => 1]]])
        ->assertConflict();
});
