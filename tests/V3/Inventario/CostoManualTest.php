<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

function promedioDe(int $ofertaId): ?float
{
    $v = DB::table('business_products')->where('id', $ofertaId)->value('avg_cost');

    return $v === null ? null : (float) $v;
}

it('el costo puesto a mano reinicia el promedio y la compra siguiente promedia desde ahí', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    DB::table('business_products')->where('id', $arroz->id)->update(['avg_cost' => 1750, 'unit_cost' => 1500]);
    Sanctum::actingAs($dueno);

    // Guardar el precio reenviando el mismo costo no toca el promedio de las compras.
    $this->putJson("/v1/negocio/productos/{$arroz->product_id}", ['price' => 3600, 'costo' => 1500])->assertOk();
    expect(promedioDe((int) $arroz->id))->toBe(1750.0);

    $this->putJson("/v1/negocio/productos/{$arroz->product_id}", ['costo' => 2000])->assertOk();
    expect(promedioDe((int) $arroz->id))->toBe(2000.0);

    $this->putJson('/v1/negocio/costos', ['costos' => [['products_id' => $arroz->product_id, 'costo' => 1000]]])->assertOk();
    expect(promedioDe((int) $arroz->id))->toBe(1000.0)
        ->and((float) DB::table('business_products')->where('id', $arroz->id)->value('unit_cost'))->toBe(1000.0);

    // Compra de 10 a 2000 sobre 10 a 1000: (10 × 1000 + 10 × 2000) / 20 = 1500.
    $this->putJson('/v1/negocio/inventario/ajustes', ['purchases' => true])->assertOk();
    $proveedor = $this->postJson('/v1/negocio/inventario/proveedores', ['name' => 'Proveedor Manual'])->json('id');
    $compra = $this->postJson('/v1/negocio/inventario/compras', ['supplier_id' => $proveedor,
        'lineas' => [['products_id' => $arroz->product_id, 'cantidad' => 10, 'precio' => 2000]]])->assertCreated()->json('compra');
    $this->postJson("/v1/negocio/inventario/compras/{$compra['id']}/recibir", ['referencia' => 'r',
        'lineas' => [['id' => $compra['lineas'][0]['id'], 'cantidad' => 10]]])->assertOk();
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    expect(promedioDe((int) $arroz->id))->toBe(1500.0);

    // La venta congela el promedio vigente.
    $venta = $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => [['products_id' => $arroz->product_id, 'amount' => 1]]])
        ->assertCreated();
    expect((float) DB::table('sale_items')->where('sale_id', $venta->json('data.venta_id'))->value('unit_cost'))->toBe(1500.0);
});

it('la libra guarda el promedio por gramo al poner el costo a mano', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $queso = Surtido::oferta($negocio, 9000, 2, ['sale_unit' => 'libra']);
    Sanctum::actingAs($dueno);

    $this->putJson('/v1/negocio/costos', ['costos' => [['products_id' => $queso->product_id, 'costo' => 5000]]])->assertOk();
    expect(promedioDe((int) $queso->id))->toBe(10.0);
});
