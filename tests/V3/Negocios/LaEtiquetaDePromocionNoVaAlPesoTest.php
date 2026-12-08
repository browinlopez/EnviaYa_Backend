<?php

declare(strict_types=1);

use App\Models\Business;
use App\Models\Business\BusinessUserAffiliation;
use App\Models\Product\ProductBusiness;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Los descuentos no rebajan lo que va al peso: la etiqueta prometería algo que el carrito no da.
/** @return array{0: Business, 1: ProductBusiness, 2: ProductBusiness} */
function tiendaConPromocionYUnProductoAlPeso(): array
{
    [$dueno, $negocio] = Tiendas::conDueno();
    $porUnidad = Surtido::oferta($negocio, 4000, 10, producto: Surtido::producto(['name' => 'Gaseosa']));
    $alPeso = Surtido::oferta($negocio, 28000, 1, ['sale_unit' => 'kg', 'min_qty' => 0.25, 'step_qty' => 0.25],
        Surtido::producto(['name' => 'Queso costeño']));

    // Sin productos: una promoción así alcanza a todo el surtido, y solo la unidad de venta los separa.
    Sanctum::actingAs($dueno);
    test()->postJson('/v1/negocio/promociones', [
        'texto' => 'Veinte por ciento en toda la tienda', 'tipo' => 'porcentaje', 'porcentaje' => 20, 'hasta' => 'semana',
    ])->assertCreated();

    return [$negocio, $porUnidad, $alPeso];
}

it('en la ficha de la tienda el producto por unidad lleva la etiqueta de promoción y el del peso no', function () {
    [$negocio, $porUnidad, $alPeso] = tiendaConPromocionYUnProductoAlPeso();
    $vecino = Personas::con(1);
    BusinessUserAffiliation::create(['user_id' => $vecino->getKey(), 'busines_id' => $negocio->getKey()]);
    Sanctum::actingAs($vecino);

    $productos = collect($this->postJson('/v1/businesses/show', ['busines_id' => $negocio->id])->assertOk()->json('products'));
    $unidad = $productos->firstWhere('product_id', (int) $porUnidad->product_id);
    $peso = $productos->firstWhere('product_id', (int) $alPeso->product_id);

    // Primero que el escenario distingue las dos unidades; si no, las dos de abajo no probarían nada.
    expect($productos)->toHaveCount(2)
        ->and($unidad['sale_unit'])->toBe('unidad')->and($peso['sale_unit'])->toBe('kg')
        ->and($unidad['promocion'])->not->toBeNull()
        ->and($peso['promocion'])->toBeNull();
});

it('el pivote de los productos de la tienda trae la unidad de venta y sus porciones', function () {
    [$negocio, , $alPeso] = tiendaConPromocionYUnProductoAlPeso();

    $peso = Business::with('products')->findOrFail($negocio->id)->products->firstWhere('id', $alPeso->product_id);

    expect($peso->pivot->sale_unit)->toBe('kg')
        ->and((float) $peso->pivot->min_qty)->toBe(0.25)
        ->and((float) $peso->pivot->step_qty)->toBe(0.25);
});
