<?php

declare(strict_types=1);

use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// `POST /v1/orders/user` recibía el user_id en el cuerpo sin compararlo con la sesión.

function compradorConUnPedido(): User
{
    foreach ([1, 4] as $id) {
        Rol::firstOrCreate(['rol_id' => $id], ['name' => 'rol'.$id, 'guard_name' => 'web']);
    }

    $user = User::factory()->create(['rol' => 1]);
    $buyerId = DB::table('buyer')->insertGetId(['user_id' => $user->user_id, 'state' => 1], 'buyer_id');
    $addressId = DB::table('user_address')->insertGetId([
        'user_id' => $user->user_id, 'address' => 'Calle secreta 123', 'state' => 1,
    ], 'address_id');
    $businessId = DB::table('business')->insertGetId([
        'name' => 'Tienda', 'qualification' => 0, 'state' => 1,
    ], 'busines_id');

    DB::table('orderssales')->insert([
        'buyer_id' => $buyerId, 'busines_id' => $businessId, 'address_id' => $addressId,
        'total' => 4500, 'subtotal' => 2500, 'domicilio' => 2000,
        'sale_date' => now(), 'state' => 1, 'payment_state' => 'pending_cash',
    ]);

    return $user;
}

it('nadie lee el historial de pedidos de otra cuenta', function () {
    $victima = compradorConUnPedido();
    $atacante = User::factory()->create(['rol' => 1]);
    DB::table('buyer')->insert(['user_id' => $atacante->user_id, 'state' => 1]);
    Sanctum::actingAs($atacante);

    $r = $this->postJson('/v1/orders/user', ['user_id' => $victima->user_id]);

    $r->assertForbidden()->assertJsonMissingPath('orders');
    expect($r->getContent())->not->toContain('Calle secreta');
});

it('cada quien sigue viendo sus propios pedidos', function () {
    $yo = compradorConUnPedido();
    Sanctum::actingAs($yo);

    $this->postJson('/v1/orders/user', ['user_id' => $yo->user_id])
        ->assertOk()
        ->assertJsonCount(1, 'orders');
});

it('el equipo interno conserva su alcance', function () {
    $cliente = compradorConUnPedido();
    Sanctum::actingAs(User::factory()->create(['rol' => 4]));

    $this->postJson('/v1/orders/user', ['user_id' => $cliente->user_id])
        ->assertOk()
        ->assertJsonCount(1, 'orders');
});
