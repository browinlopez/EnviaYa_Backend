<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Ventas\Pedidos;

// «Más comprados» cuenta el Mostrador y los pedidos entregados; lo cancelado o sin entregar no.
it('cuenta las veces que cada producto entró en una compra, de más a menos', function () {
    $e = Pedidos::armar();
    Devoluciones::delMostrador($e, 3);
    Devoluciones::delMostrador($e, 1);
    Devoluciones::pedidoEntregado($e, 2);
    // Un pedido que no se entregó no cuenta.
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['pickup' => true, 'address_id' => null])->assertCreated();

    Sanctum::actingAs($e->dueno);
    $d = $this->getJson('/v1/negocio/productos/mas-comprados')->assertOk()->json('data');

    expect($d['dias'])->toBe(30)
        ->and($d['productos'])->toBe([['product_id' => (int) $e->arroz->product_id, 'veces' => 3]]);
});

it('lo de hace más de 30 días no cuenta, salvo que se pidan 90', function () {
    $e = Pedidos::armar();
    Devoluciones::delMostrador($e, 1);
    // La venta no deja cambiar su fecha: se adelanta el reloj y la venta queda de hace 40 días.
    $this->travel(40)->days();

    Sanctum::actingAs($e->dueno);
    expect($this->getJson('/v1/negocio/productos/mas-comprados')->json('data.productos'))->toBe([])
        ->and($this->getJson('/v1/negocio/productos/mas-comprados?dias=90')->json('data.productos.0.veces'))->toBe(1);
    $this->getJson('/v1/negocio/productos/mas-comprados?dias=12')->assertStatus(422);
});
