<?php

declare(strict_types=1);

use App\Http\Resources\Producto\ProductoDelNegocioResource;
use App\Http\Resources\Producto\ProductoDestacadoResource;
use App\Http\Resources\Producto\ProductoFavoritoResource;
use App\Http\Resources\Producto\ProductoMasVendidoResource;
use App\Models\Business;
use App\Models\Product\Product;
use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// El precio se tapa sin afiliación en tres puertas y no en otras tres: queda medido cuál es cuál.

/** @return array{user: User, negocio: int, producto: Product} */
function productoDeUnaTiendaAjenaV3(): array
{
    // Quien pregunta: con sesión y SIN afiliación a la tienda.
    $user = Personas::con(1);
    Sanctum::actingAs($user);

    $negocio = Tiendas::crear(['name' => 'La de la otra cuadra']);
    Surtido::oferta($negocio, 4800, 20, ['sale_unit' => 'unidad'], Surtido::producto(['name' => 'Arroz']));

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

it('favoritos y los mas vendidos mandan el precio igual, sin comprobar nada', function () {
    $e = productoDeUnaTiendaAjenaV3();
    $req = Request::create('/v1/favorites/index', 'POST');
    $p = $e['producto'];

    $favorito = (new ProductoFavoritoResource($p))->toArray($req);
    expect((float) $favorito['price'])->toBe(4800.0);

    $masVendido = (new ProductoMasVendidoResource(
        (object) ['product' => $p, 'product_id' => $p->products_id, 'total_ordered' => 7],
        4800.0,
    ))->toArray($req);
    expect((float) $masVendido['price'])->toBe(4800.0);

    // La desigualdad, que es la afirmación: el catálogo tapa y estos dos no.
    $tapado = (new ProductoDelNegocioResource($p, false, $e['user']->user_id))
        ->toArray($req)['price'];

    expect((float) $favorito['price'])->not->toBe((float) $tapado);
    expect((float) $masVendido['price'])->not->toBe((float) $tapado);
});

it('los mas vendidos no piden ni pertenencia ni afiliacion, por HTTP', function () {
    $e = productoDeUnaTiendaAjenaV3();

    test()->postJson('/v1/product/topProductsBusiness', ['business_id' => $e['negocio']])
        ->assertOk();

    test()->postJson('/v1/product/index', ['business_id' => $e['negocio']])
        ->assertForbidden()
        ->assertJsonPath('message', 'Ese negocio no es tuyo.');
});
