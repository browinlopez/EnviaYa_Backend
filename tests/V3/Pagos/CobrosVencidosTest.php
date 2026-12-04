<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Un cobro en línea que nadie terminó no puede apartar inventario ni bloquear la caja para siempre.
beforeEach(fn () => Bold::falso());

afterEach(fn () => Carbon::setTestNow());

function pedidoConQrAbandonado(Pedidos $e): int
{
    return (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');
}

function ventaDeMostrador(int $productoId, string $forma): TestResponse
{
    return test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $productoId, 'amount' => 1]],
        'forma_de_pago' => $forma,
    ], ['Idempotency-Key' => (string) Str::uuid()]);
}

it('el pedido con QR que nadie pagó en una hora suelta lo apartado y sigue escondido', function (string $bold) {
    $e = Pedidos::armar();
    $id = pedidoConQrAbandonado($e);
    expect((float) Surtido::saldo($e->arroz)->reserved)->toBe(2.0);

    Bold::$estado = $bold;
    Carbon::setTestNow(now()->addMinutes(61));
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft')
        ->and(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('failed')
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(0.0);
    Http::assertSent(fn ($r) => $r->method() === 'GET' && str_ends_with($r->url(), '/v1/payment/'.Bold::referencia($id)));

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/orders/user', ['user_id' => $e->vecino->getKey()])->assertOk()->assertJsonCount(0, 'orders');
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/orders/business', ['business_id' => $e->negocio->id])->assertOk()->assertJsonCount(0, 'orders');

    // Una segunda vuelta no lo vuelve a tocar: ya no espera a Bold.
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft');
})->with(['Bold sigue procesando' => ['PROCESSING'], 'Bold lo dio por vencido' => ['EXPIRED']]);

it('si Bold sí cobró, el barrido lo captura por el camino de siempre', function () {
    $e = Pedidos::armar();
    $id = pedidoConQrAbandonado($e);

    Carbon::setTestNow(now()->addMinutes(61));
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('pending')
        ->and(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('succeeded')
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(2.0);
});

it('no toca el cobro que todavía está en plazo ni el que Bold no pudo contestar', function () {
    $e = Pedidos::armar();
    $id = pedidoConQrAbandonado($e);

    Bold::$estado = 'PROCESSING';
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft');

    Bold::$estado = 'caida';
    Carbon::setTestNow(now()->addMinutes(61));
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft')
        ->and(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('pending')
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(2.0);
});

it('el barrido también cancela el QR del mostrador que nadie pagó, sin tocar el kardex', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    $id = (int) ventaDeMostrador($arroz->product_id, 'qr')->assertCreated()->json('data.venta_id');

    Bold::$estado = 'EXPIRED';
    Carbon::setTestNow(now()->addMinutes(61));
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('cancelled')
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(10.0);
});

it('el QR del mostrador que quedó esperando ayer no frena la primera venta de hoy', function (string $bold, string $quedo) {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    Carbon::setTestNow(now()->startOfDay()->addHours(20));
    $ayer = (int) ventaDeMostrador($arroz->product_id, 'qr')->assertCreated()->json('data.venta_id');

    Bold::$estado = $bold;
    Carbon::setTestNow(now()->addHours(14));
    ventaDeMostrador($arroz->product_id, 'efectivo')->assertCreated();

    expect(DB::table('sales')->where('id', $ayer)->value('status'))->toBe($quedo)
        ->and(DB::table('cash_register_sessions')->where('business_id', $negocio->id)->whereNull('closed_at')->count())->toBe(1);
})->with([
    'nadie lo pagó' => ['PROCESSING', 'cancelled'],
    'Bold lo cobró' => ['APPROVED', 'completed'],
]);

it('si Bold no contesta, la venta de hoy entra en el turno abierto en vez de fallar', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    Carbon::setTestNow(now()->startOfDay()->addHours(20));
    $ayer = (int) ventaDeMostrador($arroz->product_id, 'qr')->assertCreated()->json('data.venta_id');

    Bold::$estado = 'caida';
    Carbon::setTestNow(now()->addHours(14));
    ventaDeMostrador($arroz->product_id, 'efectivo')->assertCreated();

    expect(DB::table('sales')->where('id', $ayer)->value('status'))->toBe('pending');
});

it('el barrido está en el programador cada cinco minutos', function () {
    $tarea = collect(app(Schedule::class)->events())->first(fn ($t) => str_contains((string) $t->command, 'pagos:vencer-cobros'));

    expect($tarea)->not->toBeNull()->and($tarea->expression)->toBe('*/5 * * * *');
});
