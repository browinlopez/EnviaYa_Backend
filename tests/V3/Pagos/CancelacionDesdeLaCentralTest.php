<?php

declare(strict_types=1);

use App\Events\OrderStatusUpdated;
use App\Models\Business\BusinessUserAffiliation;
use App\Models\Operacion\StoreCreditMovement;
use App\Models\Payment\PaymentRefund;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// La central cancelaba por el ciclo de la venta y se saltaba la devolución, el fiado y los avisos.

beforeEach(fn () => Bold::falso());

it('la central cancela un pedido pagado con tarjeta: aparta la devolución, avisa y lo anuncia', function () {
    // Mañana a las 10: Bold todavía anula; el trigger vence reservas con el reloj real.
    Carbon::setTestNow(Carbon::parse('tomorrow 10:00', 'America/Bogota'));
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 2, 'payment_method' => ['token' => 'tok']])
        ->assertCreated()->json('order.order_id');
    Bold::avisar(Bold::referencia($id))->assertOk()->assertJsonPath('resultado', 'cobrado');
    Event::fake([OrderStatusUpdated::class]);

    Sanctum::actingAs(Personas::con(4));
    $r = $this->postJson("/v1/admin/orders/{$id}/mover-estado", ['state' => 5, 'motivo' => 'La tienda cerró'])
        ->assertOk()->assertJsonPath('order.state', 5);

    $pago = DB::table('payments')->where('sale_id', $id)->where('status', 'succeeded')->first();
    $devolucion = PaymentRefund::where('payment_id', $pago->id)->sole();
    expect((float) $devolucion->amount)->toBe((float) $pago->amount)
        ->and($devolucion->reason)->toBe('La tienda cerró')
        ->and($r->json('message'))->toContain('se le devuelve la plata')
        ->and(DB::table('sales')->where('id', $id)->value('cancellation_reason'))->toBe('La tienda cerró')
        ->and(DB::table('notifications')->where('user_id', $e->vecino->getKey())->where('type', 'pedido_cancelado')->count())->toBe(1)
        ->and(DB::table('notifications')->where('user_id', $e->dueno->getKey())->where('type', 'pedido_cancelado')->count())->toBe(1);
    Event::assertDispatched(OrderStatusUpdated::class, fn (OrderStatusUpdated $ev) => (int) $ev->order->id === $id);
    Carbon::setTestNow();
});

it('la central cancela un pedido fiado: el cargo se reversa y el cupo vuelve', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 20000])->assertOk();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id}/mover-estado", ['state' => 5])->assertOk()->assertJsonPath('order.state', 5);

    expect(DB::table('store_credit_movements')->where('sale_id', $id)->where('type', StoreCreditMovement::REVERSO)->count())->toBe(1)
        ->and((float) DB::table('v_store_credit_balances')->where('user_id', $e->vecino->getKey())->value('balance'))->toBe(0.0)
        ->and(DB::table('sales')->where('id', $id)->value('cancellation_reason'))->toBe('Cancelado por la central');
});

it('la central no cancela dos veces: el pedido ya cancelado se rechaza sin otra devolución', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id}/mover-estado", ['state' => 5])->assertOk();
    $this->postJson("/v1/admin/orders/{$id}/mover-estado", ['state' => 5])->assertStatus(422);
    expect(DB::table('payment_refunds')->count())->toBe(0);
});

it('la central cierra un pedido en devolución por la misma cancelación: avisa y suelta el pago', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/novedad", ['motivo' => 'no_contesta'])->assertCreated();
    Event::fake([OrderStatusUpdated::class]);

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id}/mover-estado", ['state' => 5, 'motivo' => 'El cliente no apareció'])
        ->assertOk()->assertJsonPath('order.state', 5);

    expect(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('cancelled')
        ->and(DB::table('notifications')->where('user_id', $e->vecino->getKey())->where('type', 'pedido_cancelado')->count())->toBe(1)
        ->and(DB::table('notifications')->where('user_id', $e->domi->getKey())->where('type', 'pedido_cancelado')->count())->toBe(1);
    Event::assertDispatched(OrderStatusUpdated::class, fn (OrderStatusUpdated $ev) => (int) $ev->order->id === $id);
});
