<?php

declare(strict_types=1);

use App\Events\OrderStatusUpdated;
use App\Models\Area;
use App\Models\Payment\PaymentIntent;
use App\Services\ConfirmacionDePago;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// El QR que el domiciliario dejó en pantalla sin pagar no traba la entrega: vence solo y vuelve a efectivo.
afterEach(fn () => Carbon::setTestNow());

/** @return array{0: int, 1: PaymentIntent} el pedido en la puerta y el intento del QR */
function qrEnLaPuerta(Pedidos $e): array
{
    Bold::falso();
    config(['services.rutas.proveedor' => 'osrm', 'services.rutas.osrm_url' => 'https://osrm.test']);
    Http::fake(['osrm.test/*' => Http::response(['routes' => [['geometry' => 'abc']]])]);
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['cash_tendered' => 10000])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    Flota::como($e->domi);
    test()->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertCreated();

    return [$id, PaymentIntent::where('sale_id', $id)->firstOrFail()];
}

function pagosDe(int $venta, string $estado, ?int $metodo = null): int
{
    return DB::table('payments')->where('sale_id', $venta)->where('status', $estado)
        ->when($metodo !== null, fn ($q) => $q->where('payment_method_id', $metodo))->count();
}

function barrerTrasElQr(int $minutos = 13): void
{
    Carbon::setTestNow(now()->addMinutes($minutos));
    test()->artisan('pagos:vencer-cobros')->assertSuccessful();
}

it('el QR que nadie pagó vence solo: Bold lo confirma sin pagar y el pedido vuelve a efectivo con el «paga con»', function (string $bold) {
    $e = Pedidos::armar();
    [$id, $intento] = qrEnLaPuerta($e);
    Bold::$estado = $bold;
    Event::fake([OrderStatusUpdated::class]);

    barrerTrasElQr();

    expect(DB::table('payments')->where('payment_intent_id', $intento->id)->value('status'))->toBe('failed')
        ->and(pagosDe($id, 'pending', 1))->toBe(1)
        ->and((float) DB::table('payments')->where('sale_id', $id)->where('status', 'pending')->value('cash_tendered'))->toBe(10000.0)
        ->and(Pedidos::enLaV3($id)->status)->toBe('confirmed');
    // Se le preguntó a Bold antes de cerrarlo.
    Http::assertSent(fn ($r) => $r->method() === 'GET' && str_ends_with($r->url(), '/v1/payment/'.$intento->provider_reference));
    // La tienda y la pantalla del pedido se enteran en vivo, ya en efectivo.
    Event::assertDispatched(OrderStatusUpdated::class, fn (OrderStatusUpdated $ev) => $ev->order->id === $id
        && $ev->broadcastWith()['methods_id'] === 1 && $ev->broadcastWith()['payment_state'] === 'pending_cash');

    Flota::entregar($e, $id, $e->domi);
    expect(DB::table('cash_movements')->where('sale_id', $id)->where('type', 'collection')->count())->toBe(1);
})->with(['Bold sigue en curso' => ['PROCESSING'], 'Bold lo dio por vencido' => ['EXPIRED']]);

it('no lo toca mientras el QR sigue en plazo más el margen', function () {
    $e = Pedidos::armar();
    [$id, $intento] = qrEnLaPuerta($e);
    Bold::$estado = 'PROCESSING';

    barrerTrasElQr(11);

    expect(DB::table('payments')->where('payment_intent_id', $intento->id)->value('status'))->toBe('pending')
        ->and(pagosDe($id, 'pending', 1))->toBe(0);
    Http::assertNotSent(fn ($r) => $r->method() === 'GET' && str_ends_with($r->url(), '/v1/payment/'.$intento->provider_reference));
});

it('si Bold sí cobró y el aviso no llegó, el barrido lo confirma como pagado', function () {
    $e = Pedidos::armar();
    [$id, $intento] = qrEnLaPuerta($e);
    Bold::$estado = 'APPROVED';

    barrerTrasElQr();

    expect(DB::table('payments')->where('payment_intent_id', $intento->id)->value('status'))->toBe('succeeded')
        ->and(pagosDe($id, 'pending'))->toBe(0);
    Sanctum::actingAs($e->dueno);
    expect(collect($this->getJson('/v1/negocio/pedidos')->assertOk()->json('orders'))->firstWhere('order_id', $id))
        ->toMatchArray(['methods_id' => 5, 'payment_state' => 'paid']);
});

it('si Bold no contesta, no se cierra a ciegas: se vuelve a preguntar en la siguiente vuelta', function () {
    $e = Pedidos::armar();
    [$id, $intento] = qrEnLaPuerta($e);
    Bold::$estado = 'caida';

    barrerTrasElQr();
    expect(DB::table('payments')->where('payment_intent_id', $intento->id)->value('status'))->toBe('pending');

    Bold::$estado = 'PROCESSING';
    barrerTrasElQr(5);
    expect(DB::table('payments')->where('payment_intent_id', $intento->id)->value('status'))->toBe('failed')
        ->and(pagosDe($id, 'pending', 1))->toBe(1);
});

it('el aviso de pago que llega después de entregar en efectivo no cobra doble: queda para devolver', function () {
    $e = Pedidos::armar();
    [$id, $intento] = qrEnLaPuerta($e);
    Bold::$estado = 'PROCESSING';
    barrerTrasElQr();
    Flota::entregar($e, $id, $e->domi);

    Bold::$estado = 'APPROVED';
    Bold::avisar($intento->provider_reference)->assertOk()->assertJsonPath('resultado', ConfirmacionDePago::SIN_COBRO);
    // El mismo aviso repetido no cambia nada.
    Bold::avisar($intento->provider_reference, extra: ['id' => 'evt-repetido'])->assertOk();

    expect(Pedidos::enLaV3($id)->status)->toBe('completed')
        ->and(pagosDe($id, 'succeeded'))->toBe(1)
        ->and(pagosDe($id, 'succeeded', 1))->toBe(1)
        ->and(DB::table('payments')->where('payment_intent_id', $intento->id)->value('status'))->toBe('failed')
        ->and(DB::table('payment_events')->where('notification_id', 'sin-captura:'.$intento->id)->count())->toBe(1);

    // El administrador lo ve en Pagos, entre los cobros por devolver.
    Sanctum::actingAs(Personas::con(4, ['nivel' => Area::NIVEL_GESTOR]));
    $fila = collect($this->getJson('/v1/admin/payments?status_group=sin_capturar&per_page=100')->assertOk()->json('data'))
        ->firstWhere('orderSales_id', $id);
    expect($fila)->not->toBeNull()->and((bool) $fila['cobro_sin_capturar'])->toBeTrue();
});

it('dos vueltas del barrido no duplican el efectivo ni vuelven a preguntar por el QR ya cerrado', function () {
    $e = Pedidos::armar();
    [$id, $intento] = qrEnLaPuerta($e);
    Bold::$estado = 'PROCESSING';

    barrerTrasElQr();
    barrerTrasElQr(5);

    $consultas = Http::recorded(fn ($r) => $r->method() === 'GET' && str_ends_with($r->url(), '/v1/payment/'.$intento->provider_reference))->count();
    expect(pagosDe($id, 'pending', 1))->toBe(1)
        ->and(pagosDe($id, 'failed', 5))->toBe(1)
        ->and($consultas)->toBe(1);
});

it('el QR del pedido entregado o cancelado no se toca', function () {
    $e = Pedidos::armar();
    [$id, $intento] = qrEnLaPuerta($e);
    Bold::$estado = 'PROCESSING';
    Flota::como($e->domi);
    $this->deleteJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertOk();
    Flota::entregar($e, $id, $e->domi);

    barrerTrasElQr();

    expect(DB::table('payments')->where('payment_intent_id', $intento->id)->value('status'))->toBe('cancelled')
        ->and(pagosDe($id, 'succeeded', 1))->toBe(1);
});
