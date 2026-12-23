<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

it('el pago trae la comisión de VeciPa\'Ya y el descuento que pone la tienda, para el neto del negocio', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');
    $venta = DB::table('sales')->where('id', $id)->first();

    Sanctum::actingAs(Personas::con(4));
    $pago = collect($this->getJson('/v1/admin/payments?per_page=100')->assertOk()->json('data'))
        ->firstWhere('orderSales_id', $id);

    expect($pago)->not->toBeNull()
        ->and((float) $pago['comision_plataforma'])->toBe((float) $venta->platform_fee)
        ->and((float) $pago['comision_plataforma'])->toBeGreaterThan(0.0)
        ->and((float) $pago['descuento_negocio'])->toBe(0.0);
});
