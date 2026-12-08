<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Regla del dueño (2026-12-04): solo tiendas que llegan a la dirección, y tres por tipo alrededor.
const V3_CASA = [Tiendas::LAT, Tiendas::LNG];
const V3_TRABAJO = [4.7900, Tiendas::LNG];
const V3_DONDE_MAMA = [4.6187, Tiendas::LNG];

beforeEach(fn () => Ajustes::guardar(['operacion.radio_maximo_km' => 6.0], null));

/** @return array{0: User, 1: list<int>} */
function vecinoUbicadoV3(array ...$puntos): array
{
    $vecino = Personas::con(1);

    return [$vecino, array_map(fn ($p) => Tiendas::direccion($vecino, $p[0], $p[1]), $puntos)];
}

function tiendaV3En(array $punto, int $tipo = 1): int
{
    return (int) Tiendas::crear(['latitude' => $punto[0], 'longitude' => $punto[1], 'type' => $tipo])->getKey();
}

function afiliarV3(User $u, int $negocio, ?int $direccion = null)
{
    return test()->postJson('/v1/businesses/affiliations/AfiliationUser', array_filter([
        'user_id' => $u->getKey(), 'busines_id' => $negocio, 'address_id' => $direccion,
    ]));
}

it('una tienda que no llega a la dirección no deja afiliarse', function () {
    [$yo] = vecinoUbicadoV3(V3_CASA);
    Sanctum::actingAs($yo);

    afiliarV3($yo, tiendaV3En(V3_TRABAJO))->assertUnprocessable()
        ->assertJsonPath('reason', 'fuera_de_cobertura')
        ->assertJsonPath('message', 'Esta tienda no llega a tu dirección, por eso no te puedes afiliar.');
});

it('con la dirección elegida manda esa, aunque otra guardada sí quede cerca', function () {
    [$yo, [$casa, $trabajo]] = vecinoUbicadoV3(V3_CASA, V3_TRABAJO);
    Sanctum::actingAs($yo);
    $cercaDelTrabajo = tiendaV3En(V3_TRABAJO);

    afiliarV3($yo, $cercaDelTrabajo, $casa)->assertUnprocessable()->assertJsonPath('reason', 'fuera_de_cobertura');
    afiliarV3($yo, $cercaDelTrabajo, $trabajo)->assertCreated()->assertJsonPath('affiliation.address_id', $trabajo);

    expect((int) DB::table('business_customers')->where('business_id', $cercaDelTrabajo)->value('address_id'))
        ->toBe($trabajo);
});

it('tres por tipo cerca de cada dirección: lejos de casa hay otros tres cupos', function () {
    [$yo, [$casa, $trabajo]] = vecinoUbicadoV3(V3_CASA, V3_TRABAJO);
    Sanctum::actingAs($yo);

    foreach (range(1, 3) as $_) {
        afiliarV3($yo, tiendaV3En(V3_CASA), $casa)->assertCreated();
    }

    afiliarV3($yo, tiendaV3En(V3_CASA), $casa)->assertUnprocessable()
        ->assertJsonPath('reason', 'tope_por_tipo')->assertJsonPath('limite', 3)->assertJsonPath('tipo', 1)
        ->assertJsonPath('message', 'Ya tienes 3 tiendas afiliadas cerca de esta dirección.');

    afiliarV3($yo, tiendaV3En(V3_TRABAJO))->assertCreated()->assertJsonPath('affiliation.address_id', $trabajo);
    afiliarV3($yo, tiendaV3En(V3_CASA, 3), $casa)->assertCreated();
});

it('una tienda que llega a dos direcciones cercanas cuenta una vez y en las dos', function () {
    [$yo, [$casa, $mama]] = vecinoUbicadoV3(V3_CASA, V3_DONDE_MAMA);
    Sanctum::actingAs($yo);

    foreach (range(1, 3) as $_) {
        afiliarV3($yo, tiendaV3En(V3_CASA), $casa)->assertCreated();
    }

    afiliarV3($yo, tiendaV3En(V3_DONDE_MAMA), $mama)->assertUnprocessable()->assertJsonPath('reason', 'tope_por_tipo');
    afiliarV3($yo, tiendaV3En(V3_DONDE_MAMA))->assertUnprocessable()->assertJsonPath('reason', 'tope_por_tipo');
});

it('las afiliaciones de antes se respetan aunque rompan la regla, y lejos no ocupan cupo', function () {
    [$yo, [$casa]] = vecinoUbicadoV3(V3_CASA);
    Sanctum::actingAs($yo);

    foreach (range(1, 4) as $_) {
        DB::table('business_customers')->insert(['user_id' => $yo->getKey(), 'business_id' => tiendaV3En(V3_TRABAJO)]);
    }

    afiliarV3($yo, tiendaV3En(V3_CASA), $casa)->assertCreated();

    expect(DB::table('business_customers')->where('user_id', $yo->getKey())->count())->toBe(5);
});

it('sin dirección guardada se afilia igual y el tope de tres cuenta en todas partes', function () {
    [$yo, [$casa]] = vecinoUbicadoV3(V3_CASA);
    DB::table('user_addresses')->where('id', $casa)->update(['status' => 0]);
    Sanctum::actingAs($yo);

    afiliarV3($yo, tiendaV3En(V3_CASA))->assertCreated()->assertJsonPath('affiliation.address_id', null);
    afiliarV3($yo, tiendaV3En(V3_TRABAJO))->assertCreated();
    afiliarV3($yo, tiendaV3En(V3_DONDE_MAMA))->assertCreated();

    afiliarV3($yo, tiendaV3En(V3_TRABAJO))->assertUnprocessable()
        ->assertJsonPath('reason', 'tope_por_tipo')->assertJsonPath('limite', 3)
        ->assertJsonPath('message', 'Ya tienes 3 tiendas afiliadas.');

    afiliarV3($yo, tiendaV3En(V3_CASA, 3))->assertCreated();
});

it('al guardar una dirección vuelve la regla de los tres alrededor', function () {
    [$yo, [$casa]] = vecinoUbicadoV3(V3_CASA);
    DB::table('user_addresses')->where('id', $casa)->update(['status' => 0]);
    Sanctum::actingAs($yo);

    foreach (range(1, 3) as $_) {
        afiliarV3($yo, tiendaV3En(V3_TRABAJO))->assertCreated();
    }

    DB::table('user_addresses')->where('id', $casa)->update(['status' => 1]);

    afiliarV3($yo, tiendaV3En(V3_CASA))->assertCreated()->assertJsonPath('affiliation.address_id', $casa);
    afiliarV3($yo, tiendaV3En(V3_TRABAJO))->assertUnprocessable()->assertJsonPath('reason', 'fuera_de_cobertura');
});

it('con direcciones guardadas, una retirada no sirve para afiliarse', function () {
    [$yo, [$casa, $trabajo]] = vecinoUbicadoV3(V3_CASA, V3_TRABAJO);
    DB::table('user_addresses')->where('id', $trabajo)->update(['status' => 0]);
    Sanctum::actingAs($yo);

    afiliarV3($yo, tiendaV3En(V3_TRABAJO), $trabajo)->assertUnprocessable()
        ->assertJsonPath('reason', 'sin_direccion')
        ->assertJsonPath('message', 'Esa dirección ya no está guardada. Elige otra y vuelve a intentarlo.');
    afiliarV3($yo, tiendaV3En(V3_CASA), $casa)->assertCreated();
});

it('el dueño de negocio afilia por teléfono a un cliente sin dirección, con tope global', function () {
    [$dueno] = Tiendas::conDueno();
    [$sinCasa] = vecinoUbicadoV3();
    Sanctum::actingAs($dueno);

    $this->postJson("/v1/negocio/clientes/{$sinCasa->getKey()}")->assertCreated();
    expect(DB::table('business_customers')->where('user_id', $sinCasa->getKey())->value('address_id'))->toBeNull();

    [$lleno] = vecinoUbicadoV3();
    foreach (range(1, 3) as $_) {
        DB::table('business_customers')->insert(['user_id' => $lleno->getKey(), 'business_id' => tiendaV3En(V3_TRABAJO)]);
    }

    $this->postJson("/v1/negocio/clientes/{$lleno->getKey()}")->assertUnprocessable()
        ->assertJsonPath('reason', 'tope_por_tipo')
        ->assertJsonPath('message', 'Este cliente ya tiene 3 tiendas afiliadas.');
});

it('el dueño de negocio afilia solo si su negocio llega a alguna dirección del cliente', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    [$lejano] = vecinoUbicadoV3(V3_TRABAJO);
    [$vecino, [, $casaDelVecino]] = vecinoUbicadoV3(V3_TRABAJO, V3_CASA);
    Sanctum::actingAs($dueno);

    $this->postJson("/v1/negocio/clientes/{$lejano->getKey()}")->assertUnprocessable()
        ->assertJsonPath('message', 'Tu negocio no llega a ninguna dirección de este cliente, por eso no se puede afiliar.');
    $this->postJson("/v1/negocio/clientes/{$vecino->getKey()}")->assertCreated();
    $this->postJson('/v1/businesses/affiliations/toggleBusinesses', [
        'user_id' => $lejano->getKey(), 'busines_id' => $negocio->getKey(),
    ])->assertUnprocessable()->assertJsonPath('reason', 'fuera_de_cobertura');

    expect((int) DB::table('business_customers')->where('user_id', $vecino->getKey())->value('address_id'))
        ->toBe($casaDelVecino);
});
