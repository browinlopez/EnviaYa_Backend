<?php

declare(strict_types=1);

use App\Models\Business;
use App\Models\Product\Product;
use App\Models\Product\ProductBusiness;
use App\Models\User;
use App\Services\CatalogoDeProductos;
use App\Support\ProductTypeSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

/** @return array{0: User, 1: Business} */
function restauranteDelPanelV3(): array
{
    return Tiendas::conDueno(['type' => ProductTypeSchema::TYPE_RESTAURANT]);
}

// Un plato propio del restaurante: nadie más lo vende, así que sus datos los pone él.
function platoPropioV3(Business $negocio, string $nombre): int
{
    $categoria = Surtido::categoria('Almuerzos', ProductTypeSchema::TYPE_RESTAURANT);
    $plato = app(CatalogoDeProductos::class)
        ->proponer(['name' => $nombre, 'category_id' => $categoria->id], 'tendero', (int) $negocio->id);
    Surtido::oferta($negocio, 20000, 10, producto: $plato);

    return (int) $plato->id;
}

it('un restaurante le pone a su plato los datos de restaurante y los comunes, y el panel los devuelve', function () {
    [$dueno, $negocio] = restauranteDelPanelV3();
    $id = platoPropioV3($negocio, 'Mondongo');
    Sanctum::actingAs($dueno);

    $this->putJson("/v1/negocio/productos/{$id}", [
        'minutos_preparacion' => 25, 'acompanamientos' => 'Arroz y aguacate', 'is_vegan' => false,
        'is_gluten_free' => true, 'allergens' => 'Ninguno', 'presentation' => 'Plato hondo',
    ])->assertOk();

    $fila = DB::table('restaurant_products')->where('product_id', $id)->first();
    $lista = $this->getJson('/v1/negocio/productos')->assertOk();

    expect($fila->preparation_minutes)->toBe(25)->and($fila->side_dishes)->toBe('Arroz y aguacate')
        ->and((bool) $fila->is_gluten_free)->toBeTrue()->and($fila->allergens)->toBe('Ninguno')
        ->and(Product::find($id)->presentation)->toBe('Plato hondo')
        ->and($lista->json('data.0.datos_del_tipo.minutos_preparacion'))->toBe(25)
        ->and($lista->json('data.0.datos_del_tipo.presentation'))->toBe('Plato hondo');
});

it('a lo que venden otros negocios no se le cambian los datos del tipo ni la foto', function () {
    [$dueno, $negocio] = restauranteDelPanelV3();
    [, $otro] = restauranteDelPanelV3();
    $producto = Surtido::producto(['name' => 'Gaseosa personal']);
    Surtido::oferta($negocio, 3500, 5, producto: $producto);
    Surtido::oferta($otro, 3500, 5, producto: $producto);
    Sanctum::actingAs($dueno);

    $this->putJson("/v1/negocio/productos/{$producto->id}", ['allergens' => 'Azúcar'])->assertStatus(422);
    $this->postJson("/v1/negocio/productos/{$producto->id}/foto")->assertStatus(422);

    expect(DB::table('restaurant_products')->where('product_id', $producto->id)->exists())->toBeFalse();
});

it('un dato del tipo con la forma equivocada se rechaza junto a su campo', function () {
    [$dueno, $negocio] = restauranteDelPanelV3();
    $id = platoPropioV3($negocio, 'Sancocho');
    Sanctum::actingAs($dueno);

    $this->putJson("/v1/negocio/productos/{$id}", ['minutos_preparacion' => 'mucho'])
        ->assertStatus(422)->assertJsonValidationErrors('minutos_preparacion');
});

it('un restaurante arma las presentaciones de su plato, con sus datos y sin etiquetas repetidas', function () {
    [$dueno, $negocio] = restauranteDelPanelV3();
    $id = platoPropioV3($negocio, 'Sancocho de gallina');
    Sanctum::actingAs($dueno);
    $this->putJson("/v1/negocio/productos/{$id}", ['allergens' => 'Ninguno'])->assertOk();

    $nueva = $this->postJson("/v1/negocio/productos/{$id}/variantes", [
        'variante' => 'Familiar', 'price' => 45000, 'variante_actual' => 'Personal',
    ])->assertCreated()->json('data.products_id');

    $base = Product::find($id);
    $copia = Product::find($nueva);
    expect($base->group_id)->not->toBeNull()->and($copia->group_id)->toBe($base->group_id)
        ->and($base->variante)->toBe('Personal')->and($copia->variante)->toBe('Familiar')
        ->and($copia->name)->toBe('Sancocho de gallina Familiar')
        ->and(DB::table('restaurant_products')->where('product_id', $nueva)->value('allergens'))->toBe('Ninguno')
        ->and((float) ProductBusiness::where('product_id', $nueva)->value('price'))->toBe(45000.0);

    $this->postJson("/v1/negocio/productos/{$id}/variantes", ['variante' => 'familiar', 'price' => 1])
        ->assertStatus(422)->assertJsonValidationErrors('variante');

    $lista = collect($this->getJson('/v1/negocio/productos')->json('data'));
    expect($lista->where('group_id', $base->group_id)->count())->toBe(2);
});

it('a lo que venden otros negocios no se le arman presentaciones', function () {
    [$dueno, $negocio] = restauranteDelPanelV3();
    [, $otro] = restauranteDelPanelV3();
    $producto = Surtido::producto(['name' => 'Gaseosa']);
    Surtido::oferta($negocio, 3500, 5, producto: $producto);
    Surtido::oferta($otro, 3500, 5, producto: $producto);
    Sanctum::actingAs($dueno);

    $this->postJson("/v1/negocio/productos/{$producto->id}/variantes", ['variante' => 'Grande', 'price' => 5000])
        ->assertStatus(422);

    expect(Product::find($producto->id)->group_id)->toBeNull();
});

it('el grupo propio se renombra, y al sacar la penúltima presentación se deshace', function () {
    [$dueno, $negocio] = restauranteDelPanelV3();
    $id = platoPropioV3($negocio, 'Mojarra');
    Sanctum::actingAs($dueno);

    $nueva = $this->postJson("/v1/negocio/productos/{$id}/variantes", [
        'variante' => 'Grande', 'price' => 32000, 'variante_actual' => 'Mediana',
    ])->assertCreated()->json('data.products_id');
    $grupo = Product::find($id)->group_id;

    $this->putJson("/v1/negocio/productos/{$id}", ['grupo' => 'Mojarra frita'])->assertOk();
    expect(DB::table('product_groups')->where('id', $grupo)->value('name'))->toBe('Mojarra frita');

    $this->putJson("/v1/negocio/productos/{$nueva}", ['sin_grupo' => true])->assertOk();
    expect(Product::find($nueva)->group_id)->toBeNull()->and(Product::find($id)->group_id)->toBeNull()
        ->and(Product::find($id)->variante)->toBeNull()
        ->and(DB::table('product_groups')->where('id', $grupo)->exists())->toBeFalse();
});
