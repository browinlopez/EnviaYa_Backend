<?php

use App\Models\Product\Category;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

// Sin el tipo de negocio la lista de categorías no significa nada: no es un filtro opcional.
test('el listado libre de categorias exige el tipo de negocio', function () {
    Sanctum::actingAs(Personas::con(1));

    $this->getJson('/v1/categories-free')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['type']);

    $this->getJson('/v1/categories-free?type=999999')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['type']);
});

test('corregir y borrar una categoria exigen una que exista', function () {
    Sanctum::actingAs(Personas::con(4));

    $this->putJson('/v1/categories/update', ['category_id' => 999999])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['category_id']);

    $this->deleteJson('/v1/categories/delete', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['category_id']);
});

test('corregir una categoria que si existe no da error de validacion', function () {
    Sanctum::actingAs(Personas::con(4));

    $id = Category::create(['name' => 'Lácteos de la prueba', 'state' => 1])->id;

    $this->putJson('/v1/categories/update', [
        'category_id' => $id, 'name' => 'Lácteos y huevos',
    ])->assertJsonMissingPath('errors.category_id');
});

test('la foto del conjunto tiene que ser una imagen', function () {
    Storage::fake('public');

    Sanctum::actingAs(Conjunto::armar()->dueno);

    $this->postJson('/v1/conjunto/perfil/foto', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['file']);

    $this->postJson('/v1/conjunto/perfil/foto', [
        'file' => UploadedFile::fake()->create('documento.pdf', 10),
    ])->assertStatus(422)->assertJsonValidationErrors(['file']);
});

// O se nombra el pedido o se dan los dos puntos; el regex frena comas mal puestas.
test('la ruta se pide con un pedido o con dos coordenadas, no con nada', function () {
    Sanctum::actingAs(Personas::con(3));

    $this->getJson('/v1/rutas')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['origen', 'destino']);
});

test('unas coordenadas mal escritas se rechazan en vez de dar una ruta absurda', function () {
    Sanctum::actingAs(Personas::con(3));

    $this->getJson('/v1/rutas?origen=por%20ahi&destino=10.98,-74.79')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['origen']);
});
