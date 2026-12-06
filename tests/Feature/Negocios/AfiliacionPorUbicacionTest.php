<?php

use App\Models\Rol;
use App\Models\User;
use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// Regla del dueño (2026-12-04): solo tiendas que llegan a la dirección, y tres por tipo alrededor.
const CASA = [10.9894, -74.8434];
const TRABAJO = [11.1700, -74.8434];
const DONDE_MAMA = [10.9980, -74.8434];

beforeEach(function () {
    Ajustes::guardar(['operacion.radio_maximo_km' => 6.0], null);
    DB::table('category_business')->insertOrIgnore([
        ['id' => 1, 'name' => 'Tienda'], ['id' => 3, 'name' => 'Restaurante'],
    ]);
});

function compradorUbicado(array ...$puntos): array
{
    Rol::firstOrCreate(['rol_id' => 1], ['name' => 'comprador', 'guard_name' => 'web']);
    $u = User::factory()->create(['rol' => 1]);
    DB::table('buyer')->insert(['user_id' => $u->user_id, 'qualification' => 0, 'state' => 1]);

    $ids = array_map(fn ($p) => DB::table('user_address')->insertGetId([
        'user_id' => $u->user_id, 'address' => 'Dir', 'latitude' => $p[0], 'longitude' => $p[1], 'state' => 1,
    ], 'address_id'), $puntos);

    return [$u, $ids];
}

function tiendaEn(array $punto, int $tipo = 1): int
{
    return DB::table('business')->insertGetId([
        'name' => 'Tienda', 'qualification' => 0, 'state' => 1, 'type' => $tipo,
        'latitude' => $punto[0], 'longitude' => $punto[1],
    ], 'busines_id');
}

function afiliarmeDesde(User $u, int $negocio, ?int $direccion = null)
{
    return test()->postJson('/v1/businesses/affiliations/AfiliationUser', array_filter([
        'user_id' => $u->user_id, 'busines_id' => $negocio, 'address_id' => $direccion,
    ]));
}

test('una tienda que no llega a la dirección no deja afiliarse', function () {
    [$yo] = compradorUbicado(CASA);
    Sanctum::actingAs($yo);

    afiliarmeDesde($yo, tiendaEn(TRABAJO))
        ->assertStatus(422)
        ->assertJsonPath('reason', 'fuera_de_cobertura')
        ->assertJsonPath('message', 'Esta tienda no llega a tu dirección, por eso no te puedes afiliar.');
});

test('con la dirección elegida manda esa, aunque otra guardada sí quede cerca', function () {
    [$yo, [$casa, $trabajo]] = compradorUbicado(CASA, TRABAJO);
    Sanctum::actingAs($yo);
    $cercaDelTrabajo = tiendaEn(TRABAJO);

    afiliarmeDesde($yo, $cercaDelTrabajo, $casa)->assertStatus(422)->assertJsonPath('reason', 'fuera_de_cobertura');
    afiliarmeDesde($yo, $cercaDelTrabajo, $trabajo)->assertStatus(201);

    expect(DB::table('business_user_affiliations')->where('busines_id', $cercaDelTrabajo)->value('address_id'))
        ->toBe($trabajo);
});

test('tres por tipo cerca de cada dirección: lejos de casa hay otros tres cupos', function () {
    [$yo, [$casa, $trabajo]] = compradorUbicado(CASA, TRABAJO);
    Sanctum::actingAs($yo);

    foreach (range(1, 3) as $_) {
        afiliarmeDesde($yo, tiendaEn(CASA), $casa)->assertStatus(201);
    }

    afiliarmeDesde($yo, tiendaEn(CASA), $casa)
        ->assertStatus(422)
        ->assertJsonPath('reason', 'tope_por_tipo')
        ->assertJsonPath('limite', 3)
        ->assertJsonPath('message', 'Ya tienes 3 tiendas afiliadas cerca de esta dirección.');

    // Sin dirección elegida vale cualquiera a la que llegue: queda atada al trabajo.
    afiliarmeDesde($yo, tiendaEn(TRABAJO))->assertStatus(201)->assertJsonPath('affiliation.address_id', $trabajo);
    afiliarmeDesde($yo, tiendaEn(CASA, 3), $casa)->assertStatus(201);
});

test('una tienda que llega a dos direcciones cercanas cuenta una vez y en las dos', function () {
    [$yo, [$casa, $mama]] = compradorUbicado(CASA, DONDE_MAMA);
    Sanctum::actingAs($yo);

    foreach (range(1, 3) as $_) {
        afiliarmeDesde($yo, tiendaEn(CASA), $casa)->assertStatus(201);
    }

    afiliarmeDesde($yo, tiendaEn(DONDE_MAMA), $mama)->assertStatus(422)->assertJsonPath('reason', 'tope_por_tipo');
    afiliarmeDesde($yo, tiendaEn(DONDE_MAMA))->assertStatus(422)->assertJsonPath('reason', 'tope_por_tipo');
});

test('las afiliaciones de antes se respetan aunque rompan la regla, y lejos no ocupan cupo', function () {
    [$yo, [$casa]] = compradorUbicado(CASA);
    Sanctum::actingAs($yo);

    foreach (range(1, 4) as $_) {
        DB::table('business_user_affiliations')->insert(['user_id' => $yo->user_id, 'busines_id' => tiendaEn(TRABAJO)]);
    }

    afiliarmeDesde($yo, tiendaEn(CASA), $casa)->assertStatus(201);

    expect(DB::table('business_user_affiliations')->where('user_id', $yo->user_id)->count())->toBe(5);
});

test('sin dirección guardada se afilia igual y el tope de tres cuenta en todas partes', function () {
    [$yo, [$casa]] = compradorUbicado(CASA);
    DB::table('user_address')->where('address_id', $casa)->update(['state' => 0]);
    Sanctum::actingAs($yo);

    afiliarmeDesde($yo, tiendaEn(CASA))->assertStatus(201)->assertJsonPath('affiliation.address_id', null);
    afiliarmeDesde($yo, tiendaEn(TRABAJO))->assertStatus(201);
    afiliarmeDesde($yo, tiendaEn(DONDE_MAMA))->assertStatus(201);

    afiliarmeDesde($yo, tiendaEn(TRABAJO))
        ->assertStatus(422)
        ->assertJsonPath('reason', 'tope_por_tipo')
        ->assertJsonPath('limite', 3)
        ->assertJsonPath('message', 'Ya tienes 3 tiendas afiliadas.');

    afiliarmeDesde($yo, tiendaEn(CASA, 3))->assertStatus(201);
});

test('al guardar una dirección vuelve la regla de los tres alrededor', function () {
    [$yo, [$casa]] = compradorUbicado(CASA);
    DB::table('user_address')->where('address_id', $casa)->update(['state' => 0]);
    Sanctum::actingAs($yo);

    foreach (range(1, 3) as $_) {
        afiliarmeDesde($yo, tiendaEn(TRABAJO))->assertStatus(201);
    }

    DB::table('user_address')->where('address_id', $casa)->update(['state' => 1]);

    afiliarmeDesde($yo, tiendaEn(CASA))->assertStatus(201)->assertJsonPath('affiliation.address_id', $casa);
    afiliarmeDesde($yo, tiendaEn(TRABAJO))->assertStatus(422)->assertJsonPath('reason', 'fuera_de_cobertura');
});

test('con direcciones guardadas, una que no es suya o está borrada no sirve', function () {
    [$yo, [$casa, $trabajo]] = compradorUbicado(CASA, TRABAJO);
    DB::table('user_address')->where('address_id', $trabajo)->update(['state' => 0]);
    Sanctum::actingAs($yo);

    afiliarmeDesde($yo, tiendaEn(TRABAJO), $trabajo)
        ->assertStatus(422)
        ->assertJsonPath('reason', 'sin_direccion')
        ->assertJsonPath('message', 'Esa dirección ya no está guardada. Elige otra y vuelve a intentarlo.');
    afiliarmeDesde($yo, tiendaEn(CASA), $casa)->assertStatus(201);
});

test('el dueño de negocio afilia por teléfono a un cliente sin dirección, con tope global', function () {
    $t = tenderoConCatalogo();
    DB::table('business')->where('busines_id', $t['mio'])->update(['type' => 1]);
    [$sinCasa] = compradorUbicado();
    Sanctum::actingAs($t['user']);

    $this->postJson("/v1/negocio/clientes/{$sinCasa->user_id}")->assertStatus(201);
    expect(DB::table('business_user_affiliations')->where('user_id', $sinCasa->user_id)->value('address_id'))
        ->toBeNull();

    [$lleno] = compradorUbicado();
    foreach (range(1, 3) as $_) {
        DB::table('business_user_affiliations')->insert(['user_id' => $lleno->user_id, 'busines_id' => tiendaEn(TRABAJO)]);
    }

    $this->postJson("/v1/negocio/clientes/{$lleno->user_id}")
        ->assertStatus(422)
        ->assertJsonPath('reason', 'tope_por_tipo')
        ->assertJsonPath('message', 'Este cliente ya tiene 3 tiendas afiliadas.');
});

test('el dueño de negocio afilia solo si su negocio llega a alguna dirección del cliente', function () {
    $t = tenderoConCatalogo();
    DB::table('business')->where('busines_id', $t['mio'])->update(['latitude' => CASA[0], 'longitude' => CASA[1]]);
    [$lejano] = compradorUbicado(TRABAJO);
    [$vecino, [, $casaDelVecino]] = compradorUbicado(TRABAJO, CASA);
    Sanctum::actingAs($t['user']);

    $this->postJson("/v1/negocio/clientes/{$lejano->user_id}")
        ->assertStatus(422)
        ->assertJsonPath('message', 'Tu negocio no llega a ninguna dirección de este cliente, por eso no se puede afiliar.');

    $this->postJson("/v1/negocio/clientes/{$vecino->user_id}")->assertStatus(201);
    $this->postJson('/v1/businesses/affiliations/toggleBusinesses', [
        'user_id' => $lejano->user_id, 'busines_id' => $t['mio'],
    ])->assertStatus(422)->assertJsonPath('reason', 'fuera_de_cobertura');

    expect(DB::table('business_user_affiliations')->where('user_id', $vecino->user_id)->value('address_id'))
        ->toBe($casaDelVecino);
});
