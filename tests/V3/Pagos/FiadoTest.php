<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Models\Operacion\StoreCreditMovement;
use App\Models\Order\OrdersSales;
use App\Services\PinDeEntrega;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

function conFiado(int $cupo = 20000): Pedidos
{
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);

    Sanctum::actingAs($e->dueno);
    test()->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => $cupo])->assertOk()
        ->assertJsonPath('cupo.limite', $cupo);

    return $e;
}

function aCredito(Pedidos $e, int $cuantos): TestResponse
{
    return $e->pedir([Pedidos::unidades($e->arroz->product_id, $cuantos)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null]);
}

it('el pedido a crédito nace cobrado con su cargo en el fiado, dentro del cupo', function () {
    $e = conFiado();
    $id = (int) aCredito($e, 2)->assertCreated()->json('order.order_id');

    $pago = DB::table('payments')->where('sale_id', $id)->first();
    $saldo = DB::table('v_store_credit_balances')->where('user_id', $e->vecino->getKey())->first();
    expect($pago->status)->toBe('succeeded')->and($pago->paid_at)->not->toBeNull()
        ->and($pago->payment_method_id)->toBe(7)
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('pending')
        ->and(DB::table('store_credit_movements')->where('sale_id', $id)->first(['type', 'amount', 'payment_id']))
        ->toEqual((object) ['type' => 'charge', 'amount' => '7000.00', 'payment_id' => $pago->id])
        ->and((float) $saldo->balance)->toBe(7000.0)->and((float) $saldo->available)->toBe(13000.0)
        ->and(OrdersSales::find($id)->payment_state)->toBe('store_credit');

    Sanctum::actingAs($e->vecino);
    $this->getJson('/v1/creditos/tienda/'.$e->negocio->id)->assertOk()
        ->assertJsonPath('usado', 7000)->assertJsonPath('disponible', 13000)->assertJsonPath('puede_usar', true);
    $this->getJson('/v1/creditos')->assertOk()->assertJsonPath('creditos.0.busines_id', $e->negocio->id)
        ->assertJsonPath('creditos.0.usado', 7000);

    // Se entrega sin volver a cobrar.
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk()->assertJsonPath('order.state', 4);
});

it('pasarse del cupo se rechaza, en la app y en la base', function () {
    $e = conFiado(5000);
    aCredito($e, 2)->assertStatus(422)->assertJsonPath('message', 'Tu crédito disponible en este negocio es $5.000 y el pedido cuesta $7.000.');
    expect(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(0);

    $id = (int) aCredito($e, 1)->assertCreated()->json('order.order_id');
    $credito = DB::table('store_credits')->where('user_id', $e->vecino->getKey())->value('id');

    // El trigger también lo impide: un abono mayor que la deuda deja el saldo bajo cero.
    expect(fn () => DB::transaction(fn () => StoreCreditMovement::create([
        'store_credit_id' => $credito, 'type' => 'repayment', 'amount' => -3501,
    ])))->toThrow(QueryException::class, 'Credit balance outside limit')
        ->and(DB::table('store_credit_movements')->where('sale_id', $id)->count())->toBe(1);
});

it('el abono baja lo usado y el historial lo cuenta con los nombres de antes', function () {
    $e = conFiado();
    aCredito($e, 4)->assertCreated();

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/abonos', ['amount' => 5000, 'notes' => 'Pagó en la tienda'])
        ->assertCreated()->assertJsonPath('cupo.usado', 9000)->assertJsonPath('cupo.disponible', 11000);
    $this->postJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/abonos', ['amount' => 9001])->assertStatus(422);

    $this->getJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/movimientos')->assertOk()
        ->assertJsonPath('movimientos.0.tipo', 'abono')->assertJsonPath('movimientos.0.valor', -5000)
        ->assertJsonPath('movimientos.1.tipo', 'consumo')->assertJsonPath('movimientos.1.valor', 14000);
    $this->getJson('/v1/negocio/creditos')->assertOk()
        ->assertJsonPath('resumen.usado', 9000)->assertJsonPath('clientes.0.usado', 9000);

    expect((float) DB::table('v_store_credit_balances')->where('user_id', $e->vecino->getKey())->value('balance'))->toBe(9000.0);
});

it('el abono en efectivo entra a la caja del Cierre; por transferencia no', function () {
    $e = conFiado();
    aCredito($e, 4)->assertCreated();

    Sanctum::actingAs($e->dueno);
    $caja = fn () => $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json('caja');
    $antes = (float) $caja()['debes_tener'];
    $abonar = fn (array $datos) => $this->postJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/abonos', $datos)->assertCreated();
    $abonar(['amount' => 3000, 'como_pago' => 'efectivo']);
    $abonar(['amount' => 2000, 'como_pago' => 'transferencia']);
    $abonar(['amount' => 1000]);
    $this->postJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/abonos', ['amount' => 500, 'como_pago' => 'bitcoin'])
        ->assertStatus(422);

    expect((float) $caja()['abonos_fiado_efectivo'])->toBe(3000.0)
        ->and((float) $caja()['debes_tener'])->toBe($antes + 3000.0);
});

it('cancelar el pedido a crédito devuelve el cupo con su reverso', function () {
    $e = conFiado();
    $id = (int) aCredito($e, 2)->assertCreated()->json('order.order_id');

    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$id}/cancel")->assertOk()->assertJsonPath('devolucion', null);

    expect(DB::table('store_credit_movements')->where('sale_id', $id)->orderBy('id')->pluck('type')->all())->toBe(['charge', 'reversal'])
        ->and(DB::table('payment_refunds')->value('status'))->toBe('succeeded')
        ->and((float) DB::table('v_store_credit_balances')->where('user_id', $e->vecino->getKey())->value('balance'))->toBe(0.0)
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('cancelled');
});

it('otra tienda no ve ni toca el fiado ajeno', function () {
    $e = conFiado();
    aCredito($e, 1)->assertCreated();
    [$otroDueno] = Tiendas::conDueno();

    Sanctum::actingAs($otroDueno);
    $this->getJson('/v1/negocio/creditos')->assertOk()->assertJsonCount(0, 'clientes');
    $this->getJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/movimientos')->assertOk()->assertJsonCount(0, 'movimientos');
    $this->postJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/abonos', ['amount' => 100])->assertStatus(422);
    expect((float) DB::table('v_store_credit_balances')->where('user_id', $e->vecino->getKey())->value('balance'))->toBe(3500.0);
});
