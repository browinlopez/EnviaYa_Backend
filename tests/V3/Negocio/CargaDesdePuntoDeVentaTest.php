<?php

declare(strict_types=1);

use App\Models\Product\Product;
use App\Models\Product\ProductBusiness;
use Illuminate\Support\Facades\Storage;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocio\PuntoDeVenta;
use Tests\V3\Negocios\Tiendas;

beforeEach(fn () => Storage::fake('local'));

it('lee el .xls viejo que exportan los puntos de venta, de punta a punta', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Surtido::producto(['name' => 'ARROZ DIANA 500G', 'barcode' => '7702011000011']);

    $carga = PuntoDeVenta::subir($dueno, PuntoDeVenta::archivo(
        ['codigo', 'barras', 'nombre', 'existencia', 'venta1'],
        [['100194', '7702011000011', 'ARROZ DIANA 500G', -12.0, 4800.0]],
    ));

    expect($carga->estado)->toBe('terminada')->and($carga->filas)->toBe(1)->and($carga->rechazados)->toBe(0)
        ->and(ProductBusiness::where('business_id', $negocio->id)->count())->toBe(1);
});

it('la eñe del archivo viejo llega entera al catálogo compartido', function () {
    [$dueno] = Tiendas::conDueno();
    $categoria = Surtido::categoria('Abarrotes');

    PuntoDeVenta::subir($dueno, PuntoDeVenta::archivo(
        ['barras', 'nombre', 'venta1', 'categoria'],
        [['7702011000022', 'PAÑAL WINNY ETAPA 3', 2500.0, $categoria->name]],
    ));

    expect(Product::where('barcode', '7702011000022')->value('name'))->toBe('PAÑAL WINNY ETAPA 3');
});

it('el código interno del punto de venta NO se guarda como código de barras', function () {
    [$dueno] = Tiendas::conDueno();
    $categoria = Surtido::categoria();

    // `products.barcode` es único y compartido: un número interno lo bloquearía para todas las tiendas.
    PuntoDeVenta::subir($dueno, PuntoDeVenta::archivo(
        ['codigo', 'nombre', 'venta1'],
        [['101608', 'CERVEZA ARTESANAL', 6000.0]],
    ), (int) $categoria->id);

    $producto = Product::where('name', 'CERVEZA ARTESANAL')->first();

    expect($producto)->not->toBeNull()->and($producto->barcode)->toBeNull();
});

it('un código de trece dígitos en la columna codigo SÍ es un código de barras', function () {
    [$dueno] = Tiendas::conDueno();
    $categoria = Surtido::categoria();

    PuntoDeVenta::subir($dueno, PuntoDeVenta::archivo(
        ['codigo', 'nombre', 'venta1'],
        [['7702011000033', 'PANELA', 3000.0]],
    ), (int) $categoria->id);

    expect(Product::where('name', 'PANELA')->value('barcode'))->toBe('7702011000033');
});

it('las existencias negativas no pisan el conteo del dueño, pero el precio sí se actualiza', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $producto = Surtido::producto(['name' => 'ACEITE', 'barcode' => '7702011000044']);
    $oferta = Surtido::oferta($negocio, 5000, 30, producto: $producto);

    PuntoDeVenta::subir($dueno, PuntoDeVenta::archivo(
        ['barras', 'nombre', 'existencia', 'venta1'],
        [['7702011000044', 'ACEITE', -62.0, 5500.0]],
    ));

    $oferta = ProductBusiness::findOrFail($oferta->id);

    expect((float) $oferta->price)->toBe(5500.0)->and($oferta->amount)->toBe(30);
});

it('la categoría elegida al subir recoge lo que el archivo no clasifica', function () {
    [$dueno] = Tiendas::conDueno();
    $categoria = Surtido::categoria();

    $carga = PuntoDeVenta::subir($dueno, PuntoDeVenta::archivo(
        ['barras', 'nombre', 'venta1'],
        [['7702011000055', 'CHORIZO CUNIT', 4400.0]],
    ), (int) $categoria->id);

    expect($carga->rechazados)->toBe(0)
        ->and(Product::where('name', 'CHORIZO CUNIT')->value('category_id'))->toBe((int) $categoria->id);
});

it('sin categoría elegida, lo nuevo se rechaza diciendo que falta', function () {
    [$dueno] = Tiendas::conDueno();

    $carga = PuntoDeVenta::subir($dueno, PuntoDeVenta::archivo(
        ['barras', 'nombre', 'venta1'],
        [['7702011000066', 'ALGO QUE NO EXISTE', 1000.0]],
    ));

    expect($carga->rechazados)->toBe(1)
        ->and($carga->resumen['errores'][0]['motivo'])->toContain('Elige una al subir')
        ->and(Product::where('barcode', '7702011000066')->exists())->toBeFalse();
});

it('volver a subir con otro precio lo actualiza y no duplica la oferta', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    Surtido::producto(['name' => 'AZUCAR', 'barcode' => '7702011000077']);
    $archivo = fn (float $precio) => PuntoDeVenta::archivo(['barras', 'nombre', 'venta1'], [['7702011000077', 'AZUCAR', $precio]]);

    PuntoDeVenta::subir($dueno, $archivo(4000.0));
    $segunda = PuntoDeVenta::subir($dueno, $archivo(4600.0));

    expect($segunda->actualizados)->toBe(1)->and($segunda->creados)->toBe(0)
        ->and(ProductBusiness::where('business_id', $negocio->id)->count())->toBe(1)
        ->and((float) ProductBusiness::where('business_id', $negocio->id)->value('price'))->toBe(4600.0);
});

it('una categoría que no existe no tumba la fila si hay una elegida', function () {
    [$dueno] = Tiendas::conDueno();
    $categoria = Surtido::categoria();

    $carga = PuntoDeVenta::subir($dueno, PuntoDeVenta::archivo(
        ['barras', 'nombre', 'venta1', 'categoria'],
        [['7702011000088', 'JABON REY', 2000.0, 'Aseo del hogar']],
    ), (int) $categoria->id);

    expect($carga->rechazados)->toBe(0)
        ->and(Product::where('name', 'JABON REY')->value('category_id'))->toBe((int) $categoria->id);
});
