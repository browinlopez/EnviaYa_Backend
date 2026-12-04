<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Bold cobra pesos enteros: lo guardado, lo cobrado y lo que ve la app tienen que ser lo mismo.
beforeEach(fn () => Bold::falso());

function montoQueMandamosABold(int $venta): float
{
    return (float) Bold::$cobrado[Bold::referencia($venta)]['total_amount'];
}

function pedidoEnPesosConTarjeta(Pedidos $e, array $linea, array $extra = []): int
{
    return (int) $e->pedir([$linea], $extra + ['methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba']])
        ->assertCreated()->json('order.order_id');
}

it('375 g a 12.990 el kilo se cobra en pesos enteros y Bold lo captura', function () {
    $e = Pedidos::armar();
    $carne = Surtido::oferta($e->negocio, 12990, 10, ['sale_unit' => 'kg']);
    $linea = ['product_id' => $carne->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 0.375];

    Sanctum::actingAs($e->vecino);
    $cotizado = (float) $this->postJson('/v1/orders/cotizar', [
        'busines_id' => $e->negocio->id, 'products' => [$linea], 'address_id' => $e->direccion->id,
    ])->assertOk()->json('total');
    $id = pedidoEnPesosConTarjeta($e, $linea);
    $total = (float) DB::table('sales')->where('id', $id)->value('total');

    expect($total)->toBe(round($total))->and($total)->toBe($cotizado)
        ->and(montoQueMandamosABold($id))->toBe($total)
        ->and((float) DB::table('payments')->where('sale_id', $id)->value('amount'))->toBe($total);

    Bold::avisar(Bold::referencia($id))->assertOk()->assertJsonPath('resultado', 'cobrado');
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('pending');
});

it('lo pedido por valor con centavos y el cupón de porcentaje también quedan en pesos enteros', function () {
    $e = Pedidos::armar();
    DB::table($e->queso->getTable())->where('id', $e->queso->id)->update(['allows_value_based_sale' => true]);
    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/admin/marketing/coupons', [
        'code' => 'SIETE', 'type' => 'percent', 'value' => 7, 'starts_at' => now()->subDay()->toDateString(),
        'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated();
    $linea = ['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'valor', 'requested_value' => 3000.5];

    $id = pedidoEnPesosConTarjeta($e, $linea, ['coupon_code' => 'SIETE']);
    $venta = DB::table('sales')->where('id', $id)->first();

    expect((float) $venta->discount)->toBe(round((float) $venta->discount))->and((float) $venta->discount)->toBeGreaterThan(0.0)
        ->and((float) $venta->total)->toBe(round((float) $venta->total))
        ->and(montoQueMandamosABold($id))->toBe((float) $venta->total);
    Bold::avisar(Bold::referencia($id))->assertOk()->assertJsonPath('resultado', 'cobrado');
});

it('el QR del mostrador con una línea pesada cobra lo mismo que guarda', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $carne = Surtido::oferta($negocio, 12990, 10, ['sale_unit' => 'kg']);
    Sanctum::actingAs($dueno);

    $id = (int) $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $carne->product_id, 'pedido_por' => 'cantidad', 'requested_qty' => 0.375]],
        'forma_de_pago' => 'qr',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.venta_id');
    $total = (float) DB::table('sales')->where('id', $id)->value('total');

    expect($total)->toBe(round($total))->and(montoQueMandamosABold($id))->toBe($total);
    $this->getJson("/v1/negocio/ventas-mostrador/{$id}/pago")->assertOk()->assertJsonPath('data.estado_pago', 'pagada');
});

it('sin monto o con otra moneda en la consulta de Bold no se captura', function (string $caso) {
    $e = Pedidos::armar();
    $id = pedidoEnPesosConTarjeta($e, Pedidos::unidades($e->arroz->product_id, 2));
    $caso === 'sin_monto' ? Bold::$sinMonto = true : Bold::$moneda = 'USD';

    Bold::avisar(Bold::referencia($id))->assertOk()->assertJsonPath('resultado', 'sin_cobro');

    expect(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('pending')
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft');
})->with(['sin_monto', 'otra_moneda']);
