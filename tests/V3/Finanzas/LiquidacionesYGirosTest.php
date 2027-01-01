<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Services\CustodiaDeEfectivo;
use App\Services\PinDeEntrega;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

function corteDe(string $tipo, int $id): TestResponse
{
    $hoy = now()->toDateString();

    return test()->postJson('/v1/admin/settlements', ['type' => $tipo, 'target_id' => $id, 'period_start' => $hoy, 'period_end' => $hoy]);
}

function entregados(Pedidos $e, int $cuantos): array
{
    $ids = [];
    for ($i = 0; $i < $cuantos; $i++) {
        $ids[] = $id = Flota::despachado($e);
        Flota::entregar($e, $id, $e->domi);
    }

    return $ids;
}

it('el corte de la tienda reúne sus ventas, se aprueba y se gira por partes hasta el tope', function () {
    $e = Pedidos::armar();
    $ids = entregados($e, 2);
    $otra = Pedidos::armar();
    entregados($otra, 1);
    Sanctum::actingAs(Personas::con(4));

    $liq = (int) corteDe('business', $e->negocio->id)->assertCreated()
        ->assertJsonPath('message', 'Liquidación generada con 2 pedido(s).')->json('id');

    $ventas = DB::table('sales')->whereIn('id', $ids)->get();
    $neto = round($ventas->sum(fn ($v) => (float) $v->subtotal - (float) $v->discount - (float) $v->platform_fee), 2);
    $corte = $this->getJson("/v1/admin/settlements/{$liq}")->assertOk()
        ->assertJsonPath('type', 'business')->assertJsonPath('state', 0)->assertJsonPath('orders_count', 2)
        ->assertJsonPath('net_payable', number_format($neto, 2, '.', ''))->assertJsonPath('outstanding', number_format($neto, 2, '.', ''))
        ->assertJsonCount(2, 'items')->assertJsonCount(0, 'payouts');
    expect(collect($corte->json('items'))->pluck('order_id')->sort()->values()->all())->toBe($ids);

    // Antes de aprobar no hay giro; la otra tienda no entra; la misma venta no se liquida dos veces.
    $this->postJson("/v1/admin/settlements/{$liq}/payouts", ['amount' => 100, 'reference' => 'TR-1'])->assertStatus(422);
    corteDe('business', $e->negocio->id)->assertStatus(422);
    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 1, 'notes' => 'Revisado'])->assertOk();

    $this->postJson("/v1/admin/settlements/{$liq}/payouts", ['amount' => 1000, 'reference' => 'TR-1', 'channel' => 'nequi'])
        ->assertCreated()->assertJsonPath('paid', '1000.00')->assertJsonPath('state', 1)
        ->assertJsonPath('payout.channel', 'nequi')->assertJsonPath('payout.reference', 'TR-1');
    $this->postJson("/v1/admin/settlements/{$liq}/payouts", ['amount' => $neto, 'reference' => 'TR-2'])
        ->assertStatus(422);
    $this->postJson("/v1/admin/settlements/{$liq}/payouts", ['amount' => 10, 'reference' => 'TR-1', 'channel' => 'nequi'])
        ->assertStatus(422)->assertJsonPath('message', 'Esa referencia ya está registrada en otro giro.');

    // El panel de hoy: «pagada» con referencia gira lo que falta.
    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 2, 'payment_reference' => 'TR-3'])->assertOk();
    $this->getJson("/v1/admin/settlements/{$liq}")->assertJsonPath('state', 2)->assertJsonPath('outstanding', '0.00')
        ->assertJsonPath('payment_reference', 'TR-3')->assertJsonCount(2, 'payouts');
    $this->getJson('/v1/admin/settlements?state=2')->assertOk()->assertJsonPath('data.0.id', $liq);

    // Aprobado y pagado ya no se toca, ni se anula, ni se borra.
    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 3])->assertStatus(422);
    $this->deleteJson("/v1/admin/settlements/{$liq}")->assertStatus(422);
    expect((float) DB::table('v_settlement_payouts')->where('settlement_id', $liq)->value('outstanding'))->toBe(0.0);
});

it('un borrador a favor de la tienda se aprueba y se gira entero en un solo paso', function () {
    $e = Pedidos::armar();
    entregados($e, 1);
    Sanctum::actingAs(Personas::con(4));

    $liq = (int) corteDe('business', $e->negocio->id)->assertCreated()->json('id');
    $neto = $this->getJson("/v1/admin/settlements/{$liq}")->json('net_payable');

    // Sin referencia no aprueba nada: el corte sigue en borrador.
    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 2])->assertStatus(422);
    $this->getJson("/v1/admin/settlements/{$liq}")->assertJsonPath('state', 0);

    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 2, 'payment_reference' => 'NEQ-9', 'payment_channel' => 'nequi'])
        ->assertOk();
    $this->getJson("/v1/admin/settlements/{$liq}")->assertJsonPath('state', 2)->assertJsonPath('outstanding', '0.00')
        ->assertJsonCount(1, 'payouts')->assertJsonPath('payouts.0.amount', $neto)
        ->assertJsonPath('payouts.0.channel', 'nequi')->assertJsonPath('payouts.0.reference', 'NEQ-9');
    expect(DB::table('settlements')->where('id', $liq)->value('approved_at'))->not->toBeNull();
});

it('aprobar y girar en un paso no deja el corte aprobado si el giro falla', function () {
    $e = Pedidos::armar();
    entregados($e, 1);
    $f = Pedidos::armar();
    entregados($f, 1);
    Sanctum::actingAs(Personas::con(4));

    // Una referencia ya usada hace fallar el giro.
    $otro = (int) corteDe('business', $e->negocio->id)->assertCreated()->json('id');
    $this->putJson("/v1/admin/settlements/{$otro}", ['state' => 2, 'payment_reference' => 'TR-REPETIDA'])->assertOk();
    $liq = (int) corteDe('business', $f->negocio->id)->assertCreated()->json('id');

    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 2, 'payment_reference' => 'TR-REPETIDA'])
        ->assertStatus(422)->assertJsonPath('message', 'Esa referencia ya está registrada en otro giro.');
    $this->getJson("/v1/admin/settlements/{$liq}")->assertJsonPath('state', 0)->assertJsonCount(0, 'payouts');
    expect(DB::table('settlements')->where('id', $liq)->value('status'))->toBe('draft');
});

it('un borrador en rojo no se aprueba y gira en un paso', function () {
    $e = Pedidos::armar();
    entregados($e, 1);
    Sanctum::actingAs(Personas::con(4));

    $liq = (int) corteDe('domiciliary', Flota::domiId($e->domi))->assertCreated()->json('id');
    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 2, 'payment_reference' => 'X-1'])
        ->assertStatus(422)->assertJsonPath('message', 'Este corte no tiene saldo a favor: no hay nada que girar.');
    expect(DB::table('settlements')->where('id', $liq)->value('status'))->toBe('draft');
});

it('borrar un borrador lo anula y suelta sus ventas para el siguiente corte', function () {
    $e = Pedidos::armar();
    entregados($e, 1);
    Sanctum::actingAs(Personas::con(4));

    $liq = (int) corteDe('business', $e->negocio->id)->assertCreated()->json('id');
    $this->deleteJson("/v1/admin/settlements/{$liq}")->assertOk()->assertJsonPath('message', 'Liquidación eliminada.');

    expect(DB::table('settlements')->where('id', $liq)->value('status'))->toBe('cancelled')
        ->and(DB::table('settlement_items')->where('settlement_id', $liq)->count())->toBe(0);
    $this->getJson("/v1/admin/settlements/{$liq}")->assertJsonPath('state', 3);
    corteDe('business', $e->negocio->id)->assertCreated();
});

it('el corte del domiciliario resta el efectivo que recaudó y en rojo no se gira', function () {
    $e = Pedidos::armar();
    $ids = entregados($e, 1);
    Sanctum::actingAs(Personas::con(4));

    $liq = (int) corteDe('domiciliary', Flota::domiId($e->domi))->assertCreated()->json('id');
    $venta = DB::table('sales')->where('id', $ids[0])->first();
    $efectivo = (float) DB::table('cash_movements')->where('sale_id', $ids[0])->where('type', 'collection')->value('amount');

    $this->getJson("/v1/admin/settlements/{$liq}")->assertJsonPath('type', 'domiciliary')
        ->assertJsonPath('domiciliary_id', Flota::domiId($e->domi))
        ->assertJsonPath('net_payable', number_format((float) $venta->courier_fee - $efectivo, 2, '.', ''));
    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 1])->assertOk();
    $this->postJson("/v1/admin/settlements/{$liq}/payouts", ['amount' => 1, 'reference' => 'X'])
        ->assertStatus(422)->assertJsonPath('message', 'Este corte no tiene saldo a favor: no hay nada que girar.');
    $this->getJson('/v1/admin/settlements?type=domiciliary&state=1')->assertJsonPath('data.0.id', $liq)
        ->assertJsonPath('data.0.domiciliary_name', $e->domi->name);
});

it('una tienda con un corte en rojo pasado su tope no fía, y el siguiente corte arrastra la deuda', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 50000])->assertOk();
    $fiado = fn () => $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null]);

    $id = (int) $fiado()->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    Sanctum::actingAs(Personas::con(4));
    $rojo = (int) corteDe('business', $e->negocio->id)->assertCreated()->json('id');
    $deuda = -1 * (float) DB::table('settlements')->where('id', $rojo)->value('net_payable');
    expect($deuda)->toBeGreaterThan(0.0);

    // El tope por debajo de la deuda apaga el fiado, en la app y en el resumen de la tienda.
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => $deuda]);
    $fiado()->assertStatus(422)
        ->assertJsonPath('message', 'Por ahora este negocio no está vendiendo a crédito. Elige otro método de pago.');
    Sanctum::actingAs($e->dueno);
    $resumen = $this->getJson('/v1/negocio/creditos')->assertOk()->assertJsonPath('resumen.puede_vender', false);
    expect((float) $resumen->json('resumen.deuda_arrastrada'))->toBe($deuda);

    // El siguiente corte se la descuenta: ya no queda deuda pendiente y se vuelve a fiar.
    $ids = entregados($e, 1);
    Sanctum::actingAs(Personas::con(4));
    $siguiente = (int) corteDe('business', $e->negocio->id)->assertCreated()->json('id');
    $this->getJson("/v1/admin/settlements/{$siguiente}")->assertJsonPath('carried_from_id', $rojo)
        ->assertJsonPath('carried_in', number_format(-$deuda, 2, '.', ''))->assertJsonPath('items.0.order_id', $ids[0]);
    $fiado()->assertCreated();
});

it('lo entregado en el mostrador se descuenta y el listado resume lo que falta por pagar', function () {
    $e = Pedidos::armar();
    entregados($e, 1);
    DB::table('cash_deposits')->insert([
        'courier_id' => Flota::domiId($e->domi), 'channel' => 'store_counter', 'business_id' => $e->negocio->id,
        'amount' => 500, 'idempotency_key' => (string) Str::uuid(), 'status' => 'confirmed', 'deposited_at' => now(),
        'confirmed_by' => $e->dueno->getKey(), 'confirmed_at' => now(),
    ]);
    Sanctum::actingAs(Personas::con(4));

    $liq = (int) corteDe('business', $e->negocio->id)->assertCreated()->json('id');
    $corte = $this->getJson("/v1/admin/settlements/{$liq}")->assertJsonPath('counter_cash', '500.00')
        ->assertJsonPath('carried_in', '0.00');
    $items = (float) collect($corte->json('items'))->sum('net');
    expect((float) $corte->json('net_payable'))->toBe(round($items - 500, 2));

    $borrador = $this->getJson('/v1/admin/settlements')->assertOk()->json('summary');
    expect($borrador['en_borrador'])->toBeGreaterThanOrEqual(round($items - 500, 2));

    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 1])->assertOk();
    $resumen = $this->getJson('/v1/admin/settlements')->assertOk()->json('summary');
    expect((float) $resumen['por_pagar'])->toEqual(round($borrador['por_pagar'] + $items - 500, 2));
    expect($resumen['por_pagar'])->toBeGreaterThanOrEqual(round($items - 500, 2))->and($resumen['borradores'])->toBeInt();

    // La entrega queda atada a este corte: el siguiente no la vuelve a descontar.
    expect(DB::table('cash_deposits')->where('business_id', $e->negocio->id)->value('settlement_id'))->toBe($liq);
});

it('el efectivo entregado después del último día del corte queda para el siguiente', function () {
    $e = Pedidos::armar();
    entregados($e, 1);
    $entrega = fn (int $monto, $cuando) => DB::table('cash_deposits')->insertGetId([
        'courier_id' => Flota::domiId($e->domi), 'channel' => 'store_counter', 'business_id' => $e->negocio->id,
        'amount' => $monto, 'idempotency_key' => (string) Str::uuid(), 'status' => 'confirmed', 'deposited_at' => $cuando,
        'confirmed_by' => $e->dueno->getKey(), 'confirmed_at' => $cuando,
    ]);
    $hoy = $entrega(500, now());
    $manana = $entrega(3000, now()->addDay());
    Sanctum::actingAs(Personas::con(4));

    $liq = (int) corteDe('business', $e->negocio->id)->assertCreated()->json('id');

    $this->getJson("/v1/admin/settlements/{$liq}")->assertJsonPath('counter_cash', '500.00');
    expect(DB::table('cash_deposits')->where('id', $hoy)->value('settlement_id'))->toBe($liq)
        ->and(DB::table('cash_deposits')->where('id', $manana)->value('settlement_id'))->toBeNull();
});

it('solo el equipo con el módulo de liquidaciones ve y gira cortes', function () {
    $e = Pedidos::armar();
    entregados($e, 1);
    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/admin/settlements')->assertForbidden();
    corteDe('business', $e->negocio->id)->assertForbidden();
});

it('lo cobrado con QR en el mostrador entra al corte de la tienda menos el 1,5 %, sin la comisión de Bold', function () {
    Bold::falso();
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $venta = (int) $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 2]], 'forma_de_pago' => 'qr',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.venta_id');
    Bold::$estado = 'APPROVED';
    $this->getJson("/v1/negocio/ventas-mostrador/{$venta}/pago")->assertOk()->assertJsonPath('data.estado_pago', 'pagada');
    $pago = DB::table('payments')->where('sale_id', $venta)->where('status', 'succeeded')->first();

    Sanctum::actingAs(Personas::con(4));
    $liq = (int) corteDe('business', $e->negocio->id)->assertCreated()
        ->assertJsonPath('message', 'Liquidación generada con 0 pedido(s).')->json('id');
    // Bold lo paga VeciPa'Ya (decisión del 2026-12-23): a la tienda solo se le quita su comisión.
    $comision = (float) DB::table('sales')->where('id', $venta)->value('platform_fee');
    expect((float) $pago->gateway_fee)->toBeGreaterThan(0.0)->and($comision)->toBeGreaterThan(0.0);
    $neto = number_format((float) $pago->amount - $comision, 2, '.', '');
    $this->getJson("/v1/admin/settlements/{$liq}")->assertJsonPath('counter_qr', $neto)->assertJsonPath('gross', '0.00')
        ->assertJsonPath('net_payable', $neto)->assertJsonPath('items.0.order_id', $venta);
});

it('el corte diario deja en borrador el de cada tienda, sin repetirlo, y ninguno de domiciliarios', function () {
    $e = Pedidos::armar();
    entregados($e, 2);
    $hoy = now()->toDateString();

    $this->artisan('liquidaciones:diarias', ['--fecha' => $hoy])->assertSuccessful();
    $this->artisan('liquidaciones:diarias', ['--fecha' => $hoy])->assertSuccessful();

    expect(DB::table('settlements')->where('business_id', $e->negocio->id)->pluck('status')->all())->toBe(['draft'])
        ->and(DB::table('settlements')->whereNotNull('courier_id')->count())->toBe(0)
        ->and(DB::table('settlement_items as i')->join('settlements as s', 's.id', '=', 'i.settlement_id')
            ->where('s.business_id', $e->negocio->id)->count())->toBe(2);
});

it('lo pedido un día y entregado otro entra una sola vez, en el corte del día en que se entregó', function () {
    $e = Pedidos::armar();
    Carbon::setTestNow(now()->addDay()->setTime(15, 0));
    $id = Flota::despachado($e);
    $enCortes = fn (string $tipo) => DB::table('settlement_items')->where('sale_id', $id)->where('settlement_type', $tipo)->count();

    // El corte corre de madrugada y el pedido todavía va en camino.
    Carbon::setTestNow(now()->addDay()->setTime(3, 0));
    $this->artisan('liquidaciones:diarias')->assertSuccessful();
    expect($enCortes('business'))->toBe(0);

    Carbon::setTestNow(now()->setTime(9, 0));
    Flota::entregar($e, $id, $e->domi);

    $entrega = now()->toDateString();

    foreach ([1, 2] as $madrugada) {
        Carbon::setTestNow(now()->addDay()->setTime(3, 0));
        $this->artisan('liquidaciones:diarias')->assertSuccessful();
        expect([$enCortes('business'), $enCortes('courier')])->toBe([1, 0]);
    }
    expect(DB::table('settlements')->where('business_id', $e->negocio->id)->pluck('period_start')->map(fn ($d) => substr((string) $d, 0, 10))->all())
        ->toBe([$entrega]);
    Carbon::setTestNow();
});

/** Lo que el domiciliario recaudó en esas ventas y su comisión, según la base. */
function efectivoYComision(array $ids): array
{
    return [
        (float) DB::table('cash_movements')->whereIn('sale_id', $ids)->where('type', 'collection')->sum('amount'),
        (float) DB::table('sales')->whereIn('id', $ids)->sum('courier_fee'),
    ];
}

it('lo que el domiciliario ya entregó no se le vuelve a cobrar en el corte', function () {
    $e = Pedidos::armar();
    $ids = entregados($e, 2);
    $domi = Flota::domiId($e->domi);
    [$cobro, $comision] = efectivoYComision($ids);
    $custodia = app(CustodiaDeEfectivo::class);
    $custodia->recibirEnMostrador($e->negocio->id, $domi, 1000, $e->dueno->getKey());
    $custodia->confirmarDeposito($custodia->declararDeposito($domi, ['amount' => 2000]), $e->dueno->getKey());
    Sanctum::actingAs(Personas::con(4));

    $liq = (int) corteDe('domiciliary', $domi)->assertCreated()->json('id');

    // Antes restaba todo lo cobrado; ahora solo lo que todavía tiene encima.
    $this->getJson("/v1/admin/settlements/{$liq}")
        ->assertJsonPath('net_payable', number_format($comision - ($cobro - 3000), 2, '.', ''))
        ->assertJsonPath('cash_charged', number_format($cobro - 3000, 2, '.', ''))
        ->assertJsonPath('cash_balance', number_format($cobro - 3000, 2, '.', ''))
        // La cuenta del panel cuadra: comisiones + saldo anterior − efectivo cobrado = lo que se paga.
        ->assertJsonPath('courier_fees', number_format($comision, 2, '.', ''))
        ->assertJsonPath('carried_in', '0.00');
    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 1])->assertOk();
});

it('la consignación de después salda el rojo del corte anterior del domiciliario', function () {
    $e = Pedidos::armar();
    $primeras = entregados($e, 1);
    $domi = Flota::domiId($e->domi);
    [$cobro1, $comision1] = efectivoYComision($primeras);
    Sanctum::actingAs(Personas::con(4));
    $primero = (int) corteDe('domiciliary', $domi)->assertCreated()->json('id');
    $this->putJson("/v1/admin/settlements/{$primero}", ['state' => 1])->assertOk();

    $custodia = app(CustodiaDeEfectivo::class);
    $custodia->confirmarDeposito($custodia->declararDeposito($domi, ['amount' => $cobro1]), $e->dueno->getKey());
    $otras = entregados($e, 1);
    [$cobro2, $comision2] = efectivoYComision($otras);
    Sanctum::actingAs(Personas::con(4));

    $segundo = (int) corteDe('domiciliary', $domi)->assertCreated()->json('id');

    // Lo que ganó en los dos menos lo que todavía tiene encima: el primer cobro no se repite.
    $this->getJson("/v1/admin/settlements/{$segundo}")
        ->assertJsonPath('net_payable', number_format($comision1 + $comision2 - $cobro2, 2, '.', ''))
        ->assertJsonPath('carried_from_id', $primero);
    $this->putJson("/v1/admin/settlements/{$segundo}", ['state' => 1])->assertOk();
});

it('anular el corte del domiciliario y repetirlo no cobra el efectivo dos veces', function () {
    $e = Pedidos::armar();
    $ids = entregados($e, 1);
    $domi = Flota::domiId($e->domi);
    [$cobro] = efectivoYComision($ids);
    Sanctum::actingAs(Personas::con(4));

    $primero = (int) corteDe('domiciliary', $domi)->assertCreated()->json('id');
    $this->deleteJson("/v1/admin/settlements/{$primero}")->assertOk();
    $otro = (int) corteDe('domiciliary', $domi)->assertCreated()->json('id');

    $this->getJson("/v1/admin/settlements/{$otro}")
        ->assertJsonPath('cash_charged', number_format($cobro, 2, '.', ''))
        ->assertJsonPath('carried_from_id', null);
});

it('un corte migrado sin saldo no sirve de punto de partida ni arrastra su rojo', function () {
    $e = Pedidos::armar();
    $primeras = entregados($e, 1);
    $domi = Flota::domiId($e->domi);
    [$cobro1] = efectivoYComision($primeras);
    Sanctum::actingAs(Personas::con(4));
    $viejo = (int) corteDe('domiciliary', $domi)->assertCreated()->json('id');
    // Así llegan los cortes de MySQL: sin saldo de efectivo.
    DB::table('settlements')->where('id', $viejo)->update(['cash_balance' => null]);
    $this->putJson("/v1/admin/settlements/{$viejo}", ['state' => 1])->assertOk();
    [$cobro2] = efectivoYComision(entregados($e, 1));
    Sanctum::actingAs(Personas::con(4));

    $liq = (int) corteDe('domiciliary', $domi)->assertCreated()->json('id');

    $this->getJson("/v1/admin/settlements/{$liq}")
        ->assertJsonPath('cash_charged', number_format($cobro1 + $cobro2, 2, '.', ''))
        ->assertJsonPath('carried_from_id', null);
});
