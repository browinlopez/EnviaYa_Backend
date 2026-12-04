<?php

declare(strict_types=1);

use App\Http\Resources\Producto\ProductoDelNegocioResource;
use App\Http\Resources\Producto\ProductoDestacadoResource;
use App\Http\Resources\Producto\ProductoFavoritoResource;
use App\Models\Business;
use App\Models\Product\Product;
use Illuminate\Http\Request;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

// Tres puertas publican el producto con formas distintas: unirlas cambia lo que lee la app.

/** @return array{negocio: int, producto: int} */
function unProductoDeTiendaV3(): array
{
    $negocio = Tiendas::crear(['name' => 'La de la esquina']);
    $producto = Surtido::producto(['name' => 'Queso costeño']);
    // Al peso: es el caso donde la diferencia se nota en pantalla.
    Surtido::oferta($negocio, 28000, 1, ['sale_unit' => 'kg', 'min_qty' => 0.25, 'step_qty' => 0.25], $producto);

    return ['negocio' => (int) $negocio->id, 'producto' => (int) $producto->id];
}

function productoConPivoteV3(int $negocioId): Product
{
    $negocio = Business::with('products')->find($negocioId);

    expect($negocio)->not->toBeNull();

    $p = $negocio->products->first();

    expect($p)->not->toBeNull();

    return $p;
}

it('la vitrina no manda los campos del peso, y los destacados si los mandan', function () {
    $e = unProductoDeTiendaV3();
    $p = productoConPivoteV3($e['negocio']);
    $req = Request::create('/v1/businesses/index', 'GET');

    $vitrina = (new ProductoDelNegocioResource($p, true, 1))->toArray($req);
    $destacado = (new ProductoDestacadoResource($p, true, 1))->toArray($req);

    $soloEnDestacados = array_values(array_diff(
        array_keys($destacado), array_keys($vitrina),
    ));
    sort($soloEnDestacados);

    expect($soloEnDestacados)->toBe([
        'category', 'group', 'min_qty', 'por_valor', 'sale_unit', 'step_qty', 'variante',
    ]);

    $soloEnVitrina = array_values(array_diff(
        array_keys($vitrina), array_keys($destacado),
    ));

    expect($soloEnVitrina)->toBe(['category_id']);

    expect($destacado['sale_unit'])->toBe('kg');
    expect((float) $destacado['min_qty'])->toBe(0.25);
    expect((float) $destacado['step_qty'])->toBe(0.25);
});

it('favoritos manda el precio SIN comprobar la afiliacion, y el catalogo no', function () {
    $e = unProductoDeTiendaV3();
    $p = productoConPivoteV3($e['negocio']);
    $req = Request::create('/v1/favorites/index', 'POST');

    // Sin afiliación: el catálogo tapa el precio.
    $catalogo = (new ProductoDelNegocioResource($p, false, 1))->toArray($req);
    expect($catalogo['price'])->toBe(0);

    // Sin sesión tampoco: el `0` del `userId` falsy.
    $sinSesion = (new ProductoDelNegocioResource($p, true, null))->toArray($req);
    expect($sinSesion['price'])->toBe(0);

    // Favoritos lo manda igual, porque no mira ni una cosa ni la otra.
    $favorito = (new ProductoFavoritoResource($p))->toArray($req);
    expect((float) $favorito['price'])->toBe(28000.0);

    expect($favorito['price'])->not->toBe($catalogo['price']);
});

it('las tres formas comparten los seis campos que la app siempre lee', function () {
    $e = unProductoDeTiendaV3();
    $p = productoConPivoteV3($e['negocio']);
    $req = Request::create('/v1/businesses/index', 'GET');

    $formas = [
        'vitrina' => (new ProductoDelNegocioResource($p, true, 1))->toArray($req),
        'destacado' => (new ProductoDestacadoResource($p, true, 1))->toArray($req),
        'favorito' => (new ProductoFavoritoResource($p))->toArray($req),
    ];

    foreach ($formas as $nombre => $forma) {
        foreach (['product_id', 'name', 'description', 'image', 'state', 'price'] as $campo) {
            expect(array_key_exists($campo, $forma))->toBeTrue(
                "A la forma «{$nombre}» le falta «{$campo}»",
            );
        }
    }
});
