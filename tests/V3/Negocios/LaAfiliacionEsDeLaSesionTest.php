<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Models\Product\ProductBusiness;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// La afiliación salía del `user_id` del cuerpo: con el id de un afiliado se veían sus precios.

it('un user_id ajeno no da precios de afiliado ni en la ficha ni en los listados', function () {
    $negocio = Tiendas::crear(['name' => 'Afiliación V3']);
    Surtido::oferta($negocio, 9500, 3);
    $afiliado = Personas::con(1);
    BusinessUserAffiliation::create(['user_id' => $afiliado->getKey(), 'busines_id' => $negocio->getKey()]);

    Sanctum::actingAs(Personas::con(1));
    $this->postJson('/v1/businesses/show', ['busines_id' => $negocio->id, 'user_id' => $afiliado->getKey()])
        ->assertOk()->assertJsonPath('is_affiliated', false)->assertJsonPath('products.0.price', '0.00');

    foreach (['/v1/businesses/index', '/v1/businesses/top-businesses'] as $ruta) {
        $r = $this->getJson("{$ruta}?user_id={$afiliado->getKey()}")->assertOk();
        $fila = collect($r->json('businesses'))->firstWhere('business_id', (int) $negocio->id);
        // Cuenta la sesión (la app ya no manda user_id), y quien pregunta no es el afiliado.
        expect($r->json('user_authenticated'))->toBeTrue()
            ->and($fila['is_affiliated'])->toBeFalse()->and((float) $fila['products'][0]['price'])->toBe(0.0);
    }

    Sanctum::actingAs($afiliado);
    $this->postJson('/v1/businesses/show', ['busines_id' => $negocio->id, 'user_id' => $afiliado->getKey()])
        ->assertOk()->assertJsonPath('is_affiliated', true)->assertJsonPath('products.0.price', '9500.00');
});

it('sin sesión nadie está afiliado, aunque mande un id', function () {
    $negocio = Tiendas::crear(['name' => 'Afiliación libre V3']);
    Surtido::oferta($negocio, 9500, 3);
    $afiliado = Personas::con(1);
    BusinessUserAffiliation::create(['user_id' => $afiliado->getKey(), 'busines_id' => $negocio->getKey()]);

    $r = $this->getJson("/v1/top-businesses-free?user_id={$afiliado->getKey()}")->assertOk();
    $fila = collect($r->json('businesses'))->firstWhere('business_id', (int) $negocio->id);

    expect($r->json('user_authenticated'))->toBeFalse()
        ->and($fila)->not->toBeNull()->and((float) $fila['products'][0]['price'])->toBe(0.0);
});

it('un fallo al crear producto no devuelve el mensaje interno', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $categoria = Surtido::categoria();
    ProductBusiness::creating(fn () => throw new RuntimeException('SQLSTATE[42P01] tabla secreta'));

    Sanctum::actingAs($dueno);
    $r = $this->postJson('/v1/product/create', [
        'name' => 'Fallido V3', 'category_id' => $categoria->id, 'price' => 1000, 'amount' => 1,
        'business_id' => $negocio->id,
    ]);

    expect($r->status())->toBe(500)
        ->and($r->getContent())->not->toContain('SQLSTATE')->not->toContain('tabla secreta');
});

it('no se borra una categoría que usa la oferta de una tienda', function () {
    $categoria = Surtido::categoria('Reclasificada V3');
    Surtido::oferta(Tiendas::crear(), 1000, 1, ['category_id' => $categoria->id]);

    Sanctum::actingAs(Personas::con(4));
    $this->deleteJson('/v1/admin/categories', ['scope' => 'product', 'id' => $categoria->id])
        ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'oferta'));

    expect(DB::table('categories')->where('id', $categoria->id)->exists())->toBeTrue();
});
