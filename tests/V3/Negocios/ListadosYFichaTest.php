<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

const CLAVES_DEL_LISTADO = [
    'business_id', 'latitude', 'longitude', 'distance_km', 'delivery_fee', 'delivery_time_minutes', 'in_range',
    'name', 'phone', 'address', 'qualification', 'razon_social', 'NIT', 'logo', 'state', 'accepting_orders',
    'abre_de_nuevo', 'motivo_cerrado', 'type', 'municipality', 'owner_count', 'owners', 'products', 'reviews',
    'is_affiliated',
];

it('los negocios cercanos salen del más cerca al más lejos, sin inactivos y la pausada al final', function () {
    $cerca = Tiendas::crear(['name' => 'Cerca V3']);
    $lejos = Tiendas::crear(['name' => 'Lejos V3', 'latitude' => 4.70, 'longitude' => -74.05, 'type' => 3]);
    $apagada = Tiendas::crear(['name' => 'Apagada V3', 'state' => false]);
    $pausada = Tiendas::crear(['name' => 'Pausada V3', 'accepting_orders' => false]);

    Sanctum::actingAs(Personas::con(1));
    $r = $this->getJson('/v1/businesses/index?light=1&lat='.Tiendas::LAT.'&lng='.Tiendas::LNG)->assertOk();

    $mios = collect($r->json('businesses'))->whereIn('business_id', [
        $cerca->getKey(), $lejos->getKey(), $apagada->getKey(), $pausada->getKey(),
    ])->values();

    expect($mios->pluck('business_id')->all())
        ->toBe([(int) $cerca->getKey(), (int) $lejos->getKey(), (int) $pausada->getKey()])
        ->and($mios[0]['distance_km'])->toEqual(0)
        ->and($mios[1]['type'])->toBe(3)
        ->and(array_keys($mios[0]))->toEqualCanonicalizing(CLAVES_DEL_LISTADO)
        ->and($mios[0]['products'])->toBe([]);
});

it('con user_id los negocios afiliados salen primero (el CASE que reemplaza a FIELD)', function () {
    $a = Tiendas::crear(['name' => 'AAA Primera V3']);
    $z = Tiendas::crear(['name' => 'ZZZ Afiliada V3']);
    $vecino = Personas::con(1);
    BusinessUserAffiliation::create(['user_id' => $vecino->getKey(), 'busines_id' => $z->getKey()]);

    Sanctum::actingAs($vecino);
    $ids = collect($this->getJson("/v1/businesses/index?light=1&user_id={$vecino->getKey()}")->assertOk()
        ->json('businesses'))->pluck('business_id');

    expect($ids->search((int) $z->getKey()))->toBeLessThan($ids->search((int) $a->getKey()))
        ->and(collect($this->getJson("/v1/businesses/index?light=1&user_id={$vecino->getKey()}")->json('businesses'))
            ->firstWhere('business_id', (int) $z->getKey())['is_affiliated'])->toBeTrue();
});

it('el listado público por calificación y el mapa de cobertura dicen el tipo de cada negocio', function () {
    $buena = Tiendas::crear(['name' => 'Buena V3', 'type' => 2]);
    $buena->forceFill(['qualification' => 4.8])->save();

    $lista = collect($this->getJson('/v1/top-businesses-free?light=1')->assertOk()->json('businesses'));
    $fila = $lista->firstWhere('business_id', (int) $buena->getKey());

    expect($fila['type'])->toBe(2)->and($fila['qualification'])->toBe(4.8)
        ->and(array_keys($fila))->toEqualCanonicalizing([...CLAVES_DEL_LISTADO, 'description']);

    cache()->forget('cobertura.mapa');
    $punto = collect($this->getJson('/v1/cobertura-free')->assertOk()->json('data'))
        ->first(fn ($p) => $p['tipo'] === 'negocio' && $p['id'] === (int) $buena->getKey());
    expect($punto['categoria'])->toBe(2);

    $this->getJson('/v1/categories-business/indexFree')->assertOk()
        ->assertJsonFragment(['id' => 1, 'name' => 'Tienda']);
});

it('la ficha de la tienda trae sus datos legales, sus dueños y la marca de afiliado', function () {
    [$dueno, $negocio] = Tiendas::conDueno(['name' => 'Ficha V3', 'NIT' => '901222333', 'razonSocial_DCD' => 'Ficha SAS']);
    $vecino = Personas::con(1);
    BusinessUserAffiliation::create(['user_id' => $vecino->getKey(), 'busines_id' => $negocio->getKey()]);

    Sanctum::actingAs($vecino);
    $r = $this->postJson('/v1/businesses/show', ['busines_id' => $negocio->getKey(), 'user_id' => $vecino->getKey()])
        ->assertOk()
        ->assertJsonPath('business_id', (int) $negocio->getKey())
        ->assertJsonPath('NIT', '901222333')->assertJsonPath('razon_social', 'Ficha SAS')
        ->assertJsonPath('state', true)->assertJsonPath('accepting_orders', true)
        ->assertJsonPath('owner_count', 1)->assertJsonPath('owners.0.user_id', (int) $dueno->getKey())
        ->assertJsonPath('is_affiliated', true)->assertJsonPath('products', [])->assertJsonPath('promociones', []);

    expect(array_keys($r->json()))->toEqualCanonicalizing([
        'business_id', 'name', 'phone', 'address', 'qualification', 'razon_social', 'NIT', 'logo', 'type', 'state',
        'accepting_orders', 'abre_de_nuevo', 'motivo_cerrado', 'municipality', 'owner_count', 'owners',
        'is_affiliated', 'products', 'promociones', 'reviews', 'vende_con_inventario',
    ]);

    $negocio->update(['state' => false]);
    $this->postJson('/v1/businesses/show', ['busines_id' => $negocio->getKey()])->assertNotFound();
});
