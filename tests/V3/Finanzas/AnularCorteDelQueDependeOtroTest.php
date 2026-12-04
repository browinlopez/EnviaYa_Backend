<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Services\PinDeEntrega;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// El corte nocturno deja un borrador por día: anular el de ayer no daña el de hoy que salió de él.
function corteDeHoy(string $tipo, int $id): int
{
    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();

    return (int) test()->postJson('/v1/admin/settlements', ['type' => $tipo, 'target_id' => $id, 'period_start' => $hoy, 'period_end' => $hoy])
        ->assertCreated()->json('id');
}

function anularCorte(int $id): TestResponse
{
    Sanctum::actingAs(Personas::con(4));

    return test()->deleteJson("/v1/admin/settlements/{$id}");
}

function unoEntregado(Pedidos $e): int
{
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);

    return $id;
}

function corteEnRojoDeLaTienda(Pedidos $e): int
{
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 1000000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    test()->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 50000])->assertOk();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    return corteDeHoy('business', $e->negocio->id);
}

it('el borrador en rojo que arrastró el corte siguiente no se anula: la tienda pagaría la deuda dos veces', function () {
    $e = Pedidos::armar();
    $ayer = corteEnRojoDeLaTienda($e);
    unoEntregado($e);
    $hoy = corteDeHoy('business', $e->negocio->id);
    expect(DB::table('settlements')->where('id', $hoy)->value('carried_from_id'))->toBe($ayer);

    anularCorte($ayer)->assertStatus(422);
    expect(DB::table('settlements')->where('id', $ayer)->value('status'))->toBe('draft');

    // Anulando primero el de hoy, el de ayer ya se puede anular.
    anularCorte($hoy)->assertOk();
    anularCorte($ayer)->assertOk();
});

it('el borrador del domiciliario del que partió el siguiente no se anula: su efectivo se perdería', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    unoEntregado($e);
    $ayer = corteDeHoy('domiciliary', $domi);
    unoEntregado($e);
    $hoy = corteDeHoy('domiciliary', $domi);

    anularCorte($ayer)->assertStatus(422);
    expect(DB::table('settlements')->where('id', $ayer)->value('status'))->toBe('draft')
        ->and(DB::table('settlement_items')->where('settlement_id', $ayer)->count())->toBe(1);

    anularCorte($hoy)->assertOk();
    anularCorte($ayer)->assertOk();
});

it('la base tampoco deja anular un corte del que depende otro vivo', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    unoEntregado($e);
    $ayer = corteDeHoy('domiciliary', $domi);
    unoEntregado($e);
    corteDeHoy('domiciliary', $domi);

    expect(fn () => DB::transaction(function () use ($ayer) {
        DB::table('settlement_items')->where('settlement_id', $ayer)->delete();
        DB::table('settlements')->where('id', $ayer)->update(['status' => 'cancelled']);
    }))->toThrow(QueryException::class, 'later live settlement');
});
