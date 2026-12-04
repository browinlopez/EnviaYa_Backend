<?php

declare(strict_types=1);

use App\Http\Resources\Producto\ProductoDelNegocioResource;
use App\Http\Resources\Producto\ProductoDestacadoResource;
use App\Models\Business;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// El precio de una tienda solo lo ve su afiliado, su dueño o el equipo (decisión 2026-12-04).
function productoDeUnaTiendaAjena(): array
{
    Rol::firstOrCreate(['rol_id' => 1], ['name' => 'comprador', 'guard_name' => 'web']);

    // Quien pregunta: con sesión y SIN afiliación a la tienda.
    $user = User::factory()->create(['rol' => 1]);
    Sanctum::actingAs($user);

    $tipo = DB::table('category_business')->insertGetId(['name' => 'Tienda'], 'id');
    $negocio = DB::table('business')->insertGetId([
        'name' => 'La de la otra cuadra', 'qualification' => 0, 'state' => 1, 'type' => $tipo,
    ], 'busines_id');

    $producto = DB::table('products')->insertGetId([
        'name' => 'Arroz', 'state' => 1,
    ], 'products_id');

    DB::table('products_business')->insert([
        'busines_id' => $negocio, 'products_id' => $producto,
        'price' => 4800, 'amount' => 20, 'sale_unit' => 'unidad',
    ]);

    $pedido = DB::table('orderssales')->insertGetId([
        'busines_id' => $negocio, 'total' => 33600, 'subtotal' => 33600,
        'domicilio' => 0, 'state' => 1, 'sale_date' => now(),
    ], 'orderSales_id');
    DB::table('orderssales_detail')->insert([
        'orderSales_id' => $pedido, 'product_id' => $producto, 'amount' => 7, 'unit_price' => 4800,
    ]);

    $p = Business::with('products')->find($negocio)->products->first();

    return ['user' => $user, 'negocio' => (int) $negocio, 'producto' => $p];
}

it('las tres formas del catalogo tapan el precio sin afiliacion', function () {
    $e = productoDeUnaTiendaAjena();
    $req = Request::create('/v1/businesses/index', 'GET');
    $p = $e['producto'];
    $uid = $e['user']->user_id;

    // `afiliado = false`, que es la situacion de quien no tiene relacion.
    expect((new ProductoDelNegocioResource($p, false, $uid))->toArray($req)['price'])->toBe(0);
    expect((new ProductoDestacadoResource($p, false, $uid))->toArray($req)['price'])->toBe(0);

    // Y con afiliacion, el precio SI viaja: sin esto la prueba pasaria con un
    // Resource que devolviera 0 siempre, que no es la regla.
    expect((float) (new ProductoDelNegocioResource($p, true, $uid))->toArray($req)['price'])
        ->toBe(4800.0);
});

function favoritosDe(array $e): array
{
    DB::table('business_user_favorites')->insert(['user_id' => $e['user']->user_id, 'busines_id' => $e['negocio']]);

    return test()->postJson('/v1/favorites/index', ['user_id' => $e['user']->user_id])
        ->assertOk()->json('favorites.0.products.0');
}

it('favoritos tapa el precio a quien no esta afiliado, como el catalogo', function () {
    $e = productoDeUnaTiendaAjena();

    expect(favoritosDe($e)['price'])->toBe(0);
});

it('favoritos le muestra el precio al afiliado de esa tienda', function () {
    $e = productoDeUnaTiendaAjena();
    DB::table('business_user_affiliations')->insert(['user_id' => $e['user']->user_id, 'busines_id' => $e['negocio']]);

    expect((float) favoritosDe($e)['price'])->toBe(4800.0);
});

it('los mas vendidos de una tienda ajena contestan 403 sin datos', function () {
    $e = productoDeUnaTiendaAjena();

    test()->postJson('/v1/product/topProductsBusiness', ['business_id' => $e['negocio']])
        ->assertForbidden()
        ->assertJsonPath('message', 'Ese negocio no es tuyo.')
        ->assertJsonMissingPath('products');
});

it('los mas vendidos los lee su dueño con la misma respuesta de siempre', function () {
    $e = productoDeUnaTiendaAjena();
    Rol::firstOrCreate(['rol_id' => 2], ['name' => 'tendero', 'guard_name' => 'web']);
    $dueno = User::factory()->create(['rol' => 2]);
    $ownerId = DB::table('owner')->insertGetId(['user_id' => $dueno->user_id, 'state' => 1], 'owner_id');
    DB::table('owner_busines')->insert(['owner_id' => $ownerId, 'busines_id' => $e['negocio'], 'state' => 1]);
    Sanctum::actingAs($dueno);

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
    $e = productoDeUnaTiendaAjena();
    Rol::firstOrCreate(['rol_id' => 4], ['name' => 'admin', 'guard_name' => 'web']);
    Sanctum::actingAs(User::factory()->create(['rol' => 4]));

    test()->postJson('/v1/product/topProductsBusiness', ['business_id' => $e['negocio']])
        ->assertOk()
        ->assertJsonPath('products.0.total_ordered', 7);
});
