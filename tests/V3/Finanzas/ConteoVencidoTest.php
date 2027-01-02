<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Ventas\Pedidos;

// Una tienda que fía, con $7.000 del mostrador en efectivo contados a las 10:30.
function contadaALasDiezYMedia(): Pedidos
{
    Carbon::setTestNow(Carbon::parse('2027-01-05 10:00:00', 'America/Bogota'));
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    test()->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 20000])->assertOk();
    venderParaElConteo($e, 'efectivo', 2)->assertCreated();

    Carbon::setTestNow(Carbon::parse('2027-01-05 10:30:00', 'America/Bogota'));
    test()->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 7000])->assertCreated();
    Carbon::setTestNow(Carbon::parse('2027-01-05 11:00:00', 'America/Bogota'));

    return $e;
}

/** @param array<string, mixed> $mas */
function venderParaElConteo(Pedidos $e, string $forma, int $cuantos, array $mas = []): TestResponse
{
    return test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => $cuantos]], 'forma_de_pago' => $forma,
    ] + $mas, ['Idempotency-Key' => (string) Str::uuid()]);
}

function cierreConConteo(): TestResponse
{
    return test()->getJson('/v1/negocio/cierre-del-dia')->assertOk();
}

it('recién contada la caja el conteo vale', function () {
    contadaALasDiezYMedia();

    cierreConConteo()->assertJsonPath('conteo_vencido', false)->assertJsonPath('cuadre.diferencia', 0);
    $this->getJson('/v1/negocio/ingresos')->assertOk()->assertJsonPath('hoy_caja_contada', true);
});

it('una venta en efectivo después del conteo lo vence; al volver a contar vale otra vez', function () {
    $e = contadaALasDiezYMedia();
    venderParaElConteo($e, 'efectivo', 1)->assertCreated();

    cierreConConteo()->assertJsonPath('conteo_vencido', true)->assertJsonPath('cuadre.esperado', 7000)
        ->assertJsonPath('caja.debes_tener', 10500);
    // Lo que entró: el efectivo vuelve a esconderse hasta recontar.
    $this->getJson('/v1/negocio/ingresos')->assertOk()->assertJsonPath('hoy_caja_contada', false);

    Carbon::setTestNow(Carbon::parse('2027-01-05 11:10:00', 'America/Bogota'));
    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 10500])->assertCreated();
    cierreConConteo()->assertJsonPath('conteo_vencido', false);
    $this->getJson('/v1/negocio/ingresos')->assertOk()->assertJsonPath('hoy_caja_contada', true);
});

it('un abono por QR después del conteo lo vence aunque la caja espere lo mismo', function () {
    $e = contadaALasDiezYMedia();
    venderParaElConteo($e, 'fiado', 2, ['cliente_id' => $e->vecino->getKey()])->assertCreated();
    // Lo fiado no es plata que entra: no vence el conteo.
    cierreConConteo()->assertJsonPath('conteo_vencido', false);

    $this->postJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/abonos', ['amount' => 2000, 'como_pago' => 'transferencia'])
        ->assertCreated();

    cierreConConteo()->assertJsonPath('conteo_vencido', true)->assertJsonPath('caja.debes_tener', 7000);
});

it('una devolución después del conteo lo vence aunque la caja espere lo mismo', function () {
    // Sin hora fija: la devolución toma la hora de la base (el inicio de la transacción de la prueba).
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 20000])->assertOk();
    $venta = (int) venderParaElConteo($e, 'fiado', 2, ['cliente_id' => $e->vecino->getKey()])->assertCreated()
        ->json('data.venta_id');
    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 0])->assertCreated();
    DB::table('cash_day_counts')->update(['created_at' => DB::raw("now() - interval '1 minute'")]);
    cierreConConteo()->assertJsonPath('conteo_vencido', false);

    $this->postJson("/v1/negocio/ventas-mostrador/{$venta}/devolucion", [
        'lineas' => [['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    cierreConConteo()->assertJsonPath('conteo_vencido', true)->assertJsonPath('caja.debes_tener', 0);
});

it('sin conteo no hay nada vencido', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-05 10:00:00', 'America/Bogota'));
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    venderParaElConteo($e, 'efectivo', 1)->assertCreated();

    cierreConConteo()->assertJsonPath('cuadre', null)->assertJsonPath('conteo_vencido', false);
});
