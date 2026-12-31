<?php

declare(strict_types=1);

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexCensus;
use App\Services\Conjuntos\CarteraDelConjunto;
use App\Services\Conjuntos\CensoDelConjunto;
use App\Services\Conjuntos\ModulosDelConjunto;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

// La cuota se cobra sola una vez al mes, y ni un Excel ni un corte nuevo la pierden o la repiten.
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow('2027-02-10 10:00:00');
});
afterEach(fn () => Carbon::setTestNow());

function conCuota(array $mas = []): Conjunto
{
    $c = Conjunto::armar();
    foreach (['censo', 'cartera', 'recaudo'] as $m) {
        app(ModulosDelConjunto::class)->cambiar($c->id, $m, true, (int) $c->dueno->getKey());
    }
    Sanctum::actingAs($c->dueno);
    foreach (['101' => 60, '102' => 40] as $apto => $k) {
        test()->putJson('/v1/conjunto/coeficientes', ['tower' => '1', 'apartment' => (string) $apto, 'coefficient' => $k])->assertOk();
    }
    test()->putJson('/v1/conjunto/recaudo/ajustes', ['due_day' => 10])->assertOk();
    test()->putJson('/v1/conjunto/cuotas', $mas + reglaDeLaCuota())->assertOk();

    return $c;
}

function reglaDeLaCuota(): array
{
    return ['is_on' => true, 'mode' => 'coeficiente', 'month_total' => 1000000, 'equal_amount' => null, 'concept' => 'Cuota de administración', 'charge_day' => 1, 'first_period' => '2027-03'];
}

function elDia(string $dia): void
{
    Carbon::setTestNow("{$dia} 10:00:00");
    test()->artisan('conjuntos:cobros')->assertSuccessful();
}

/** @return array<string, float> */
function saldosDe(Conjunto $c): array
{
    Sanctum::actingAs($c->dueno);

    return collect(test()->getJson('/v1/conjunto/cartera')->assertOk()->json('data'))->mapWithKeys(fn ($u) => ["a{$u['apartment']}" => (float) $u['saldo']])->all();
}

function pagoA(Conjunto $c, string $apto, int $valor, string $dia): void
{
    Carbon::setTestNow("{$dia} 12:00:00");
    Sanctum::actingAs($c->dueno);
    test()->postJson('/v1/conjunto/recaudo', ['tower' => '1', 'apartment' => $apto, 'amount' => $valor, 'paid_on' => $dia, 'method' => 'efectivo'])->assertCreated();
}

it('reparte por coeficiente y cobra el mes una sola vez, desde el mes escogido', function () {
    $c = conCuota();
    $ana = $c->vecino('1', '101');
    Sanctum::actingAs($ana);
    $this->putJson('/v1/mi-conjunto/censo', ['tenure' => 'propietario', 'vehicles' => [], 'pets' => []])->assertOk();
    app(CensoDelConjunto::class)->revisa($c->id, (int) ComplexCensus::where('complex_id', $c->id)->value('id'), (int) $c->dueno->getKey(), null);
    elDia('2027-02-28');
    expect(saldosDe($c))->toBe([]);
    elDia('2027-03-01');
    elDia('2027-03-01');
    elDia('2027-03-02');
    expect(saldosDe($c))->toBe(['a101' => 600000.0, 'a102' => 400000.0]);
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->tipo === 'cartera_actualizada' && ! str_contains($j->mensaje, '600'));
    $this->getJson('/v1/conjunto/cuotas')->assertJsonPath('data.cobros.0.units', 2)->assertJsonPath('data.cobros.0.total', 1000000)->assertJsonPath('data.proximo', '2027-04-01');
    Sanctum::actingAs($ana);
    $this->getJson('/v1/mi-conjunto/cartera')->assertJsonPath('data.saldo', 600000)->assertJsonPath('data.items.0.concept', 'Cuota de administración');
    elDia('2027-04-01');
    expect(saldosDe($c)['a101'])->toBe(1200000.0);
});

it('respeta la cuota a mano, el que no paga y los cobros fijos', function () {
    $c = conCuota(['mode' => 'igual', 'equal_amount' => 200000, 'month_total' => null]);
    $this->putJson('/v1/conjunto/cuotas/apartamentos', ['tower' => '1', 'apartment' => '101', 'amount' => 0])->assertOk();
    $this->putJson('/v1/conjunto/cuotas/apartamentos', ['tower' => '1', 'apartment' => '102', 'amount' => 150000])->assertOk();
    $this->putJson('/v1/conjunto/cuotas/apartamentos', ['tower' => '2', 'apartment' => '201', 'amount' => 90000])->assertOk();
    $this->putJson('/v1/conjunto/cuotas/apartamentos', ['tower' => '2', 'apartment' => '201', 'amount' => null])->assertOk();
    $fijo = ['tower' => '1', 'apartment' => '101', 'concept' => 'Parqueadero', 'amount' => 50000];
    $this->postJson('/v1/conjunto/cuotas/fijos', $fijo)->assertCreated();
    $this->postJson('/v1/conjunto/cuotas/fijos', $fijo)->assertStatus(409);
    elDia('2027-03-01');
    expect(saldosDe($c))->toBe(['a101' => 50000.0, 'a102' => 150000.0]);
    $id = $this->getJson('/v1/conjunto/cuotas/apartamentos?apartamento=101')->assertJsonPath('data.0.fee', 0)->assertJsonPath('data.0.by_hand', true)->json('data.0.extras.0.id');
    $this->postJson("/v1/conjunto/cuotas/fijos/{$id}/quitar")->assertOk();
    elDia('2027-04-01');
    expect(saldosDe($c))->toBe(['a101' => 50000.0, 'a102' => 300000.0]);
});

it('no se prende si los coeficientes no suman 100 ni hacia atrás', function () {
    $c = conCuota();
    $this->putJson('/v1/conjunto/cuotas', ['is_on' => false] + reglaDeLaCuota())->assertOk();
    $this->putJson('/v1/conjunto/cuotas', ['first_period' => '2027-01'] + reglaDeLaCuota())->assertStatus(409);
    $this->putJson('/v1/conjunto/coeficientes', ['tower' => '1', 'apartment' => '102', 'coefficient' => 30])->assertOk();
    $this->putJson('/v1/conjunto/cuotas', reglaDeLaCuota())->assertStatus(409)->assertJsonPath('message', 'Los coeficientes suman 90 % y deben sumar 100 %.');
    Sanctum::actingAs($c->celador);
    $this->getJson('/v1/conjunto/cuotas')->assertForbidden();
});

it('si el Excel ya trae la cuota no la repite, y la administración puede cobrarla igual', function () {
    $c = conCuota();
    Carbon::setTestNow('2027-03-01 07:00:00');
    $this->postJson('/v1/conjunto/cartera/cortes', ['corte' => '2027-03-01', 'copiar' => false])->assertCreated();
    $this->postJson('/v1/conjunto/cartera/renglones', ['torre' => '1', 'apartamento' => '101', 'concepto' => 'Administración', 'periodo' => '2027-03', 'saldo' => 600000])->assertCreated();
    elDia('2027-03-01');
    expect(saldosDe($c))->toBe(['a101' => 600000.0]);
    $this->getJson('/v1/conjunto/cuotas')->assertJsonPath('data.cobros.0.status', 'omitido');
    $this->postJson('/v1/conjunto/cuotas/cobros', ['kind' => 'cuota', 'period' => '2027-03'])->assertOk()->assertJsonPath('message', 'Cobrado a 2 apartamentos.');
    expect(saldosDe($c))->toBe(['a101' => 1200000.0, 'a102' => 400000.0]);
    $this->postJson('/v1/conjunto/cuotas/cobros', ['kind' => 'cuota', 'period' => '2027-03'])->assertStatus(409);
});

it('un corte nuevo no pierde ni repite cobros ni pagos, y quien pagó de más queda con saldo a favor', function () {
    $c = conCuota();
    elDia('2027-03-01');
    pagoA($c, '101', 100000, '2027-03-05');
    pagoA($c, '102', 450000, '2027-03-05');
    $antes = saldosDe($c);
    expect($antes)->toBe(['a101' => 500000.0, 'a102' => -50000.0]);
    Carbon::setTestNow('2027-03-20 10:00:00');
    $this->postJson('/v1/conjunto/cartera/cortes', ['corte' => '2027-03-20', 'copiar' => true])->assertCreated();
    expect(saldosDe($c))->toBe($antes);
    $this->postJson('/v1/conjunto/cartera/cortes', ['corte' => '2027-03-02', 'copiar' => true])->assertStatus(409);
    // El Excel con corte de fin de mes anterior no borra la cuota que se cobró después.
    $this->postJson('/v1/conjunto/cartera/cortes', ['corte' => '2027-02-28', 'copiar' => false])->assertCreated();
    expect(saldosDe($c))->toBe($antes);
});

it('anular el mes lo quita a todos, y el sistema no lo vuelve a cobrar solo', function () {
    $c = conCuota();
    elDia('2027-03-01');
    Sanctum::actingAs($c->dueno);
    $r = $this->getJson('/v1/conjunto/cartera')->json('data.0.items.0');
    expect($r['id'])->toBeNull();
    $this->postJson("/v1/conjunto/cuotas/cargos/{$r['charge_id']}/anular", ['motivo' => 'Está exento'])->assertOk();
    expect(saldosDe($c))->toBe(['a102' => 400000.0]);
    $id = $this->getJson('/v1/conjunto/cuotas')->json('data.cobros.0.id');
    $this->postJson("/v1/conjunto/cuotas/cobros/{$id}/anular", ['motivo' => 'El total estaba mal'])->assertOk();
    elDia('2027-03-02');
    expect(saldosDe($c))->toBe([]);
    Sanctum::actingAs(Conjunto::armar()->dueno);
    $this->postJson("/v1/conjunto/cuotas/cobros/{$id}/anular", ['motivo' => 'No es mío'])->assertForbidden();
});

it('cobra intereses del mes que cerró: lo viejo completo y lo del mes desde que venció', function () {
    $c = conCuota();
    $this->putJson('/v1/conjunto/cuotas/mora', ['late_on' => true, 'grace_days' => 0])->assertOk();
    elDia('2027-03-01');
    // Pagó tarde, pero antes de que el mes cerrara.
    pagoA($c, '102', 400000, '2027-03-28');
    elDia('2027-04-01');
    Queue::assertPushed(AvisarAlConjunto::class, fn ($j) => $j->mensaje === 'Falta la tasa de mora de marzo. Sin ella no se cobran intereses.');
    Sanctum::actingAs($c->dueno);
    $this->putJson('/v1/conjunto/cuotas/tasas', ['period' => '2027-03', 'rate' => 2])->assertOk();
    elDia('2027-04-01');
    elDia('2027-04-02');
    // 600.000 × 2 % × 21/31 = 8.129; a 102 solo le queda abril.
    expect(saldosDe($c))->toBe(['a101' => 1208129.0, 'a102' => 400000.0]);
    $this->putJson('/v1/conjunto/cuotas/tasas', ['period' => '2027-03', 'rate' => 1])->assertStatus(409);

    // Abril: el pago cubre primero los intereses. (508.129 viejo + 600.000 × 20/30) × 2 %.
    pagoA($c, '101', 100000, '2027-04-15');
    $this->putJson('/v1/conjunto/cuotas/tasas', ['period' => '2027-04', 'rate' => 2])->assertOk();
    elDia('2027-05-01');
    expect(saldosDe($c)['a101'])->toBe(1208129.0 - 100000 + 18163 + 600000);
});

it('con días de gracia no hay intereses del mes, y nunca corren hacia atrás', function () {
    $c = conCuota();
    elDia('2027-03-01');
    Sanctum::actingAs($c->dueno);
    $this->putJson('/v1/conjunto/cuotas/mora', ['late_on' => true, 'grace_days' => 30])->assertOk();
    $this->putJson('/v1/conjunto/cuotas/tasas', ['period' => '2027-03', 'rate' => 2])->assertOk();
    $this->putJson('/v1/conjunto/cuotas/tasas', ['period' => '2027-04', 'rate' => 2])->assertOk();
    elDia('2027-04-01');
    expect(saldosDe($c)['a101'])->toBe(1200000.0);
    elDia('2027-05-01');
    // Solo lo de marzo: 600.000 × 2 %.
    expect(saldosDe($c)['a101'])->toBe(1812000.0);
});

it('quien aún está a tiempo de pagar no está en mora', function () {
    $c = conCuota();
    elDia('2027-03-01');
    $mora = fn () => app(CarteraDelConjunto::class)->vencidos($c->id);
    expect($mora())->toBe([]);
    Carbon::setTestNow('2027-03-11 10:00:00');
    expect(array_values($mora()))->toEqual([600000, 400000]);
    expect(DB::table('complex_charges')->where('complex_id', $c->id)->count())->toBe(2);
});
