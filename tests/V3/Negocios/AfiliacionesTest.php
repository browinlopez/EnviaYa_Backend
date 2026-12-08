<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

it('el vecino se afilia solo, con tope de tres tiendas del mismo tipo', function () {
    $vecino = Personas::con(1);
    $tiendas = collect(range(1, 4))->map(fn () => Tiendas::crear(['type' => 1]));
    $farmacia = Tiendas::crear(['type' => 2]);
    Tiendas::direccion($vecino);
    Sanctum::actingAs($vecino);

    $afiliar = fn ($n) => $this->postJson('/v1/businesses/affiliations/AfiliationUser', [
        'user_id' => $vecino->getKey(), 'busines_id' => $n->getKey(),
    ]);

    $r = $afiliar($tiendas[0])->assertCreated();
    expect(array_keys($r->json('affiliation')))->toEqualCanonicalizing(['id', 'user_id', 'busines_id', 'address_id'])
        ->and($r->json('affiliation.busines_id'))->toBe((int) $tiendas[0]->getKey());

    $afiliar($tiendas[0])->assertStatus(409);
    $afiliar($tiendas[1])->assertCreated();
    $afiliar($tiendas[2])->assertCreated();
    $afiliar($tiendas[3])->assertUnprocessable()->assertJsonPath('limite', 3)->assertJsonPath('tipo', 1);
    $afiliar($farmacia)->assertCreated();

    expect(DB::table('business_customers')->where('user_id', $vecino->getKey())->count())->toBe(4);

    $this->postJson('/v1/businesses/affiliations/DesafiliationUser', [
        'user_id' => $vecino->getKey(), 'busines_id' => $tiendas[0]->getKey(),
    ])->assertOk();
    $afiliar($tiendas[3])->assertCreated();
});

it('nadie afilia ni desafilia a otra persona en una tienda que no es suya', function () {
    [, $suya] = Tiendas::conDueno();
    [$otroDueno] = Tiendas::conDueno();
    $vecino = Personas::con(1);
    $intruso = Personas::con(1);

    Sanctum::actingAs($intruso);
    $this->postJson('/v1/businesses/affiliations/AfiliationUser', [
        'user_id' => $vecino->getKey(), 'busines_id' => $suya->getKey(),
    ])->assertForbidden();

    Sanctum::actingAs($otroDueno);
    $this->postJson('/v1/businesses/affiliations/toggleBusinesses', [
        'user_id' => $vecino->getKey(), 'busines_id' => $suya->getKey(),
    ])->assertForbidden();
    $this->postJson('/v1/businesses/affiliations/getAffiliatedUsers', ['busines_id' => $suya->getKey()])
        ->assertForbidden();

    expect(DB::table('business_customers')->where('business_id', $suya->getKey())->exists())->toBeFalse();
});

it('el dueño busca a su cliente por teléfono, lo afilia a su tienda y lo ve en la lista', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $vecino = Personas::con(1);
    $vecino->update(['phone' => '300 765 4321']);
    Tiendas::direccion($vecino);
    $tendero = Personas::con(3);
    $tendero->update(['phone' => '3007654321']);

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/businesses/affiliations/searchBusinesses?phone=%2B57%20300%20765%204321')->assertOk()
        ->assertJsonPath('user.user_id', (int) $vecino->getKey())
        ->assertJsonPath('buyer.user_id', (int) $vecino->getKey());

    $this->getJson('/v1/negocio/clientes/buscar?telefono=3007654321')->assertOk()
        ->assertJsonPath('cliente.user_id', (int) $vecino->getKey())->assertJsonPath('cliente.afiliado', false);

    $this->postJson("/v1/negocio/clientes/{$vecino->getKey()}")->assertCreated();
    $this->postJson("/v1/negocio/clientes/{$vecino->getKey()}")->assertCreated();
    $this->postJson("/v1/negocio/clientes/{$tendero->getKey()}")->assertNotFound();

    $lista = $this->postJson('/v1/businesses/affiliations/getAffiliatedUsers', ['busines_id' => $negocio->getKey()])
        ->assertOk()->assertJsonPath('count', 1)->json('affiliations.0');

    expect($lista['user']['user_id'])->toBe((int) $vecino->getKey())
        ->and($lista['user']['rol'])->toBe('comprador')
        ->and($lista['user']['buyer']['buyer_id'])->toBeInt()
        ->and($lista['user']['domiciliary'])->toBeNull();

    $this->deleteJson("/v1/negocio/clientes/{$vecino->getKey()}")->assertOk()->assertJsonPath('debia', 0);
    expect(DB::table('business_customers')->where('business_id', $negocio->getKey())->exists())->toBeFalse();
});
