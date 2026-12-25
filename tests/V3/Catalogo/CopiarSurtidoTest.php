<?php

declare(strict_types=1);

use App\Models\Product\ProductBusiness;
use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

// Copiar el surtido solo entre negocios del mismo dueño y del mismo tipo; viajan precio y mínimo.

it('copia de otro negocio suyo del mismo tipo: productos, precio, cómo se vende y mínimo, sin existencias', function () {
    [$dueno, $negocio] = Tiendas::conDueno(['type' => 1]);
    $hermana = Tiendas::crear(['type' => 1]);
    app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), (int) $hermana->getKey());
    $arroz = Surtido::oferta($hermana, 3500, 12);
    $queso = Surtido::oferta($hermana, 9000, 6, ['sale_unit' => 'libra']);
    DB::table('business_products')->where('id', $arroz->id)->update(['min_stock' => 4]);
    Sanctum::actingAs($dueno);
    $this->withHeader('X-Negocio', (string) $negocio->id);

    $this->getJson('/v1/negocio/productos/tiendas-para-copiar')->assertOk()
        ->assertJsonPath('data.0.busines_id', (int) $hermana->id);
    $this->postJson('/v1/negocio/productos/copiar', ['desde' => $hermana->id])->assertOk()
        ->assertJsonPath('copiados', 2);

    $copiado = ProductBusiness::where('business_id', $negocio->id)->where('product_id', $arroz->product_id)->first();
    $libra = ProductBusiness::where('business_id', $negocio->id)->where('product_id', $queso->product_id)->first();
    expect($copiado->price)->toBe('3500.00')->and((float) $copiado->getRawOriginal('min_stock'))->toBe(4.0)
        ->and($copiado->is_active)->toBeTrue()
        ->and(DB::table('inventory_stocks')->where('business_product_id', $copiado->id)->exists())->toBeFalse()
        ->and($libra->sale_unit)->toBe('libra')->and($libra->price)->toBe('9000.00')->and($libra->min_qty)->toBe('0.500');
});

it('no copia de un negocio de otro dueño, aunque sea del mismo tipo', function () {
    [$dueno, $negocio] = Tiendas::conDueno(['type' => 1]);
    [, $ajena] = Tiendas::conDueno(['type' => 1]);
    Surtido::oferta($ajena, 3500, 5);
    Sanctum::actingAs($dueno);

    $this->getJson('/v1/negocio/productos/tiendas-para-copiar')->assertOk()->assertJsonPath('data', []);
    $this->postJson('/v1/negocio/productos/copiar', ['desde' => $ajena->id])->assertStatus(422)
        ->assertJsonPath('reason', 'no_copiable');

    expect(ProductBusiness::where('business_id', $negocio->id)->count())->toBe(0);
});

it('no copia de un negocio suyo de otro tipo', function () {
    [$dueno, $negocio] = Tiendas::conDueno(['type' => 1]);
    $drogueria = Tiendas::crear(['type' => 2]);
    app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), (int) $drogueria->getKey());
    Surtido::oferta($drogueria, 12000, 5);
    Sanctum::actingAs($dueno);
    $this->withHeader('X-Negocio', (string) $negocio->id);

    $this->getJson('/v1/negocio/productos/tiendas-para-copiar')->assertOk()->assertJsonPath('data', []);
    $this->postJson('/v1/negocio/productos/copiar', ['desde' => $drogueria->id])->assertStatus(422)
        ->assertJsonPath('message', 'Solo puedes copiar de otro negocio tuyo que sea del mismo tipo que este.');

    expect(ProductBusiness::where('business_id', $negocio->id)->count())->toBe(0);
});
