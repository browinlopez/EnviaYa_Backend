<?php

declare(strict_types=1);

use App\Http\Resources\Negocio\CategoriaDeNegocioResource;
use App\Models\Business\CategoryBusiness;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// La ruta indexFree no pide sesión: una columna nueva se publicaría a cualquiera sin cuenta.
function unosTiposDeNegocioPublicos(): int
{
    $antes = CategoryBusiness::query()->count();

    foreach ([['Tienda', 'Abarrotes del barrio'], ['Droguería', 'Medicamentos']] as [$n, $d]) {
        CategoryBusiness::create(['name' => $n, 'description' => $d, 'image' => 'x.png']);
    }

    return $antes + 2;
}

it('una columna nueva NO se publica, ni a quien no tiene cuenta', function () {
    $tipo = new CategoryBusiness;
    $tipo->setRawAttributes([
        'id' => 1,
        'name' => 'Tienda',
        'description' => 'Abarrotes del barrio',
        'image' => 'tienda.png',
        'comision_por_tipo' => '0.08',
    ], true);

    $publicado = (new CategoriaDeNegocioResource($tipo))->resolve();

    expect($publicado)->not->toHaveKey('comision_por_tipo');
    expect($publicado)->toHaveKey('name', 'Tienda');

    // Control: el crudo sí la saca; sin esto un Resource vacío pasaría la de arriba.
    expect($tipo->toArray())->toHaveKey('comision_por_tipo');
});

it('la ruta publica sigue devolviendo la lista, con sus seis claves', function () {
    $total = unosTiposDeNegocioPublicos();

    // Sin sesión a propósito: la app la llama antes de que nadie entre.
    $r = $this->getJson('/v1/categories-business/indexFree');

    $r->assertStatus(200);

    $cuerpo = $r->json();

    expect($cuerpo)->toHaveCount($total);
    expect(array_keys($cuerpo[0]))
        ->toBe(['id', 'name', 'description', 'image', 'created_at', 'updated_at']);
    expect(array_column($cuerpo, 'name'))->toContain('Tienda', 'Droguería');
});

it('las dos rutas devuelven lo MISMO, y por eso una de las dos sobra', function () {
    unosTiposDeNegocioPublicos();

    $publica = $this->getJson('/v1/categories-business/indexFree')->json();

    Sanctum::actingAs(Personas::con(1));

    $conSesion = $this->getJson('/v1/categories-business/index')->json();

    // Fijado para que nadie arregle una sola y las deje diciendo cosas distintas.
    expect($conSesion)->toEqual($publica);
});
