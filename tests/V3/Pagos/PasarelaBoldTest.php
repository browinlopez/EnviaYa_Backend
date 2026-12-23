<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Bold::falso());

function conTarjeta(Pedidos $e, int $cuantos = 2): int
{
    return (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, $cuantos)], [
        'methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba', 'installments' => 1],
    ])->assertCreated()->json('order.order_id');
}

function pagoDe(int $venta): object
{
    return DB::table('payments')->where('sale_id', $venta)->orderByDesc('id')->first();
}

it('con tarjeta abre intento, transacción y pago pendiente; el pedido queda escondido hasta que Bold cobre', function () {
    $e = Pedidos::armar();
    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba'],
    ])->assertCreated();
    $id = (int) $r->json('order.order_id');

    expect($r->json('bold_reference_id'))->toStartWith('ORD-'.$id.'-')
        ->and($r->json('action.status'))->toBe('running')
        ->and(OrdersSales::find($id)->payment_state)->toBe('pending_online')
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft')
        ->and(DB::table('payment_intents')->where('sale_id', $id)->first(['provider', 'status']))
        ->toEqual((object) ['provider' => 'bold', 'status' => 'active'])
        ->and(DB::table('payment_transactions')->where('sale_id', $id)->value('status'))->toBe('pending')
        ->and(pagoDe($id)->status)->toBe('pending')
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(2.0);

    // La tienda no ve lo que nadie ha pagado.
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/orders/business', ['business_id' => $e->negocio->id])->assertOk()->assertJsonCount(0, 'orders');
});

it('el aviso firmado y confirmado por la consulta a Bold cobra y el pedido aparece', function () {
    $e = Pedidos::armar();
    $id = conTarjeta($e);

    Bold::avisar(Bold::referencia($id))->assertOk()->assertJsonPath('resultado', 'cobrado');

    $pago = pagoDe($id);
    expect($pago->status)->toBe('succeeded')->and($pago->paid_at)->not->toBeNull()
        ->and($pago->provider_payment_id)->toBe('TX-'.Bold::referencia($id))
        ->and(DB::table('payment_transactions')->where('id', $pago->payment_transaction_id)->value('status'))->toBe('succeeded')
        ->and(DB::table('payment_intents')->where('sale_id', $id)->value('status'))->toBe('succeeded')
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('pending')
        ->and(DB::table('payment_events')->where('reference_id', Bold::referencia($id))->first(['processed_at', 'processing_error']))
        ->processed_at->not->toBeNull();
    Http::assertSent(fn ($r) => $r->method() === 'GET' && str_ends_with($r->url(), '/v1/payment/'.Bold::referencia($id)));

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/orders/business', ['business_id' => $e->negocio->id])->assertOk()
        ->assertJsonPath('orders.0.order_id', $id)->assertJsonPath('orders.0.payment_state', 'paid');

    // Ya cobrado, la tienda lo lleva hasta el final sin volver a cobrar.
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk()->assertJsonPath('order.state', 4);
    expect(DB::table('payments')->where('sale_id', $id)->where('status', 'succeeded')->count())->toBe(1)
        ->and(DB::table('cash_movements')->where('sale_id', $id)->count())->toBe(0);
});

it('con la firma mala no guarda ni cobra nada', function () {
    $e = Pedidos::armar();
    $id = conTarjeta($e);

    Bold::avisar(Bold::referencia($id), firma: hash_hmac('sha256', 'otro', Bold::SECRETO))->assertStatus(400);
    Bold::avisar(Bold::referencia($id), firma: hash_hmac('sha256', base64_encode('{}'), ''))->assertStatus(400);

    expect(pagoDe($id)->status)->toBe('pending')
        ->and(DB::table('payment_events')->count())->toBe(0)
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft');
    Http::assertNotSent(fn ($r) => $r->method() === 'GET');
});

it('el aviso repetido, o uno nuevo del mismo cobro, no cobra dos veces', function () {
    $e = Pedidos::armar();
    $id = conTarjeta($e);
    $ref = Bold::referencia($id);

    Bold::avisar($ref)->assertOk()->assertJsonPath('resultado', 'cobrado');
    Bold::avisar($ref)->assertOk()->assertJsonPath('duplicated', true);
    Bold::avisar($ref, extra: ['id' => 'otro-aviso'])->assertOk()->assertJsonPath('resultado', 'cobrado');

    expect(DB::table('payments')->where('sale_id', $id)->where('status', 'succeeded')->count())->toBe(1)
        ->and(DB::table('payment_events')->where('reference_id', $ref)->count())->toBe(2)
        ->and((float) DB::table('v_sale_payment_totals')->where('sale_id', $id)->value('captured'))
        ->toBe((float) DB::table('sales')->where('id', $id)->value('total'));
});

it('si el aviso dice aprobado y Bold dice otra cosa, no se cobra', function () {
    $e = Pedidos::armar();
    $id = conTarjeta($e);
    $ref = Bold::referencia($id);

    Bold::$estado = 'PROCESSING';
    Bold::avisar($ref)->assertOk()->assertJsonPath('resultado', 'en_curso');
    expect(pagoDe($id)->status)->toBe('pending')
        ->and(DB::table('payment_events')->where('reference_id', $ref)->value('processing_error'))->toContain('PROCESSING');

    // Con otro monto tampoco: la plata se devuelve a mano.
    Bold::$estado = 'APPROVED';
    Bold::$monto = 1.0;
    Bold::avisar($ref, extra: ['id' => 'con-otro-monto'])->assertOk()->assertJsonPath('resultado', 'sin_cobro');
    expect(pagoDe($id)->status)->toBe('pending');

    Bold::$monto = null;
    Bold::$estado = 'REJECTED';
    Bold::avisar($ref, extra: ['id' => 'rechazado'])->assertOk()->assertJsonPath('resultado', 'rechazado');
    expect(pagoDe($id)->status)->toBe('failed')
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft')
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(0.0);

    Sanctum::actingAs($e->vecino);
    $this->getJson('/v1/payment/status?referenceId='.$id)->assertOk()->assertJsonPath('order_payment_state', 'rejected');
});

it('si Bold no contesta la consulta responde 503 sin cobrar, y el reintento de Bold cobra', function () {
    $e = Pedidos::armar();
    $id = conTarjeta($e);
    $ref = Bold::referencia($id);

    Bold::$estado = 'caida';
    Bold::avisar($ref)->assertStatus(503);
    expect(pagoDe($id)->status)->toBe('pending')
        ->and(DB::table('payment_events')->where('reference_id', $ref)->value('processed_at'))->toBeNull();

    Bold::$estado = 'APPROVED';
    Bold::avisar($ref)->assertOk()->assertJsonPath('resultado', 'cobrado');
    expect(pagoDe($id)->status)->toBe('succeeded')
        ->and(DB::table('payment_events')->where('reference_id', $ref)->count())->toBe(1);
});

it('PSE devuelve el enlace del banco y el sondeo de la app cobra; nadie más consulta ese pago', function () {
    $e = Pedidos::armar();
    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'methods_id' => 4, 'payment_method' => ['bank_code' => 1007, 'bank_name' => 'Banco de prueba'],
        'payer' => ['document_type' => 'CEDULA', 'document_number' => '1047123456'],
    ])->assertCreated();
    $id = (int) $r->json('order.order_id');

    expect($r->json('action.redirect_url'))->toBe('https://banco.prueba/pse');
    Http::assertSent(fn ($q) => $q->url() === 'https://bold.prueba/v1/payment'
        && $q['payment_method'] === ['name' => 'PSE', 'bank_code' => 1007, 'bank_name' => 'Banco de prueba']);

    Sanctum::actingAs(Personas::con(1));
    $this->getJson('/v1/payment/status?referenceId='.$id)->assertNotFound();
    $this->getJson('/v1/bold/status/'.Bold::referencia($id))->assertNotFound();
    expect(pagoDe($id)->status)->toBe('pending');

    Sanctum::actingAs($e->vecino);
    $this->getJson('/v1/payment/status?referenceId='.$id)->assertOk()
        ->assertJsonPath('status', 'APPROVED')->assertJsonPath('order_payment_state', 'paid');
    expect(pagoDe($id)->status)->toBe('succeeded');
});

it('mientras Bold dice PROCESSING o PENDING la app sigue esperando y no da el pago por rechazado', function () {
    $e = Pedidos::armar();
    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'methods_id' => 6, 'payment_method' => ['phone' => '3001234567'],
    ])->assertCreated();
    $id = (int) $r->json('order.order_id');
    Sanctum::actingAs($e->vecino);

    foreach (['PROCESSING', 'PENDING', 'processing'] as $enCurso) {
        Bold::$estado = $enCurso;
        $this->getJson('/v1/payment/status?referenceId='.$id)->assertOk()
            ->assertJsonPath('status', 'RUNNING')->assertJsonPath('payment_status', strtoupper($enCurso));
        expect(pagoDe($id)->status)->toBe('pending');
    }

    Bold::$estado = 'APPROVED';
    $this->getJson('/v1/payment/status?referenceId='.$id)->assertOk()->assertJsonPath('status', 'APPROVED');
    expect(pagoDe($id)->status)->toBe('succeeded');
});

it('un rechazo de Bold sí llega a la app como rechazo', function () {
    $e = Pedidos::armar();
    $id = conTarjeta($e);
    Sanctum::actingAs($e->vecino);

    Bold::$estado = 'REJECTED';
    $this->getJson('/v1/payment/status?referenceId='.$id)->assertOk()->assertJsonPath('status', 'REJECTED');
});

it('el QR del pedido sale en la respuesta y en la clave del pago', function () {
    $e = Pedidos::armar();
    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])->assertCreated();
    $id = (int) $r->json('order.order_id');

    expect($r->json('action.qr_payload'))->toBe('QR-'.Bold::referencia($id))
        ->and(Payment::where('sale_id', $id)->firstOrFail()->qr_expires_at)->not->toBeNull();

    Bold::avisar(Bold::referencia($id))->assertOk();
    $pago = Payment::where('sale_id', $id)->firstOrFail()->toArray();
    expect($pago['status'])->toBe('approved')->and($pago['payment_status'])->toBe(1)
        ->and($pago['payments_id'])->toBeInt()->and($pago['qr_payload'])->toBe('QR-'.Bold::referencia($id))
        ->and($pago['refund_status'])->toBeNull()->and($pago)->not->toHaveKey('idempotency_key');
});

it('si Bold no abre el cobro, el pedido queda escondido, rechazado y sin nada apartado', function () {
    $e = Pedidos::armar();
    Bold::$cerrada = true;

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])->assertStatus(422)
        ->assertJsonPath('message', 'No pudimos iniciar el cobro, así que no creamos el pedido. Inténtalo de nuevo o elige pago en efectivo.');
    $venta = DB::table('sales')->where('business_id', $e->negocio->id)->sole();

    // El cobro va tras el commit: la venta queda como rastro, en `draft`, como un rechazo de Bold.
    expect($venta->status)->toBe('draft')
        ->and(pagoDe((int) $venta->id)->status)->toBe('failed')
        ->and(DB::table('payment_intents')->where('sale_id', $venta->id)->value('status'))->toBe('failed')
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(0.0);

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/orders/business', ['business_id' => $e->negocio->id])->assertOk()->assertJsonCount(0, 'orders');
});

it('lista solo los medios que se cobran, con la forma congelada y las formas de pago de producción', function () {
    Sanctum::actingAs(Personas::con(1));
    $medios = $this->getJson('/v1/paymentMethods')->assertOk()->json();

    expect(Tiendas::forma($medios))->toBe(Tiendas::congelada('GET /v1/paymentMethods'))
        ->and(array_column($medios, 'methods_id'))->toBe([1, 2, 4, 5, 6, 7])
        ->and(array_keys($medios[0]))->toBe(['methods_id', 'name', 'state', 'forms'])
        ->and($medios[0]['forms'])->toBe([['forms_id' => 1, 'name' => 'Pago contra entrega', 'state' => 1,
            'pivot' => ['methods_id' => 1, 'forms_id' => 1]]])
        ->and(array_column($medios[1]['forms'], 'forms_id'))->toBe([2, 3])
        ->and($medios[5]['forms'])->toBe([]);
});
