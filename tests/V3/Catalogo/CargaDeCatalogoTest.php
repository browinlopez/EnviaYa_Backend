<?php

declare(strict_types=1);

use App\Imports\LectorDeArchivoDeCatalogo;
use App\Models\Product\CatalogUpload;
use App\Models\Product\ProductBusiness;
use App\Services\CatalogoDeProductos;
use App\Services\ImportadorDeCatalogo;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

it('la carga por archivo crea o reconoce productos, abre su saldo y rechaza solo las filas malas', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    [, $otra] = Tiendas::conDueno();
    $categoria = Surtido::categoria('Carga V3');
    $existente = Surtido::producto(['barcode' => '7702222333444']);
    $ajeno = app(CatalogoDeProductos::class)->proponer(['name' => 'Privado de otra V3', 'barcode' => '7703333444555'], 'tendero', (int) $otra->id);
    $queso = Surtido::oferta($negocio, 9000, 6, ['sale_unit' => 'libra']);

    $lector = Mockery::mock(LectorDeArchivoDeCatalogo::class);
    $lector->shouldReceive('leer')->andReturn([
        ['codigo_barras' => '7702222333444', 'precio' => '2.500', 'cantidad' => 10],
        ['nombre' => 'Galletas de la carga V3', 'precio' => 1800, 'cantidad' => 5, 'categoria' => $categoria->name],
        ['nombre' => 'Sin precio V3', 'cantidad' => 1],
        ['codigo_barras' => '7703333444555', 'precio' => 100, 'cantidad' => 1],
        ['codigo_barras' => $queso->product->barcode, 'precio' => 9200, 'cantidad' => 0],
    ]);
    app()->instance(LectorDeArchivoDeCatalogo::class, $lector);

    $carga = CatalogUpload::create([
        'busines_id' => $negocio->id, 'user_id' => $dueno->getKey(), 'archivo' => 'cargas/prueba.xlsx',
        'nombre_original' => 'prueba.xlsx', 'estado' => 'pendiente',
    ]);
    app(ImportadorDeCatalogo::class)->procesar($carga);
    $carga->refresh();

    $nuevo = ProductBusiness::where('business_id', $negocio->id)->whereHas('product', fn ($q) => $q->where('name', 'Galletas de la carga V3'))->first();

    expect($carga->estado)->toBe('terminada')->and($carga->creados)->toBe(2)->and($carga->actualizados)->toBe(1)
        ->and($carga->rechazados)->toBe(2)
        ->and(collect($carga->resumen['errores'])->pluck('fila')->all())->toBe([4, 5])
        ->and(ProductBusiness::where('business_id', $negocio->id)->where('product_id', $existente->id)->first()->amount)->toBe(10)
        ->and($nuevo->amount)->toBe(5)->and($nuevo->product->origen)->toBe('excel')
        ->and(ProductBusiness::where('business_id', $negocio->id)->where('product_id', $ajeno->id)->exists())->toBeFalse()
        // La plantilla cuenta unidades: el queso por libra conserva su saldo y toma el precio nuevo.
        ->and($queso->fresh()->stock_weight)->toBe('6.000')->and($queso->fresh()->price)->toBe('9200.00');

    Sanctum::actingAs($dueno);
    $this->getJson("/v1/negocio/productos/cargas/{$carga->id}")->assertOk()
        ->assertJsonPath('data.catalog_upload_id', (int) $carga->id)->assertJsonPath('data.estado', 'terminada')
        ->assertJsonPath('data.creados', 2);
    $this->getJson('/v1/negocio/productos/cargas')->assertOk()->assertJsonPath('data.0.rechazados', 2);
});
