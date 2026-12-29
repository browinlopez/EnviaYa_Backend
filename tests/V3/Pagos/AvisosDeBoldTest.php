<?php

declare(strict_types=1);

use App\Models\Payment\PaymentRefund;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Bold::falso());

function cobradoConQr(Pedidos $e): int
{
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');
    Bold::avisar(Bold::referencia($id))->assertOk()->assertJsonPath('resultado', 'cobrado');

    return $id;
}

function canceladoConDevolucion(Pedidos $e): int
{
    $id = cobradoConQr($e);
    Sanctum::actingAs($e->vecino);
    test()->putJson("/v1/orders/{$id}/cancel")->assertOk();
    expect(PaymentRefund::sole()->status)->toBe('pending');

    return $id;
}

it('VOID_APPROVED con Bold en VOIDED da por hecha la devolución apartada', function () {
    $e = Pedidos::armar();
    $id = canceladoConDevolucion($e);

    Bold::$estado = 'VOIDED';
    Bold::avisar(Bold::referencia($id), 'VOID_APPROVED')->assertOk()->assertJsonPath('resultado', 'anulada');

    $devolucion = PaymentRefund::sole();
    expect($devolucion->status)->toBe('succeeded')
        ->and($devolucion->confirmed_at)->not->toBeNull()
        ->and($devolucion->provider_refund_id)->toStartWith(PaymentRefund::PREFIJO_ANULACION);
});

it('VOID_APPROVED sin que Bold confirme la anulación no toca la devolución', function () {
    $e = Pedidos::armar();
    $id = canceladoConDevolucion($e);

    Bold::avisar(Bold::referencia($id), 'VOID_APPROVED')->assertOk()->assertJsonPath('resultado', 'sin_cambios');

    expect(PaymentRefund::sole()->status)->toBe('pending');
});

it('VOID_REJECTED no le quita el pago a un pedido pagado', function () {
    $e = Pedidos::armar();
    $id = cobradoConQr($e);

    Bold::avisar(Bold::referencia($id), 'VOID_REJECTED')->assertOk()->assertJsonPath('resultado', 'cobrado');

    expect(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('succeeded')
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('pending')
        ->and(DB::table('payment_refunds')->count())->toBe(0);
});

it('el cobro rechazado deja el pago fallido, suelta lo apartado y el pedido sigue escondido', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');

    Bold::$estado = 'REJECTED';
    Bold::avisar(Bold::referencia($id), 'SALE_REJECTED')->assertOk()->assertJsonPath('resultado', 'rechazado');

    expect(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('failed')
        ->and(DB::table('payment_intents')->where('sale_id', $id)->value('status'))->toBe('failed')
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft')
        ->and(DB::table('inventory_reservations')->where('sale_id', $id)->where('status', 'active')->count())->toBe(0);
});

it('el aviso de un pago que no existe queda guardado y responde 200 para que Bold no insista', function () {
    Bold::avisar('ORD-0-desconocido')->assertOk()->assertJsonPath('matched', false);

    $evento = DB::table('payment_events')->where('reference_id', 'ORD-0-desconocido')->sole();
    expect($evento->processed_at)->not->toBeNull()
        ->and($evento->processing_error)->toContain('No hay intento')
        ->and($evento->payment_intent_id)->toBeNull();
});

it('todo aviso válido queda guardado, aunque no cambie nada', function () {
    $e = Pedidos::armar();
    $id = cobradoConQr($e);
    $ref = Bold::referencia($id);

    Bold::avisar($ref, 'VOID_REJECTED')->assertOk();
    Bold::avisar($ref, 'VOID_APPROVED')->assertOk()->assertJsonPath('resultado', 'sin_cambios');

    expect(DB::table('payment_events')->where('reference_id', $ref)->pluck('event_type')->sort()->values()->all())
        ->toBe(['SALE_APPROVED', 'VOID_APPROVED', 'VOID_REJECTED'])
        ->and(DB::table('payment_events')->where('reference_id', $ref)->whereNull('processed_at')->count())->toBe(0);
});

it('el aviso del QR vale firmado con la llave del Botón de pagos, como firma Bold la API de pagos en línea', function () {
    config(['services.bold.boton_secret_key' => 'llave-del-boton']);
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');
    $cuerpo = (string) json_encode(['id' => "evt-boton-{$id}", 'type' => 'SALE_APPROVED', 'subject' => 'TX-'.Bold::referencia($id),
        'data' => ['metadata' => ['reference' => Bold::referencia($id)]]]);
    $avisar = fn (string $llave) => $this->call('POST', '/v1/webhooks/bold', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_BOLD_SIGNATURE' => hash_hmac('sha256', base64_encode($cuerpo), $llave),
    ], $cuerpo);

    $avisar('otra-llave')->assertStatus(400);
    $avisar('llave-del-boton')->assertOk()->assertJsonPath('resultado', 'cobrado');
});
