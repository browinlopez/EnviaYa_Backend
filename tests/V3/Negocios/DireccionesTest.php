<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Conjuntos\UnidadDelConjunto;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

const CLAVES_DE_LA_DIRECCION = [
    'address_id', 'address', 'street', 'nombre', 'latitude', 'longitude', 'complex_id', 'complex_name', 'tower',
    'apartment', 'is_primary', 'residency_state', 'alias_id', 'alias_name', 'municipality_id', 'municipality_name', 'department_id',
    'department_name', 'country_id', 'country_name', 'country_iso_code',
];

it('una dirección sin conjunto se guarda, se lista con su forma y se retira', function () {
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);

    $r = $this->postJson('/v1/users/addresses/add', [
        'user_id' => $vecino->getKey(), 'address' => 'Calle 10 # 5-20', 'street' => 'Casa azul',
        'municipality' => 'Bogotá', 'alias_id' => 1, 'nombre' => 'Donde mi mamá',
        'latitude' => 4.61, 'longitude' => -74.08,
    ])->assertCreated();

    expect($r->json('nombre'))->toBe('Donde mi mamá')->and($r->json('tower'))->toBeNull()
        ->and($r->json())->toHaveKeys(['address_id', 'user_id', 'complex_id', 'tower', 'apartment', 'state']);

    $lista = $this->postJson('/v1/users/addresses', ['user_id' => $vecino->getKey()])->assertOk()->json();
    expect($lista)->toHaveCount(1)
        ->and(array_keys($lista[0]))->toEqualCanonicalizing(CLAVES_DE_LA_DIRECCION)
        ->and($lista[0]['alias_name'])->toBe('Casa')
        ->and($lista[0]['municipality_name'])->toBe('Bogotá')
        ->and($lista[0]['country_iso_code'])->toBe('COL');

    $otro = Personas::con(1);
    Sanctum::actingAs($otro);
    $this->postJson('/v1/users/addresses', ['user_id' => $vecino->getKey()])->assertForbidden();

    Sanctum::actingAs($vecino);
    $this->deleteJson("/v1/users/addresses/{$r->json('address_id')}", ['user_id' => $vecino->getKey()])->assertOk();
    expect($this->postJson('/v1/users/addresses', ['user_id' => $vecino->getKey()])->json())->toBe([]);
});

it('«T2», «Torre 2» y «torre 02» son la misma torre: la unidad se busca o se crea una sola vez', function () {
    $conjunto = Personas::conjunto();
    $a = Personas::con(1);
    $b = Personas::con(1);

    Sanctum::actingAs($a);
    $r = $this->postJson('/v1/users/addresses/add', [
        'user_id' => $a->getKey(), 'address' => 'Conjunto', 'complex_id' => $conjunto, 'tower' => 'T2', 'apartment' => '502',
    ])->assertCreated();
    expect($r->json('tower'))->toBe('2')->and($r->json('apartment'))->toBe('502');

    Sanctum::actingAs($b);
    $this->postJson('/v1/users/addresses/add', [
        'user_id' => $b->getKey(), 'address' => 'Conjunto', 'complex_id' => $conjunto, 'tower' => 'Torre 2', 'apartment' => 'Apto 502',
    ])->assertCreated();
    $this->postJson('/v1/users/addresses/add', [
        'user_id' => $b->getKey(), 'address' => 'Conjunto', 'complex_id' => $conjunto, 'tower' => 'torre 02', 'apartment' => '502b',
    ])->assertCreated();

    expect(DB::table('complex_towers')->where('complex_id', $conjunto)->pluck('code')->all())->toBe(['2'])
        ->and(DB::table('complex_units')->where('complex_id', $conjunto)->orderBy('unit_code')->pluck('unit_code')->all())
        ->toBe(['502', '502B'])
        ->and(DB::table('user_addresses')->where('complex_id', $conjunto)->distinct()->count('complex_unit_id'))->toBe(2);

    $lista = $this->postJson('/v1/users/addresses', ['user_id' => $b->getKey()])->json();
    expect(collect($lista)->pluck('tower')->unique()->all())->toBe(['2'])
        ->and($lista[0]['complex_name'])->toBe('Conjunto V3 Prueba');

    $this->postJson('/v1/users/addresses/add', [
        'user_id' => $b->getKey(), 'address' => 'Conjunto', 'complex_id' => $conjunto, 'tower' => 'Torre 3',
    ])->assertUnprocessable()->assertJsonValidationErrors('apartment');

    expect(UnidadDelConjunto::codigoDeTorre('Torre A'))->toBe('A')
        ->and(UnidadDelConjunto::codigoDeTorre('Bloque 4'))->toBe('4')
        ->and(UnidadDelConjunto::codigoDeApartamento('apto. 0101'))->toBe('101');
});

it('registrarse en un conjunto crea la cuenta, su primera dirección y la unidad', function () {
    $conjunto = Personas::conjunto();
    DB::table('residential_complexes')->where('id', $conjunto)
        ->update(['address' => 'Cra 50 # 10-10', 'latitude' => 4.65, 'longitude' => -74.1]);

    $this->postJson('/v1/register', [
        'name' => 'Residente V3', 'email' => 'residente-v3@pruebas.vecipaya.com', 'password' => 'secreta123',
        'belongs_to_complex' => true, 'complex_id' => $conjunto, 'tower' => 'Torre 1', 'apartment' => '101',
        'consentimiento' => true,
    ])->assertCreated();

    $usuario = User::where('email', 'residente-v3@pruebas.vecipaya.com')->firstOrFail();
    $direccion = DB::table('user_addresses')->where('user_id', $usuario->getKey())->first();

    expect($usuario->rol)->toBe(1)
        ->and($usuario->buyer->belongs_to_complex)->toBe(1)
        ->and($direccion->complex_id)->toBe($conjunto)
        ->and($direccion->address)->toBe('Cra 50 # 10-10')
        ->and(DB::table('complex_units')->where('id', $direccion->complex_unit_id)->value('unit_code'))->toBe('101');
});

it('con «en_conjunto» en falso la casa cerca del conjunto no hereda su torre; sin el campo, sí', function () {
    $conjunto = Personas::conjunto();
    DB::table('residential_complexes')->where('id', $conjunto)->update(['latitude' => 4.65, 'longitude' => -74.1]);
    $vecina = Personas::con(1);
    Sanctum::actingAs($vecina);

    $this->postJson('/v1/users/addresses/add', [
        'user_id' => $vecina->getKey(), 'address' => 'Conjunto', 'complex_id' => $conjunto, 'tower' => '2', 'apartment' => '302',
    ])->assertCreated();

    $casa = $this->postJson('/v1/users/addresses/add', [
        'user_id' => $vecina->getKey(), 'address' => 'Carrera 44 # 76-160', 'alias_id' => 1,
        'latitude' => 4.6501, 'longitude' => -74.1001, 'en_conjunto' => false,
    ])->assertCreated();

    expect($casa->json('complex_id'))->toBeNull()->and($casa->json('tower'))->toBeNull()
        ->and($casa->json('apartment'))->toBeNull();

    $deApp = $this->postJson('/v1/users/addresses/add', [
        'user_id' => $vecina->getKey(), 'address' => 'Mi ubicación', 'latitude' => 4.6501, 'longitude' => -74.1001,
    ])->assertCreated();

    expect((int) $deApp->json('complex_id'))->toBe($conjunto);
});
