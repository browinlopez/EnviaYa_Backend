<?php

declare(strict_types=1);

use App\Models\Product\Product;
use App\Models\Product\ProductBusiness;
use App\Services\CatalogoDeProductos;
use App\Services\Inventario\InventarioV3;
use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

const CLAVES_DE_LA_TIENDA = [
    'products_id', 'name', 'barcode', 'brand', 'description', 'image', 'category', 'state', 'price', 'costo',
    'amount', 'lleva_inventario', 'min_stock', 'sale_unit', 'stock_weight', 'min_qty', 'step_qty', 'por_valor', 'sin_precio', 'expiration_date',
    'qualification', 'compartido', 'group_id', 'variante', 'grupo', 'datos_del_tipo', 'detalles',
];

it('el dueño agrega un producto del catálogo con su saldo y lo ve en su lista con las claves de siempre', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $producto = Surtido::producto(['category_id' => Surtido::categoria()->id]);

    Sanctum::actingAs($dueno);
    $this->postJson('/v1/negocio/productos', ['products_id' => $producto->id, 'price' => 3500, 'amount' => 12])
        ->assertCreated()->assertJsonPath('actualizado', false);
    $this->postJson('/v1/negocio/productos', ['products_id' => $producto->id, 'price' => 3600, 'amount' => 12])
        ->assertOk()->assertJsonPath('actualizado', true);

    $fila = collect($this->getJson('/v1/negocio/productos')->assertOk()->json('data'))
        ->firstWhere('products_id', (int) $producto->id);

    expect(array_keys($fila))->toEqualCanonicalizing(CLAVES_DE_LA_TIENDA)
        ->and($fila['amount'])->toBe(12)->and($fila['price'])->toEqual(3600)
        ->and($fila['sale_unit'])->toBe('unidad')->and($fila['compartido'])->toBe(0)
        ->and(DB::table('inventory_movements')->where('event_key', 'apertura')
            ->where('created_by', $dueno->getKey())->exists())->toBeTrue();
});

it('editar las existencias registra el ajuste, el vencimiento crea el lote y se lee igual que antes', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $oferta = Surtido::oferta($negocio, 9000, 6, ['sale_unit' => 'libra']);

    Sanctum::actingAs($dueno);
    $this->putJson("/v1/negocio/productos/{$oferta->product_id}", [
        'stock_weight' => 8.5, 'price' => 9500, 'expiration_date' => now()->addDays(3)->toDateString(),
    ])->assertOk();

    $fila = collect($this->getJson('/v1/negocio/productos')->json('data'))->firstWhere('products_id', $oferta->product_id);
    $ultimo = collect(Surtido::movimientos($oferta))->last();

    expect($fila['sale_unit'])->toBe('libra')->and($fila['stock_weight'])->toBe(8.5)
        ->and($fila['price'])->toEqual(9500)->and($fila['min_qty'])->toEqual(0.5)
        ->and($fila['expiration_date'])->toBe(now()->addDays(3)->toDateString())
        ->and($ultimo->movement_type)->toBe('adjustment_in')->and((float) $ultimo->quantity_delta)->toBe(1250.0)
        ->and($ultimo->batch_id)->not->toBeNull();

    $this->putJson("/v1/negocio/productos/{$oferta->product_id}", ['amount' => 2.5])->assertUnprocessable();
    // Pasar a unidad con saldo en libras: sale el de libras y entran las unidades que dice la tienda.
    $this->putJson("/v1/negocio/productos/{$oferta->product_id}", ['sale_unit' => 'unidad', 'price' => 4000, 'amount' => 7])
        ->assertOk();
    $fila = collect($this->getJson('/v1/negocio/productos')->json('data'))->firstWhere('products_id', $oferta->product_id);
    expect($fila['sale_unit'])->toBe('unidad')->and($fila['amount'])->toEqual(7)->and($fila['price'])->toEqual(4000);
});

it('con es_el_total la cantidad es todo lo que hay: lo apartado para pedidos no se suma', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $oferta = Surtido::oferta($negocio, 4000, 12);
    // Una unidad apartada por un pedido abierto: hay 12 y quedan 11 para vender.
    [, $linea] = Surtido::venta($oferta, 1);
    app(InventarioV3::class)->reservar($linea);

    Sanctum::actingAs($dueno);
    $this->putJson("/v1/negocio/productos/{$oferta->product_id}", ['amount' => 12, 'es_el_total' => true])->assertOk();
    $fila = DB::table('inventory_stocks')->where('business_product_id', $oferta->id)->first();
    expect((float) $fila->on_hand)->toBe(12.0)->and((float) $fila->reserved)->toBe(1.0);

    $this->putJson("/v1/negocio/productos/{$oferta->product_id}", ['amount' => 10, 'es_el_total' => true])->assertOk();
    expect((float) DB::table('inventory_stocks')->where('business_product_id', $oferta->id)->value('on_hand'))->toBe(10.0);

    // Sin la marca sigue como antes: lo escrito es lo libre, y el total queda en lo escrito más lo apartado.
    $this->putJson("/v1/negocio/productos/{$oferta->product_id}", ['amount' => 10])->assertOk();
    expect((float) DB::table('inventory_stocks')->where('business_product_id', $oferta->id)->value('on_hand'))->toBe(11.0);
});

it('un dueño no ajusta la oferta de otra tienda, ni con X-Negocio ni con el id del producto', function () {
    [$dueno] = Tiendas::conDueno();
    [, $ajena] = Tiendas::conDueno();
    $oferta = Surtido::oferta($ajena, 2000, 10);

    Sanctum::actingAs($dueno);
    $this->putJson("/v1/negocio/productos/{$oferta->product_id}", ['amount' => 0], ['X-Negocio' => (string) $ajena->id])
        ->assertForbidden();
    $this->putJson("/v1/negocio/productos/{$oferta->product_id}", ['amount' => 0])->assertNotFound();
    $this->putJson('/v1/negocio/productos/precios', ['cambios' => [['products_id' => $oferta->product_id, 'amount' => 0]]])
        ->assertOk()->assertJsonPath('ignorados', [(int) $oferta->product_id]);
    $this->deleteJson("/v1/negocio/productos/{$oferta->product_id}")->assertNotFound();

    expect((float) Surtido::saldo($oferta)->on_hand)->toBe(10.0)
        ->and(ProductBusiness::find($oferta->id)->is_active)->toBeTrue();
});

it('con dos locales, X-Negocio elige en cuál se ajusta', function () {
    [$dueno, $primera] = Tiendas::conDueno();
    $segunda = Tiendas::crear();
    app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), (int) $segunda->getKey());
    $producto = Surtido::producto();
    $aca = Surtido::oferta($primera, 1000, 5, producto: $producto);
    $alla = Surtido::oferta($segunda, 1000, 5, producto: $producto);

    Sanctum::actingAs($dueno->fresh());
    $this->putJson("/v1/negocio/productos/{$producto->id}", ['amount' => 9], ['X-Negocio' => (string) $segunda->id])
        ->assertOk();

    expect((float) Surtido::saldo($aca)->on_hand)->toBe(5.0)->and((float) Surtido::saldo($alla)->on_hand)->toBe(9.0);
});

it('quitar retira la oferta sin borrar su kardex, y volver a agregarla la reactiva', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $oferta = Surtido::oferta($negocio, 1500, 4);

    Sanctum::actingAs($dueno);
    $this->deleteJson("/v1/negocio/productos/{$oferta->product_id}")->assertOk();
    expect(collect($this->getJson('/v1/negocio/productos')->json('data'))->pluck('products_id'))
        ->not->toContain((int) $oferta->product_id);

    $this->postJson('/v1/negocio/productos', ['products_id' => $oferta->product_id, 'price' => 1600, 'amount' => 6])
        ->assertCreated();

    expect(ProductBusiness::find($oferta->id)->is_active)->toBeTrue()
        ->and((float) Surtido::saldo($oferta)->on_hand)->toBe(6.0)
        ->and(Surtido::movimientos($oferta))->toHaveCount(2);
});

it('el producto propio nace solo en su tienda; el de otra no se puede agregar', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    [, $otra] = Tiendas::conDueno();
    $ajeno = app(CatalogoDeProductos::class)->proponer(['name' => 'Arepa de otra V3'], 'tendero', (int) $otra->id);

    Sanctum::actingAs($dueno);
    $r = $this->postJson('/v1/negocio/productos/propio', [
        'name' => 'Hormiga culona V3', 'price' => 3000, 'sale_unit' => 'libra', 'amount' => 2,
    ])->assertCreated()->assertJsonPath('data.sale_unit', 'libra')->assertJsonPath('data.price', 3000);

    $this->postJson('/v1/negocio/productos/propio', ['name' => 'hormiga culona v3', 'price' => 3000])
        ->assertOk()->assertJsonPath('data.ya_existia', true);
    $this->postJson('/v1/negocio/productos', ['products_id' => $ajeno->id, 'price' => 100, 'amount' => 1])
        ->assertNotFound();

    $oferta = ProductBusiness::where('product_id', $r->json('data.products_id'))->first();
    expect((float) Surtido::saldo($oferta)->on_hand)->toBe(1000.0);
});

it('precios en lote cambian precio y saldo juntos; copiar trae el surtido de otra tienda suya con precios', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $oferta = Surtido::oferta($negocio, 1000, 3);
    $otra = Tiendas::crear(['name' => 'Para copiar V3']);
    app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), (int) $otra->getKey());
    Surtido::oferta($otra, 2500, 9);
    Surtido::oferta($otra, 2500, 9, producto: $oferta->product);
    app(CatalogoDeProductos::class)->proponer(['name' => 'Privado V3'], 'tendero', (int) $otra->id);

    Sanctum::actingAs($dueno);
    $this->withHeader('X-Negocio', (string) $negocio->id);
    $this->putJson('/v1/negocio/productos/precios', ['cambios' => [
        ['products_id' => $oferta->product_id, 'price' => 1100, 'amount' => 8],
    ]])->assertOk()->assertJsonPath('actualizados', 1);

    $tiendas = $this->getJson('/v1/negocio/productos/tiendas-para-copiar')->assertOk()->json();
    $this->postJson('/v1/negocio/productos/copiar', ['desde' => $otra->id])->assertOk()
        ->assertJsonPath('copiados', 1)->assertJsonPath('ya_tenia', 1);

    expect(Tiendas::forma($tiendas))->toBe(Tiendas::congelada('GET /v1/negocio/productos/tiendas-para-copiar'))
        ->and((float) Surtido::saldo($oferta)->on_hand)->toBe(8.0)
        ->and(ProductBusiness::find($oferta->id)->price)->toBe('1100.00')
        ->and(ProductBusiness::where('business_id', $negocio->id)->where('price', 0)->count())->toBe(0);
});

it('el dueño no cambia la foto de un producto, ni siquiera uno que solo vende su negocio', function () {
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);
    $id = $this->postJson('/v1/negocio/productos/propio', ['name' => 'Arepa de la casa V3', 'price' => 2000])
        ->assertCreated()->json('data.products_id');
    $antes = Product::find($id)->image;

    $this->post("/v1/negocio/productos/{$id}/foto", [
        'file' => UploadedFile::fake()->image('arepa.jpg'),
    ], ['Accept' => 'application/json'])->assertNotFound();

    expect(Product::find($id)->image)->toBe($antes);
});

it('compartido, el precio se guarda aunque llegue «a la venta» igual; cambiarlo sigue rechazado', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    [$otroDueno] = Tiendas::conDueno();
    $producto = Surtido::producto(['category_id' => Surtido::categoria()->id]);
    foreach ([$otroDueno, $dueno] as $quien) {
        Sanctum::actingAs($quien);
        $this->postJson('/v1/negocio/productos', ['products_id' => $producto->id, 'price' => 3500, 'amount' => 5])->assertCreated();
    }

    $estado = (int) Product::whereKey($producto->id)->value('status');
    $this->putJson('/v1/negocio/productos/'.$producto->id, ['price' => 4000, 'state' => $estado])->assertOk();
    $this->putJson('/v1/negocio/productos/'.$producto->id, ['price' => 4100, 'state' => $estado ? 0 : 1])
        ->assertStatus(422)->assertJsonPath('message', fn (string $m) => str_contains($m, 'existencias en cero'));

    expect((float) ProductBusiness::where('product_id', $producto->id)->where('business_id', $negocio->id)->value('price'))
        ->toBe(4000.0);
});
