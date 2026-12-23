<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// El cliente tocó «Pagar» dos veces: el primer intento no le sale a la tienda como «Cancelado».
beforeEach(fn () => Bold::falso());

it('el intento reemplazado no sale en el tablero ni en el historial de la tienda', function () {
    $e = Pedidos::armar();
    Bold::$estado = 'PROCESSING';
    $viejo = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');
    $nuevo = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');
    expect(DB::table('sales')->where('id', $viejo)->value('status'))->toBe('cancelled');

    Bold::$estado = 'APPROVED';
    Bold::avisar(Bold::referencia($nuevo))->assertOk();

    Sanctum::actingAs($e->dueno);
    $tablero = collect($this->getJson('/v1/negocio/pedidos?business_id='.$e->negocio->id)->assertOk()->json('orders'));
    $historial = collect($this->getJson('/v1/negocio/pedidos/historial')->assertOk()->json('data'));

    expect($tablero->pluck('order_id')->all())->toBe([$nuevo])
        ->and($historial->pluck('order_id')->merge($historial->pluck('orderSales_id'))->filter()->all())->not->toContain($viejo);
});

it('un pedido que la tienda sí vio y canceló sigue saliendo como cancelado', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    Sanctum::actingAs($e->dueno);
    $this->putJson("/v1/negocio/pedidos/{$id}/cancelar", ['motivo' => 'Se nos acabó el producto'])->assertOk();

    $tablero = collect($this->getJson('/v1/negocio/pedidos?business_id='.$e->negocio->id)->assertOk()->json('orders'));
    expect($tablero->pluck('order_id')->all())->toBe([$id]);
});
