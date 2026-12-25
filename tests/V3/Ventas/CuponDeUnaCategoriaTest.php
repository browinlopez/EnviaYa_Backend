<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// Un cupón de una categoría solo vale si el carrito la trae, y rebaja solo esos productos.

function cuponDeLacteos(int $categoria): void
{
    Sanctum::actingAs(Personas::con(4));
    test()->postJson('/v1/admin/marketing/coupons', [
        'code' => 'LACTEOS', 'type' => 'fixed', 'value' => 20000, 'category_id' => $categoria,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated();
}

it('sin productos de la categoría el cupón no aplica y lo dice', function () {
    $e = Pedidos::armar();
    $lacteos = Surtido::categoria('Lácteos');
    cuponDeLacteos($lacteos->id);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['coupon_code' => 'LACTEOS'])
        ->assertStatus(422)
        ->assertJsonFragment(['message' => "Este cupón es para productos de {$lacteos->name}."]);
});

it('con productos de la categoría descuenta solo sobre ellos', function () {
    $e = Pedidos::armar();
    $lacteos = Surtido::categoria('Lácteos');
    $leche = Surtido::oferta($e->negocio, 4000, 10);
    DB::table('business_products')->where('id', $leche->id)->update(['category_id' => $lacteos->id]);
    cuponDeLacteos($lacteos->id);

    $id = (int) $e->pedir([
        Pedidos::unidades($e->arroz->product_id, 3),
        Pedidos::unidades($leche->product_id, 1),
    ], ['coupon_code' => 'LACTEOS'])->assertCreated()->json('order.order_id');

    $venta = DB::table('sales')->where('id', $id)->first();
    // $20.000 de cupón, pero solo hay $4.000 de lácteos: el arroz no se rebaja.
    expect((float) $venta->subtotal)->toBe(14500.0)
        ->and((float) $venta->discount)->toBeLessThanOrEqual(4000.0)
        ->and((float) $venta->discount)->toBeGreaterThan(0.0);
});
