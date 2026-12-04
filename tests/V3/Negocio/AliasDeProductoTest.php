<?php

declare(strict_types=1);

use App\Models\Product\Product;
use App\Models\Product\ProductAlias;
use App\Models\Product\ProductBusiness;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocio\PuntoDeVenta;
use Tests\V3\Negocios\Tiendas;

beforeEach(fn () => Storage::fake('local'));

it('normaliza el nombre antes de guardarlo o buscarlo', function (string $entra, string $sale) {
    expect(ProductAlias::normalizar($entra))->toBe($sale);
})->with([
    ['AJINOMEN CARNE  80 GR', 'AJINOMEN CARNE 80 GR'],
    ['  BOTELLON BRISA  18,9L ', 'BOTELLON BRISA 18 9L'],
    ['Pañal Winny', 'PANAL WINNY'],
    ['CAFÉ TOSTAO', 'CAFE TOSTAO'],
]);

it('el alias encuentra el producto aunque el nombre no se parezca, y sin alias no inventa nada', function () {
    $p = Surtido::producto(['name' => 'ACETAMINOFEN TABLETAS 500MG XUNIDAD']);
    ProductAlias::create(['product_id' => $p->id, 'alias' => ProductAlias::normalizar('ACETAMINOFEN'), 'source' => 'staff']);

    expect(ProductAlias::resolver('ACETAMINOFEN'))->toBe((int) $p->id)
        ->and(ProductAlias::resolver('  acetaminofen '))->toBe((int) $p->id)
        ->and(ProductAlias::resolver('ALGO QUE NADIE DECIDIO'))->toBeNull();
});

it('el alias de una tienda gana sobre el general', function () {
    $negocio = Tiendas::crear();
    $general = Surtido::producto(['name' => 'GASEOSA GRANDE GENERICA']);
    $suyo = Surtido::producto(['name' => 'COCA COLA 2.25']);
    ProductAlias::create(['product_id' => $general->id, 'alias' => 'LA GRANDE', 'source' => 'staff']);
    ProductAlias::create(['product_id' => $suyo->id, 'alias' => 'LA GRANDE', 'business_id' => $negocio->id, 'source' => 'staff']);

    expect(ProductAlias::resolver('LA GRANDE', (int) $negocio->id))->toBe((int) $suyo->id)
        ->and(ProductAlias::resolver('LA GRANDE'))->toBe((int) $general->id);
});

it('la carga usa el alias en vez de crear un duplicado', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $categoria = Surtido::categoria();
    $p = Surtido::producto(['name' => 'NORAVER-P GARGANTA']);
    ProductAlias::create(['product_id' => $p->id, 'alias' => 'NORAVER GARGANTA', 'source' => 'staff']);
    $antes = Product::count();

    $carga = PuntoDeVenta::subir($dueno, PuntoDeVenta::archivo(
        ['barras', 'nombre', 'venta1'],
        [['', 'NORAVER GARGANTA', 2500.0]],
    ), (int) $categoria->id);

    expect($carga->rechazados)->toBe(0)->and(Product::count())->toBe($antes)
        ->and((float) ProductBusiness::where('business_id', $negocio->id)->where('product_id', $p->id)->value('price'))
        ->toBe(2500.0);
});

it('el nombre con espacios de más ya no crea un producto nuevo', function () {
    [$dueno] = Tiendas::conDueno();
    $categoria = Surtido::categoria();
    Surtido::producto(['name' => 'AJINOMEN CARNE 80 GR']);
    $antes = Product::count();

    PuntoDeVenta::subir($dueno, PuntoDeVenta::archivo(
        ['barras', 'nombre', 'venta1'],
        [['', 'AJINOMEN CARNE  80 GR', 4500.0]],
    ), (int) $categoria->id);

    expect(Product::count())->toBe($antes);
});

it('dos alias generales iguales no pueden existir', function () {
    $a = Surtido::producto(['name' => 'UNO']);
    $b = Surtido::producto(['name' => 'OTRO']);
    ProductAlias::create(['product_id' => $a->id, 'alias' => 'MISMO', 'source' => 'staff']);

    // En un punto de guardado: en PostgreSQL el fallo dejaría abortada la transacción de la prueba.
    expect(fn () => DB::transaction(fn () => ProductAlias::create([
        'product_id' => $b->id, 'alias' => 'MISMO', 'source' => 'staff',
    ])))->toThrow(QueryException::class);
});

it('un nombre ambiguo se queda SIN alias, y la carga pide el código de barras', function () {
    [$dueno] = Tiendas::conDueno();
    $categoria = Surtido::categoria();

    Surtido::producto(['name' => 'PANELA']);
    expect(ProductAlias::resolver('PANELA'))->not->toBeNull();

    Surtido::producto(['name' => 'PANELA']);
    expect(ProductAlias::resolver('PANELA'))->toBeNull();

    $carga = PuntoDeVenta::subir($dueno, PuntoDeVenta::archivo(
        ['barras', 'nombre', 'venta1'],
        [['', 'PANELA', 3000.0]],
    ), (int) $categoria->id);

    expect($carga->rechazados)->toBe(1)
        ->and($carga->resumen['errores'][0]['motivo'])->toContain('código de barras');
});

it('un alias decidido a mano no lo borra uno automático', function () {
    $bueno = Surtido::producto(['name' => 'ACETAMINOFEN TABLETAS 500MG']);
    ProductAlias::create(['product_id' => $bueno->id, 'alias' => 'ACETAMINOFEN', 'source' => 'staff']);

    Surtido::producto(['name' => 'ACETAMINOFEN']);

    expect(ProductAlias::resolver('ACETAMINOFEN'))->toBe((int) $bueno->id);
});
