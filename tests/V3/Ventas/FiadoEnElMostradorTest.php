<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// Decisión del dueño (2026-12-29): el Mostrador fía a quien tiene cupo; si pasa el cupo, no vende.
function conCupoDeFiado(Pedidos $e, float $cupo): void
{
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    test()->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => $cupo])->assertOk();
}

function fiarEnElMostrador(Pedidos $e, int $arroces, ?int $cliente)
{
    Sanctum::actingAs($e->dueno);

    return test()->postJson('/v1/negocio/ventas-mostrador', array_filter([
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => $arroces]],
        'forma_de_pago' => 'fiado',
        'cliente_id' => $cliente,
    ]), ['Idempotency-Key' => (string) Str::uuid()]);
}

function loQueDebe(Pedidos $e): float
{
    return (float) DB::table('v_store_credit_balances')->where('business_id', $e->negocio->id)
        ->where('user_id', $e->vecino->getKey())->value('balance');
}

it('fía en el Mostrador a un cliente con cupo y lo carga a su libro', function () {
    $e = Pedidos::armar();
    conCupoDeFiado($e, 20000);

    $r = fiarEnElMostrador($e, 2, $e->vecino->getKey())->assertCreated()
        ->assertJsonPath('data.forma_de_pago', 'fiado')
        ->assertJsonPath('data.fiado_a', $e->vecino->name);
    $venta = (int) $r->json('data.venta_id');

    expect(loQueDebe($e))->toBe(7000.0)
        ->and((int) DB::table('buyers')->where('id', DB::table('sales')->where('id', $venta)->value('buyer_id'))->value('user_id'))
        ->toBe((int) $e->vecino->getKey())
        // Lo fiado no entra a la caja: no hay movimiento de efectivo.
        ->and(DB::table('cash_register_movements')->where('event_key', 'venta:'.$venta)->count())->toBe(0);
});

it('si pasa el cupo no vende y dice cuánto le queda', function () {
    $e = Pedidos::armar();
    conCupoDeFiado($e, 5000);
    $antes = DB::table('sales')->count();
    $nombre = explode(' ', trim((string) $e->vecino->name))[0];

    fiarEnElMostrador($e, 2, $e->vecino->getKey())->assertStatus(422)
        ->assertJsonPath('message', "A {$nombre} le quedan \$5.000 de cupo.");

    expect(DB::table('sales')->count())->toBe($antes)->and(loQueDebe($e))->toBe(0.0);
});

it('no fía a quien no tiene cupo ni sin escoger el cliente', function () {
    $e = Pedidos::armar();
    conCupoDeFiado($e, 20000);
    $otro = Pedidos::armar()->vecino;

    fiarEnElMostrador($e, 1, null)->assertStatus(422)->assertJsonValidationErrors('cliente_id');
    fiarEnElMostrador($e, 1, $otro->getKey())->assertStatus(422)
        ->assertJsonPath('message', explode(' ', trim((string) $otro->name))[0].' no tiene cupo de fiado en tu tienda.');
});

it('el Mostrador ofrece «Fiado» solo si la tienda tiene a quién fiarle', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $formas = fn () => collect(test()->getJson('/v1/negocio/ventas-mostrador/formas-de-pago')->assertOk()->json('data'))->pluck('forma')->all();

    expect($formas())->not->toContain('fiado');
    conCupoDeFiado($e, 20000);
    expect($formas())->toContain('fiado');
});

it('el Cierre del día muestra lo fiado en el Mostrador y no lo cuenta como efectivo', function () {
    $e = Pedidos::armar();
    conCupoDeFiado($e, 20000);
    fiarEnElMostrador($e, 2, $e->vecino->getKey())->assertCreated();

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()
        ->assertJsonPath('mostrador.fiado', 7000)
        ->assertJsonPath('mostrador.efectivo', 0);
});

// Decisión del dueño (2026-12-30): lo fiado es venta, no ingreso; el abono entra el día del pago.
it('lo fiado no suma al ingreso del día y el abono sí; las ventas siguen contándolo', function () {
    $e = Pedidos::armar();
    conCupoDeFiado($e, 20000);
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    fiarEnElMostrador($e, 2, $e->vecino->getKey())->assertCreated();

    $ingresos = fn () => test()->getJson('/v1/negocio/ingresos')->assertOk()->json();
    $medios = fn (array $i) => collect($i['por_medio_hoy'])->pluck('total', 'medio')->map(fn ($t) => (float) $t)->all();
    $hoy = $ingresos();
    expect((float) $hoy['hoy'])->toBe(3500.0)
        ->and((float) $hoy['hoy_mostrador'])->toBe(3500.0)
        ->and((float) $hoy['hoy_abonos'])->toBe(0.0)
        ->and((float) $hoy['current_week_income'])->toBe(3500.0)
        ->and($medios($hoy))->toEqual(['Efectivo' => 3500.0])
        // Ventas sí son dos: el ticket va sobre lo vendido.
        ->and((int) $hoy['ventas_hoy'])->toBe(2)
        ->and((float) $hoy['ticket_promedio'])->toBe(5250.0);

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/abonos', ['amount' => 5000],
        ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    $hoy = $ingresos();
    expect((float) $hoy['hoy'])->toBe(8500.0)
        ->and((float) $hoy['hoy_mostrador'])->toBe(8500.0)
        ->and((float) $hoy['hoy_abonos'])->toBe(5000.0)
        ->and((float) $hoy['current_week_income'])->toBe(8500.0)
        ->and((float) $hoy['monthly_income'])->toBe(8500.0)
        ->and($medios($hoy))->toEqual(['Abonos al fiado' => 5000.0, 'Efectivo' => 3500.0]);

    // «Ventas hoy» del panel sí cuenta lo fiado: es venta.
    expect((float) test()->getJson('/v1/negocio/me')->assertOk()->json('stats.venta_hoy'))->toBe(10500.0);
});
