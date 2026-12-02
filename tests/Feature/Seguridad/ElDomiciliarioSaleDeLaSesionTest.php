<?php

declare(strict_types=1);

use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// Posición, entregas y flota recibían el domiciliario o el negocio en el cuerpo sin cotejarlo.

/** @return array<string, mixed> */
function flotaDeLaSesion(): array
{
    foreach ([1, 2, 3, 4] as $id) {
        Rol::firstOrCreate(['rol_id' => $id], ['name' => 'rol'.$id, 'guard_name' => 'web']);
    }

    $tendero = User::factory()->create(['rol' => 2]);
    $otroTendero = User::factory()->create(['rol' => 2]);
    $negocio = DB::table('business')->insertGetId([
        'name' => 'Tienda propia', 'qualification' => 0, 'state' => 1,
    ], 'busines_id');
    $otroNegocio = DB::table('business')->insertGetId([
        'name' => 'Tienda ajena', 'qualification' => 0, 'state' => 1,
    ], 'busines_id');

    foreach ([[$tendero, $negocio], [$otroTendero, $otroNegocio]] as [$u, $n]) {
        $owner = DB::table('owner')->insertGetId(['user_id' => $u->user_id, 'state' => 1], 'owner_id');
        DB::table('owner_busines')->insert(['owner_id' => $owner, 'busines_id' => $n]);
    }

    $domiUser = User::factory()->create(['rol' => 3]);
    $otroDomiUser = User::factory()->create(['rol' => 3]);
    $domi = DB::table('domiciliary')->insertGetId([
        'user_id' => $domiUser->user_id, 'qualification' => 0, 'state' => 1,
    ], 'domiciliary_id');
    $otroDomi = DB::table('domiciliary')->insertGetId([
        'user_id' => $otroDomiUser->user_id, 'qualification' => 0, 'state' => 1,
    ], 'domiciliary_id');
    DB::table('business_domiciliary')->insert(['busines_id' => $negocio, 'domiciliary_id' => $domi]);

    DB::table('payment_methods')->insertOrIgnore(['methods_id' => 1, 'name' => 'Efectivo', 'state' => 1]);
    $cliente = User::factory()->create(['rol' => 1]);
    $buyer = DB::table('buyer')->insertGetId([
        'user_id' => $cliente->user_id, 'qualification' => 0, 'belongs_to_complex' => 0, 'state' => 1,
    ], 'buyer_id');
    $pedido = DB::table('orderssales')->insertGetId([
        'buyer_id' => $buyer, 'busines_id' => $negocio, 'domiciliary_id' => $domi,
        'methods_id' => 1, 'total' => 10000, 'subtotal' => 8000, 'domicilio' => 2000,
        'state' => 3, 'sale_date' => now(),
    ], 'orderSales_id');

    return compact(
        'tendero', 'otroTendero', 'negocio', 'otroNegocio',
        'domiUser', 'otroDomiUser', 'domi', 'otroDomi', 'cliente', 'pedido'
    );
}

/** @param array<string, mixed> $f */
function posicionDe(array $f, int $domi)
{
    return test()->postJson('/v1/orders/geolocation', [
        'domiciliary_id' => $domi, 'orderSales_id' => $f['pedido'],
        'latitude' => 10.98, 'longitude' => -74.79,
    ]);
}

it('nadie manda posiciones a nombre de otro domiciliario', function () {
    $f = flotaDeLaSesion();

    foreach ([$f['cliente'], $f['tendero'], $f['otroDomiUser']] as $atacante) {
        Sanctum::actingAs($atacante);
        posicionDe($f, $f['domi'])->assertStatus(403);
    }

    expect(DB::table('order_geolocation')->count())->toBe(0);
});

it('un domiciliario no manda posiciones de un pedido que no lleva', function () {
    $f = flotaDeLaSesion();
    Sanctum::actingAs($f['otroDomiUser']);

    posicionDe($f, $f['otroDomi'])->assertStatus(403);

    expect(DB::table('order_geolocation')->count())->toBe(0);
});

it('el domiciliario del pedido sigue mandando su posicion', function () {
    $f = flotaDeLaSesion();
    Sanctum::actingAs($f['domiUser']);

    posicionDe($f, $f['domi'])->assertCreated()->assertJsonPath('success', true);

    expect(DB::table('order_geolocation')->where('domiciliary_id', $f['domi'])->count())->toBe(1);
});

it('nadie ve las entregas de otro domiciliario', function () {
    $f = flotaDeLaSesion();

    foreach ([$f['cliente'], $f['tendero'], $f['otroDomiUser']] as $curioso) {
        Sanctum::actingAs($curioso);
        $r = $this->postJson('/v1/domiciliaries/incomeDomiciliary', ['domiciliary_id' => $f['domi']]);
        $r->assertStatus(403);
        expect($r->json())->not->toHaveKey('total_deliveries');
    }
});

it('el domiciliario y el equipo siguen viendo sus entregas', function () {
    $f = flotaDeLaSesion();

    foreach ([$f['domiUser'], User::factory()->create(['rol' => 4])] as $quien) {
        Sanctum::actingAs($quien);
        $this->postJson('/v1/domiciliaries/incomeDomiciliary', ['domiciliary_id' => $f['domi']])
            ->assertOk()->assertJsonStructure(['total_deliveries', 'weekly_current_total']);
    }
});

it('nadie lista la flota de una tienda ajena', function () {
    $f = flotaDeLaSesion();

    foreach ([$f['otroTendero'], $f['cliente'], $f['domiUser']] as $curioso) {
        Sanctum::actingAs($curioso);
        $r = $this->getJson('/v1/domiciliaries/listDomiciliariesByBusiness?busines_id='.$f['negocio']);
        $r->assertStatus(403);
        expect($r->json())->not->toHaveKey('domiciliaries');
    }
});

it('el dueño y el equipo siguen listando la flota de la tienda', function () {
    $f = flotaDeLaSesion();

    foreach ([$f['tendero'], User::factory()->create(['rol' => 4])] as $quien) {
        Sanctum::actingAs($quien);
        $this->getJson('/v1/domiciliaries/listDomiciliariesByBusiness?busines_id='.$f['negocio'])
            ->assertOk()
            ->assertJsonPath('busines_id', $f['negocio'])
            ->assertJsonCount(1, 'domiciliaries');
    }

    Sanctum::actingAs($f['tendero']);
    $this->getJson('/v1/negocio/domiciliarios')->assertOk()->assertJsonCount(1, 'domiciliaries');
});
