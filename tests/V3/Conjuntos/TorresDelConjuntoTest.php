<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

// La app mostraba torres 1-4 aunque el conjunto tuviera otras: aquí salen los códigos de verdad.
it('sin sesión no se leen las torres de un conjunto', function () {
    $this->getJson('/v1/complexes/'.Conjunto::armar()->id.'/towers')->assertUnauthorized();
});

it('torres con letra: salen sus códigos y no los números declarados', function () {
    $c = Conjunto::armar(['towers_count' => 4]);
    $c->vecino('Torre A', 'Apto 502');
    $c->vecino('torre a', '101');
    $c->vecino('B', '201');
    DB::table('complex_towers')->insert(['complex_id' => $c->id, 'code' => 'C', 'is_active' => false]);
    Sanctum::actingAs(Personas::con(1));

    $this->getJson("/v1/complexes/{$c->id}/towers")
        ->assertOk()
        ->assertJsonPath('data.complex_id', $c->id)
        ->assertJsonPath('data.towers_count', 4)
        ->assertJsonPath('data.apartments_per_tower', 20)
        ->assertJsonPath('data.towers', [
            ['code' => 'A', 'name' => 'Torre A', 'units' => ['101', '502']],
            ['code' => 'B', 'name' => 'B', 'units' => ['201']],
        ]);
});

it('torres numeradas: las declaradas completan las que faltan, en orden natural', function () {
    $c = Conjunto::armar(['towers_count' => 3]);
    $c->vecino('T-02', '0101');
    $c->vecino('10', '1001');
    Sanctum::actingAs(Personas::con(1));

    $torres = $this->getJson("/v1/complexes/{$c->id}/towers")->assertOk()->json('data.towers');

    expect(array_column($torres, 'code'))->toBe(['1', '2', '3', '10'])
        ->and($torres[1]['units'])->toBe(['101']);
});

it('un conjunto sin catálogo responde la lista vacía y la app deja escribir', function () {
    $c = Conjunto::armar(['towers_count' => null]);
    Sanctum::actingAs(Personas::con(1));

    $this->getJson("/v1/complexes/{$c->id}/towers")->assertOk()->assertJsonPath('data.towers', []);
});

it('no dice nada de quién vive ni de conjuntos inactivos', function () {
    $c = Conjunto::armar();
    $c->vecino('A', '101');
    Sanctum::actingAs(Personas::con(1));

    $cuerpo = (string) json_encode($this->getJson("/v1/complexes/{$c->id}/towers")->json());
    expect($cuerpo)->not->toContain('user_id')->not->toContain('membership');

    $apagado = Conjunto::armar(['status' => 0]);
    $this->getJson("/v1/complexes/{$apagado->id}/towers")->assertNotFound();
    $this->getJson('/v1/complexes/999999/towers')->assertNotFound();
});

it('el registro lee las torres sin sesión por la ruta pública, con el mismo catálogo', function () {
    $c = Conjunto::armar();
    $c->vecino('A', '101');

    $cuerpo = $this->getJson("/v1/complexes-free/{$c->id}/towers")
        ->assertOk()
        ->assertJsonPath('data.towers.0', ['code' => 'A', 'name' => 'A', 'units' => ['101']])
        ->json();
    expect((string) json_encode($cuerpo))->not->toContain('user_id')->not->toContain('membership');

    $this->getJson('/v1/complexes-free/'.Conjunto::armar(['status' => 0])->id.'/towers')->assertNotFound();
});

it('la torre «Administración» sale con su nombre y el registro la enlaza sin duplicarla', function () {
    $c = Conjunto::armar(['towers_count' => 2]);
    $c->vecino('1', '101');
    $torre = DB::table('complex_towers')->insertGetId(['complex_id' => $c->id, 'code' => 'ADMINISTRACION', 'name' => 'Administración']);
    foreach (['1', '2', '3'] as $u) {
        DB::table('complex_units')->insert(['complex_id' => $c->id, 'tower_id' => $torre, 'unit_code' => $u]);
    }

    $torres = $this->getJson("/v1/complexes-free/{$c->id}/towers")->assertOk()->json('data.towers');
    expect($torres)->toContain(['code' => 'ADMINISTRACION', 'name' => 'Administración', 'units' => ['1', '2', '3']]);

    $this->postJson('/v1/register', [
        'name' => 'Vecina Admin', 'email' => 'v3-registro-admin@vecipaya.test', 'password' => 'clave-larga-1',
        'belongs_to_complex' => true, 'complex_id' => $c->id, 'tower' => 'Administración', 'apartment' => '1',
        'consentimiento' => true,
    ])->assertSuccessful();

    $vecina = User::where('email', 'v3-registro-admin@vecipaya.test')->firstOrFail();
    expect(Conjunto::residencias($vecina)[0])->toMatchArray(['torre' => 'ADMINISTRACION', 'apto' => '1'])
        ->and(DB::table('complex_towers')->where('complex_id', $c->id)->count())->toBe(2);
});
