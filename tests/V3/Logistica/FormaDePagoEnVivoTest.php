<?php

declare(strict_types=1);

use App\Events\OrderStatusUpdated;
use App\Models\Payment\PaymentIntent;
use App\Services\ConfirmacionDePago;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// La forma de pago real sale de un solo sitio (`Payment::vigenteSql`) y todo la sigue en vivo.

function enLaPuertaConQr(Pedidos $e): array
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

function respuestaDeBold(PaymentIntent $intento, string $estado): array
{
    return ['status' => $estado, 'transaction_id' => 'TX-'.$intento->id,
        'amount' => ['total_amount' => (float) $intento->amount, 'currency' => 'COP (Colombian Pesos)']];
}

function enElTablero(Pedidos $e, int $id): array
{
    Sanctum::actingAs($e->dueno);

    return collect(test()->getJson('/v1/negocio/pedidos')->assertOk()->json('orders'))->firstWhere('order_id', $id);
}

function porRecibir(Pedidos $e): float
{
    Sanctum::actingAs($e->dueno);

    return (float) test()->getJson('/v1/negocio/efectivo')->assertOk()->json('resumen.pendiente');
}

it('efectivo → QR pagado en la puerta: el tablero dice QR, no queda efectivo por recibir y el ingreso va en la app', function () {
    $e = Pedidos::armar();
    [$id, $intento] = enLaPuertaConQr($e);

    // Con el QR en pantalla nadie ha pagado: sigue siendo efectivo por cobrar.
    expect(enElTablero($e, $id))->toMatchArray(['methods_id' => 1, 'payment_state' => 'pending_cash']);

    app(ConfirmacionDePago::class)->aplicar($intento, respuestaDeBold($intento, 'APPROVED'));
    expect(enElTablero($e, $id))->toMatchArray(['methods_id' => 5, 'payment_state' => 'paid']);

    Flota::entregar($e, $id, $e->domi);
    Sanctum::actingAs($e->dueno);
    $ingresos = $this->getJson('/v1/negocio/ingresos')->assertOk();

    expect(DB::table('cash_movements')->where('sale_id', $id)->count())->toBe(0)
        ->and(porRecibir($e))->toBe(0.0)
        ->and(collect($ingresos->json('por_medio_hoy'))->pluck('medio')->all())->toBe(['Pagado en la app']);
});

it('QR rechazado por Bold → vuelve solo a efectivo, con el «paga con», y sí queda efectivo por recibir', function () {
    $e = Pedidos::armar();
    [$id, $intento] = enLaPuertaConQr($e);

    app(ConfirmacionDePago::class)->aplicar($intento, respuestaDeBold($intento, 'REJECTED'));

    expect(enElTablero($e, $id))->toMatchArray(['methods_id' => 1, 'payment_state' => 'pending_cash'])
        ->and((float) DB::table('payments')->where('sale_id', $id)->where('status', 'pending')
            ->where('payment_method_id', 1)->value('cash_tendered'))->toBe(10000.0);

    Flota::entregar($e, $id, $e->domi);
    $total = (float) DB::table('sales')->where('id', $id)->value('total');
    Sanctum::actingAs($e->dueno);

    expect(DB::table('cash_movements')->where('sale_id', $id)->where('type', 'collection')->count())->toBe(1)
        ->and(porRecibir($e))->toBe($total)
        ->and(collect($this->getJson('/v1/negocio/ingresos')->assertOk()->json('por_medio_hoy'))->pluck('medio')->all())
        ->toBe(['Efectivo']);
});

it('el cambio de forma de pago sale al canal de la tienda, con la forma nueva', function () {
    $e = Pedidos::armar();
    [$id, $intento] = enLaPuertaConQr($e);
    Event::fake([OrderStatusUpdated::class]);

    app(ConfirmacionDePago::class)->aplicar($intento, respuestaDeBold($intento, 'APPROVED'));

    Event::assertDispatched(OrderStatusUpdated::class, function (OrderStatusUpdated $ev) use ($e, $id) {
        $canales = array_map(fn ($c) => $c->name, $ev->broadcastOn());

        return $ev->order->id === $id
            && in_array('private-business.'.$e->negocio->id, $canales, true)
            && in_array("private-order.{$id}", $canales, true)
            && $ev->broadcastWith()['methods_id'] === 5
            && $ev->broadcastWith()['payment_state'] === 'paid';
    });
});

it('volver a efectivo a mano y el rechazo de Bold también avisan a la tienda', function () {
    $e = Pedidos::armar();
    [$id] = enLaPuertaConQr($e);
    Event::fake([OrderStatusUpdated::class]);

    Flota::como($e->domi);
    $this->deleteJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertOk();
    Event::assertDispatched(OrderStatusUpdated::class, fn (OrderStatusUpdated $ev) => $ev->order->id === $id
        && $ev->broadcastWith()['methods_id'] === 1);

    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertCreated();
    $intento = PaymentIntent::where('sale_id', $id)->orderByDesc('id')->firstOrFail();
    app(ConfirmacionDePago::class)->aplicar($intento, respuestaDeBold($intento, 'EXPIRED'));

    Event::assertDispatchedTimes(OrderStatusUpdated::class, 2);
    expect(enElTablero($e, $id))->toMatchArray(['methods_id' => 1, 'payment_state' => 'pending_cash']);
});
