<?php

declare(strict_types=1);

use App\Models\Business;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Support\CategoriaDelNegocio;
use Illuminate\Support\Facades\DB;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

// Nombres exactos de database/data/categorias_revisadas.php: el comando las busca por nombre.
/** @return array<string, int> */
function oficiosYCategoriasRevisadas(): array
{
    $cat = fn (string $nombre, int $tipo) => (int) Category::create(['name' => $nombre, 'state' => 1, 'business_category_id' => $tipo])->id;

    return [
        'gripa' => $cat('Gripa y tos', 2),
        'medicina' => $cat('Medicina', 2),
        'botiquin' => $cat('Botiquín y medicamentos', 1),
        'tienda' => (int) Tiendas::crear(['type' => 1])->id,
        'drogueria' => (int) Tiendas::crear(['type' => 2])->id,
    ];
}

// El id es el de la lista revisada: el comando corrige productos concretos, no por parecido.
function productoRevisadoEnLosDos(array $o, int $id, string $nombre): void
{
    DB::table('products')->insert(['id' => $id, 'name' => $nombre, 'status' => 1, 'category_id' => $o['medicina']]);

    foreach ([$o['tienda'], $o['drogueria']] as $negocio) {
        Surtido::oferta(Business::findOrFail($negocio), 5000, producto: Product::findOrFail($id));
    }
}

it('en la tienda, un producto de droguería pasa a la categoría de tienda; la droguería usa la del producto', function () {
    $o = oficiosYCategoriasRevisadas();
    productoRevisadoEnLosDos($o, 562, 'VICK VAPORUB');

    $this->artisan('catalogo:ordenar-categorias', ['--aplicar' => true])->assertSuccessful();

    $categoriaEn = fn (int $negocio) => DB::table('business_products')->where('business_id', $negocio)
        ->where('product_id', 562)->value('category_id');

    expect(DB::table('products')->where('id', 562)->value('category_id'))->toBe($o['gripa'])
        ->and($categoriaEn($o['tienda']))->toBe($o['botiquin'])
        ->and($categoriaEn($o['drogueria']))->toBeNull();

    CategoriaDelNegocio::olvidar();
    expect(CategoriaDelNegocio::de($o['botiquin'], $o['gripa'])['name'])->toBe('Botiquín y medicamentos')
        ->and(CategoriaDelNegocio::de(null, $o['gripa'])['name'])->toBe('Gripa y tos');
});

it('los alimentos salen de la droguería (retirados, no borrados) y siguen en la tienda; ensayar no escribe', function () {
    $o = oficiosYCategoriasRevisadas();
    productoRevisadoEnLosDos($o, 6784, 'Quesitos light');
    $activos = fn () => DB::table('business_products')->where('product_id', 6784)->where('is_active', true)
        ->pluck('business_id')->all();

    $this->artisan('catalogo:ordenar-categorias')->assertSuccessful();
    expect($activos())->toHaveCount(2);

    $this->artisan('catalogo:ordenar-categorias', ['--aplicar' => true])->assertSuccessful();

    // ADR-009 §26: el kardex cita la oferta, así que se retira en vez de borrarse.
    expect($activos())->toBe([$o['tienda']])
        ->and(DB::table('business_products')->where('product_id', 6784)->count())->toBe(2);
});
