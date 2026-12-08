<?php

declare(strict_types=1);

use App\Http\Resources\Producto\ProductoDelNegocioResource;
use App\Http\Resources\Producto\ProductoDestacadoResource;
use App\Models\Business;
use App\Models\Business\BusinessUserAffiliation;
use App\Models\Business\BusinessUserFavorite;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// El precio de una tienda solo lo ve su afiliado, su dueño o el equipo (decisión 2026-12-04).

/** @return array{user: User, negocio: int, producto: Product} */
function productoDeUnaTiendaAjenaV3(): array
{
    // Quien pregunta: con sesión y SIN afiliación a la tienda.
    $user = Personas::con(1);
    Sanctum::actingAs($user);

    $negocio = Tiendas::crear(['name' => 'La de la otra cuadra']);
    $oferta = Surtido::oferta($negocio, 4800, 20, ['sale_unit' => 'unidad'], Surtido::producto(['name' => 'Arroz']));
    Surtido::venta($oferta, 7);

    $p = Business::with('products')->find($negocio->id)->products->first();

    return ['user' => $user, 'negocio' => (int) $negocio->id, 'producto' => $p];
}

it('las tres formas del catalogo tapan el precio sin afiliacion', function () {
    $e = productoDeUnaTiendaAjenaV3();
    $req = Request::create('/v1/businesses/index', 'GET');
    $p = $e['producto'];
    $uid = $e['user']->user_id;

    // `afiliado = false`, que es la situacion de quien no tiene relacion.
    expect((new ProductoDelNegocioResource($p, false, $uid))->toArray($req)['price'])->toBe(0);
    expect((new ProductoDestacadoResource($p, false, $uid))->toArray($req)['price'])->toBe(0);

    // Control: con afiliación el precio viaja; si no, un Resource que diera siempre 0 pasaría.
    expect((float) (new ProductoDelNegocioResource($p, true, $uid))->toArray($req)['price'])
        ->toBe(4800.0);
});

/** @return array<string, mixed> */
function favoritosDeV3(array $e): array
{
    BusinessUserFavorite::create(['user_id' => $e['user']->getKey(), 'busines_id' => $e['negocio']]);

    return test()->postJson('/v1/favorites/index', ['user_id' => $e['user']->getKey()])
        ->assertOk()->json('favorites.0.products.0');
}

it('favoritos tapa el precio a quien no esta afiliado, como el catalogo', function () {
    $e = productoDeUnaTiendaAjenaV3();

    expect(favoritosDeV3($e)['price'])->toBe(0);
});

it('favoritos le muestra el precio al afiliado de esa tienda', function () {
    $e = productoDeUnaTiendaAjenaV3();
    BusinessUserAffiliation::create(['business_id' => $e['negocio'], 'user_id' => $e['user']->getKey()]);

    expect((float) favoritosDeV3($e)['price'])->toBe(4800.0);
});

it('los mas vendidos de una tienda ajena contestan 403 sin datos', function () {
    $e = productoDeUnaTiendaAjenaV3();

    test()->postJson('/v1/product/topProductsBusiness', ['business_id' => $e['negocio']])
        ->assertForbidden()
        ->assertJsonPath('message', 'Ese negocio no es tuyo.')
        ->assertJsonMissingPath('products');
});

it('los mas vendidos los lee su dueño con la misma respuesta de siempre', function () {
    $e = productoDeUnaTiendaAjenaV3();
    $dueno = Tiendas::cuenta();
    app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), $e['negocio']);
    Sanctum::actingAs($dueno->fresh());

    test()->postJson('/v1/product/topProductsBusiness', ['business_id' => $e['negocio']])
        ->assertOk()
        ->assertJsonPath('message', 'Productos más populares del negocio')
        ->assertJsonCount(1, 'products')
        ->assertJsonPath('products.0.product_id', $e['producto']->products_id)
        ->assertJsonPath('products.0.name', 'Arroz')
        ->assertJsonPath('products.0.price', 4800)
        ->assertJsonPath('products.0.total_ordered', 7)
        ->assertJsonStructure(['products' => [[
            'product_id', 'name', 'description', 'category_id', 'image', 'state', 'price', 'total_ordered',
        ]]]);
});

it('los mas vendidos los lee el equipo interno', function () {
    $e = productoDeUnaTiendaAjenaV3();
    Sanctum::actingAs(Personas::con(4));

    test()->postJson('/v1/product/topProductsBusiness', ['business_id' => $e['negocio']])
        ->assertOk()
        ->assertJsonPath('products.0.total_ordered', 7);
});
