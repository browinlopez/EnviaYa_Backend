<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// Se devuelve en lo que se vende: el guineo de a uno y el queso en libras, no en gramos.
it('lo devolvible dice unidades y libras, y la devolución en libras cobra lo justo', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $venta = (int) $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [
            ['products_id' => $e->arroz->product_id, 'amount' => 9],
            ['products_id' => $e->queso->product_id, 'pedido_por' => 'cantidad', 'requested_qty' => 1.5],
        ],
        'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.venta_id');

    $d = $this->getJson("/v1/negocio/ventas-mostrador/{$venta}/devolvible")->assertOk()->json('data');
    $arroz = collect($d['lineas'])->firstWhere('products_id', $e->arroz->product_id);
    $queso = collect($d['lineas'])->firstWhere('products_id', $e->queso->product_id);

    expect($arroz['sale_unit'])->toBe('unidad')->and((float) $arroz['devolvible'])->toBe(9.0)
        ->and($queso['sale_unit'])->toBe('libra')->and((float) $queso['vendida'])->toBe(1.5);

    // Dos guineos de 3.500 y media libra de queso a 9.000 la libra.
    $r = $this->postJson("/v1/negocio/ventas-mostrador/{$venta}/devolucion", [
        'lineas' => [
            ['linea_id' => $arroz['linea_id'], 'cantidad' => 2],
            ['linea_id' => $queso['linea_id'], 'cantidad' => 0.5],
        ],
        'motivo' => 'no_lo_quiere',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data');
    expect((float) $r['monto'])->toBe(11500.0);

    $d = $this->getJson("/v1/negocio/ventas-mostrador/{$venta}/devolvible")->json('data');
    $queso = collect($d['lineas'])->firstWhere('products_id', $e->queso->product_id);
    // Lo devuelto por cada camino también en libras: el detalle tacha la línea con esto.
    expect((float) $queso['devuelta'])->toBe(0.5)->and((float) $queso['devolvible'])->toBe(1.0)
        ->and((float) $queso['devuelta_plata'])->toBe(0.5)->and((float) $queso['devuelta_saldo'])->toBe(0.0);

    // Más de lo que queda se dice en libras.
    $this->postJson("/v1/negocio/ventas-mostrador/{$venta}/devolucion", [
        'lineas' => [['linea_id' => $queso['linea_id'], 'cantidad' => 2]], 'motivo' => 'no_lo_quiere',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(422)
        ->assertJsonPath('message', 'De «'.$queso['nombre'].'» solo se pueden devolver 1 libra.');
});
