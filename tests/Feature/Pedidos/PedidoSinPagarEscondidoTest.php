<?php

use App\Models\Order\OrdersSales;
use App\Services\CancelacionDelPedido;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// Lo que espera el cobro en línea o que Bold rechazó no existe para la tienda ni el comprador.

function pedidoEscondidoSinPagar(string $pago): array
{
    $t = pedidoCancelable(2);
    DB::table('orderssales')->where('orderSales_id', $t['id'])->update(['payment_state' => $pago, 'pickup' => 1]);

    return $t;
}

test('la tienda no puede tocar por número un pedido sin pagar', function (string $pago) {
    $t = pedidoEscondidoSinPagar($pago);
    $id = $t['id'];
    Sanctum::actingAs($t['tendero']);

    $this->putJson('/v1/negocio/pedidos/estado', ['order_id' => $id, 'state' => 2])->assertNotFound();
    $this->putJson("/v1/negocio/pedidos/{$id}/cancelar", ['motivo' => 'No tengo arroz'])->assertNotFound();
    $this->postJson("/v1/negocio/pedidos/{$id}/listo")->assertNotFound();
    $this->getJson("/v1/negocio/pedidos/{$id}/pin")->assertNotFound();
    $this->postJson("/v1/negocio/pedidos/{$id}/devolucion")->assertNotFound();
    $this->putJson('/v1/negocio/pedidos/pesaje', [
        'order_id' => $id, 'lineas' => [['orderDet_id' => 1, 'qty_final' => 1]],
    ])->assertNotFound();

    expect((int) OrdersSales::find($id)->state)->toBe(OrdersSales::NUEVO);
})->with([OrdersSales::ESPERANDO_PAGO, OrdersSales::PAGO_RECHAZADO]);

test('el comprador tampoco cancela ni ve el PIN de un pedido sin pagar', function (string $pago) {
    $t = pedidoEscondidoSinPagar($pago);
    Sanctum::actingAs($t['comprador']);

    $this->putJson("/v1/orders/{$t['id']}/cancel")->assertNotFound();
    $this->getJson("/v1/orders/{$t['id']}/pin")->assertNotFound();

    expect((int) OrdersSales::find($t['id'])->state)->toBe(OrdersSales::NUEVO);
})->with([OrdersSales::ESPERANDO_PAGO, OrdersSales::PAGO_RECHAZADO]);

test('el pedido pagado sí se acepta por número', function () {
    $t = pedidoCancelable(2, cobrado: true);
    DB::table('orderssales')->where('orderSales_id', $t['id'])->update(['payment_state' => 'paid']);
    Sanctum::actingAs($t['tendero']);

    $this->putJson('/v1/negocio/pedidos/estado', ['order_id' => $t['id'], 'state' => 2])->assertOk();
});

test('cancelar vuelve a mirar el estado con la fila bloqueada', function (string $origen, array $desde) {
    $t = pedidoCancelable();
    // Lo que leyó la petición antes de que la tienda despachara.
    $leido = OrdersSales::findOrFail($t['id']);
    DB::table('orderssales')->where('orderSales_id', $t['id'])->update(['state' => OrdersSales::EN_CAMINO]);

    $hecho = app(CancelacionDelPedido::class)->cancelar($leido, $t['comprador']->user_id, $origen, null, $desde);

    expect($hecho['cambio'])->toBeTrue()->and($hecho['ya_estaba'])->toBeFalse()
        ->and((int) OrdersSales::find($t['id'])->state)->toBe(OrdersSales::EN_CAMINO)
        ->and(DB::table('status_history')->where('order_id', $t['id'])->exists())->toBeFalse();
})->with([
    'comprador' => [CancelacionDelPedido::COMPRADOR, [OrdersSales::NUEVO]],
    'tienda' => [CancelacionDelPedido::TIENDA, [OrdersSales::NUEVO, OrdersSales::PREPARANDO]],
]);

test('sin estados que exigir, cancelar sigue como antes', function () {
    $t = pedidoCancelable();
    $leido = OrdersSales::findOrFail($t['id']);

    $hecho = app(CancelacionDelPedido::class)->cancelar($leido, $t['comprador']->user_id, CancelacionDelPedido::COMPRADOR);

    expect($hecho['cambio'])->toBeFalse()->and((int) OrdersSales::find($t['id'])->state)->toBe(OrdersSales::CANCELADO);
});
