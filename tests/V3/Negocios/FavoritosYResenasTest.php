<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

it('marcar y desmarcar un favorito, y la lista con la forma de siempre', function () {
    $negocio = Tiendas::crear(['name' => 'Favorita V3']);
    $apagada = Tiendas::crear(['name' => 'Favorita apagada V3']);
    $vecino = Personas::con(1);
    Sanctum::actingAs($vecino);

    $marcar = fn ($n) => $this->postJson('/v1/favorites/toggle', ['user_id' => $vecino->getKey(), 'busines_id' => $n->getKey()]);
    $marcar($negocio)->assertOk()->assertJsonPath('message', 'Agregado a favoritos');
    $marcar($apagada)->assertOk();
    $apagada->update(['state' => false]);

    $lista = $this->postJson('/v1/favorites/index', ['user_id' => $vecino->getKey(), 'light' => 1])->assertOk()
        ->json('favorites');

    expect($lista)->toHaveCount(1)
        ->and($lista[0]['business_id'])->toBe((int) $negocio->getKey())
        ->and(array_keys($lista[0]))->toEqualCanonicalizing([
            'favorite_id', 'business_id', 'latitude', 'longitude', 'distance_km', 'delivery_fee', 'in_range', 'name',
            'description', 'phone', 'address', 'qualification', 'razon_social', 'NIT', 'logo', 'state',
            'accepting_orders', 'abre_de_nuevo', 'motivo_cerrado', 'type', 'municipality', 'owner_count', 'owners',
            'products', 'reviews',
        ]);

    $marcar($negocio)->assertOk()->assertJsonPath('message', 'Eliminado de favoritos');
    expect(DB::table('business_user_favorites')->where('user_id', $vecino->getKey())->count())->toBe(1);
});

it('calificar una tienda guarda la reseña, recalcula su nota y responde la forma congelada', function () {
    $negocio = Tiendas::crear(['name' => 'Calificada V3']);
    $vecino = Personas::con(1);
    $otro = Personas::con(1);
    Sanctum::actingAs($vecino);

    $r = $this->postJson('/v1/reviews/store', [
        'user_id' => $vecino->getKey(), 'type' => 'business', 'id' => $negocio->getKey(),
        'qualification' => 5, 'comment' => 'Muy buena', 'order_id' => 999999,
    ])->assertCreated();

    $congelada = collect(Tiendas::congelada('POST /v1/reviews/store'))->keys()->sort()->values()->all();
    expect(array_keys(Tiendas::forma($r->json())))->toBe($congelada)
        ->and($r->json('review.busines_id'))->toBe((int) $negocio->getKey())
        ->and($r->json('review.state'))->toBe(1);

    Sanctum::actingAs($otro);
    $this->postJson('/v1/reviews/store', [
        'user_id' => $otro->getKey(), 'type' => 'business', 'id' => $negocio->getKey(), 'qualification' => 4,
    ])->assertCreated();

    expect($negocio->fresh()->qualification)->toBe('4.50');

    $resenas = $this->postJson('/v1/reviews/business/by', ['business_id' => $negocio->getKey()])->assertOk()->json();
    expect($resenas)->toHaveCount(2)
        ->and($resenas[0]['business']['business_id'])->toBe((int) $negocio->getKey())
        ->and($resenas[0]['user'])->not->toBeNull();
});
