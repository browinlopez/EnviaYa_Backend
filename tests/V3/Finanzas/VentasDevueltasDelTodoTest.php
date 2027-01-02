<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Ventas\Pedidos;

// «2 ventas» cuando las dos se devolvieron confundía: las cifras dicen cuántas quedaron devueltas.
it('cuenta aparte las ventas devueltas del todo, en las cifras y en Lo que entró', function () {
    $e = Pedidos::armar();
    $entera = Devoluciones::delMostrador($e, 2);
    $aMedias = Devoluciones::delMostrador($e, 2);
    $pedido = Devoluciones::pedidoEntregado($e, 1);

    Devoluciones::devolver($e, 'ventas-mostrador', $entera, [
        'lineas' => [['linea_id' => Devoluciones::linea($entera), 'cantidad' => 2]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();
    Devoluciones::devolver($e, 'ventas-mostrador', $aMedias, [
        'lineas' => [['linea_id' => Devoluciones::linea($aMedias), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();
    Devoluciones::devolver($e, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1, 'al_estante' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();

    Sanctum::actingAs($e->dueno);
    $hoy = now()->toDateString();
    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json('cifras');
    $ingresos = $this->getJson('/v1/negocio/ingresos')->assertOk()->json();
    $rango = $this->getJson("/v1/negocio/ingresos?desde={$hoy}&hasta={$hoy}")->assertOk()->json('rango');

    expect($c['ventas_mostrador'])->toBe(2)
        ->and($c['ventas_mostrador_devueltas'])->toBe(1)
        ->and($c['pedidos'])->toBe(1)
        ->and($c['pedidos_devueltos'])->toBe(1)
        ->and($ingresos['ventas_hoy'])->toBe(3)
        ->and($ingresos['ventas_hoy_devueltas'])->toBe(2)
        ->and($ingresos['ventas_semana_devueltas'])->toBe(2)
        ->and($rango['ventas_devueltas'])->toBe(2)
        // El promedio es entre la única venta que quedó, no entre las tres.
        ->and((float) $ingresos['ticket_promedio'])->toBe((float) $c['vendido'])
        ->and((float) $rango['ticket_promedio'])->toBe((float) $c['vendido']);
});

it('sin devoluciones no cuenta ninguna devuelta', function () {
    $e = Pedidos::armar();
    Devoluciones::delMostrador($e, 1);

    Sanctum::actingAs($e->dueno);
    $ingresos = $this->getJson('/v1/negocio/ingresos')->assertOk()->json();

    expect($ingresos['ventas_hoy'])->toBe(1)
        ->and($ingresos['ventas_hoy_devueltas'])->toBe(0)
        ->and($ingresos['cifras_hoy']['pedidos_devueltos'])->toBe(0)
        ->and($ingresos['cifras_hoy']['ventas_mostrador_devueltas'])->toBe(0);
});
