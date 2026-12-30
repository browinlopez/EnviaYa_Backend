<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\User\UserAddress;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

it('ADR-008 §1: el registro con torre y apartamento abre la residencia', function () {
    $c = Conjunto::armar();

    $this->postJson('/v1/register', [
        'name' => 'Vecina Nueva', 'email' => 'v3-registro-conjunto@pruebas.vecipaya.com', 'password' => 'clave-larga-1',
        'belongs_to_complex' => true, 'complex_id' => $c->id, 'tower' => 'Torre 2', 'apartment' => 'apto 502',
        'consentimiento' => true,
    ])->assertSuccessful();

    $vecina = User::where('email', 'v3-registro-conjunto@pruebas.vecipaya.com')->firstOrFail();
    expect(Conjunto::residencias($vecina))->toHaveCount(1)
        ->and(Conjunto::residencias($vecina)[0])->toMatchArray(['torre' => '2', 'apto' => '502'])
        ->and(DB::table('complex_unit_memberships')->where('user_id', $vecina->getKey())->value('role'))->toBe('resident');
});

it('ADR-008 §1: la dirección abre la residencia, la mudanza la cierra y abre otra, y borrarla la cierra', function () {
    $c = Conjunto::armar();
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);

    $primera = $this->postJson('/v1/users/addresses/add', [
        'user_id' => $vecino->getKey(), 'address' => 'Calle 80 # 10-20', 'complex_id' => $c->id,
        'tower' => 'T1', 'apartment' => '101', 'latitude' => 4.65, 'longitude' => -74.05,
    ])->assertCreated()->json('address_id');
    expect(Conjunto::residencias($vecino))->toHaveCount(1);

    // Se muda: agrega la nueva y retira la vieja; mientras tanto vive en una sola.
    $this->postJson('/v1/users/addresses/add', [
        'user_id' => $vecino->getKey(), 'address' => 'Calle 80 # 10-20', 'complex_id' => $c->id,
        'tower' => 'Torre 3', 'apartment' => '304', 'latitude' => 4.65, 'longitude' => -74.05,
    ])->assertCreated();
    expect(array_column(Conjunto::residencias($vecino), 'torre'))->toBe(['1']);

    $this->deleteJson("/v1/users/addresses/{$primera}", ['user_id' => $vecino->getKey()])->assertOk();
    expect(array_column(Conjunto::residencias($vecino), 'torre'))->toBe(['3'])
        ->and(array_column(Conjunto::residencias($vecino, abiertas: false), 'apto'))->toBe(['101']);

    // Cambiar de apartamento la misma dirección también mueve la residencia.
    $direccion = UserAddress::where('user_id', $vecino->getKey())->where('status', 1)->firstOrFail();
    $direccion->update(['tower' => '3', 'apartment' => '305']);
    expect(array_column(Conjunto::residencias($vecino), 'apto'))->toBe(['305'])
        ->and(Conjunto::residencias($vecino, abiertas: false))->toHaveCount(2);

    // Sin conjunto ya no es residente de nada.
    $direccion->update(['complex_id' => null]);
    expect(Conjunto::residencias($vecino))->toBe([]);
});

it('el administrador ve a sus residentes por torre y apartamento, y no ve los de otro conjunto', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('2', '201');
    $c->vecino('2', '202');
    $c->vecino('4', '401');
    Conjunto::armar()->vecino('2', '203');

    Sanctum::actingAs($c->dueno);
    $resumen = $this->getJson('/v1/conjunto/residentes')->assertOk();
    expect($resumen->json('total'))->toBe(3)
        ->and(collect($resumen->json('data'))->pluck('residentes', 'tower')->all())->toBe(['2' => 2, '4' => 1])
        ->and($resumen->json('resumen.unidades'))->toBe(100);

    $detalle = $this->getJson('/v1/conjunto/residentes/detalle?tower=2')->assertOk()->json('data');
    expect(array_column($detalle, 'apartment'))->toBe(['201', '202'])
        ->and($detalle[0]['name'])->toBe($ana->name);

    $this->getJson('/v1/conjunto/me')->assertOk()->assertJsonPath('stats.residentes', 3)
        ->assertJsonPath('complex.towers_count', 5);

    // El celador no entra a la lista de residentes.
    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/residentes')->assertForbidden();
});

it('el panel interno crea, corrige y lista conjuntos con su forma y sus residentes', function () {
    $admin = Personas::con(4);
    Sanctum::actingAs($admin);

    $id = $this->postJson('/v1/admin/complexes', [
        'name' => 'Conjunto del Panel', 'towers_count' => 3, 'apartments_per_tower' => 10,
        'nit' => '900123', 'require_authorization' => true,
    ])->assertCreated()->json('complex_id');
    $this->putJson("/v1/admin/complexes/{$id}", ['gate_notes' => 'Timbre 3', 'state' => 0])->assertOk();

    expect(DB::table('residential_complexes')->where('id', $id)->first(['tax_id', 'requires_authorization', 'gate_notes', 'status']))
        ->toEqual((object) ['tax_id' => '900123', 'requires_authorization' => true, 'gate_notes' => 'Timbre 3', 'status' => 0]);

    $fila = collect($this->getJson('/v1/admin/complexes')->assertOk()->json())->firstWhere('complex_id', $id);
    expect($fila)->toMatchArray(['name' => 'Conjunto del Panel', 'towers_count' => 3, 'nit' => '900123', 'residents_count' => 0]);

    $this->postJson("/v1/admin/complexes/{$id}/owner", ['name' => 'Admin Conjunto', 'email' => 'v3-admin-panel@pruebas.vecipaya.com'])
        ->assertCreated();
    $dueno = User::where('email', 'v3-admin-panel@pruebas.vecipaya.com')->firstOrFail();
    expect($dueno->rol)->toBe(5)
        ->and($this->getJson("/v1/admin/complexes/{$id}/staff")->assertOk()->json('dueno.user_id'))->toBe($dueno->getKey());
});
