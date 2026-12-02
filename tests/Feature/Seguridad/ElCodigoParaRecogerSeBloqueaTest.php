<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

// Sin tope en el mostrador, los mil códigos de tres dígitos se podían probar uno por uno.

function pedidoParaRecogerConCodigo(): array
{
    Queue::fake();
    $e = escenarioDeTope(null);
    DB::table('orderssales')->where('orderSales_id', $e['orderId'])->update([
        'pickup' => 1, 'state' => 2, 'domiciliary_id' => null, 'pin_entrega' => '305', 'ready_at' => now(),
    ]);
    Sanctum::actingAs($e['tendero']);

    return $e;
}

function entregarEnMostrador(int $pedido, string $pin)
{
    return test()->putJson('/v1/orders/update', ['order_id' => $pedido, 'state' => 4, 'pin' => $pin]);
}

it('a los cinco fallos se bloquea y ni el código correcto lo entrega', function () {
    $e = pedidoParaRecogerConCodigo();

    foreach (range(1, 5) as $_) {
        entregarEnMostrador($e['orderId'], '999')->assertStatus(422)->assertJsonPath('reason', 'pin_incorrecto');
    }

    entregarEnMostrador($e['orderId'], '998')->assertStatus(423)->assertJsonPath('reason', 'pin_bloqueado');
    entregarEnMostrador($e['orderId'], '305')->assertStatus(423)->assertJsonPath('reason', 'pin_bloqueado');

    $pedido = OrdersSales::find($e['orderId']);
    expect((int) $pedido->state)->toBe(2)->and((int) $pedido->pin_intentos)->toBe(5);
});

it('antes del tope el código correcto entrega', function () {
    $e = pedidoParaRecogerConCodigo();

    foreach (range(1, 4) as $_) {
        entregarEnMostrador($e['orderId'], '999')->assertStatus(422);
    }

    entregarEnMostrador($e['orderId'], '305')->assertOk();
    expect((int) OrdersSales::find($e['orderId'])->state)->toBe(4);
});

it('la tienda ve el bloqueo y la salida es cancelar el pedido', function () {
    $e = pedidoParaRecogerConCodigo();
    DB::table('orderssales')->where('orderSales_id', $e['orderId'])->update(['pin_intentos' => 5]);

    $this->getJson("/v1/negocio/pedidos/{$e['orderId']}/pin")
        ->assertOk()->assertJsonPath('data.bloqueado', true)->assertJsonPath('data.pin', null);

    $this->putJson("/v1/negocio/pedidos/{$e['orderId']}/cancelar", ['motivo' => 'El código para recoger quedó bloqueado'])
        ->assertOk();
    expect((int) OrdersSales::find($e['orderId'])->state)->toBe(OrdersSales::CANCELADO);
});

it('en la puerta el domiciliario también queda bloqueado a los cinco fallos', function () {
    Queue::fake();
    $e = escenarioDeTope(null);
    DB::table('orderssales')->where('orderSales_id', $e['orderId'])->update([
        'state' => 3, 'domiciliary_id' => $e['domiId'], 'pin_entrega' => '427', 'pin_intentos' => 5,
    ]);
    Sanctum::actingAs($e['repartidor']);

    $this->putJson('/v1/orders/update', ['order_id' => $e['orderId'], 'state' => 4, 'pin' => '427'])
        ->assertStatus(423)->assertJsonPath('reason', 'pin_bloqueado');
});
