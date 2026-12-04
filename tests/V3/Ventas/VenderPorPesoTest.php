<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Support\PrecioDeLaLinea;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

function quesoPorValor(Pedidos $e): void
{
    DB::table($e->queso->getTable())->where('id', $e->queso->id)->update(['allows_value_based_sale' => true]);
}

function pedidosDe(Pedidos $e): int
{
    return DB::table('sales')->where('business_id', $e->negocio->id)->count();
}

it('«3.000 de queso»: lo pedido por valor es lo que vale y no se pesa', function () {
    $e = Pedidos::armar();
    quesoPorValor($e);

    $r = $e->pedir([['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'valor', 'requested_value' => 3000]])
        ->assertCreated()->assertJsonPath('order.details.0.line_total', '3000.00');

    expect($r->json('order.weighing_state'))->not->toBe(OrdersSales::POR_PESAR)
        ->and((float) DB::table('sales')->where('id', $r->json('order.order_id'))->value('subtotal'))->toBe(3000.0);
});

it('si la tienda no lo vende por valor, pedirlo así da 422 y no crea el pedido', function () {
    $e = Pedidos::armar();

    $e->pedir([['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'valor', 'requested_value' => 3000]])
        ->assertStatus(422)->assertJsonPath('product_ids', [$e->queso->product_id]);

    expect(pedidosDe($e))->toBe(0);
});

it('una app vieja que no sabe de pesos recibe un 422 que se entiende', function () {
    $e = Pedidos::armar();

    $e->pedir([Pedidos::unidades($e->queso->product_id, 1)])->assertStatus(422)
        ->assertJsonPath('message', 'Actualiza la app para comprar productos que se venden al peso.')
        ->assertJsonPath('product_ids', [$e->queso->product_id]);

    expect(pedidosDe($e))->toBe(0);
});

it('200 libras no es un pedido: es un error de dedo', function () {
    $e = Pedidos::armar();

    $e->pedir([['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 200]])
        ->assertStatus(422)->assertJsonPath('message', 'Esa cantidad es más de lo que se puede pedir de una vez.');

    expect(pedidosDe($e))->toBe(0);
});

it('un peso disparatado al pesar no se guarda', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1]])
        ->assertCreated()->json('order.order_id');
    $linea = DB::table('sale_items')->where('sale_id', $id)->first();

    Sanctum::actingAs($e->dueno);
    $r = $this->putJson('/v1/negocio/pedidos/pesaje', ['order_id' => $id, 'lineas' => [['orderDet_id' => $linea->id, 'qty_final' => 3.0]]])
        ->assertStatus(422);

    expect($r->json('message'))->toContain('pidió')
        ->and(DB::table('sale_items')->where('id', $linea->id)->value('weighed_by'))->toBeNull();
});

it('nadie pesa el pedido de otra tienda', function () {
    $e = Pedidos::armar();
    $otra = Pedidos::armar();
    $id = (int) $e->pedir([['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1]])
        ->assertCreated()->json('order.order_id');
    $linea = DB::table('sale_items')->where('sale_id', $id)->first();

    Sanctum::actingAs($otra->dueno);
    $r = $this->putJson('/v1/negocio/pedidos/pesaje', ['order_id' => $id, 'lineas' => [['orderDet_id' => $linea->id, 'qty_final' => 1.0]]]);

    expect($r->status())->toBeIn([403, 404])
        ->and(DB::table('sale_items')->where('id', $linea->id)->value('weighed_by'))->toBeNull();
});

it('la cotización y el pedido calculan el peso igual', function () {
    $e = Pedidos::armar();
    $lineas = [['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1.5]];

    Sanctum::actingAs($e->vecino);
    $cotizado = $this->postJson('/v1/orders/cotizar', ['busines_id' => $e->negocio->id, 'products' => $lineas, 'address_id' => $e->direccion->id])
        ->assertOk()->json('total');
    $pedido = $e->pedir($lineas)->assertCreated()->json('order.total');

    expect((float) $cotizado)->toBe((float) $pedido);
});

it('en el mostrador «3.000 de queso» también cuesta 3.000, sin el centavo del redondeo', function () {
    $e = Pedidos::armar();
    quesoPorValor($e);
    Sanctum::actingAs($e->dueno);

    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->queso->product_id, 'pedido_por' => 'valor', 'requested_value' => 3000]],
        'forma_de_pago' => 'efectivo', 'cash_tendered' => 5000,
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->assertJsonPath('data.total', 3000);
});

it('el precio de la línea cuadra con lo pactado moviendo la cantidad una milésima si hace falta', function () {
    [$precio, $cantidad] = PrecioDeLaLinea::pactado(3000, 166.667);

    expect(PrecioDeLaLinea::importe($precio, $cantidad))->toBe(3000.0)
        ->and(abs($cantidad - 166.667))->toBeLessThanOrEqual(0.002);
});
