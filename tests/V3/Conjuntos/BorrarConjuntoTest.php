<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

function conjuntoVacio(): int
{
    return (int) DB::table('residential_complexes')->insertGetId([
        'name' => 'Vacío '.Str::random(6), 'address' => 'Calle 1', 'towers_count' => 1, 'apartments_per_tower' => 1,
    ]);
}

function borrarConjunto(int $id)
{
    Sanctum::actingAs(Personas::con(4));

    return test()->deleteJson("/v1/admin/complexes/{$id}");
}

it('un conjunto sin nada detrás se borra; uno que no existe da 404', function () {
    $id = conjuntoVacio();

    borrarConjunto($id)->assertOk();
    expect(DB::table('residential_complexes')->where('id', $id)->exists())->toBeFalse();

    borrarConjunto(999999999)->assertNotFound();
});

it('con personal a cargo de su portería no se borra', function () {
    $c = Conjunto::armar();

    expect(borrarConjunto($c->id)->assertStatus(422)->json('message'))->toContain('portería');
    expect(DB::table('residential_complexes')->where('id', $c->id)->exists())->toBeTrue()
        ->and(DB::table('complex_staff')->where('complex_id', $c->id)->count())->toBe(2);
});

it('con entradas registradas tampoco: son la constancia de quién entró', function () {
    $id = conjuntoVacio();
    DB::table('complex_entries')->insert(['complex_id' => $id, 'kind' => 'visitor', 'method' => 'manual', 'visitor_name' => 'Ana']);

    expect(borrarConjunto($id)->assertStatus(422)->json('message'))->toContain('entrada');
    expect(DB::table('complex_entries')->where('complex_id', $id)->count())->toBe(1);
});

it('con residentes vinculados sigue sin borrarse', function () {
    $c = Conjunto::armar();
    $c->vecino('2', '201');
    DB::table('complex_staff')->where('complex_id', $c->id)->update(['is_active' => false]);

    expect(borrarConjunto($c->id)->assertStatus(422)->json('message'))->toContain('vinculados');
    expect(DB::table('residential_complexes')->where('id', $c->id)->exists())->toBeTrue();
});
