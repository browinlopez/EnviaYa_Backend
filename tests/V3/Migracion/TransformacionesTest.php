<?php

declare(strict_types=1);

use App\Services\MigracionV3\Transformaciones as T;

// Reglas MySQL → V3 sin base: todo con datos inventados.

function pedidoDePrueba(array $cambios = []): array
{
    return [
        'orderSales_id' => 1, 'state' => 4, 'methods_id' => 1, 'pickup' => 0, 'payment_state' => 'paid',
        'domiciliary_id' => 3, 'ready_at' => null, 'llego_at' => null, ...$cambios,
    ];
}

it('lleva la hora de pared de Bogotá a UTC y deja nulas las fechas vacías', function () {
    expect(T::fecha('2026-11-20 10:00:00'))->toBe('2026-11-20 15:00:00+00:00')
        ->and(T::fecha(null))->toBeNull()
        ->and(T::fecha('0000-00-00 00:00:00'))->toBeNull();
});

it('reparte el rol de MySQL en roles de plataforma; 2, 5 y 6 salen de membresías', function () {
    expect(T::rolesDePlataforma(1, 'consulta'))->toBe(['buyer'])
        ->and(T::rolesDePlataforma(3, 'consulta'))->toBe(['courier'])
        ->and(T::rolesDePlataforma(4, 'gestor'))->toBe(['admin_gestor'])
        ->and(T::rolesDePlataforma(4, 'consulta'))->toBe(['admin_consulta'])
        ->and(T::rolesDePlataforma(7, null))->toBe(['investor'])
        ->and(T::rolesDePlataforma(2, null))->toBe([])
        ->and(T::rolesDePlataforma(6, null))->toBe([]);
});

it('pasa la oferta por libra a gramos con porción mínima de media libra', function () {
    $o = T::oferta(['sale_unit' => 'libra', 'price' => '9002.00', 'costo' => '5000.00', 'min_qty' => '0.250', 'step_qty' => '0.500']);

    expect($o['sale_unit'])->toBe('g')->and($o['display_unit'])->toBe('lb')
        ->and($o['price'])->toBe(18.004)->and($o['unit_cost'])->toBe(10.0)
        ->and((float) $o['min_qty'])->toBe(250.0)->and($o['step_qty'])->toBe(250.0);
});

it('lee el saldo de hoy en la unidad V3, negativo incluido', function () {
    expect(T::saldo(['sale_unit' => 'unidad', 'amount' => -3, 'stock_weight' => '0']))->toBe(-3.0)
        ->and(T::saldo(['sale_unit' => 'libra', 'amount' => 0, 'stock_weight' => '2.500']))->toBe(1250.0)
        ->and(T::saldo(['sale_unit' => 'kg', 'amount' => 0, 'stock_weight' => '1.250']))->toBe(1.25);
});

it('conserva el importe de una línea pesada en libras con el precio efectivo', function () {
    $l = T::linea('libra', 1.1, 9000, 9900.0, 'cantidad');

    expect($l['quantity'])->toBe(550.0)->and($l['line_total'])->toBe(9900.0)
        ->and(round(round($l['unit_price'], 4) * $l['quantity'], 2))->toBe(9900.0)
        ->and($l['requested_by_unit'])->toBe('cantidad');
});

it('reparte los estados 1–6 en venta, entrega, pago y reserva', function (array $cambios, string $venta, ?string $entrega, string $pago, string $reserva) {
    $plan = T::planDelPedido(pedidoDePrueba($cambios), null);

    expect([$plan['venta'], $plan['entrega'], $plan['pago'], $plan['reserva']])->toBe([$venta, $entrega, $pago, $reserva]);
})->with([
    'nuevo en efectivo' => [['state' => 1, 'payment_state' => 'pending_cash'], 'pending', 'pending', 'pending', 'active'],
    'nuevo con Bold rechazado' => [['state' => 1, 'methods_id' => 5, 'payment_state' => 'rejected'], 'draft', 'pending', 'failed', 'none'],
    'nuevo con Bold pagado' => [['state' => 1, 'methods_id' => 5], 'pending', 'pending', 'succeeded', 'active'],
    'preparando y listo' => [['state' => 2, 'ready_at' => '2026-11-20 10:00:00', 'payment_state' => 'pending_cash'], 'confirmed', 'ready', 'pending', 'active'],
    'en camino, llegó' => [['state' => 3, 'llego_at' => '2026-11-20 10:00:00', 'payment_state' => 'pending_cash'], 'confirmed', 'arrived', 'pending', 'active'],
    'entregado' => [[], 'completed', 'fulfilled', 'succeeded', 'consumed'],
    'cancelado con fiado' => [['state' => 5, 'methods_id' => 7], 'cancelled', 'cancelled', 'refunded', 'none'],
    'cancelado en efectivo' => [['state' => 5], 'cancelled', 'cancelled', 'cancelled', 'none'],
    'devolviendo' => [['state' => 6, 'payment_state' => 'pending_cash'], 'confirmed', 'failed', 'pending', 'active'],
]);

it('solo asigna domiciliario a lo que salió a domicilio', function () {
    expect(T::planDelPedido(pedidoDePrueba(), null)['asignacion'])->toBeTrue()
        ->and(T::planDelPedido(pedidoDePrueba(['pickup' => 1, 'domiciliary_id' => null]), null)['asignacion'])->toBeFalse()
        ->and(T::planDelPedido(pedidoDePrueba(['state' => 2]), null)['asignacion'])->toBeFalse();
});

it('cierra el QR del mostrador que nadie pagó salvo si es de hoy', function () {
    expect(T::planDelMostrador('pagada', false))->toBe(['venta' => 'completed', 'pago' => 'succeeded'])
        ->and(T::planDelMostrador('esperando', true))->toBe(['venta' => 'pending', 'pago' => 'pending'])
        ->and(T::planDelMostrador('esperando', false))->toBe(['venta' => 'cancelled', 'pago' => 'cancelled'])
        ->and(T::planDelMostrador('rechazada', false)['pago'])->toBe('failed');
});

it('traduce preórdenes, porcentajes y los pedidos guardados en la entrada', function () {
    expect(T::estadoDeLaPreorden('paid', true))->toBe(['status' => 'confirmed', 'sale' => true, 'confirmada' => true])
        ->and(T::estadoDeLaPreorden('confirmed', false)['status'])->toBe('pending')
        ->and(T::porcentaje('0.15'))->toBe(15.0)
        ->and(T::pedidosDeLaEntrada('[{"orderSales_id": 7}, {"orderSales_id": 7}, {"x": 1}]'))->toBe([7])
        ->and(T::lineasDeLaPreorden('[{"product_id": 2, "name": "Pan", "quantity": 0, "price": 1000.555}]'))
        ->toBe([['product_id' => 2, 'name' => 'Pan', 'quantity' => 1.0, 'price' => 1000.56, 'requested_by_unit' => null, 'agreed_amount' => null]])
        ->and(T::lineasDeLaPreorden([
            ['product_id' => 3, 'name' => 'Queso', 'quantity' => 1, 'price' => 9000, 'pedido_por' => 'cantidad', 'requested_qty' => 1.5],
            ['product_id' => 4, 'name' => 'Carne', 'quantity' => 1, 'price' => 12400, 'pedido_por' => 'valor', 'requested_value' => 15200],
        ]))
        ->toBe([
            ['product_id' => 3, 'name' => 'Queso', 'quantity' => 1.5, 'price' => 9000.0, 'requested_by_unit' => 'cantidad', 'agreed_amount' => 13500.0],
            ['product_id' => 4, 'name' => 'Carne', 'quantity' => 1.226, 'price' => 12400.0, 'requested_by_unit' => 'valor', 'agreed_amount' => 15200.0],
        ]);
});

it('pasa la confirmación de la residencia y, si dos direcciones discrepan, gana la más estricta', function () {
    expect(T::residencia('confirmada'))->toBe('confirmed')
        ->and(T::residencia('pendiente'))->toBe('pending')
        ->and(T::residencia('rechazada'))->toBe('rejected')
        ->and(T::residencia(null))->toBe('confirmed')
        ->and(T::residencia('confirmada', 'pending'))->toBe('pending')
        ->and(T::residencia('rechazada', 'pending'))->toBe('rejected')
        ->and(T::residencia('pendiente', 'rejected'))->toBe('rejected');
});
