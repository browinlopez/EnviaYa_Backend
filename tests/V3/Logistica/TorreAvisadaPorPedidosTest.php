<?php

// La Torre sondea cada 60 s de respaldo: pedidos nuevos y cambios de estado le llegan por el canal.

use App\Events\OrderCreated;
use App\Events\OrderStatusUpdated;
use App\Models\Order\OrdersSales;

function pedidoParaLaTorre(): OrdersSales
{
    return (new OrdersSales)->forceFill(['orderSales_id' => 41, 'busines_id' => 7, 'state' => 2]);
}

function canalesDeLaTorre(array $lista): array
{
    return array_map(fn ($c) => $c->name, $lista);
}

it('avisa a la Torre cuando llega un pedido, además de al negocio', function () {
    expect(canalesDeLaTorre((new OrderCreated(pedidoParaLaTorre()))->broadcastOn()))
        ->toBe(['private-business.7', 'private-admin.torre']);
});

it('avisa a la Torre cuando cambia el estado, además de al pedido y al negocio', function () {
    expect(canalesDeLaTorre((new OrderStatusUpdated(pedidoParaLaTorre()))->broadcastOn()))
        ->toBe(['private-order.41', 'private-business.7', 'private-admin.torre']);
});
