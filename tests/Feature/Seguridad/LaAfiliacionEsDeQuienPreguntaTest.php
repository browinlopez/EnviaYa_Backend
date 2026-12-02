<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Business;
use App\Models\Product\Category;
use App\Models\Product\ProductBusiness;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// La afiliación salía del `user_id` del cuerpo: con el id de un afiliado se veían sus precios.

function tiendaConPrecioYAfiliado(): array
{
    Rol::firstOrCreate(['rol_id' => 1], ['name' => 'comprador', 'guard_name' => 'web']);

    $negocio = (int) DB::table('business')->insertGetId([
        'name' => 'Tienda con precios', 'qualification' => 5, 'state' => 1,
    ], 'busines_id');
    $producto = (int) DB::table('products')->insertGetId(['name' => 'Arroz', 'state' => 1], 'products_id');
    DB::table('products_business')->insert([
        'busines_id' => $negocio, 'products_id' => $producto, 'price' => 9500, 'amount' => 10,
    ]);

    $afiliado = User::factory()->create(['rol' => 1]);
    DB::table('business_user_affiliations')->insert([
        'user_id' => $afiliado->user_id, 'busines_id' => $negocio,
    ]);

    return [$negocio, $afiliado, User::factory()->create(['rol' => 1])];
}

it('la ficha no da precios de afiliado a quien manda el id de otro', function () {
    [$negocio, $afiliado, $intruso] = tiendaConPrecioYAfiliado();
    Sanctum::actingAs($intruso);

    $this->postJson('/v1/businesses/show', ['busines_id' => $negocio, 'user_id' => $afiliado->user_id])
        ->assertOk()
        ->assertJsonPath('is_affiliated', false)
        ->assertJsonPath('products.0.price', '0.00');
});

it('los listados tampoco', function () {
    [$negocio, $afiliado, $intruso] = tiendaConPrecioYAfiliado();
    Sanctum::actingAs($intruso);

    foreach (['/v1/businesses/top-businesses', '/v1/businesses/index'] as $ruta) {
        $r = $this->getJson("{$ruta}?user_id={$afiliado->user_id}")->assertOk();

        expect($r->json('user_authenticated'))->toBeFalse();
        expect($r->json('businesses.0.is_affiliated'))->toBeFalse();
        expect((float) $r->json('businesses.0.products.0.price'))->toBe(0.0);
    }
});

it('sin sesión nadie está afiliado, aunque mande un id', function () {
    [, $afiliado] = tiendaConPrecioYAfiliado();

    $r = $this->getJson("/v1/top-businesses-free?user_id={$afiliado->user_id}")->assertOk();

    expect($r->json('user_authenticated'))->toBeFalse();
    expect((float) $r->json('businesses.0.products.0.price'))->toBe(0.0);
});

it('el afiliado sigue viendo sus precios', function () {
    [$negocio, $afiliado] = tiendaConPrecioYAfiliado();
    Sanctum::actingAs($afiliado);

    $this->postJson('/v1/businesses/show', ['busines_id' => $negocio, 'user_id' => $afiliado->user_id])
        ->assertOk()
        ->assertJsonPath('is_affiliated', true)
        ->assertJsonPath('products.0.price', '9500.00');

    $r = $this->getJson("/v1/businesses/top-businesses?user_id={$afiliado->user_id}")->assertOk();
    expect($r->json('user_authenticated'))->toBeTrue();
    expect((float) $r->json('businesses.0.products.0.price'))->toBe(9500.0);
});

it('un fallo al crear producto no devuelve el mensaje interno', function () {
    tiposDeNegocioReales();
    $negocio = Business::forceCreate(['name' => 'Negocio', 'type' => 1, 'qualification' => 0]);
    $categoria = Category::forceCreate(['name' => 'Granos', 'state' => 1, 'business_category_id' => 1]);
    DB::table('category_category_business')->insert([
        'category_id' => $categoria->category_id, 'business_category_id' => 1,
    ]);
    $dueno = User::factory()->create();
    $ownerId = DB::table('owner')->insertGetId(['user_id' => $dueno->user_id, 'state' => 1], 'owner_id');
    DB::table('owner_busines')->insert(['owner_id' => $ownerId, 'busines_id' => $negocio->busines_id, 'state' => 1]);
    Sanctum::actingAs($dueno);
    ProductBusiness::creating(fn () => throw new RuntimeException('SQLSTATE[42S02] tabla secreta'));

    $r = $this->postJson('/v1/product/create', [
        'name' => 'Arroz', 'category_id' => $categoria->category_id, 'price' => 1000,
        'amount' => 1, 'business_id' => $negocio->busines_id,
    ]);

    expect($r->status())->toBe(500);
    expect($r->getContent())->not->toContain('SQLSTATE')->not->toContain('tabla secreta');
    expect(DB::table('products')->where('name', 'Arroz')->count())->toBe(0);
});

it('no se borra una categoría que usa la oferta de una tienda', function () {
    Rol::firstOrCreate(['rol_id' => 4], ['name' => 'admin', 'guard_name' => 'web']);
    Sanctum::actingAs(User::factory()->create([
        'rol' => 4,
        'area_id' => Area::where('code', 'sistema')->firstOrFail()->id,
        'access_level' => Area::NIVEL_GESTOR,
    ]));
    $categoria = (int) DB::table('category')->insertGetId(['name' => 'Aseo', 'state' => 1], 'category_id');
    $negocio = (int) DB::table('business')->insertGetId(['name' => 'T', 'qualification' => 0, 'state' => 1], 'busines_id');
    $producto = (int) DB::table('products')->insertGetId(['name' => 'Jabón', 'state' => 1], 'products_id');
    DB::table('products_business')->insert([
        'busines_id' => $negocio, 'products_id' => $producto, 'price' => 1, 'amount' => 1,
        'category_id' => $categoria,
    ]);

    $r = $this->deleteJson('/v1/admin/categories', ['scope' => 'product', 'id' => $categoria]);

    expect($r->status())->toBe(422);
    expect($r->json('message'))->toContain('oferta');
    expect(DB::table('category')->where('category_id', $categoria)->exists())->toBeTrue();
});
