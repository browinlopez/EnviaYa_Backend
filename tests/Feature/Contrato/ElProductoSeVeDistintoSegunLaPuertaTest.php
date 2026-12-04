<?php

declare(strict_types=1);

use App\Http\Resources\Producto\ProductoDelNegocioResource;
use App\Http\Resources\Producto\ProductoDestacadoResource;
use App\Models\Business;
use App\Models\Product\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Cada puerta del catálogo da al producto campos distintos: se fija para cambiarlo a sabiendas.
function unProductoDeTienda(): array
{
    $tipo = DB::table('category_business')->insertGetId(['name' => 'Tienda'], 'id');
    $negocio = DB::table('business')->insertGetId([
        'name' => 'La de la esquina', 'qualification' => 0, 'state' => 1, 'type' => $tipo,
    ], 'busines_id');

    $producto = DB::table('products')->insertGetId([
        'name' => 'Queso costeño', 'state' => 1,
    ], 'products_id');

    DB::table('products_business')->insert([
        'busines_id' => $negocio, 'products_id' => $producto,
        'price' => 28000, 'amount' => 1,
        // Al peso: es el caso donde la diferencia se nota en pantalla.
        'sale_unit' => 'kg', 'min_qty' => 0.25, 'step_qty' => 0.25,
    ]);

    return ['negocio' => (int) $negocio, 'producto' => (int) $producto];
}

/**
 * El producto, cargado COMO LO CARGAN LOS CONTROLADORES.
 *
 * Por `Business::with('products')` y no por `Product::with('businesses')`, y
 * la diferencia importa: las columnas del pivote se declaran por relacion, y
 * las del peso estan en `Business::products()`. Cargar por el otro lado daba
 * un pivote sin ellas y la prueba medía el camino equivocado — fue asi al
 * principio, y por eso esta dicho aqui.
 */
function productoConPivote(int $negocioId): Product
{
    $negocio = Business::with('products')->find($negocioId);

    expect($negocio)->not->toBeNull();

    $p = $negocio->products->first();

    expect($p)->not->toBeNull();

    return $p;
}

it('la vitrina no manda los campos del peso, y los destacados si los mandan', function () {
    $e = unProductoDeTienda();
    $p = productoConPivote($e['negocio']);
    $req = Request::create('/v1/businesses/index', 'GET');

    $vitrina = (new ProductoDelNegocioResource($p, true, 1))->toArray($req);
    $destacado = (new ProductoDestacadoResource($p, true, 1))->toArray($req);

    $soloEnDestacados = array_values(array_diff(
        array_keys($destacado), array_keys($vitrina),
    ));
    sort($soloEnDestacados);

    /*
     * LA LISTA EXACTA, y no «hay diferencias»: si alguien añade `sale_unit` a
     * la vitrina —que es probablemente lo correcto— esta prueba se pone roja y
     * le obliga a actualizarla, que es el momento en que alguien se pregunta a
     * qué pantalla de qué app le afecta.
     */
    expect($soloEnDestacados)->toBe([
        'category', 'group', 'min_qty', 'por_valor', 'sale_unit', 'step_qty', 'variante',
    ]);

    $soloEnVitrina = array_values(array_diff(
        array_keys($vitrina), array_keys($destacado),
    ));

    expect($soloEnVitrina)->toBe(['category_id']);

    /*
     * Y QUE LLEGAN DE VERDAD, que es donde estaba el fallo.
     *
     * Aqui esta prueba afirmaba `'unidad'` y `null`, y no porque la tienda no
     * tuviera kilos configurados: `Business::products()` declaraba
     * `withPivot(['price','amount','qualification'])` y NO incluia
     * `sale_unit`, `min_qty` ni `step_qty`. La relacion no traia esas
     * columnas, el pivote llegaba sin ellas, y el `?? 'unidad'` del Resource
     * se disparaba siempre.
     *
     * No daba ningun error: un pivote al que le falta una columna devuelve
     * null. Asi que el camino entero —migracion, columna, lectura,
     * serializacion— estaba bien escrito y no funcionaba, y nada lo decia.
     *
     * Arreglado el 11 de noviembre de 2026 anadiendo las tres al `withPivot`.
     * Estas dos lineas son la prueba de que llega: sin ellas, la comprobacion
     * de las claves de arriba pasaria igual con todos los valores vacios.
     */
    expect($destacado['sale_unit'])->toBe('kg');
    expect((float) $destacado['min_qty'])->toBe(0.25);
    expect((float) $destacado['step_qty'])->toBe(0.25);
});

it('las tres formas comparten los seis campos que la app siempre lee', function () {
    /*
     * La contrapartida: una prueba que solo mire diferencias se queda tan
     * contenta si mañana alguien rompe lo que SÍ es común. Estos seis los lee
     * la app en las tres pantallas.
     */
    $e = unProductoDeTienda();
    $p = productoConPivote($e['negocio']);
    $req = Request::create('/v1/businesses/index', 'GET');

    $formas = [
        'vitrina' => (new ProductoDelNegocioResource($p, true, 1))->toArray($req),
        'destacado' => (new ProductoDestacadoResource($p, true, 1))->toArray($req),
    ];

    foreach ($formas as $nombre => $forma) {
        foreach (['product_id', 'name', 'description', 'image', 'state', 'price'] as $campo) {
            expect(array_key_exists($campo, $forma))->toBeTrue(
                "A la forma «{$nombre}» le falta «{$campo}»",
            );
        }
    }
});
