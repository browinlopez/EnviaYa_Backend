<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Models\Business\BusinessUserFavorite;
use App\Services\CatalogoDeProductos;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

const CLAVES_DE_LA_FICHA = [
    'product_id', 'name', 'description', 'category_id', 'category', 'image', 'state', 'price', 'sale_unit',
    'min_qty', 'step_qty', 'por_valor', 'brand', 'variante', 'group', 'detalles', 'promocion', 'agotado', 'disponible',
];

it('la ficha de la tienda trae su surtido: precio al afiliado, libra como libra, sin retirados ni sin precio', function () {
    $negocio = Tiendas::crear(['name' => 'Ficha Catálogo V3']);
    $categoria = Surtido::categoria('Lácteos V3');
    $queso = Surtido::oferta($negocio, 9000, 6, ['sale_unit' => 'libra', 'category_id' => $categoria->id]);
    $sinPrecio = Surtido::oferta($negocio, 0, 3);
    $retirado = Surtido::oferta($negocio, 1000, 3);
    $retirado->fill(['is_active' => false])->save();
    $vecino = Personas::con(1);
    BusinessUserAffiliation::create(['user_id' => $vecino->getKey(), 'busines_id' => $negocio->getKey()]);

    Sanctum::actingAs($vecino);
    $productos = $this->postJson('/v1/businesses/show', ['busines_id' => $negocio->id, 'user_id' => $vecino->getKey()])
        ->assertOk()->json('products');

    expect($productos)->toHaveCount(1)
        ->and(array_keys($productos[0]))->toEqualCanonicalizing(CLAVES_DE_LA_FICHA)
        ->and($productos[0]['product_id'])->toBe((int) $queso->product_id)
        ->and($productos[0]['price'])->toBe('9000.00')->and($productos[0]['sale_unit'])->toBe('libra')
        ->and($productos[0]['min_qty'])->toEqual(0.5)->and($productos[0]['category'])->toBe($categoria->name)
        ->and($productos[0]['promocion'])->toBeNull()
        ->and(collect($productos)->pluck('product_id'))->not->toContain((int) $sinPrecio->product_id);

    // La afiliación es de quien tiene la sesión: sin ella el precio sigue saliendo en cero.
    Sanctum::actingAs(Personas::con(1));
    $this->postJson('/v1/businesses/show', ['busines_id' => $negocio->id])->assertOk()
        ->assertJsonPath('products.0.price', '0.00');
});

it('los listados y los favoritos llevan los productos de la tienda con su forma de siempre', function () {
    $negocio = Tiendas::crear(['name' => 'Listado Catálogo V3']);
    $oferta = Surtido::oferta($negocio, 2500, 5);
    $vecino = Personas::con(1);
    BusinessUserFavorite::create(['user_id' => $vecino->getKey(), 'busines_id' => $negocio->getKey()]);

    Sanctum::actingAs($vecino);
    $cerca = collect($this->getJson('/v1/businesses/index?lat='.Tiendas::LAT.'&lng='.Tiendas::LNG)->assertOk()
        ->json('businesses'))->firstWhere('business_id', (int) $negocio->id);
    $top = collect($this->getJson('/v1/top-businesses-free')->assertOk()->json('businesses'))
        ->firstWhere('business_id', (int) $negocio->id);
    $favorito = collect($this->postJson('/v1/favorites/index', ['user_id' => $vecino->getKey()])->assertOk()
        ->json('favorites'))->first();

    expect(array_keys($cerca['products'][0]))
        ->toEqualCanonicalizing(['product_id', 'name', 'description', 'category_id', 'image', 'state', 'price'])
        ->and($cerca['products'][0]['product_id'])->toBe((int) $oferta->product_id)
        ->and(array_keys($top['products'][0]))->toEqualCanonicalizing([
            'product_id', 'name', 'description', 'category', 'image', 'state', 'variante', 'group', 'price',
            'sale_unit', 'min_qty', 'step_qty', 'por_valor',
        ])
        ->and($favorito['products'][0]['price'])->toBe(0);
});

it('el buscador del dueño encuentra por nombre sin importar mayúsculas y no muestra lo privado de otra tienda', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    [, $otra] = Tiendas::conDueno();
    $catalogo = app(CatalogoDeProductos::class);
    $general = Surtido::producto(['name' => 'Panela Redonda Buscable V3']);
    $mio = $catalogo->proponer(['name' => 'Panela de la casa Buscable V3'], 'tendero', (int) $negocio->id);
    $ajeno = $catalogo->proponer(['name' => 'Panela ajena Buscable V3'], 'tendero', (int) $otra->id);
    Surtido::oferta($negocio, 3000, 1, producto: $general);

    Sanctum::actingAs($dueno);
    $encontrados = collect($this->getJson('/v1/negocio/catalogo?q=panela%20')->assertOk()->json('data'))
        ->keyBy('products_id');

    expect($encontrados->keys()->all())->toContain((int) $general->id, (int) $mio->id)
        ->and($encontrados->keys()->all())->not->toContain((int) $ajeno->id)
        ->and($encontrados[(int) $general->id]['ya_lo_tienes'])->toBeTrue()
        ->and($encontrados[(int) $mio->id]['ya_lo_tienes'])->toBeFalse()
        ->and(array_keys($encontrados[(int) $general->id]))->toEqualCanonicalizing([
            'products_id', 'barcode', 'name', 'brand', 'description', 'image', 'variante', 'group', 'category',
            'ya_lo_tienes', 'es_borrador',
        ]);
});

it('el código de barras trae el producto del catálogo; uno que no existe responde 404 sin crear nada', function () {
    Http::fake(['*' => Http::response([], 404)]);
    [$dueno] = Tiendas::conDueno();
    $producto = Surtido::producto(['barcode' => '7701234567895']);

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/catalogo/codigo/770-1234-567895')->assertOk()
        ->assertJsonPath('data.products_id', (int) $producto->id)->assertJsonPath('data.es_borrador', false);
    $this->getJson('/v1/negocio/catalogo/codigo/7709999999990')->assertNotFound()
        ->assertJsonPath('barcode', '7709999999990');
});

it('las categorías de un tipo y el esquema del producto salen con category_id y state', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $categoria = Surtido::categoria('Bebidas V3');
    Surtido::categoria('De farmacia V3', 2);

    $lista = collect($this->getJson('/v1/categories-free?type=1')->assertOk()->json('data'));
    $fila = $lista->firstWhere('category_id', (int) $categoria->id);

    Sanctum::actingAs($dueno);
    $esquema = collect($this->getJson("/v1/product/schema?business_id={$negocio->id}")->assertOk()->json('categories'));

    expect(array_keys($fila))->toEqualCanonicalizing(['category_id', 'name', 'description', 'state', 'business_category_id'])
        ->and($fila['state'])->toBe(1)
        ->and($lista->pluck('name'))->not->toContain('De farmacia V3')
        ->and($esquema->firstWhere('category_id', (int) $categoria->id))
        ->toBe(['category_id' => (int) $categoria->id, 'name' => $categoria->name]);
});
