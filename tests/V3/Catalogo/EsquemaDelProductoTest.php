<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

// Cada oficio pide lo suyo al dar de alta, y un campo de otro oficio se rechaza en vez de colarse.
function tiendaDelTipo(int $tipo): array
{
    [$dueno, $negocio] = Tiendas::conDueno(['type' => $tipo]);
    Sanctum::actingAs($dueno);

    return [$negocio, Surtido::categoria('Propia V3', $tipo)];
}

function altaDeProducto(array $negocioYCategoria, array $datos): TestResponse
{
    [$negocio, $categoria] = $negocioYCategoria;

    return test()->postJson('/v1/product/create', $datos + [
        'category_id' => $categoria->id, 'price' => 5000, 'amount' => 10, 'business_id' => $negocio->id,
    ]);
}

function filaDeFarmacia(string $nombre): ?object
{
    return DB::table('pharmacy_products as f')->join('products as p', 'p.id', '=', 'f.product_id')
        ->where('p.name', $nombre)->first(['f.*']);
}

it('farmacia NO exige principio activo ni dosis: una droguería vende más que medicinas', function () {
    altaDeProducto(tiendaDelTipo(2), ['name' => 'Pañales etapa 3 x 40 V3'])->assertCreated();
});

it('farmacia guarda lo suyo: registro INVIMA y dosis aparte, contenido y envase en el producto', function () {
    altaDeProducto(tiendaDelTipo(2), [
        'name' => 'Acetaminofén 500 mg V3', 'dosage' => '500 mg', 'presentation' => 'Caja',
        'content' => '10 tabletas', 'registro_invima' => 'INVIMA 2019M-0012345', 'requiere_formula' => false,
    ])->assertCreated();

    $producto = DB::table('products')->where('name', 'Acetaminofén 500 mg V3')->first();
    $fila = filaDeFarmacia('Acetaminofén 500 mg V3');
    expect($producto->content)->toBe('10 tabletas')->and($producto->presentation)->toBe('Caja')
        ->and($fila->invima_registration)->toBe('INVIMA 2019M-0012345')
        ->and($fila->dosage)->toBe('500 mg')->and($fila->requires_prescription)->toBeFalse();
});

it('lo que requiere fórmula queda marcado', function () {
    altaDeProducto(tiendaDelTipo(2), ['name' => 'Amoxicilina 500 mg V3', 'requiere_formula' => true])->assertCreated();

    expect(filaDeFarmacia('Amoxicilina 500 mg V3')->requires_prescription)->toBeTrue();
});

it('sin decir nada, NO requiere fórmula', function () {
    // Algún dato de farmacia hace falta para que exista la fila; sin ninguno no se escribe.
    altaDeProducto(tiendaDelTipo(2), ['name' => 'Gasa estéril V3', 'dosage' => 'n/a'])->assertCreated();

    expect(filaDeFarmacia('Gasa estéril V3')->requires_prescription)->toBeFalse();
});

it('crea el producto de farmacia con principio activo y dosis', function () {
    altaDeProducto(tiendaDelTipo(2), [
        'name' => 'Acetaminofén V3', 'active_ingredient' => 'Paracetamol', 'dosage' => '500mg',
    ])->assertCreated();

    expect(filaDeFarmacia('Acetaminofén V3'))->active_ingredient->toBe('Paracetamol')->dosage->toBe('500mg');
});

it('rechaza campos de otro tipo de negocio y no crea nada', function () {
    altaDeProducto(tiendaDelTipo(2), [
        'name' => 'Con repuesto V3', 'active_ingredient' => 'Paracetamol', 'oem_code' => 'GM-12345',
    ])->assertUnprocessable()->assertJsonValidationErrors('oem_code');

    expect(DB::table('products')->where('name', 'Con repuesto V3')->exists())->toBeFalse();
});

it('rechaza una categoría de otro tipo de negocio', function () {
    [$negocio] = tiendaDelTipo(2);
    $deTienda = Surtido::categoria('Abarrotes V3', 1);

    altaDeProducto([$negocio, $deTienda], ['name' => 'Mal categorizado V3'])
        ->assertUnprocessable()->assertJsonValidationErrors('category_id');
});

it('una categoría ligada a varios tipos sirve en cualquiera de ellos', function () {
    $categoria = Surtido::categoria('Cuidado personal V3', 2);
    DB::table('category_business_categories')->insert(['category_id' => $categoria->id, 'business_category_id' => 1]);
    [$dueno, $tienda] = Tiendas::conDueno(['type' => 1]);
    Sanctum::actingAs($dueno);

    altaDeProducto([$tienda, $categoria], ['name' => 'Alcohol antiséptico V3'])->assertCreated();
});

it('la tienda crea como antes, con la marca en el producto y sin fila de nulos de tipo', function () {
    $antes = DB::table('grocery_products')->count();

    altaDeProducto(tiendaDelTipo(1), ['name' => 'Arroz Diana V3', 'brand' => 'Diana'])->assertCreated();

    expect(DB::table('products')->where('name', 'Arroz Diana V3')->value('brand'))->toBe('Diana')
        ->and(DB::table('grocery_products')->count())->toBe($antes);
});

it('el esquema devuelve los campos del tipo y los comunes aparte', function () {
    [$negocio, $categoria] = tiendaDelTipo(3);

    $r = $this->getJson("/v1/product/schema?business_id={$negocio->id}")->assertOk()
        ->assertJsonPath('business_type', 3)->assertJsonPath('type_name', 'restaurant');

    expect(collect($r->json('categories'))->pluck('category_id'))->toContain((int) $categoria->id)
        ->and(collect($r->json('fields'))->pluck('name'))
        ->toContain('minutos_preparacion', 'acompanamientos', 'is_vegan', 'allergens')
        ->not->toContain('food_type')->not->toContain('active_ingredient')
        ->and(collect($r->json('common'))->pluck('name'))->toContain('content', 'presentation', 'requiere_frio');
});
