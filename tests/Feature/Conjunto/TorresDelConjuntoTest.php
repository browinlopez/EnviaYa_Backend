<?php

use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Rol::firstOrCreate(['rol_id' => 1], ['name' => 'comprador', 'guard_name' => 'web']));

// La app mostraba torres 1-4 aunque el conjunto tuviera otras: aquí salen los códigos de verdad.
function conjuntoConTorres(array $datos = []): int
{
    return DB::table('residential_complexes')->insertGetId(array_merge([
        'name' => 'Conjunto Los Almendros', 'address' => 'Calle 84', 'state' => 1,
        'people_count' => 0, 'towers_count' => 4, 'apartments_per_tower' => 20,
    ], $datos), 'complex_id');
}

function vivienda(int $conjunto, ?string $torre, ?string $apto, int $estado = 1): void
{
    $u = User::factory()->create(['rol' => 1]);
    DB::table('user_address')->insert([
        'user_id' => $u->user_id, 'address' => 'Dir', 'state' => $estado,
        'complex_id' => $conjunto, 'tower' => $torre, 'apartment' => $apto,
    ]);
}

test('sin sesión no se leen las torres de un conjunto', function () {
    $this->getJson('/v1/complexes/'.conjuntoConTorres().'/towers')->assertUnauthorized();
});

test('torres con letra: salen sus códigos y no los números declarados', function () {
    $id = conjuntoConTorres();
    vivienda($id, 'Torre A', 'Apto 502');
    vivienda($id, 'torre a', '101');
    vivienda($id, 'B', '201');
    vivienda($id, 'C', '301', 0);
    Sanctum::actingAs(User::factory()->create(['rol' => 1]));

    $this->getJson("/v1/complexes/{$id}/towers")
        ->assertOk()
        ->assertExactJson(['status' => true, 'message' => 'Torres y apartamentos del conjunto', 'data' => [
            'complex_id' => $id, 'towers_count' => 4, 'apartments_per_tower' => 20,
            'towers' => [['code' => 'A', 'units' => ['101', '502']], ['code' => 'B', 'units' => ['201']]],
        ]]);
});

test('torres numeradas: las declaradas completan las que faltan, en orden natural', function () {
    $id = conjuntoConTorres(['towers_count' => 3]);
    vivienda($id, 'T-02', '0101');
    vivienda($id, '10', '1001');
    Sanctum::actingAs(User::factory()->create(['rol' => 1]));

    $torres = $this->getJson("/v1/complexes/{$id}/towers")->assertOk()->json('data.towers');

    expect(array_column($torres, 'code'))->toBe(['1', '2', '3', '10'])
        ->and($torres[1]['units'])->toBe(['101']);
});

test('un conjunto sin catálogo responde la lista vacía y la app deja escribir', function () {
    $id = conjuntoConTorres(['towers_count' => null]);
    Sanctum::actingAs(User::factory()->create(['rol' => 1]));

    $this->getJson("/v1/complexes/{$id}/towers")->assertOk()->assertJsonPath('data.towers', []);
});

test('no dice nada de quién vive ni de conjuntos inactivos', function () {
    $id = conjuntoConTorres();
    vivienda($id, 'A', '101');
    Sanctum::actingAs(User::factory()->create(['rol' => 1]));

    $cuerpo = json_encode($this->getJson("/v1/complexes/{$id}/towers")->json());
    expect($cuerpo)->not->toContain('user_id')->not->toContain('address_id');

    $apagado = conjuntoConTorres(['state' => 0]);
    $this->getJson("/v1/complexes/{$apagado}/towers")->assertNotFound();
    $this->getJson('/v1/complexes/999999/towers')->assertNotFound();
});
