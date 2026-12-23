<?php

declare(strict_types=1);

use App\Models\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Un corte con Bold no es un rechazo: el cobro pudo salir y solo Bold sabe si salió.
beforeEach(fn () => Bold::falso());

afterEach(fn () => Carbon::setTestNow());

function filaDelPanel(int $venta): ?array
{
    Sanctum::actingAs(Personas::con(4));

    return collect(test()->getJson('/v1/admin/payments?per_page=100')->assertOk()->json('data'))
        ->firstWhere('orderSales_id', $venta);
}

it('si la tarjeta se corta por tiempo, el pago queda pendiente y lo resuelve Bold', function () {
    $e = Pedidos::armar();
    Bold::$sinRespuesta = true;

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba'],
    ])->assertStatus(503)->assertJsonPath('reason', 'cobro_sin_confirmar');

    $venta = DB::table('sales')->where('business_id', $e->negocio->id)->sole();
    expect($venta->status)->toBe('draft')
        ->and(DB::table('payments')->where('sale_id', $venta->id)->value('status'))->toBe('pending')
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(2.0);

    // Bold sí había cobrado: el barrido lo captura y el pedido aparece.
    Carbon::setTestNow(now()->addMinutes(61));
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();
    expect(DB::table('sales')->where('id', $venta->id)->value('status'))->toBe('pending')
        ->and(DB::table('payments')->where('sale_id', $venta->id)->value('status'))->toBe('succeeded');
});

it('si Bold responde que no, se suelta como siempre', function () {
    $e = Pedidos::armar();
    Bold::$cerrada = true;

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5])->assertStatus(422);

    $venta = DB::table('sales')->where('business_id', $e->negocio->id)->sole();
    expect(DB::table('payments')->where('sale_id', $venta->id)->value('status'))->toBe('failed')
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(0.0);
});

it('el QR del mostrador que se corta por tiempo no da 500 ni deja la venta abierta', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    Bold::$sinRespuesta = true;

    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => 1]],
        'forma_de_pago' => 'qr',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(422);

    $venta = DB::table('sales')->where('business_id', $negocio->id)->sole();
    expect($venta->status)->toBe('cancelled')
        ->and(DB::table('payments')->where('sale_id', $venta->id)->value('status'))->toBe('cancelled');
});

it('lo que Bold cobró después de vencido sale marcado en el panel de pagos', function () {
    $e = Pedidos::armar();
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');
    // Mientras espera a Bold sale como pendiente, para poder consultarlo desde el panel.
    expect(filaDelPanel($venta))->toMatchArray(['status' => 'pending', 'consultable_en_bold' => true]);

    Bold::$estado = 'EXPIRED';
    Carbon::setTestNow(now()->addMinutes(61));
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();
    expect(filaDelPanel($venta))->toBeNull();

    Bold::$estado = 'APPROVED';
    Bold::avisar(Bold::referencia($venta))->assertOk()->assertJsonPath('resultado', 'sin_cobro');

    expect(filaDelPanel($venta))->toMatchArray(['cobro_sin_capturar' => true, 'status' => 'rejected']);
    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/payments?status_group=sin_capturar')->assertOk()
        ->assertJsonPath('data.0.orderSales_id', $venta)->assertJsonCount(1, 'data');
});

it('el cobro por otro monto que encuentra el barrido también queda marcado', function () {
    $e = Pedidos::armar();
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');

    Bold::$monto = 1.0;
    Carbon::setTestNow(now()->addMinutes(61));
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect(DB::table('sales')->where('id', $venta)->value('status'))->toBe('draft')
        ->and(filaDelPanel($venta))->toMatchArray(['cobro_sin_capturar' => true])
        ->and(filaDelPanel($venta)['cobro_sin_capturar_motivo'])->toContain('monto');
});

it('un pedido de $0 con tarjeta nace como pedido normal, sin cobro en línea', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/admin/marketing/coupons', [
        'code' => 'GRATIS', 'type' => 'percent', 'value' => 100,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated();

    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba'], 'pickup' => true, 'address_id' => null,
        'coupon_code' => 'GRATIS',
    ])->assertCreated();
    $id = (int) $r->json('order.order_id');

    expect((float) DB::table('sales')->where('id', $id)->value('total'))->toBe(0.0)
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('pending')
        ->and(DB::table('payment_intents')->where('sale_id', $id)->exists())->toBeFalse()
        ->and($r->json('action'))->toBeNull();
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/orders/business', ['business_id' => $e->negocio->id])->assertOk()->assertJsonCount(1, 'orders');
});

function cobrosMandadosABold(): int
{
    return Http::recorded(fn ($r) => $r->method() === 'POST' && parse_url($r->url(), PHP_URL_PATH) === '/v1/payment')->count();
}

it('reintentar tras un corte no cobra otra vez mientras Bold no diga qué pasó', function (string $estado) {
    $e = Pedidos::armar();
    $tarjeta = ['methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba']];
    Bold::$sinRespuesta = true;
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], $tarjeta)->assertStatus(503);

    Bold::$sinRespuesta = false;
    Bold::$estado = $estado;
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], $tarjeta)
        ->assertStatus(503)->assertJsonPath('reason', 'cobro_sin_confirmar');

    expect(cobrosMandadosABold())->toBe(1)
        ->and(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(1);
})->with(['Bold no contesta' => 'caida', 'sigue procesando' => 'PROCESSING']);

it('si el cobro cortado sí salió, el reintento entrega ese pedido sin cobrar de nuevo', function () {
    $e = Pedidos::armar();
    $tarjeta = ['methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba']];
    Bold::$sinRespuesta = true;
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], $tarjeta)->assertStatus(503);
    $venta = (int) DB::table('sales')->where('business_id', $e->negocio->id)->value('id');

    Bold::$sinRespuesta = false;
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], $tarjeta)->assertCreated()
        ->assertJsonPath('order.order_id', $venta)->assertJsonPath('action.status', 'approved');

    expect(cobrosMandadosABold())->toBe(1)
        ->and(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(1)
        ->and(DB::table('sales')->where('id', $venta)->value('status'))->toBe('pending')
        ->and(DB::table('payments')->where('sale_id', $venta)->value('status'))->toBe('succeeded');
});

it('si Bold rechazó el cobro cortado, el reintento cobra de nuevo', function () {
    $e = Pedidos::armar();
    $tarjeta = ['methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba']];
    Bold::$sinRespuesta = true;
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], $tarjeta)->assertStatus(503);
    $venta = (int) DB::table('sales')->where('business_id', $e->negocio->id)->value('id');

    Bold::$sinRespuesta = false;
    Bold::$estado = 'REJECTED';
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], $tarjeta)->assertCreated();

    expect(cobrosMandadosABold())->toBe(2)
        ->and(DB::table('payments')->where('sale_id', $venta)->value('status'))->toBe('failed')
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(2.0);
});

/** @return list<string> los avisos que recibió el comprador por esa venta */
function avisosDelVecino(Pedidos $e, int $venta): array
{
    return Notification::where('user_id', $e->vecino->id)->get()
        ->filter(fn ($a) => (int) ($a->datos['order_id'] ?? 0) === $venta)->pluck('tipo')->values()->all();
}

it('al comprador se le avisa cuando el banco confirma o rechaza el cobro cortado', function (string $estado, array $avisos) {
    $e = Pedidos::armar();
    Bold::$sinRespuesta = true;
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], [
        'methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba'],
    ])->assertStatus(503);
    $venta = (int) DB::table('sales')->where('business_id', $e->negocio->id)->value('id');

    Bold::$estado = $estado;
    Carbon::setTestNow(now()->addMinutes(61));
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect(avisosDelVecino($e, $venta))->toBe($avisos);
})->with([
    'aprobado' => ['APPROVED', ['pago_confirmado']],
    'rechazado' => ['REJECTED', ['pago_rechazado']],
]);

it('el QR que nadie pagó no le manda aviso de rechazo al comprador', function () {
    $e = Pedidos::armar();
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');

    Bold::$estado = 'EXPIRED';
    Carbon::setTestNow(now()->addMinutes(61));
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect(avisosDelVecino($e, $venta))->toBe([]);
});
