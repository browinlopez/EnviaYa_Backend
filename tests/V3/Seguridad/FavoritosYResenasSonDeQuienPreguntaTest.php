<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Favoritos y reseñas recibían el user_id en el cuerpo sin compararlo con la sesión.

it('nadie marca favoritos a nombre de otra cuenta', function () {
    $victima = Personas::con(1);
    Sanctum::actingAs(Personas::con(1));

    $r = $this->postJson('/v1/favorites/toggle', [
        'user_id' => $victima->getKey(),
        'busines_id' => Tiendas::crear()->getKey(),
    ]);

    expect($r->status())->toBe(403);
    expect(DB::table('business_user_favorites')->where('user_id', $victima->getKey())->count())->toBe(0);
});

it('nadie lista los favoritos de otra cuenta', function () {
    $victima = Personas::con(1);
    Sanctum::actingAs(Personas::con(1));

    $r = $this->postJson('/v1/favorites/index', ['user_id' => $victima->getKey()]);

    expect($r->status())->toBe(403);
});

it('nadie califica a nombre de otra cuenta', function () {
    $victima = Personas::con(1);
    $tienda = Tiendas::crear();
    Sanctum::actingAs(Personas::con(1));

    $r = $this->postJson('/v1/reviews/store', [
        'user_id' => $victima->getKey(),
        'type' => 'business',
        'id' => $tienda->getKey(),
        'qualification' => 1,
        'comment' => 'Reseña falsa',
    ]);

    expect($r->status())->toBe(403);
    expect(DB::table('business_reviews')->where('business_id', $tienda->getKey())->count())->toBe(0);
});
