<?php

declare(strict_types=1);

use App\Events\PaymentStatusUpdated;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;

beforeEach(fn () => Bold::falso());

function qrDelMostradorEnVivo(): array
{
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    $id = (int) test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => 1]],
        'forma_de_pago' => 'qr',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.venta_id');

    return [$dueno, $id];
}

it('el aviso del pago sale en el acto y no espera a la cola', function () {
    // En cola, con el trabajador dormido hasta 3 s, llegaba igual o después que el sondeo del panel.
    expect(PaymentStatusUpdated::class)->toImplement(ShouldBroadcastNow::class);
});

it('el QR del mostrador cobrado por el aviso de Bold se anuncia en el canal de la venta', function () {
    [, $id] = qrDelMostradorEnVivo();
    Event::fake([PaymentStatusUpdated::class]);

    Bold::avisar(Bold::referencia($id))->assertOk()->assertJsonPath('resultado', 'cobrado');

    Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $e) => $e->broadcastOn()->name === 'private-order.'.$id
        && $e->broadcastAs() === 'payment.updated'
        && $e->broadcastWith()['payment_status'] === 'APPROVED'
        && $e->broadcastWith()['orderSales_id'] === $id);
});

it('el QR rechazado también se anuncia, para que el panel lo diga sin esperar', function () {
    [, $id] = qrDelMostradorEnVivo();
    Event::fake([PaymentStatusUpdated::class]);

    Bold::$estado = 'REJECTED';
    Bold::avisar(Bold::referencia($id), 'SALE_REJECTED')->assertOk()->assertJsonPath('resultado', 'rechazado');

    Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $e) => $e->broadcastOn()->name === 'private-order.'.$id
        && $e->broadcastWith()['payment_status'] === 'REJECTED');
});

it('el canal de la venta del mostrador lo oye su tendero y no el de otra tienda', function () {
    config(['broadcasting.default' => 'reverb']);
    app(Factory::class)->forgetDrivers();
    require base_path('routes/channels.php');
    [$dueno, $id] = qrDelMostradorEnVivo();
    [$otro] = Tiendas::conDueno();

    foreach ([[$dueno, 200], [$otro, 403]] as [$quien, $estado]) {
        Sanctum::actingAs($quien);
        $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-order.'.$id])
            ->assertStatus($estado);
    }
});
