<?php

declare(strict_types=1);

use App\Models\Negocio\GastoDelNegocio;
use App\Services\CuentaDelNegocio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

afterEach(fn () => Carbon::setTestNow());

// El 24 de noviembre: los fijos del mes cuentan 24 de 30 días.
function aLas24DeNoviembre(): void
{
    Carbon::setTestNow(Carbon::parse('2026-11-24 12:00:00', 'America/Bogota'));
}

/** @param array<string, mixed> $datos */
function gastoV3(int $negocio, array $datos): GastoDelNegocio
{
    return GastoDelNegocio::create($datos + [
        'business_id' => $negocio, 'type' => 'electricity', 'name' => 'Luz', 'amount' => 3000,
        'frequency' => 'monthly', 'starts_at' => '2026-11-01',
    ]);
}

it('crea, lista, cambia y quita gastos en español sobre business_expenses y monthly_expenses', function () {
    aLas24DeNoviembre();
    [$dueno, $negocio] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);
    $clave = fn () => ['Idempotency-Key' => (string) Str::uuid()];

    $luz = $this->postJson('/v1/negocio/gastos', ['tipo' => 'luz', 'monto' => 80000, 'frecuencia' => 'mensual'], $clave())
        ->assertCreated()->assertJsonPath('nombre', 'Luz')->assertJsonPath('desde', '2026-11-01')
        ->assertJsonPath('frecuencia', 'mensual')->json('gasto_id');
    $this->postJson('/v1/negocio/gastos', ['tipo' => 'otro', 'nombre' => 'Nevera', 'monto' => 120000,
        'frecuencia' => 'una_vez', 'fecha' => '2026-11-10'], $clave())->assertCreated()->assertJsonPath('desde', '2026-11-10');
    $this->postJson('/v1/negocio/gastos', ['tipo' => 'arriendo', 'monto' => 900000, 'frecuencia' => 'mensual'], $clave())
        ->assertCreated();

    expect(DB::table('business_expenses')->where('id', $luz)->first(['type', 'frequency', 'business_id']))
        ->toEqual((object) ['type' => 'electricity', 'frequency' => 'monthly', 'business_id' => $negocio->id]);

    $lista = $this->getJson('/v1/negocio/gastos')->assertOk();
    expect(array_column($lista->json('gastos'), 'nombre'))->toBe(['Arriendo', 'Luz', 'Nevera'])
        ->and(array_keys($lista->json('gastos.0')))->toBe([
            'gasto_id', 'tipo', 'nombre', 'monto', 'monto_este_mes', 'cambiado_este_mes', 'frecuencia', 'desde',
        ])
        ->and($lista->json('gastos.1.tipo'))->toBe('luz')
        ->and($lista->json('tipos.luz'))->toBe('Luz');

    // Solo este mes: el recibo vino distinto; sin la marca cambia en adelante y el del mes se va.
    $this->putJson("/v1/negocio/gastos/{$luz}", ['monto' => 95000, 'solo_este_mes' => true])->assertOk()
        ->assertJsonPath('monto', 80000)->assertJsonPath('monto_este_mes', 95000)->assertJsonPath('cambiado_este_mes', true);
    expect(DB::table('monthly_expenses')->where('expense_id', $luz)->value('period'))->toBe('2026-11');
    $this->putJson("/v1/negocio/gastos/{$luz}", ['monto' => 85000, 'nombre' => 'Luz del local'])->assertOk()
        ->assertJsonPath('monto_este_mes', 85000)->assertJsonPath('nombre', 'Luz del local');
    expect(DB::table('monthly_expenses')->where('expense_id', $luz)->exists())->toBeFalse();

    // Lo anotado este mes se borra, con el valor del mes que tuviera.
    $this->putJson("/v1/negocio/gastos/{$luz}", ['monto' => 90000, 'solo_este_mes' => true])->assertOk();
    $this->deleteJson("/v1/negocio/gastos/{$luz}")->assertOk()->assertJsonPath('message', 'Gasto quitado.');
    expect(DB::table('business_expenses')->where('id', $luz)->exists())->toBeFalse()
        ->and(DB::table('monthly_expenses')->where('expense_id', $luz)->exists())->toBeFalse();
});

it('un fijo de meses atrás no se borra al quitarlo: termina el mes pasado y octubre sigue contándolo', function () {
    aLas24DeNoviembre();
    [$dueno, $negocio] = Tiendas::conDueno();
    $g = gastoV3($negocio->id, ['type' => 'internet', 'name' => 'Internet', 'amount' => 60000, 'starts_at' => '2026-09-01']);
    DB::table('monthly_expenses')->insert(['expense_id' => $g->id, 'period' => '2026-10', 'amount' => 70000]);

    Sanctum::actingAs($dueno);
    $this->deleteJson("/v1/negocio/gastos/{$g->id}")->assertOk();

    expect(GastoDelNegocio::findOrFail($g->id)->ends_at->toDateString())->toBe('2026-10-31');
    $this->getJson('/v1/negocio/gastos')->assertOk()->assertJsonCount(0, 'gastos');

    $cuenta = app(CuentaDelNegocio::class);
    expect($cuenta->para($negocio->id, 'mes', Carbon::parse('2026-10-15'))['gastos'])->toBe(70000.0)
        ->and($cuenta->para($negocio->id, 'mes', now())['gastos'])->toBe(0.0);
});

it('otra tienda no ve, no cambia ni quita los gastos ajenos', function () {
    aLas24DeNoviembre();
    [, $negocio] = Tiendas::conDueno();
    $g = gastoV3($negocio->id, []);
    [$otro] = Tiendas::conDueno();
    Sanctum::actingAs($otro);

    $this->getJson('/v1/negocio/gastos')->assertOk()->assertJsonCount(0, 'gastos');
    $this->putJson("/v1/negocio/gastos/{$g->id}", ['monto' => 1])->assertNotFound();
    $this->deleteJson("/v1/negocio/gastos/{$g->id}")->assertNotFound();
    expect((float) GastoDelNegocio::findOrFail($g->id)->amount)->toBe(3000.0);
});

it('los fijos cuentan por los días del rango hasta hoy y el valor del mes manda sobre el de siempre', function () {
    aLas24DeNoviembre();
    [, $negocio] = Tiendas::conDueno();
    $arriendo = gastoV3($negocio->id, ['type' => 'rent', 'name' => 'Arriendo', 'amount' => 300000, 'starts_at' => '2026-10-01']);
    DB::table('monthly_expenses')->insert(['expense_id' => $arriendo->id, 'period' => '2026-11', 'amount' => 330000]);
    $cuenta = app(CuentaDelNegocio::class);

    $octubre = $cuenta->para($negocio->id, 'mes', Carbon::parse('2026-10-15'));
    $noviembre = $cuenta->para($negocio->id, 'mes', now());
    $semana = $cuenta->para($negocio->id, 'semana', now());

    expect($octubre['gastos'])->toBe(300000.0)->and($octubre['gastos_hasta'])->toBe('2026-10-31')
        ->and($noviembre['gastos'])->toBe(264000.0)->and($noviembre['gastos_hasta'])->toBe('2026-11-24')
        // Semana del 23 al 29, pero es el 24: 2 de 30 días.
        ->and($semana['gastos'])->toBe(22000.0)
        ->and($noviembre['gastos_detalle'])->toBe([['gasto_id' => $arriendo->id, 'tipo' => 'arriendo', 'nombre' => 'Arriendo', 'monto' => 264000.0]]);
});

it('«cuánto te queda» resta costo, comisión y gastos a lo vendido en la app y el mostrador', function () {
    // Hoy a mediodía: el saldo del kardex nace con la hora de la base; la fecha fija ha de ser hoy.
    Carbon::setTestNow(Carbon::today('America/Bogota')->setTime(12, 0));
    $mes = now()->startOfMonth()->toDateString();
    $e = Pedidos::armar();
    DB::table('business_products')->where('id', $e->arroz->id)->update(['unit_cost' => 2000]);
    $id = Flota::despachado($e, null, 2);
    Flota::entregar($e, $id, $e->domi);
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    gastoV3($e->negocio->id, ['starts_at' => $mes]);
    gastoV3($e->negocio->id, ['type' => 'other', 'name' => 'Nevera', 'amount' => 1000, 'frequency' => 'one_time', 'starts_at' => $mes]);
    $comision = (float) DB::table('sales')->where('id', $id)->value('platform_fee');
    $gastos = round(round(3000 * now()->day / now()->daysInMonth, 2) + 1000, 2);

    $r = $this->getJson('/v1/negocio/cuanto-te-queda?periodo=mes')->assertOk();

    expect((float) $r->json('ventas'))->toBe(10500.0)
        ->and((float) $r->json('ventas_app'))->toBe(7000.0)
        ->and((float) $r->json('ventas_mostrador'))->toBe(3500.0)
        ->and($r->json('pedidos'))->toBe(1)
        ->and($r->json('ventas_en_mostrador'))->toBe(1)
        ->and((float) $r->json('costo_de_lo_vendido'))->toBe(6000.0)
        ->and((float) $r->json('gastos'))->toBe($gastos)
        ->and((float) $r->json('comision'))->toBe($comision)
        ->and((float) $r->json('queda'))->toBe(round(10500 - 6000 - $comision - $gastos, 2))
        ->and(array_column($r->json('gastos_detalle'), 'tipo'))->toBe(['luz', 'otro']);

    $costos = $this->getJson('/v1/negocio/costos')->assertOk();
    expect($costos->json('productos.0.products_id'))->toBe($e->arroz->product_id)
        ->and($costos->json('productos.0.vendidos'))->toBe(1);
});
