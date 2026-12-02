<?php

declare(strict_types=1);

use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// Favoritos y reseñas recibían el user_id en el cuerpo sin compararlo con la sesión.

function rolesParaFavoritos(): void
{
    foreach ([1, 2, 3, 4] as $id) {
        Rol::firstOrCreate(['rol_id' => $id], ['name' => 'rol'.$id, 'guard_name' => 'web']);
    }
}

function tiendaParaFavoritos(): int
{
    return (int) DB::table('business')->insertGetId([
        'name' => 'Tienda de la prueba', 'qualification' => 0, 'state' => 1,
    ], 'busines_id');
}

it('nadie marca favoritos a nombre de otra cuenta', function () {
    rolesParaFavoritos();
    $victima = User::factory()->create(['rol' => 1]);
    Sanctum::actingAs(User::factory()->create(['rol' => 1]));

    $r = $this->postJson('/v1/favorites/toggle', [
        'user_id' => $victima->user_id,
        'busines_id' => tiendaParaFavoritos(),
    ]);

    expect($r->status())->toBe(403);
    expect(DB::table('business_user_favorites')->where('user_id', $victima->user_id)->count())->toBe(0);
});

it('nadie lista los favoritos de otra cuenta', function () {
    rolesParaFavoritos();
    $victima = User::factory()->create(['rol' => 1]);
    Sanctum::actingAs(User::factory()->create(['rol' => 1]));

    $r = $this->postJson('/v1/favorites/index', ['user_id' => $victima->user_id]);

    expect($r->status())->toBe(403);
});

it('cada quien sigue marcando y listando sus propios favoritos', function () {
    rolesParaFavoritos();
    $yo = User::factory()->create(['rol' => 1]);
    Sanctum::actingAs($yo);
    $tienda = tiendaParaFavoritos();

    $this->postJson('/v1/favorites/toggle', ['user_id' => $yo->user_id, 'busines_id' => $tienda])
        ->assertOk();

    expect(DB::table('business_user_favorites')->where('user_id', $yo->user_id)->count())->toBe(1);
    $this->postJson('/v1/favorites/index', ['user_id' => $yo->user_id])->assertOk();
});

it('nadie califica a nombre de otra cuenta', function () {
    rolesParaFavoritos();
    $victima = User::factory()->create(['rol' => 1]);
    DB::table('buyer')->insert(['user_id' => $victima->user_id, 'qualification' => 0, 'state' => 1]);
    Sanctum::actingAs(User::factory()->create(['rol' => 1]));

    $r = $this->postJson('/v1/reviews/store', [
        'user_id' => $victima->user_id,
        'type' => 'business',
        'id' => tiendaParaFavoritos(),
        'qualification' => 1,
        'comment' => 'Reseña falsa',
    ]);

    expect($r->status())->toBe(403);
    expect(DB::table('business_reviews')->count())->toBe(0);
});
