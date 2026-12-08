<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Payment\PaymentRefund;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(function () {
    Bold::falso();
    // Mañana y no una fecha fija: el trigger vence las reservas con el reloj real de la base.
    Carbon::setTestNow(Carbon::parse('tomorrow 10:00', 'America/Bogota'));
});

afterEach(fn () => Carbon::setTestNow());

// Pedido cobrado por Bold (2 tarjeta, 5 QR): devuelve la venta y su pago.
function cobradoPorBold(Pedidos $e, int $metodo): array
{
    $extra = $metodo === 2 ? ['payment_method' => ['token' => 'tok']] : [];
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], $extra + ['methods_id' => $metodo])
        ->assertCreated()->json('order.order_id');
    Bold::avisar(Bold::referencia($id))->assertOk();

    return [$id, DB::table('payments')->where('sale_id', $id)->where('status', 'succeeded')->first()];
}

// Una devolución de tarjeta que Bold nunca tomó: pendiente y sin id.
function devolucionAtascada(object $pago): PaymentRefund
{
    return PaymentRefund::create(['payment_id' => $pago->id, 'amount' => $pago->amount, 'status' => 'pending',
        'idempotency_key' => 'prueba:'.$pago->id, 'reason' => 'El vecino no lo quiso']);
}

function equipoDePagos(string $nivel = Area::NIVEL_GESTOR): void
{
    Sanctum::actingAs(Personas::con(4, ['nivel' => $nivel]));
}

it('reintenta la devolución de tarjeta atascada: Bold la anula el mismo día', function () {
    $e = Pedidos::armar();
    [, $pago] = cobradoPorBold($e, 2);
    $d = devolucionAtascada($pago);
    equipoDePagos();

    $this->postJson("/v1/admin/payments/refunds/{$d->id}/reintentar", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('refund.refund_status', 'anulada')
        ->assertJsonPath('refund.refund_id', $d->id)->assertJsonPath('refund.payments_id', (int) $pago->id);
    expect($d->refresh()->status)->toBe('succeeded');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/payment/void'));

    // Ya hecha: no se vuelve a mandar.
    $this->postJson("/v1/admin/payments/refunds/{$d->id}/reintentar")->assertStatus(409);
});

it('pasadas las 9 p. m. el reintento pide el reembolso, que queda solicitado', function () {
    $e = Pedidos::armar();
    [, $pago] = cobradoPorBold($e, 2);
    $d = devolucionAtascada($pago);
    Carbon::setTestNow(Carbon::parse('tomorrow 22:00', 'America/Bogota'));
    equipoDePagos();

    $this->postJson("/v1/admin/payments/refunds/{$d->id}/reintentar")->assertOk()
        ->assertJsonPath('refund.refund_status', 'solicitada')->assertJsonPath('refund.reference', 'RF-1');
});

it('la rechazada de una venta viva se reintenta con otra devolución; la de una cancelada, no', function () {
    $e = Pedidos::armar();
    [, $pago] = cobradoPorBold($e, 2);
    $d = devolucionAtascada($pago);
    $d->forceFill(['status' => 'failed'])->save();
    equipoDePagos();

    $nueva = $this->postJson("/v1/admin/payments/refunds/{$d->id}/reintentar")->assertOk()->json('refund.refund_id');
    expect($nueva)->not->toBe($d->id)->and(PaymentRefund::find($nueva)->idempotency_key)->toBe('reintento:'.$d->id);

    // Venta cancelada: Bold la rechazó y la V3 no deja abrir otra.
    Carbon::setTestNow(Carbon::parse('tomorrow 22:00', 'America/Bogota'));
    [$otra, $pagoOtro] = cobradoPorBold($e, 2);
    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$otra}/cancel")->assertOk();
    $rechazada = PaymentRefund::where('payment_id', $pagoOtro->id)->sole();
    $rechazada->forceFill(['status' => 'failed'])->save();
    equipoDePagos();
    $this->postJson("/v1/admin/payments/refunds/{$rechazada->id}/reintentar")->assertStatus(409)
        ->assertJsonPath('message', 'Bold la rechazó y la venta está cancelada: hay que devolverla a mano.');
});

it('el QR no se reintenta: se marca hecho a mano con su soporte, una sola vez', function () {
    $e = Pedidos::armar();
    [$id, $pago] = cobradoPorBold($e, 5);
    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$id}/cancel")->assertOk()->assertJsonPath('devolucion', 'manual');
    $d = PaymentRefund::sole();
    equipoDePagos();

    $this->postJson("/v1/admin/payments/refunds/{$d->id}/reintentar")->assertStatus(409);
    $this->postJson("/v1/admin/payments/refunds/{$d->id}/hecha", [])->assertStatus(422)->assertJsonValidationErrors('reference');

    $this->postJson("/v1/admin/payments/refunds/{$d->id}/hecha", ['reference' => 'NEQUI-778899'])->assertOk()
        ->assertJsonPath('refund.refund_status', 'devuelta')->assertJsonPath('refund.reference', 'manual:NEQUI-778899')
        ->assertJsonPath('refund.orderSales_id', $id);
    expect($d->refresh()->status)->toBe('succeeded')->and($d->confirmed_at)->not->toBeNull()
        ->and((float) DB::table('v_sale_payment_totals')->where('sale_id', $id)->value('net_paid'))->toBe(0.0);

    $fila = collect($this->getJson("/v1/admin/payments?page=1&business_id={$e->negocio->id}")->json('data'))
        ->firstWhere('payments_id', (int) $pago->id);
    expect($fila)->toMatchArray(['refund_id' => $d->id, 'refund_status' => 'devuelta', 'provider' => 'bold']);

    $this->postJson("/v1/admin/payments/refunds/{$d->id}/hecha", ['reference' => 'otra'])->assertStatus(409);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/refund') || str_contains($r->url(), '/void'));
});

it('mover devoluciones pide gestionar pagos y la devolución tiene que existir', function () {
    $e = Pedidos::armar();
    [, $pago] = cobradoPorBold($e, 2);
    $d = devolucionAtascada($pago);

    equipoDePagos(Area::NIVEL_CONSULTA);
    $this->postJson("/v1/admin/payments/refunds/{$d->id}/reintentar")->assertForbidden();
    $this->postJson("/v1/admin/payments/refunds/{$d->id}/hecha", ['reference' => 'x123'])->assertForbidden();
    Sanctum::actingAs($e->dueno);
    $this->postJson("/v1/admin/payments/refunds/{$d->id}/hecha", ['reference' => 'x123'])->assertForbidden();

    equipoDePagos();
    $this->postJson('/v1/admin/payments/refunds/999999999/reintentar')->assertNotFound();
    expect($d->refresh()->status)->toBe('pending');
});
