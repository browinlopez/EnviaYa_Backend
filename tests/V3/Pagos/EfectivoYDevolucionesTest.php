<?php

declare(strict_types=1);

use App\Models\Payment\Payment;
use App\Models\Payment\PaymentRefund;
use App\Services\PinDeEntrega;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Bold::falso());

function pagadoEnLinea(Pedidos $e, int $metodo, array $extra = []): int
{
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], $extra + ['methods_id' => $metodo])
        ->assertCreated()->json('order.order_id');
    Bold::avisar(Bold::referencia($id))->assertOk()->assertJsonPath('resultado', 'cobrado');

    return $id;
}

it('efectivo: pendiente al pedir, cobrado con `paid_at` al entregar y en la clave `payments`', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->assertJsonPath('order.payments', null)->json('order.order_id');
    expect(DB::table('payments')->where('sale_id', $id)->first(['status', 'paid_at']))
        ->toEqual((object) ['status' => 'pending', 'paid_at' => null]);

    $e->mover($e->dueno, $id, 2)->assertOk();
    $r = $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    $pago = DB::table('payments')->where('sale_id', $id)->first();
    expect($pago->status)->toBe('succeeded')->and($pago->paid_at)->not->toBeNull()
        ->and($r->json('order.payments.status'))->toBe('approved')
        ->and($r->json('order.payments.payment_status'))->toBe(1)
        ->and($r->json('order.payments.payments_id'))->toBe((int) $pago->id);
});

it('efectivo: el pago se cancela con el pedido', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');

    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$id}/cancel")->assertOk()->assertJsonPath('devolucion', null);
    expect(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('cancelled')
        ->and(DB::table('payment_refunds')->count())->toBe(0);
});

it('la tarjeta cobrada hoy se anula al cancelar: devolución total, una sola vez', function () {
    // Mañana y no una fecha fija: el trigger vence las reservas con el reloj real de la base.
    Carbon::setTestNow(Carbon::parse('tomorrow 10:00', 'America/Bogota'));
    $e = Pedidos::armar();
    $id = pagadoEnLinea($e, 2, ['payment_method' => ['token' => 'tok']]);

    Sanctum::actingAs($e->dueno);
    $this->putJson("/v1/negocio/pedidos/{$id}/cancelar", ['motivo' => 'Se acabó'])->assertOk();

    $pago = DB::table('payments')->where('sale_id', $id)->first();
    $devolucion = PaymentRefund::where('payment_id', $pago->id)->sole();
    expect($devolucion->status)->toBe('succeeded')->and((float) $devolucion->amount)->toBe((float) $pago->amount)
        ->and($devolucion->provider_refund_id)->toBe('void:'.$pago->provider_payment_id)
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('cancelled')
        ->and((float) DB::table('v_sale_payment_totals')->where('sale_id', $id)->value('net_paid'))->toBe(0.0)
        ->and(Payment::find($pago->id)->refund_status)->toBe('anulada');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/payment/void') && $r['transaction_id'] === $pago->provider_payment_id);

    // Otra vez: ni otra devolución ni otra llamada a Bold.
    $this->putJson("/v1/negocio/pedidos/{$id}/cancelar", ['motivo' => 'Otra vez'])->assertStatus(409);
    expect(PaymentRefund::where('payment_id', $pago->id)->count())->toBe(1);
    Carbon::setTestNow();
});

it('pasadas las 9 p. m. se pide el reembolso, que queda en curso y se confirma después', function () {
    Carbon::setTestNow(Carbon::parse('tomorrow 10:00', 'America/Bogota'));
    $e = Pedidos::armar();
    $id = pagadoEnLinea($e, 2, ['payment_method' => ['token' => 'tok']]);
    Carbon::setTestNow(Carbon::parse('tomorrow 22:00', 'America/Bogota'));

    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$id}/cancel")->assertOk()->assertJsonPath('devolucion', 'solicitada');

    $devolucion = PaymentRefund::sole();
    expect($devolucion->status)->toBe('pending')->and($devolucion->provider_refund_id)->toBe('RF-1')
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('cancelled');

    // La venta ya cancelada deja confirmar la devolución en curso, pero no abrir otra.
    $devolucion->forceFill(['status' => 'succeeded', 'confirmed_at' => now()])->save();
    expect(fn () => DB::transaction(fn () => PaymentRefund::create([
        'payment_id' => $devolucion->payment_id, 'amount' => 1, 'idempotency_key' => 'otra', 'reason' => 'x',
    ])))->toThrow(QueryException::class, 'Refund requires a captured payment');
    Carbon::setTestNow();
});

it('QR y PSE no se devuelven solos: queda a mano y el pedido igual se cancela', function () {
    $e = Pedidos::armar();
    $id = pagadoEnLinea($e, 5);

    Sanctum::actingAs($e->vecino);
    $r = $this->putJson("/v1/orders/{$id}/cancel")->assertOk()->assertJsonPath('devolucion', 'manual');
    expect($r->json('message'))->toBeString()
        ->and(PaymentRefund::sole()->status)->toBe('pending')
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('cancelled');
    Http::assertNotSent(fn ($q) => str_contains($q->url(), '/refund') || str_contains($q->url(), '/void'));
});

it('la devolución no pasa de lo cobrado', function () {
    $e = Pedidos::armar();
    $id = pagadoEnLinea($e, 5);
    $pago = DB::table('payments')->where('sale_id', $id)->first();

    expect(fn () => DB::transaction(fn () => PaymentRefund::create([
        'payment_id' => $pago->id, 'amount' => (float) $pago->amount + 1, 'idempotency_key' => 'demas', 'reason' => 'x',
    ])))->toThrow(QueryException::class, 'Refund exceeds original payment amount');

    PaymentRefund::create(['payment_id' => $pago->id, 'amount' => $pago->amount, 'idempotency_key' => 'total', 'reason' => 'x']);
    expect(fn () => DB::transaction(fn () => PaymentRefund::create([
        'payment_id' => $pago->id, 'amount' => 1, 'idempotency_key' => 'otra', 'reason' => 'x',
    ])))->toThrow(QueryException::class, 'Refund exceeds original payment amount');
});
