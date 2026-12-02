<?php

declare(strict_types=1);

use App\Console\Commands\CuentasDePruebaV3;
use App\Models\Business;
use App\Models\Product\Product;
use App\Models\Product\ProductBusiness;
use App\Services\CatalogoDeProductos;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

it('el panel lista las ofertas con las claves de MySQL, su saldo por libra y la bandeja de tenderos', function () {
    $negocio = Tiendas::crear(['name' => 'Panel Catálogo V3']);
    $queso = Surtido::oferta($negocio, 9000, 6, ['sale_unit' => 'libra']);
    $propio = app(CatalogoDeProductos::class)->crearPropio((int) $negocio->id, ['name' => 'Propio Panel V3', 'price' => 500]);

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson("/v1/admin/products?business_id={$negocio->id}&page=1")->assertOk();
    $filas = collect($r->json('data'))->keyBy('products_id');
    $fila = $filas[(int) $queso->product_id];

    expect($fila)->toHaveKeys([
        'products_id', 'name', 'state', 'origen', 'en_catalogo_general', 'busines_id_propietario', 'revisado_at',
        'busines_products_id', 'price', 'amount', 'qualification', 'sale_unit', 'stock_weight', 'busines_id',
        'business_name', 'category_name', 'sold',
    ])
        ->and($fila['sale_unit'])->toBe('libra')->and((float) $fila['price'])->toBe(9000.0)
        ->and((float) $fila['stock_weight'])->toBe(6.0)->and($fila['busines_id'])->toBe((int) $negocio->id)
        ->and($filas[(int) $propio->product_id]['origen'])->toBe('tendero')
        ->and($r->json('pendientesDeTenderos'))->toBeGreaterThanOrEqual(1)
        // 9.000 la libra por 6 libras, más el propio sin saldo: el valor no depende de guardar gramos.
        ->and($r->json('summary.inventario'))->toEqual(54000)->and($r->json('summary.agotados'))->toBe(1);

    $this->getJson('/v1/admin/products/categorias')->assertOk();
});

it('el panel ve, corrige y pasa al catálogo general un producto de tendero', function () {
    $negocio = Tiendas::crear();
    $propio = app(CatalogoDeProductos::class)->crearPropio((int) $negocio->id, ['name' => 'Propio Revisar V3', 'price' => 800]);
    $categoria = Surtido::categoria();

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/products/{$propio->product_id}")->assertOk()
        ->assertJsonPath('products_id', (int) $propio->product_id)->assertJsonPath('origen', 'tendero')
        ->assertJsonPath('busines_id_propietario', (int) $negocio->id)->assertJsonPath('en_catalogo_general', 0);

    $this->putJson("/v1/admin/products/{$propio->product_id}", ['category_id' => $categoria->id, 'state' => false])
        ->assertOk()->assertJsonPath('category_id', (int) $categoria->id)->assertJsonPath('state', 0);

    $this->postJson("/v1/admin/products/{$propio->product_id}/catalogo-general", ['general' => true])->assertOk()
        ->assertJsonPath('en_catalogo_general', 1)->assertJsonPath('busines_id_propietario', null)
        ->assertJsonPath('revisado_at', fn ($v) => $v !== null);

    $this->postJson('/v1/admin/products', [
        'name' => 'Alta del panel V3', 'category_id' => $categoria->id, 'busines_id' => $negocio->id,
        'price' => 1200, 'amount' => 7,
    ])->assertCreated();

    $alta = ProductBusiness::where('business_id', $negocio->id)
        ->where('product_id', Product::where('name', 'Alta del panel V3')->value('id'))->first();
    expect($alta->amount)->toBe(7)->and(Product::find($alta->product_id)->origen)->toBe('equipo');
});

it('las categorías del panel se crean, se ligan a sus tipos y no se borran si tienen productos', function () {
    Sanctum::actingAs(Personas::con(4));

    $id = $this->postJson('/v1/admin/categories', [
        'scope' => 'product', 'name' => 'Panel Categoría V3', 'business_category_ids' => [1, 3],
    ])->assertCreated()->json('id');

    $fila = collect($this->getJson('/v1/admin/categories?scope=product')->assertOk()->json())->firstWhere('id', $id);
    expect($fila['business_category_ids'])->toBe([3, 1])->and($fila['state'])->toBe(1)->and($fila['items_count'])->toBe(0);

    Surtido::producto(['category_id' => $id]);
    $this->deleteJson('/v1/admin/categories', ['scope' => 'product', 'id' => $id])->assertUnprocessable();

    $tipos = collect($this->getJson('/v1/admin/categories?scope=business')->assertOk()->json())->firstWhere('id', 1);
    expect($tipos['product_categories_count'])->toBeGreaterThanOrEqual(1);
});

it('la app de siempre (product/index y product/create) lee y crea sobre la oferta V3, solo en su tienda', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    [, $ajena] = Tiendas::conDueno();
    $categoria = Surtido::categoria();
    Surtido::oferta($negocio, 4000, 2, ['sale_unit' => 'kg', 'costo' => 3000]);

    Sanctum::actingAs($dueno);
    $this->postJson('/v1/product/create', [
        'name' => 'Creado por la app V3', 'category_id' => $categoria->id, 'price' => 1500, 'amount' => 4,
        'business_id' => $negocio->id,
    ])->assertCreated()->assertJsonPath('product.state', 1);
    $this->postJson('/v1/product/create', [
        'name' => 'Ajeno V3', 'category_id' => $categoria->id, 'price' => 1, 'amount' => 1, 'business_id' => $ajena->id,
    ])->assertForbidden();

    $lista = collect($this->postJson('/v1/product/index', ['business_id' => $negocio->id])->assertOk()->json());
    $kilo = $lista->firstWhere('sale_unit', 'kg');

    expect($lista)->toHaveCount(2)
        ->and($lista->firstWhere('name', 'Creado por la app V3')['amount'])->toBe(4)
        ->and((float) $kilo['stock_weight'])->toBe(2.0)->and($kilo['costo'])->toEqual(3000);
});

it('las cuentas de prueba dejan doce productos en la Tienda de prueba, con libra, kilo, litro y un vencimiento', function () {
    config(['database.v3_clave_de_prueba' => 'clave-larga-de-prueba-v3']);

    $this->artisan('v3:cuentas-de-prueba')->assertSuccessful();
    $this->artisan('v3:cuentas-de-prueba')->assertSuccessful();

    $negocio = Business::where('name', CuentasDePruebaV3::NEGOCIO)->firstOrFail();
    $ofertas = ProductBusiness::where('business_id', $negocio->id)->get();

    expect($ofertas)->toHaveCount(12)
        ->and($ofertas->pluck('sale_unit')->unique()->sort()->values()->all())->toBe(['kg', 'libra', 'litro', 'unidad'])
        ->and($ofertas->filter(fn ($o) => $o->expiration_date !== null))->toHaveCount(1)
        ->and(DB::table('inventory_movements')->whereIn('business_product_id', $ofertas->pluck('id'))
            ->where('movement_type', 'opening')->count())->toBe(12)
        ->and(DB::table('inventory_movements')->whereIn('business_product_id', $ofertas->pluck('id'))->count())->toBe(12);
});
