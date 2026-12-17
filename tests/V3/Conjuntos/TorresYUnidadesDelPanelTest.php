<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

function centralDeConjuntos(): void
{
    Sanctum::actingAs(Personas::con(4));
}

it('lista torres y apartamentos con sus residentes, en orden natural', function () {
    $c = Conjunto::armar();
    $c->vecino('2', '201');
    $c->vecino('2', '1001', confirmado: false);
    centralDeConjuntos();

    $torre = collect($this->getJson("/v1/admin/complexes/{$c->id}/units")->assertOk()->json('towers'))
        ->firstWhere('code', '2');

    expect(collect($torre['units'])->pluck('unit_code')->all())->toBe(['201', '1001'])
        ->and($torre['units'][0]['residentes'])->toBe(1)
        ->and($torre['units'][1]['pendientes'])->toBe(1);
});

it('crea una torre con el código normalizado y no la duplica', function () {
    $c = Conjunto::armar();
    centralDeConjuntos();

    $this->postJson("/v1/admin/complexes/{$c->id}/towers", ['code' => 'Torre 7', 'name' => 'Torre 7'])
        ->assertCreated();
    expect(DB::table('complex_towers')->where('complex_id', $c->id)->where('code', '7')->exists())->toBeTrue();

    $this->postJson("/v1/admin/complexes/{$c->id}/towers", ['code' => 't7'])
        ->assertStatus(422)->assertJsonValidationErrors(['code']);
});

it('agrega apartamentos en lote y dice cuáles ya existían', function () {
    $c = Conjunto::armar();
    $c->vecino('3', '301');
    $torre = (int) DB::table('complex_towers')->where('complex_id', $c->id)->where('code', '3')->value('id');
    centralDeConjuntos();

    $r = $this->postJson("/v1/admin/complex-towers/{$torre}/units", ['codes' => ['301', 'Apto 302', '303', '303']])
        ->assertCreated();

    expect($r->json('creados'))->toBe(2)
        ->and($r->json('ya_existian'))->toBe(['301'])
        ->and(DB::table('complex_units')->where('tower_id', $torre)->count())->toBe(3);
});

it('renombra un apartamento sin tocar a quien vive ahí', function () {
    $c = Conjunto::armar();
    $vecino = $c->vecino('4', '41');
    $unidad = (int) DB::table('complex_unit_memberships')->where('user_id', $vecino->getKey())->value('complex_unit_id');
    centralDeConjuntos();

    $this->putJson("/v1/admin/complex-units/{$unidad}", ['unit_code' => '401'])->assertOk();

    expect(DB::table('complex_units')->where('id', $unidad)->value('unit_code'))->toBe('401')
        ->and(Conjunto::residencias($vecino))->not->toBeEmpty();
});

it('no deja apagar una torre ni un apartamento con residentes', function () {
    $c = Conjunto::armar();
    $vecino = $c->vecino('5', '501');
    $unidad = (int) DB::table('complex_unit_memberships')->where('user_id', $vecino->getKey())->value('complex_unit_id');
    $torre = (int) DB::table('complex_units')->where('id', $unidad)->value('tower_id');
    centralDeConjuntos();

    $this->putJson("/v1/admin/complex-units/{$unidad}", ['is_active' => false])->assertStatus(422);
    $this->putJson("/v1/admin/complex-towers/{$torre}", ['is_active' => false])->assertStatus(422);

    $vacia = (int) DB::table('complex_units')->insertGetId(['complex_id' => $c->id, 'tower_id' => $torre, 'unit_code' => '599']);
    $this->putJson("/v1/admin/complex-units/{$vacia}", ['is_active' => false])->assertOk();
    expect((bool) DB::table('complex_units')->where('id', $vacia)->value('is_active'))->toBeFalse();
});

it('quien no gestiona conjuntos no los cambia', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs(Personas::con(1));

    $this->postJson("/v1/admin/complexes/{$c->id}/towers", ['code' => '9'])->assertForbidden();
});
