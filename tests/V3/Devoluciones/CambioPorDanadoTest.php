<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Ventas\Pedidos;

it('el huevo roto se cambia por uno igual: sale como merma «dano» y no se mueve plata', function () {
    $e = Pedidos::armar();
    $venta = Devoluciones::delMostrador($e, 3);
    $linea = Devoluciones::linea($venta);

    $r = Devoluciones::cambiar($e, 'ventas-mostrador', $venta, ['linea_id' => $linea, 'cantidad' => 1, 'modo' => 'mismo'])
        ->assertCreated();

    $merma = DB::table('inventory_movements')->where('business_product_id', $e->arroz->id)->where('movement_type', 'waste')->first();
    expect($r->json('data.diferencia'))->toEqual(0)
        ->and($r->json('data.devolucion'))->toBeNull()
        ->and((float) Surtido::saldo($e->arroz)->on_hand)->toBe(6.0)
        ->and($merma->reason)->toBe('dano')
        ->and((float) $merma->quantity_delta)->toBe(-1.0)
        ->and(Devoluciones::caja($venta))->toBe(10500.0)
        ->and(DB::table('returns')->where('sale_id', $venta)->exists())->toBeFalse()
        ->and(DB::table('sale_exchanges')->where('id', $r->json('data.cambio_id'))->value('inventory_movement_id'))->toBe($merma->id);
});

it('sin más del mismo, un pedido entregado se cambia por otro producto y la diferencia se cobra en la caja', function () {
    $e = Pedidos::armar();
    $frijol = Surtido::oferta($e->negocio, 5000, 5);
    $pedido = Devoluciones::pedidoEntregado($e, 2);
    $antes = (float) Surtido::saldo($e->arroz)->on_hand;

    $r = Devoluciones::cambiar($e, 'pedidos', $pedido, [
        'linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1, 'modo' => 'otro', 'products_id' => $frijol->product_id,
    ])->assertCreated();

    $nueva = (int) $r->json('data.venta_nueva_id');
    expect($r->json('data.diferencia'))->toEqual(1500)
        ->and($r->json('data.texto'))->toBe('Cóbrale $1.500 de diferencia.')
        ->and($r->json('data.devolucion.monto'))->toEqual(3500)
        // Lo dañado no vuelve al estante; el frijol sale con su venta del Mostrador.
        ->and((float) Surtido::saldo($e->arroz)->on_hand)->toBe($antes)
        ->and((float) Surtido::saldo($frijol)->on_hand)->toBe(4.0)
        ->and(DB::table('sales')->where('id', $nueva)->value('status'))->toBe('completed')
        ->and(Devoluciones::caja($nueva))->toBe(1500.0)
        ->and(DB::table('returns')->where('sale_id', $pedido)->value('reason'))->toBe('danado');
});

it('sin más del mismo se devuelve: el dañado del Mostrador sale de la caja sin volver al estante', function () {
    $e = Pedidos::armar();
    $venta = Devoluciones::delMostrador($e, 2);

    Devoluciones::cambiar($e, 'ventas-mostrador', $venta, ['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1, 'modo' => 'devolver'])
        ->assertCreated()->assertJsonPath('data.devolucion.como_va', 'devuelta_en_caja')->assertJsonPath('data.diferencia', -3500);

    expect((float) Surtido::saldo($e->arroz)->on_hand)->toBe(8.0)->and(Devoluciones::caja($venta))->toBe(3500.0);
});
